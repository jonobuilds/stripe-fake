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

    /** @link https://docs.stripe.com/payments/ach-direct-debit */
    public const BANK_ACCOUNT = 'us_bank_account';

    /** Cash that the customer has with Stripe, which comes by bank transfer. @link https://docs.stripe.com/payments/customer-balance */
    public const CASH = 'customer_balance';

    /**
     * @param  list<string>  $types
     * @param  string|null  $namedBy  The parameter that named them, or null when that was left to Stripe.
     * @param  array<string, array<string, mixed>>  $wanted  By type.
     */
    public function __construct(public array $types = [self::CARD], public ?string $namedBy = null, private array $wanted = []) {}

    /** The parameter that names the types, which has another name since 2026-09-30.endive. */
    public static function parameter(Parameters $params): ?string
    {
        return $params->has('payment_method_types') ? 'payment_method_types' : ($params->has('allowed_payment_method_types') ? 'allowed_payment_method_types' : null);
    }

    /** @param  list<string>  $supported */
    public static function read(Parameters $params, array $supported): self
    {
        $name = self::parameter($params);
        if ($name === null) {
            return (new self)->with($params);
        }
        $types = $params->strings($name);
        foreach ($types as $type) {
            if (! in_array($type, $supported, true)) {
                throw $params->unsupported("{$name}[]={$type}");
            }
        }
        if ($types === [] || (in_array(self::CASH, $types, true) && count($types) > 1)) {
            throw $params->unsupported($types === [] ? "an empty {$name}" : "{$name} with customer_balance and another type");
        }

        return (new self($types, $name))->with($params);
    }

    /** With what a later request wants instead. Stripe ignores the options of a type that the payment does not take. */
    public function with(Parameters $params): self
    {
        if (! $params->has('payment_method_options')) {
            return $this;
        }
        $given = $params->nested('payment_method_options', [self::CARD, self::BANK_ACCOUNT, self::CASH]);
        $wanted = $this->wanted;
        if ($given->has(self::CARD)) {
            $card = $given->nested(self::CARD, ['request_incremental_authorization', 'request_multicapture', 'request_overcapture']);
            $wanted[self::CARD] = [];
            foreach (['request_incremental_authorization', 'request_multicapture', 'request_overcapture'] as $name) {
                $wanted[self::CARD][$name] = $card->oneOf($name, ['if_available', 'never']);
            }
            if ($wanted[self::CARD]['request_overcapture'] === 'if_available') { // How much more depends on the card, its country and what your business sells.
                throw $params->unsupported('payment_method_options[card][request_overcapture]=if_available');
            }
        }
        if ($given->has(self::BANK_ACCOUNT)) {
            $wanted[self::BANK_ACCOUNT] = ['verification_method' => $given->nested(self::BANK_ACCOUNT, ['verification_method'])->oneOf('verification_method', ['automatic', 'microdeposits'])];
        }
        if ($given->has(self::CASH)) {
            $wanted[self::CASH] = $this->transfer($given->nested(self::CASH, ['bank_transfer', 'funding_type']));
        }

        return new self($this->types, $this->namedBy, array_map(fn (array $one): array => array_filter($one, fn (mixed $value): bool => $value !== null), $wanted));
    }

    public function accepts(PaymentMethod $method): bool
    {
        return in_array($method->type(), $this->types, true);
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

    /** @link https://docs.stripe.com/payments/multicapture */
    public function mayCaptureAgain(): bool
    {
        return ($this->wanted[self::CARD]['request_multicapture'] ?? null) === 'if_available';
    }

    /** The kind of bank transfer that can bring the money, or null when only the cash that is there can pay. */
    public function transferType(): ?string
    {
        $transfer = $this->wanted[self::CASH]['bank_transfer'] ?? null;

        return is_array($transfer) && is_string($transfer['type'] ?? null) ? $transfer['type'] : null;
    }

    /** What Stripe refuses as soon as a payment names a type. */
    public function ensureFor(Parameters $params, string $currency, string $captureMethod, ?string $customer): void
    {
        if (count($this->types) === 1 && $this->types !== [self::CARD] && $captureMethod === 'manual') {
            throw StripeError::refusedValue("The payment method type {$this->types[0]} does not take capture_method=manual.");
        }
        if (in_array(self::BANK_ACCOUNT, $this->types, true) && $currency !== 'usd') {
            if ($this->namedBy === 'allowed_payment_method_types' && count($this->types) > 1) {
                throw $params->unsupported("us_bank_account with {$currency}, which Stripe then leaves out by itself,");
            }

            throw StripeError::refusedValue("The payment method type us_bank_account takes usd only, and not {$currency}.", 'currency');
        }
        if ($this->types !== [self::CASH]) {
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

    /** @return array<string, array<string, mixed>> As a payment or a setup shows it. */
    public function options(bool $isSetup = false): array
    {
        $shown = [];
        foreach ($this->types as $type) {
            $shown[$type] = ($this->wanted[$type] ?? []) + match ($type) {
                self::BANK_ACCOUNT => ['mandate_options' => new stdClass, ...($isSetup ? [] : ['transaction_purpose' => 'unspecified']), 'verification_method' => 'automatic'],
                self::CASH => ['funding_type' => null],
                default => [...($isSetup ? [] : ['installments' => null]), 'mandate_options' => null, 'network' => null, 'request_three_d_secure' => 'automatic'],
            };
        }

        return $shown;
    }

    /** @return array<string, mixed> */
    private function transfer(Parameters $given): array
    {
        if ($given->oneOf('funding_type', ['bank_transfer']) === null) {
            return $given->has('bank_transfer') ? throw $given->unsupported($given->name('bank_transfer').' without funding_type') : [];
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
        $country->required('country');

        return ['bank_transfer' => ['eu_bank_transfer' => ['country' => $country->oneOf('country', ['DE'])], 'type' => $type], 'funding_type' => 'bank_transfer'];
    }
}
