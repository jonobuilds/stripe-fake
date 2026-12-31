<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What the rules of Radar can ask about a payment by card. The fake works out what follows from the payment, the card, the customer and the
 * earlier payments of the test. The test has to say the rest, such as where the customer is.
 *
 * @internal
 *
 * @link https://docs.stripe.com/radar/rules/supported-attributes
 */
final readonly class RadarFacts
{
    private const BRANDS = ['mastercard' => 'mc', 'discover' => 'dscvr', 'unionpay' => 'cup'];

    private const ADDRESS = ['line1' => 'line1', 'line2' => 'line2', 'postal_code' => 'postal_code', 'city' => 'city', 'state' => 'state', 'country' => 'country'];

    /** How long each period of a count is, with the last bucket. @link https://docs.stripe.com/radar/rules/reference#velocity-rules */
    private const PERIODS = ['hourly' => 3900, 'daily' => 90000, 'weekly' => 608400, 'yearly' => 31622400, 'all_time' => 157766400];

    private const UNITS = ['hours' => 3600, 'minutes' => 60, 'seconds' => 1];

    /**
     * @param  array<string, string|int|float|bool|null>  $given  What the test says about it.
     * @param  Closure(): array<string, Charge>  $charges  Every earlier attempt, oldest first.
     * @param  Closure(string): ?Customer  $customers
     * @param  Closure(string): ?Record  $accounts
     */
    public function __construct(
        private PaymentIntent $payment,
        private PaymentMethod $card,
        private array $given,
        private Closure $charges,
        private Closure $customers,
        private Closure $accounts,
        private ExchangeRateList $rates,
    ) {}

    /** @param  string  $name  As in a rule, such as :card_country: or ::order::. */
    public function find(string $name): string|float|bool|null
    {
        if (str_starts_with($name, '::')) {
            return $this->metadata(trim($name, ':'));
        }
        $name = trim($name, ':');
        $value = array_key_exists($name, $this->given) ? $this->given[$name] : $this->known($name);

        return is_int($value) ? (float) $value : $value;
    }

    private function metadata(string $key): ?string
    {
        [$of, $rest] = str_contains($key, ':') ? explode(':', $key, 2) : ['', $key];
        $metadata = match ($of) {
            'customer' => $this->customer($this->payment->customer)->metadata ?? [],
            'destination' => ($this->accounts)((string) $this->payment->terms->destination)?->map('metadata') ?? [],
            default => $this->payment->metadata,
        };
        $value = $metadata[in_array($of, ['customer', 'destination'], true) ? $rest : $key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    private function known(string $name): string|int|float|bool|null
    {
        [$brand, , $funding, $country] = TestCards::details($this->card->testCard);
        $payment = $this->payment;
        $checks = $this->card->checks('pass', 'pass');
        $isAuthenticated = $payment->isAuthenticated;

        return match (true) {
            $name === 'risk_score' => $this->score(),
            $name === 'risk_level' => $this->level(),
            in_array($name, ['fraudulent_dispute_score', 'early_fraud_warning_score', 'fraudulent_payment_score'], true) => $this->find(':risk_score:'),
            str_starts_with($name, 'amount_in_') => $this->amountIn(substr($name, 10), $payment->amount, $payment->currency),
            $name === 'currency' => $payment->currency,
            $name === 'payment_method_type' => 'card',
            $name === 'transaction_type' => 'charge',
            $name === 'charge_description' => $payment->description,
            $name === 'statement_descriptor' => $payment->statementDescriptorSuffix ?? $payment->statementDescriptor,
            $name === 'customer' => $payment->customer,
            $name === 'account' => $payment->account,
            $name === 'destination' => $payment->terms->destination,
            $name === 'billing_reason' => $payment->invoice?->reason,
            $name === 'is_recurring' => $payment->invoice?->subscription !== null,
            $name === 'is_off_session' => $payment->isOffSession,
            $name === 'is_checkout' => $payment->isFromCheckout || $payment->invoice?->isPaidInCheckout === true,
            $name === 'is_setup_intent' => false,
            $name === 'is_agent_initiated' => $payment->sharedToken !== null,
            $name === 'email' => $this->email($payment, $this->card),
            $name === 'email_domain' => ltrim((string) strrchr((string) $this->email($payment, $this->card), '@'), '@') ?: null,
            $name === 'cardholder_name' => self::name($this->card),
            str_starts_with($name, 'billing_address') => self::address(self::billing($this->card), substr($name, 16)),
            str_starts_with($name, 'shipping_address') => self::address(is_array($payment->shipping['address'] ?? null) ? $payment->shipping['address'] : [], substr($name, 17)),
            $name === 'card_bin' => TestCards::firstSix($this->card->testCard),
            $name === 'card_brand' => self::BRANDS[$brand] ?? $brand,
            $name === 'card_country' => $country,
            $name === 'card_funding' => $funding,
            $name === 'card_fingerprint' => $this->card->fingerprint(),
            $name === 'card_3d_secure_support' => TestCards::is3ds($this->card->testCard) ? 'optional' : 'not_supported',
            $name === 'card_3d_secure_result' => $isAuthenticated ? 'authenticated' : null,
            in_array($name, ['is_3d_secure', 'is_3d_secure_authenticated', 'has_liability_shift'], true) => $isAuthenticated,
            $name === 'digital_wallet' => $this->card->wallet === 'google_pay' ? 'android_pay' : $this->card->wallet ?? 'none',
            $name === 'has_cryptogram' => $this->card->wallet !== null,
            $name === 'cvc_check' => $checks['cvc_check'] ?? 'not_provided',
            $name === 'address_line1_check' => $checks['address_line1_check'] ?? 'not_provided',
            $name === 'address_zip_check' => $checks['address_postal_code_check'] ?? 'not_provided',
            $name === 'is_new_card_on_customer' => $payment->customer !== null && $this->earlier('customer', 'all_time', fn (Charge $charge): bool => $charge->method()->fingerprint() === $this->card->fingerprint()) === [],
            default => $this->counted($name),
        };
    }

    public function score(): int
    {
        $given = $this->given['risk_score'] ?? null;

        return is_numeric($given) ? (int) $given : match ($this->given['risk_level'] ?? TestCards::risk($this->card->testCard)) {
            'highest' => 80,
            'elevated' => 70,
            default => 20,
        };
    }

    /** @link https://docs.stripe.com/radar/transaction-risk-prevention#risk-outcomes */
    public function level(): string
    {
        $given = $this->given['risk_level'] ?? null;

        return is_string($given) ? $given : self::levelOf($this->score());
    }

    public static function levelOf(int $score): string
    {
        return match (true) {
            $score >= 75 => 'highest',
            $score >= 65 => 'elevated',
            default => 'normal',
        };
    }

    /** What Radar counts in the earlier payments of the test. */
    private function counted(string $name): int|float|null
    {
        $results = 'total|authorized|declined|blocked';
        $groups = 'card_number|customer|email|billing_address|shipping_address';
        $periods = implode('|', array_keys(self::PERIODS));
        if (preg_match("/^({$results})_charges_per_({$groups})_({$periods})$/D", $name, $of) === 1) {
            return count($this->earlier($of[2], $of[3], fn (Charge $charge): bool => $of[1] === 'total' || self::result($charge) === $of[1]));
        }
        if (preg_match("/^(card|email|name)_count_for_({$groups}|card)_({$periods})$/D", $name, $of) === 1) {
            $all = $this->earlier($of[2] === 'card' ? 'card_number' : $of[2], $of[3]);

            return count(array_unique(array_filter(array_map(fn (Charge $charge): ?string => match ($of[1]) {
                'card' => $charge->method()->fingerprint(),
                'email' => $this->email($charge->payment, $charge->method()),
                default => self::name($charge->method()),
            }, $all))));
        }
        if (preg_match("/^(dispute|refund)_count_on_card(?:_number)?_({$periods})$/D", $name, $of) === 1) {
            return count($this->earlier('card_number', $of[2], fn (Charge $charge): bool => $of[1] === 'dispute' ? $charge->isDisputed : $charge->refunds() !== []));
        }
        if (preg_match("/^(total|average)_usd_amount_(attempted|charged|failed|successful)_on_(card|customer)_({$periods})$/D", $name, $of) === 1) {
            $all = array_map(fn (Charge $charge): float => $this->amountIn('usd', $charge->payment->amount, $charge->payment->currency), $this->earlier($of[3] === 'card' ? 'card_number' : 'customer', $of[4], fn (Charge $charge): bool => match ($of[2]) {
                'failed' => $charge->hasFailed(),
                'successful' => ! $charge->hasFailed(),
                default => true,
            }));

            return match (true) {
                $of[1] === 'total' => array_sum($all),
                $all === [] => null,
                default => array_sum($all) / count($all),
            };
        }
        if (preg_match('/^(hours|minutes|seconds)_since_(customer_was_created|card_first_seen|email_first_seen|first_successful_auth_on_card)$/D', $name, $of) === 1) {
            $all = match ($of[2]) {
                'card_first_seen' => $this->earlier('card_number', 'all_time'),
                'email_first_seen' => $this->earlier('email', 'all_time'),
                'first_successful_auth_on_card' => $this->earlier('card_number', 'all_time', fn (Charge $charge): bool => ! $charge->hasFailed()),
                default => [],
            };
            $since = $of[2] === 'customer_was_created' ? $this->customer($this->payment->customer)?->created : (reset($all) ?: null)?->created;

            return $since === null ? null : intdiv(Clock::now() - $since, self::UNITS[$of[1]]);
        }

        throw new StripeFakeException("A Radar rule asks for :{$name}:, and the fake does not know it. Say it with radarSees(['{$name}' => ...]), or null when Radar would not know it either.");
    }

    /**
     * The attempts before this one with the same card, customer and so on.
     *
     * @param  (Closure(Charge): bool)|null  $isWanted
     * @return list<Charge>
     */
    private function earlier(string $group, string $period, ?Closure $isWanted = null): array
    {
        $of = fn (PaymentIntent $payment, PaymentMethod $card): ?string => match ($group) {
            'card_number' => $card->fingerprint(),
            'customer' => $payment->customer,
            'email' => $this->email($payment, $card),
            'billing_address' => self::address(self::billing($card), ''),
            default => self::address(is_array($payment->shipping['address'] ?? null) ? $payment->shipping['address'] : [], ''),
        };
        $here = $of($this->payment, $this->card);
        $since = Clock::now() - self::PERIODS[$period];

        return $here === null ? [] : array_values(array_filter(($this->charges)(), fn (Charge $charge): bool => $charge->type() === PaymentTypes::CARD
            && $charge->created >= $since && $of($charge->payment, $charge->method()) === $here && ($isWanted === null || $isWanted($charge))));
    }

    private static function result(Charge $charge): string
    {
        return match (true) {
            $charge->isBlocked() => 'blocked',
            $charge->hasFailed() => 'declined',
            default => 'authorized',
        };
    }

    private function amountIn(string $currency, int $amount, string $of): float
    {
        $rate = $this->rates->between($of, $currency)
            ?? throw new StripeFakeException("A Radar rule asks for an amount in {$currency}, and this payment is in {$of}. Give the exchange rate with hasExchangeRate('{$of}', '{$currency}', ...).");

        return round($amount / 10 ** ChargeLimits::places($of) * $rate, 4);
    }

    private function customer(?string $id): ?Customer
    {
        return $id === null ? null : ($this->customers)($id);
    }

    private function email(PaymentIntent $payment, PaymentMethod $card): ?string
    {
        return $payment->receiptEmail ?? $this->customer($payment->customer)->email ?? $card->billingDetails->email(); // Checked in Stripe test mode on 2026-12-30.
    }

    private static function name(PaymentMethod $card): ?string
    {
        $name = $card->billingDetails->toArray(ApiVersion::newest())['name'] ?? null;

        return is_string($name) ? $name : null;
    }

    /** @return array<array-key, mixed> */
    private static function billing(PaymentMethod $card): array
    {
        $address = $card->billingDetails->toArray(ApiVersion::newest())['address'] ?? null;

        return is_array($address) ? $address : [];
    }

    /**
     * One line of it, or all of it such as "1234 Main St #2A Brooklyn, NY 10022 US".
     *
     * @param  array<array-key, mixed>  $address
     */
    private static function address(array $address, string $part): ?string
    {
        $of = fn (string $name): string => is_string($address[$name] ?? null) ? $address[$name] : '';
        if ($part !== '') {
            return $of(self::ADDRESS[$part]) === '' ? null : $of(self::ADDRESS[$part]);
        }
        $city = implode(', ', array_filter([$of('city'), $of('state')]));

        return implode(' ', array_filter([$of('line1'), $of('line2'), $city, $of('postal_code'), $of('country')])) ?: null;
    }
}
