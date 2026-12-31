<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The kinds of payment method that a payment or a setup takes, and what the request wants from each of them.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options
 */
final readonly class PaymentTypes
{
    public const CARD = 'card';

    /** What Stripe calls a debit of a bank account that is a source. It no longer makes any. */
    public const LEGACY_DEBIT = 'ach_debit';

    /** A card on a reader. @link https://docs.stripe.com/terminal */
    public const PRESENT = 'card_present';

    /** A debit card of the Canadian network Interac on a reader. @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA */
    public const INTERAC = 'interac_present';

    /** What names the types of the payments of a subscription: payment_settings[payment_method_types]. */
    public const BY_SUBSCRIPTION = 'payment_settings';

    /** @link https://docs.stripe.com/payments/ach-direct-debit */
    public const BANK_ACCOUNT = 'us_bank_account';

    /** @link https://docs.stripe.com/payments/bacs-debit */
    public const BACS = 'bacs_debit';

    /** @link https://docs.stripe.com/payments/sepa-debit */
    public const SEPA = 'sepa_debit';

    /** @link https://docs.stripe.com/payments/acss-debit */
    public const ACSS = 'acss_debit';

    /** @link https://docs.stripe.com/payments/au-becs-debit */
    public const AU_BECS = 'au_becs_debit';

    /** @link https://docs.stripe.com/payments/nz-bank-account */
    public const NZ_BANK_ACCOUNT = 'nz_bank_account';

    /** The kinds of bank account that are debited, which takes days, and the currencies of each. */
    private const DEBITS = [
        self::BANK_ACCOUNT => ['usd'], self::BACS => ['gbp'], self::SEPA => ['eur'], self::ACSS => ['cad', 'usd'], self::AU_BECS => ['aud'], self::NZ_BANK_ACCOUNT => ['nzd'],
    ];

    /** Cash that the customer has with Stripe, which comes by bank transfer. @link https://docs.stripe.com/payments/customer-balance */
    public const CASH = 'customer_balance';

    /**
     * @param  list<string>  $types
     * @param  string|null  $namedBy  The parameter that named them, or null when that was left to Stripe.
     * @param  array<string, array<string, mixed>>  $wanted  By type.
     * @param  list<string>|null  $allowed  What allowed_payment_method_types said, with those that are switched off.
     */
    public function __construct(public array $types = [self::CARD], public ?string $namedBy = null, private array $wanted = [], public ?array $allowed = null) {}

    /** What a payment with a card can say about how the card is used. The other options are about the capture. */
    private const CARD_USE = [
        'network' => ['amex', 'cartes_bancaires', 'diners', 'discover', 'eftpos_au', 'girocard', 'interac', 'jcb', 'link', 'mastercard', 'unionpay', 'unknown', 'visa'],
        'request_three_d_secure' => ['any', 'automatic', 'challenge'],
        'setup_credential_usage' => self::USAGES,
        'stored_credential_usage' => self::USAGES,
    ];

    /** @link https://docs.stripe.com/payments/cards/save-and-reuse#choose-the-credential-usage-type */
    private const USAGES = ['installment', 'recurring', 'unscheduled'];

    public static function isSwitchedOff(string $type): bool
    {
        return in_array($type, AccountMethods::$switchedOff, true);
    }

    /** @return list<string> Those whose money comes from a bank account days later. */
    public static function debits(): array
    {
        return array_keys(self::DEBITS);
    }

    /** Whether it is a card, typed in or held against a reader. */
    public static function isCard(string $type): bool
    {
        return $type === self::CARD || self::isPresent($type);
    }

    /** Whether it is a card that is held against a reader. */
    public static function isPresent(string $type): bool
    {
        return $type === self::PRESENT || $type === self::INTERAC;
    }

    public static function isDebit(string $type): bool
    {
        return isset(self::DEBITS[$type]);
    }

    /** @return list<string> What a payment can be made with. */
    public static function known(): array
    {
        return [self::CARD, self::PRESENT, self::INTERAC, ...self::debits(), self::CASH, ...array_filter(RedirectMethods::types(), fn (string $type): bool => ! RedirectMethods::isGone($type))];
    }

    /** @return list<string>|null The currencies that a type takes, or null for any. */
    private static function currencies(string $type): ?array
    {
        return match (true) {
            self::isDebit($type) => self::DEBITS[$type],
            $type === self::INTERAC => ['cad'],
            RedirectMethods::isKnown($type) => RedirectMethods::currencies($type),
            default => null,
        };
    }

    /** Whether the money can be held until it is captured. */
    private static function canWait(string $type): bool
    {
        return ($type !== self::INTERAC && self::isCard($type)) || (RedirectMethods::isKnown($type) && RedirectMethods::canWait($type));
    }

    /** The parameter that names the types, which has another name since 2026-09-30.endive. */
    public static function parameter(Parameters $params): ?string
    {
        return $params->has('payment_method_types') ? 'payment_method_types' : ($params->has('allowed_payment_method_types') ? 'allowed_payment_method_types' : null);
    }

    /**
     * @param  list<string>  $supported
     * @param  'payment'|'setup'  $kind
     */
    public static function read(Parameters $params, array $supported, string $kind = 'payment'): self
    {
        $name = self::parameter($params);
        if ($name === null) {
            return (new self)->with($params);
        }
        $types = $params->isEmpty($name) ? [] : array_values(array_unique($params->strings($name)));
        if ($types === []) {
            throw StripeError::emptyParameter($name); // Checked in Stripe test mode on 2026-12-30, like the unknown types.
        }
        foreach ($types as $type) {
            if ($type === 'custom') {
                throw $params->unsupported("{$name}[]={$type}");
            }
            if (! in_array($type, $supported, true)) {
                throw StripeError::unknownType($type, $kind, $name);
            }
        }

        // Checked in Stripe test mode on 2026-12-30.
        $off = array_values(array_filter($types, self::isSwitchedOff(...)));
        if ($off !== [] && $name === 'payment_method_types') {
            throw StripeError::typeSwitchedOff($off[0], $kind);
        }
        $allowed = $name === 'allowed_payment_method_types' ? $types : null;
        $types = array_values(array_diff($types, $off));
        if ($types === []) {
            throw StripeError::allTypesSwitchedOff();
        }

        return (new self($types, $name, allowed: $allowed))->with($params);
    }

    /** With what a later request wants instead, which leaves the other options of a card as they are. Checked in Stripe test mode on 2026-12-30. Stripe ignores the options of a type that the payment does not take. */
    public function with(Parameters $params): self
    {
        if (! $params->has('payment_method_options')) {
            return $this;
        }
        $given = $params->nested('payment_method_options', [self::CARD, self::PRESENT, self::INTERAC, self::BANK_ACCOUNT, self::CASH, self::ACSS, ...array_filter(RedirectMethods::types(), fn (string $type): bool => RedirectMethods::optionNames($type) !== [])]);
        $wanted = $this->wanted;
        if ($given->has(self::CARD)) {
            $card = $given->nested(self::CARD, ['request_incremental_authorization', 'request_multicapture', 'request_overcapture', 'mandate_options', 'setup_future_usage', ...array_keys(self::CARD_USE)]);
            foreach (['request_incremental_authorization', 'request_multicapture', 'request_overcapture'] as $name) {
                $wanted[self::CARD][$name] = $card->oneOf($name, ['if_available', 'never']) ?? $wanted[self::CARD][$name] ?? null;
            }
            foreach (self::CARD_USE as $name => $values) {
                $wanted[self::CARD][$name] = $card->choice($name, $values) ?? $wanted[self::CARD][$name] ?? null;
            }
            $wanted[self::CARD]['mandate_options'] = IndianMandate::read($card) ?? $wanted[self::CARD]['mandate_options'] ?? null;
            if ($card->isEmpty('setup_future_usage')) {
                unset($wanted[self::CARD]['setup_future_usage']);
            } elseif ($card->has('setup_future_usage')) {
                $wanted[self::CARD]['setup_future_usage'] = $card->choice('setup_future_usage', ['none', 'off_session', 'on_session']);
            }
            if ($card->string('request_overcapture') === 'if_available' && ! ChargeLimits::allowsOvercapture()) { // How much more depends on the card, its country and what your business sells.
                throw $params->unsupported('payment_method_options[card][request_overcapture]=if_available before the test names your limit with allowsOvercapture()');
            }
        }
        if ($given->has(self::PRESENT)) {
            $present = $given->nested(self::PRESENT, ['capture_method', 'request_extended_authorization', 'request_incremental_authorization_support', 'routing']);
            $wanted[self::PRESENT] = ['capture_method' => $present->oneOf('capture_method', ['manual', 'manual_preferred'])];
            foreach (['request_extended_authorization', 'request_incremental_authorization_support'] as $name) {
                $wanted[self::PRESENT][$name] = $present->has($name) ? $present->boolean($name) : null;
            }
            $priority = $present->nested('routing', ['requested_priority'])->oneOf('requested_priority', ['domestic', 'international']);
            $wanted[self::PRESENT]['routing'] = $priority === null ? null : ['requested_priority' => $priority];
        }
        if ($given->has(self::INTERAC)) {
            $given->nested(self::INTERAC, []); // It has no options yet.
        }
        if ($given->has(self::BANK_ACCOUNT)) {
            $wanted[self::BANK_ACCOUNT] = ['verification_method' => $given->nested(self::BANK_ACCOUNT, ['verification_method'])->oneOf('verification_method', ['automatic', 'microdeposits'])];
        }
        if ($given->has(self::ACSS)) {
            $wanted[self::ACSS] = $this->canadianMandate($given->nested(self::ACSS, ['currency', 'mandate_options', 'verification_method']));
        }
        foreach (RedirectMethods::types() as $type) {
            if ($given->has($type)) {
                $options = $given->nested($type, RedirectMethods::optionNames($type));
                foreach (array_diff(RedirectMethods::optionNames($type), ['on_demand', 'subscriptions']) as $name) { // Stripe does not show what these tell Klarna.
                    if ($name === 'mandate_options') {
                        if ($options->has($name)) {
                            $wanted[$type][$name] = self::mandate($options->nested($name, match ($type) {
                                'payto' => ['amount', 'amount_type', 'end_date', 'payment_schedule', 'payments_per_period', 'purpose', 'start_date'],
                                'pix' => ['amount', 'amount_includes_iof', 'amount_type', 'currency', 'end_date', 'payment_schedule', 'reference', 'start_date'],
                                default => ['amount', 'amount_type', 'description', 'end_date'],
                            }), $type === 'upi');
                        }

                        continue;
                    }
                    $value = $options->string($name);
                    $wanted[$type][$name] = $value !== null && in_array($name, ['expires_after_days', 'expires_after_seconds', 'expires_at'], true) ? (int) $value : $value;
                }
            }
        }
        if ($given->has(self::CASH)) {
            $wanted[self::CASH] = $this->transfer($given->nested(self::CASH, ['bank_transfer', 'funding_type']));
        }

        return new self($this->types, $this->namedBy, array_map(fn (array $one): array => array_filter($one, fn (mixed $value): bool => $value !== null), $wanted), $this->allowed);
    }

    /**
     * With how the invoice wants its card to be used.
     *
     * @param  array<string, mixed>  $card
     */
    public function using(array $card): self
    {
        return new self($this->types, $this->namedBy, [...$this->wanted, self::CARD => $card], $this->allowed);
    }

    /** With the options that were sent before the types changed. */
    public function remembering(self $earlier): self
    {
        return new self($this->types, $this->namedBy, $earlier->wanted, $this->allowed);
    }

    /**
     * With the type of a payment method that is used. Without named types, your settings in the Dashboard decide, and the fake takes it that
     * they allow what the application uses. Bank transfers have to be named.
     */
    /** @param  'payment'|'setup'  $kind */
    public function including(string $type, string $kind = 'payment'): self
    {
        if (in_array($type, $this->types, true)) {
            return $this;
        }

        if ($this->namedBy === null && self::isSwitchedOff($type)) {
            throw StripeError::typeNotAllowed($type, $kind); // Checked in Stripe test mode on 2026-12-30.
        }

        return $this->namedBy === null && $type !== self::CASH
            ? new self([...$this->types, $type], null, $this->wanted)
            : throw StripeError::refusedValue("The payment method is of type {$type}, but this takes ".implode(', ', $this->types).' only.'); // Checked in Stripe test mode on 2026-12-28.
    }

    /** With a type that somebody who pays an invoice chose, whatever the invoice names. Checked in Stripe test mode on 2026-12-30. */
    public function adding(string $type): self
    {
        return in_array($type, $this->types, true) ? $this : new self([...$this->types, $type], $this->namedBy, $this->wanted, $this->allowed);
    }

    /** With what an application cannot ask for by itself. */
    public function withLegacyDebit(): self
    {
        return $this->adding(self::LEGACY_DEBIT);
    }

    public static function isTaken(string $type, string $currency): bool
    {
        $currencies = self::currencies($type);

        return $currencies === null || in_array($currency, $currencies, true);
    }

    /** What Stripe refuses when a payment is made with a payment method of this type. */
    public static function ensureTakes(string $type, string $currency, string $captureMethod): void
    {
        if ($captureMethod === 'manual' && ! self::canWait($type)) {
            throw StripeError::refusedValue("The payment method type {$type} does not take capture_method=manual.");
        }
        $currencies = self::currencies($type);
        if ($currencies !== null && ! in_array($currency, $currencies, true)) {
            throw StripeError::refusedValue("The payment method type {$type} takes ".implode(', ', $currencies)." only, and not {$currency}.", 'currency');
        }
    }

    /**
     * What the customer agrees to for later payments by Pix or UPI, as Stripe shows it again.
     *
     * @return array<string, int|string|null>
     */
    private static function mandate(Parameters $given, bool $endsAtTime): array
    {
        $shown = [];
        foreach (['amount', 'amount_includes_iof', 'amount_type', 'currency', 'description', 'end_date', 'payment_schedule', 'payments_per_period', 'purpose', 'reference', 'start_date'] as $name) {
            if ($given->has($name)) {
                $value = $given->string($name);
                $shown[$name] = $name === 'amount' || $name === 'payments_per_period' || ($name === 'end_date' && $endsAtTime) ? (int) $value : $value;
            }
        }

        return $shown;
    }

    /** @return array<string, mixed> What was asked for with payment_method_options. */
    public function wantedFor(string $type): array
    {
        return $this->wanted[$type] ?? [];
    }

    /**
     * For which later payments a payment method is saved. An option of its type goes before what the payment says.
     *
     * @link https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options-card-setup_future_usage
     */
    public function usage(string $type, ?string $ofPayment): ?string
    {
        $own = $type === self::CARD ? $this->wanted[$type]['setup_future_usage'] ?? null : null;

        return match (true) {
            $own === 'none' => null,
            is_string($own) => $own,
            default => $ofPayment,
        };
    }

    /**
     * Whether the application wants the customer to authenticate this card, although their bank may not ask for it.
     *
     * Without the customer that fails for every card. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/3d-secure/authentication-flow#manual-three-ds
     */
    public function wantAuthentication(PaymentMethod $card, bool $isOffSession = false): bool
    {
        return $card->type() === self::CARD && in_array($this->wanted[self::CARD]['request_three_d_secure'] ?? null, ['any', 'challenge'], true) && ($isOffSession || TestCards::is3ds($card->testCard));
    }

    /** The type of the payment method that is chosen, or that a customer would choose in the browser. */
    public function of(?PaymentMethod $method): string
    {
        return $method?->type() ?? (in_array(self::CARD, $this->types, true) ? self::CARD : $this->types[0]);
    }

    /** @link https://docs.stripe.com/payments/incremental-authorization */
    public function mayIncrease(): bool
    {
        return ($this->wanted[self::CARD]['request_incremental_authorization'] ?? null) === 'if_available';
    }

    /** @link https://docs.stripe.com/terminal/features/incremental-authorizations */
    public function mayIncreaseOnReader(): bool
    {
        return ($this->wanted[self::PRESENT]['request_incremental_authorization_support'] ?? null) === true;
    }

    /**
     * How the money of a payment is taken when it is made with this type. A card on a reader can have a capture method of its own. "Interac card
     * payments are authorized and captured in a single step", also with manual_preferred.
     *
     * @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA
     */
    public function captureMethod(string $type, string $ofPayment): string
    {
        $wanted = $this->wanted[self::PRESENT]['capture_method'] ?? null;

        return match (true) {
            $wanted === null || ! self::isPresent($type) => $ofPayment,
            $type === self::INTERAC && $wanted === 'manual_preferred' => $ofPayment === 'manual' ? 'automatic' : $ofPayment,
            default => 'manual',
        };
    }

    /** Whether a card on a reader waits for its capture where its network can do that. */
    public function prefersToWait(): bool
    {
        return ($this->wanted[self::PRESENT]['capture_method'] ?? null) === 'manual_preferred';
    }

    /** The network that the application prefers for a card on a reader that belongs to two: domestic or international. */
    public function preferredNetwork(): ?string
    {
        $routing = $this->wanted[self::PRESENT]['routing'] ?? null;
        $asked = is_array($routing) ? $routing['requested_priority'] ?? null : null;

        return is_string($asked) ? $asked : null;
    }

    /** @link https://docs.stripe.com/payments/multicapture */
    public function mayCaptureAgain(): bool
    {
        return ($this->wanted[self::CARD]['request_multicapture'] ?? null) === 'if_available';
    }

    /** @link https://docs.stripe.com/payments/overcapture */
    public function mayOvercapture(): bool
    {
        return ($this->wanted[self::CARD]['request_overcapture'] ?? null) === 'if_available';
    }

    /** The kind of bank transfer that can bring the money, or null when only the cash that is there can pay. */
    public function transferType(): ?string
    {
        $transfer = $this->wanted[self::CASH]['bank_transfer'] ?? null;

        return is_array($transfer) && is_string($transfer['type'] ?? null) ? $transfer['type'] : null;
    }

    /** Where the account is that the customer sends euros to, or null for the usual one. */
    public function transferCountry(): ?string
    {
        $transfer = $this->wanted[self::CASH]['bank_transfer'] ?? null;
        $country = is_array($transfer) && is_array($transfer['eu_bank_transfer'] ?? null) ? $transfer['eu_bank_transfer']['country'] ?? null : null;

        return is_string($country) ? $country : null;
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    public function ensureSaves(?string $usage): void
    {
        if ($usage !== null && in_array(self::CASH, $this->types, true)) {
            throw StripeError::refusedValue('setup_future_usage does not go together with the payment method type customer_balance.');
        }
    }

    /**
     * The type of a payment method that a request describes.
     *
     * @param  list<string>  $others  Besides cards, bank accounts and what the customer uses somewhere else.
     */
    public static function ofMethod(Parameters $params, array $others = []): ?string
    {
        $type = $params->string('type');
        if ($type === null || in_array($type, [self::CARD, ...$others, ...self::debits(), ...RedirectMethods::types()], true)) {
            return $type;
        }

        throw in_array($type, ['custom', 'stripe_balance', 'vipps'], true)
            ? $params->unsupported("{$params->name('type')}={$type}")
            : StripeError::refusedValue("There is no payment method type '{$type}' to make.", $params->name('type')); // Checked in Stripe test mode on 2026-12-30.
    }

    /** What Stripe refuses as soon as a payment names a type. */
    public function ensureFor(Parameters $params, string $currency, string $captureMethod, ?string $customer): void
    {
        foreach ($this->namedBy === null ? [] : $this->types as $type) {
            $currencies = self::currencies($type);
            if ($this->namedBy === 'allowed_payment_method_types' && count($this->types) > 1 && $currencies !== null && ! in_array($currency, $currencies, true)) {
                throw $params->unsupported("{$type} with {$currency}, which Stripe then leaves out by itself,");
            }
            self::ensureTakes($type, $currency, count($this->types) === 1 || $type === self::CASH ? $captureMethod : 'automatic');
        }
        RedirectMethods::ensureKonbini($this->wantedFor('konbini'));
        if (! in_array(self::CASH, $this->types, true)) {
            return;
        }
        if ($customer === null) {
            throw StripeError::refusedValue('A payment with customer_balance needs a customer.');
        }
        $type = $this->transferType();
        if ($type !== null && $type !== CashBalances::transferIn($currency)) {
            throw StripeError::refusedValue("The bank transfer {$type} does not take the currency {$currency}.");
        }
    }

    /** @return array<string, array<string, mixed>|stdClass> As a payment or a setup shows it. */
    public function options(bool $isSetup = false): array
    {
        $shown = [];
        foreach ($this->types as $type) {
            if ($isSetup && in_array($type, ['pix', 'sofort', 'upi'], true)) { // Checked in Stripe test mode on 2026-12-30.
                $shown += isset($this->wanted[$type]['mandate_options']) ? [$type => ['mandate_options' => $this->wanted[$type]['mandate_options']]] : [];

                continue;
            }
            $wanted = array_diff_key($this->wanted[$type] ?? [], ['code' => 1, 'risk_correlation_id' => 1] + ($isSetup || $type !== 'klarna' ? [] : ['currency' => 1])); // A code of blik is used up.
            $shown[$type] = $wanted + match ($type) {
                self::BANK_ACCOUNT => ['mandate_options' => new stdClass, ...($isSetup ? [] : ['transaction_purpose' => 'unspecified']), 'verification_method' => 'automatic'],
                self::BACS, self::SEPA => $isSetup ? ['mandate_options' => new stdClass] : [],
                self::ACSS => ['verification_method' => 'automatic'],
                self::AU_BECS, self::NZ_BANK_ACCOUNT, self::LEGACY_DEBIT => [],
                self::CASH => ['funding_type' => null],
                self::PRESENT => $isSetup ? [] : ['request_extended_authorization' => false, 'request_incremental_authorization_support' => false, 'surcharge' => ['maximum_amount' => 0, 'status' => 'unavailable']],
                self::INTERAC => [],
                default => RedirectMethods::isKnown($type) ? RedirectMethods::options($type) : [...($isSetup ? [] : ['installments' => null]), 'mandate_options' => null, 'network' => null, 'request_three_d_secure' => 'automatic'],
            };
        }

        return array_map(fn (array $one): array|stdClass => $one === [] ? new stdClass : $one, $shown);
    }

    /**
     * What the customer agrees to, which Stripe needs before every debit in Canada. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/acss-debit#mandates
     *
     * @return array<string, mixed>
     */
    private function canadianMandate(Parameters $given): array
    {
        $wanted = ['currency' => $given->oneOf('currency', self::DEBITS[self::ACSS]), 'verification_method' => $given->oneOf('verification_method', ['automatic', 'instant', 'microdeposits'])];
        if (! $given->has('mandate_options')) {
            return $wanted;
        }
        $mandate = $given->nested('mandate_options', ['custom_mandate_url', 'default_for', 'interval_description', 'payment_schedule', 'transaction_type']);
        $url = array_filter(['custom_mandate_url' => $mandate->string('custom_mandate_url')]);
        if ($mandate->isEmpty('default_for')) {
            throw StripeError::emptyParameter($mandate->name('default_for'));
        }
        if ($mandate->has('default_for')) {
            $products = $mandate->strings('default_for');
            foreach ($products as $place => $product) {
                if (! in_array($product, ['invoice', 'subscription'], true)) {
                    throw StripeError::refusedValue('default_for takes invoice and subscription.', $mandate->name('default_for')."[{$place}]");
                }
            }
            if ($mandate->has('interval_description') || $mandate->has('payment_schedule')) {
                throw StripeError::refusedValue('Stripe chooses the interval_description and the payment_schedule of a mandate with default_for.');
            }
            if (count(array_unique($products)) < 2) {
                throw StripeError::refusedValue('default_for takes subscription and invoice only together.');
            }

            return [...$wanted, 'mandate_options' => $url + ['default_for' => $products, 'interval_description' => null, 'payment_schedule' => null, 'transaction_type' => $mandate->oneOf('transaction_type', ['business', 'personal'])]];
        }
        $schedule = $mandate->oneOf('payment_schedule', ['combined', 'interval', 'sporadic']) ?? throw StripeError::refusedValue('A mandate for acss_debit needs a payment_schedule.');
        $interval = $mandate->string('interval_description');
        if ($interval === null && $schedule !== 'sporadic') {
            throw StripeError::refusedValue("A mandate with the payment_schedule {$schedule} needs an interval_description.");
        }

        return [...$wanted, 'mandate_options' => $url + ['interval_description' => $interval, 'payment_schedule' => $schedule, 'transaction_type' => $mandate->oneOf('transaction_type', ['business', 'personal'])]];
    }

    /**
     * How an invoice or a subscription wants its card to be used: payment_settings[payment_method_options][card].
     *
     * @param  list<string>  $names  What it takes.
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>|null
     */
    public static function cardOfInvoice(Parameters $settings, array $names, ?array $before): ?array
    {
        if ($settings->isEmpty('payment_method_options')) {
            return null;
        }
        $options = $settings->nested('payment_method_options', [self::CARD, self::CASH, ...BillingOptions::types()]);
        if (! $options->has(self::CARD)) {
            return $before;
        }
        if ($options->isEmpty(self::CARD)) {
            return null;
        }
        $card = $options->nested(self::CARD, $names);
        $wanted = ['mandate_options' => IndianMandate::ofSubscription($card)];
        foreach (array_diff($names, ['mandate_options']) as $name) {
            $wanted[$name] = $card->choice($name, self::CARD_USE[$name]);
        }

        return array_filter($wanted, fn (mixed $value): bool => $value !== null) + ['request_three_d_secure' => 'automatic'];
    }

    /**
     * The bank transfer with which an invoice can be paid: payment_settings[payment_method_options].
     *
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>|null
     */
    public static function transferOfInvoice(Parameters $settings, ?array $before): ?array
    {
        if ($settings->isEmpty('payment_method_options')) {
            return null;
        }
        if (! $settings->has('payment_method_options')) {
            return $before;
        }
        $options = $settings->nested('payment_method_options', [self::CARD, self::CASH, ...BillingOptions::types()]);

        return match (true) {
            $options->isEmpty(self::CASH) => null,
            $options->has(self::CASH) => (new self)->transfer($options->nested(self::CASH, ['bank_transfer', 'funding_type'])),
            default => $before,
        };
    }

    /**
     * How an invoice or a subscription shows that again. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>|null  $transfer
     * @param  array<string, mixed>|null  $card
     * @return array<string, mixed>|null
     */
    public static function optionsOfInvoice(?array $transfer, ?array $card): ?array
    {
        return $transfer === null && $card === null ? null : [
            self::ACSS => null, 'bancontact' => null, 'billie' => null, 'blik' => null, self::CARD => $card, self::CASH => $transfer, 'konbini' => null, 'payto' => null, 'pix' => null,
            self::SEPA => null, 'upi' => null, self::BANK_ACCOUNT => null,
        ];
    }

    /** @return array<string, mixed> */
    private function transfer(Parameters $given): array
    {
        if ($given->oneOf('funding_type', ['bank_transfer']) === null) {
            return $given->has('bank_transfer') ? throw StripeError::refusedValue('A bank transfer needs payment_method_options[customer_balance][funding_type]=bank_transfer.') : []; // Checked in Stripe test mode on 2026-12-30.
        }
        $transfer = $given->nested('bank_transfer', ['eu_bank_transfer', 'type']);
        $type = $transfer->oneOf('type', CashBalances::transferTypes())
            ?? throw StripeError::refusedValue('A payment by bank transfer needs payment_method_options[customer_balance][bank_transfer][type].');
        if ($type !== 'eu_bank_transfer') {
            return ['bank_transfer' => ['type' => $type], 'funding_type' => 'bank_transfer'];
        }
        if (! $transfer->has('eu_bank_transfer')) {
            throw StripeError::missingParameter($transfer->name('eu_bank_transfer'));
        }
        $country = $transfer->nested('eu_bank_transfer', ['country']);
        $code = $country->required('country');
        if (! in_array($code, CashBalances::COUNTRIES, true)) {
            throw StripeError::refusedValue('The account for an eu_bank_transfer can be in '.implode(', ', CashBalances::COUNTRIES).'.', $country->name('country')); // Checked in Stripe test mode on 2026-12-30.
        }

        return ['bank_transfer' => ['eu_bank_transfer' => ['country' => $code], 'type' => $type], 'funding_type' => 'bank_transfer'];
    }
}
