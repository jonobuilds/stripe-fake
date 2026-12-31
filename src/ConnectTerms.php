<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How your platform and a connected account share the money of a payment.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/charges
 */
final readonly class ConnectTerms
{
    /**
     * @param  int|null  $fee  application_fee_amount
     * @param  string|null  $destination  The account that gets the money.
     * @param  int|null  $amount  What it gets. Everything when null.
     */
    public function __construct(
        public ?int $fee = null,
        public ?string $onBehalfOf = null,
        public ?string $destination = null,
        public ?int $amount = null,
    ) {}

    /**
     * The terms after a request, which only names what it changes. The errors about accounts and fees come from Stripe
     * test mode, checked on 2026-12-28.
     */
    public static function read(Parameters $params, Accounts $accounts, ?string $account, self $current = new self): self
    {
        $given = $params->nested('transfer_data', ['amount', 'destination']);
        $number = fn (Parameters $of, string $name, ?int $value): ?int => match (true) {
            ! $of->has($name) => $value,
            $of->isEmpty($name) => null,
            default => (int) self::amount($of, $name),
        };
        $isCleared = $params->has('transfer_data') && $params->isEmpty('transfer_data');
        $terms = new self(
            $number($params, 'application_fee_amount', $current->fee),
            $params->has('on_behalf_of') ? ($params->isEmpty('on_behalf_of') ? null : $params->string('on_behalf_of')) : $current->onBehalfOf,
            $isCleared ? null : $given->string('destination') ?? $current->destination,
            $isCleared ? null : $number($given, 'amount', $current->amount),
        );
        if ($terms->destination !== null && $terms->destination !== $current->destination) {
            $accounts->ensureExists($terms->destination, 'destination', $given->name('destination'));
        }
        if ($terms->destination !== null && $terms->destination === $account) {
            // Checked in Stripe test mode on 2026-12-29, for a payment, an invoice and Checkout.
            throw StripeError::rule('An account cannot pass a payment on to itself.', $given->name('destination'));
        }
        if ($terms->onBehalfOf !== null && $terms->onBehalfOf !== $current->onBehalfOf) {
            $accounts->ensureExists($terms->onBehalfOf, 'on_behalf_of', $params->name('on_behalf_of'));
        }
        if ($terms->fee !== null && $terms->destination === null && $account === null) {
            throw StripeError::rule('application_fee_amount needs a connected account: send transfer_data[destination], or make the request for the account with Stripe-Account.', 'application_fee_amount', 'parameter_missing');
        }
        if ($terms->fee !== null && $terms->amount !== null) {
            // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::rule('A payment takes application_fee_amount or transfer_data[amount], not both.', 'application_fee_amount', 'parameters_exclusive');
        }
        if ($terms->amount !== null && $terms->destination === null) {
            throw StripeError::missingParameter('transfer_data[destination]');
        }

        return $terms;
    }

    /**
     * An invoice names fewer codes than a payment does, and nothing takes its fee away. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create#create_invoice-application_fee_amount
     */
    public static function ofInvoice(Parameters $params, Accounts $accounts, ?string $account, self $current): self
    {
        $fee = $params->string('application_fee_amount');
        if ($fee !== null && str_starts_with($fee, '-')) {
            throw StripeError::refusedValue('application_fee_amount cannot be less than 0.', 'application_fee_amount');
        }
        if ($params->has('application_fee_amount') && $params->isEmpty('application_fee_amount')) {
            throw StripeError::rule('application_fee_amount needs a number. An invoice keeps its fee.', 'application_fee_amount', 'parameter_invalid_integer');
        }
        $given = $params->nested('transfer_data', ['amount', 'destination']);
        $isPassedOn = ($given->notEmpty('destination') ?? $current->destination) !== null && ! $params->isEmpty('transfer_data');
        if ($fee !== null && $account === null && ! $isPassedOn) {
            throw StripeError::rule('application_fee_amount needs a connected account: send transfer_data[destination], or make the request for the account with Stripe-Account.', 'application_fee_amount');
        }
        if (($fee ?? $current->fee) !== null && $isPassedOn && ($given->notEmpty('amount') ?? $current->amount) !== null) {
            throw StripeError::rule('An invoice takes application_fee_amount or transfer_data[amount], not both.');
        }

        return self::read($params, $accounts, $account, $current);
    }

    /**
     * Who sends the invoice: the account that it is made on behalf of, unless the request says otherwise. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/invoicing/connect#on-behalf-of
     *
     * @return array{type: string, account?: string}
     */
    public static function issuer(?string $onBehalfOf): array
    {
        return $onBehalfOf === null ? ['type' => 'self'] : ['account' => $onBehalfOf, 'type' => 'account'];
    }

    /**
     * The account that sends the invoice has to be the one that owes the tax. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/tax/tax-for-platforms
     *
     * @param  array{type: string, account?: string}  $issuer
     */
    public static function ensureOwesTax(array $issuer, ?AutomaticTax $tax): void
    {
        if ($tax !== null && ! $tax->isOwedBy($issuer['account'] ?? null)) {
            throw StripeError::rule('The account in automatic_tax[liability] has to be the one that sends the invoice. Name the same account in on_behalf_of.');
        }
    }

    /**
     * An existing payment only takes another transfer_data[amount]. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/payment_intents/update#update_payment_intent-transfer_data
     */
    public static function ensureChangeable(Parameters $params, self $current): void
    {
        if ($params->isEmpty('transfer_data')) {
            throw StripeError::emptyParameter('transfer_data');
        }
        $given = $params->nested('transfer_data', ['amount', 'destination']);
        if ($given->has('destination')) {
            throw StripeError::unknownParameter('transfer_data[destination]');
        }
        if ($given->has('amount') && $current->destination === null) {
            throw StripeError::rule('transfer_data[amount] needs the transfer_data[destination] that the payment was made with.', 'transfer_data[amount]', 'payment_intent_invalid_parameter');
        }
    }

    /** Checked in Stripe test mode on 2026-12-29, for a new payment, for another transfer_data[amount] and for a smaller payment. */
    public function ensureWithin(int $amount): self
    {
        return $this->amount !== null && $this->amount > $amount
            ? throw StripeError::rule('transfer_data[amount] cannot be more than the amount of the payment.', code: 'payment_intent_invalid_parameter')
            : $this;
    }

    /** The same terms, for what is left of them when only a part of the money is taken. */
    public function isEmpty(): bool
    {
        return $this->fee === null && $this->onBehalfOf === null && $this->destination === null;
    }

    /** @return array<string, int|string>|null */
    public function transferData(): ?array
    {
        return $this->destination === null ? null : [...($this->amount === null ? [] : ['amount' => $this->amount]), 'destination' => $this->destination];
    }

    private static function amount(Parameters $params, string $name): int
    {
        $value = $params->required($name);

        return $value === '0' ? 0 : $params->amount($name, $value);
    }
}
