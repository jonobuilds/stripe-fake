<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How your platform and a connected account share the money of a subscription. Its invoices differ, so the shares are percentages.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/subscriptions
 */
final readonly class SharedRevenue
{
    public function __construct(
        public ?string $onBehalfOf = null,
        public ?string $destination = null,
        public int|float|null $feePercent = null,
        public int|float|null $amountPercent = null,
    ) {}

    /**
     * The shares after a request, which only names what it changes. An empty text or null takes one away.
     *
     * @param  array<array-key, mixed>  $given
     * @param  bool  $isCheckout  Checkout has them in subscription_data, and does not name the one that is missing.
     */
    public static function read(array $given, Accounts $accounts, ?string $account, self $current = new self, bool $isCheckout = false): self
    {
        $data = is_array($given['transfer_data'] ?? null) ? $given['transfer_data'] : [];
        $text = fn (mixed $value): ?string => is_string($value) && $value !== '' ? $value : null;
        $isCleared = array_key_exists('transfer_data', $given) && $data === [];
        $shared = new self(
            array_key_exists('on_behalf_of', $given) ? $text($given['on_behalf_of']) : $current->onBehalfOf,
            $isCleared ? null : $text($data['destination'] ?? null) ?? $current->destination,
            array_key_exists('application_fee_percent', $given) ? self::percent($given['application_fee_percent'], 'application_fee_percent') : $current->feePercent,
            $isCleared ? null : (array_key_exists('amount_percent', $data) ? self::percent($data['amount_percent'], 'transfer_data[amount_percent]') : $current->amountPercent),
        );
        if ($shared->destination !== null && $shared->destination !== $current->destination) {
            $accounts->ensureExists($shared->destination, 'destination', $isCheckout ? 'subscription_data[transfer_data][destination]' : 'transfer_data[destination]');
        }
        if ($shared->onBehalfOf !== null && $shared->onBehalfOf !== $current->onBehalfOf) {
            $accounts->ensureExists($shared->onBehalfOf, 'on_behalf_of', $isCheckout ? 'subscription_data[on_behalf_of]' : 'on_behalf_of');
        }
        if ($shared->feePercent !== null && $shared->destination === null && $account === null) {
            throw StripeError::rule('application_fee_percent needs a connected account: send transfer_data[destination], or make the request for the account with Stripe-Account.', $isCheckout ? null : 'application_fee_percent'); // Checked in Stripe test mode on 2026-12-30.
        }
        if ($shared->feePercent !== null && $shared->amountPercent !== null) {
            throw StripeError::rule('A subscription takes application_fee_percent or transfer_data[amount_percent], not both.');
        }
        if ($shared->amountPercent !== null && $shared->destination === null) {
            throw StripeError::missingParameter('transfer_data[destination]');
        }

        return $shared;
    }

    /** What an invoice of the subscription takes over. It works out the shares itself, because it has an amount. */
    public function terms(): ConnectTerms
    {
        return new ConnectTerms(null, $this->onBehalfOf, $this->destination);
    }

    /** @return array{type: string, account?: string} Who sends the invoices, when nothing else is said. */
    public function issuer(): array
    {
        return ConnectTerms::issuer($this->onBehalfOf);
    }

    /** Stripe does not document how it rounds, so the fake rounds to the nearest unit. */
    public static function part(int $amount, int|float|null $percent): ?int
    {
        return $percent === null ? null : Rounding::nearest($amount * $percent / 100);
    }

    /** @return array{amount_percent: int|float|null, destination: string}|null */
    public function transferData(): ?array
    {
        return $this->destination === null ? null : ['amount_percent' => $this->amountPercent, 'destination' => $this->destination];
    }

    /** "a non-negative decimal between 0 and 100, with at most two decimal places" */
    public static function percent(mixed $value, string $name): int|float|null
    {
        if ($value === '' || $value === null) {
            return null;
        }
        $percent = is_numeric($value) ? $value + 0 : throw StripeError::notANumber($name, is_string($value) ? $value : '');

        if ($percent > 100) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::outOfRange($name, 0, 100);
        }

        return $percent >= 0 && round($percent, 2) == $percent
            ? $percent
            : throw StripeError::refusedValue("{$name} takes 0 to 100, with two decimal places at most.", $name);
    }
}
