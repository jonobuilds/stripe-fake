<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Money that customers sent by bank transfer and that no payment has used yet. BankTransfers says which payment uses it.
 *
 * Checked in Stripe test mode on 2026-12-28 with British pounds.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/customer-balance
 */
final readonly class CashBalances implements Endpoints
{
    private const PATH = '/v1/customers/{id}/cash_balance';

    private const MOVEMENTS = '/v1/customers/{id}/cash_balance_transactions';

    public const FUND = 'POST /v1/test_helpers/customers/{id}/fund_cash_balance';

    private const INSTRUCTIONS = 'POST /v1/customers/{id}/funding_instructions';

    /** The kind of bank transfer for each currency, the country of the account, and its addresses with their networks. */
    private const TRANSFERS = [
        'eur' => ['eu_bank_transfer', 'DE', ['iban' => ['sepa', 'swift']]],
        'gbp' => ['gb_bank_transfer', 'GB', ['sort_code' => ['bacs', 'fps', 'chaps']]],
        'jpy' => ['jp_bank_transfer', 'JP', ['zengin' => ['zengin']]],
        'mxn' => ['mx_bank_transfer', 'MX', ['spei' => ['spei']]],
        'usd' => ['us_bank_transfer', 'US', ['aba' => ['ach', 'domestic_wire_us'], 'swift' => ['swift']]],
    ];

    /** Where the account for a transfer in euros can be. Checked in Stripe test mode on 2026-12-30. */
    public const COUNTRIES = ['DE', 'FR', 'IE', 'NL'];

    /** How many digits an IBAN there has after the country. */
    private const LENGTHS = ['DE' => 20, 'FR' => 25, 'IE' => 20, 'NL' => 16];

    /** Accounts that do not exist. */
    private const ACCOUNTS = [
        'aba' => ['account_number' => '11119987600453127', 'account_type' => 'checking', 'bank_name' => 'Test Bank', 'routing_number' => '999999999'],
        'iban' => ['iban' => '00000000000000000000'],
        'sort_code' => ['account_number' => '00012345', 'sort_code' => '108800'],
        'spei' => ['bank_code' => '000', 'bank_name' => 'Test Bank', 'clabe' => '000000000000000000'],
        'swift' => ['account_number' => '11119987600453127', 'account_type' => 'checking', 'bank_name' => 'Test Bank', 'swift_code' => 'TESTUS99XXX'],
        'zengin' => ['account_number' => '0000000', 'account_type' => 'futsu', 'bank_code' => '0000', 'bank_name' => 'Test Bank', 'branch_code' => '000', 'branch_name' => 'Test'],
    ];

    public function __construct(private Library $library, private Vault $vault, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => function (RecordedRequest $request, ApiVersion $version, string $customer): Response {
                Input::read($request, $version, 'GET '.self::PATH);

                return new Response(200, $this->find($customer, $request)->toArray($version));
            },
            'POST '.self::PATH => $this->update(...),
            self::INSTRUCTIONS => $this->instruct(...),
            'GET '.self::MOVEMENTS => function (RecordedRequest $request, ApiVersion $version, string $customer): Response {
                $this->find($customer, $request);

                return (new Lists($this->library))->list($request, $version, 'GET '.self::MOVEMENTS, 'customer_cash_balance_transaction', [], fn (array $one): bool => $one['customer'] === $customer);
            },
            'GET '.self::MOVEMENTS.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $customer, string $id): Response {
                Input::read($request, $version, 'GET '.self::MOVEMENTS.'/{id}');
                $found = $this->library->record('customer_cash_balance_transaction', $id, $request->account());

                return $found?->text('customer') === $customer ? new Response(200, $found->toArray($version)) : throw StripeError::noSuch(404, 'customer cash balance transaction', $id, 'transaction');
            },
        ];
    }

    /** @return list<string> */
    public static function transferTypes(): array
    {
        return array_column(self::TRANSFERS, 0);
    }

    /** The kind of bank transfer in a currency. */
    public static function transferIn(string $currency): ?string
    {
        return self::TRANSFERS[$currency][0] ?? null;
    }

    public function available(PaymentIntent $payment): int
    {
        return $this->holds((string) $payment->customer, $payment->account, $payment->currency);
    }

    /** What a customer has left with you in a currency. */
    public function holds(string $customer, ?string $account, string $currency): int
    {
        $available = $this->of($customer, $account)->map('available')[$currency] ?? 0;

        return is_int($available) ? $available : 0;
    }

    /**
     * Money goes back to the customer, or stays after all.
     *
     * @link https://docs.stripe.com/payments/customer-balance#types
     */
    public function return(Record $refund, bool $isUndone = false): void
    {
        $amount = $refund->number('amount');
        $this->move((string) $refund->text('customer'), $refund->account, (string) $refund->text('currency'), $isUndone ? $amount : -$amount, $isUndone ? 'return_canceled' : 'return_initiated');
    }

    public function hasMoney(string $customer, ?string $account): bool
    {
        return array_filter($this->library->record('cash_balance', $customer, $account)?->map('available') ?? []) !== [];
    }

    /** Whether Stripe itself uses the money for payments that wait. @link https://docs.stripe.com/payments/customer-balance/reconciliation */
    public function isAutomatic(string $customer, ?string $account): bool
    {
        return ($this->of($customer, $account)->map('settings')['reconciliation_mode'] ?? null) === 'automatic';
    }

    public function reconcile(string $customer, ?string $account, ?string $mode): void
    {
        if ($mode !== null) {
            $isDefault = $mode === 'merchant_default';
            $this->of($customer, $account)->values['settings'] = ['reconciliation_mode' => $isDefault ? 'automatic' : $mode, 'using_merchant_default' => $isDefault];
        }
    }

    /**
     * Money goes to a payment, or comes back from it when the amount is negative.
     *
     * @link https://docs.stripe.com/api/cash_balance_transactions/object
     */
    public function apply(PaymentIntent $payment, int $amount): void
    {
        $type = $amount > 0 ? 'applied_to_payment' : 'unapplied_from_payment';
        $this->move((string) $payment->customer, $payment->account, $payment->currency, -$amount, $type, ['payment_intent' => $payment->id]);
    }

    public function announce(string $customer, ?string $account): void
    {
        $this->events->record('cash_balance.funds_available', $this->of($customer, $account));
    }

    /**
     * Where the customer sends the money for a payment.
     *
     * @link https://docs.stripe.com/api/payment_intents/object#payment_intent_object-next_action-display_bank_transfer_instructions
     *
     * @return array<string, mixed>
     */
    public function instructions(PaymentIntent $payment): array
    {
        return ['type' => 'display_bank_transfer_instructions', 'display_bank_transfer_instructions' => [
            'amount_remaining' => $payment->amount - $payment->amountFunded,
            'currency' => $payment->currency,
            'financial_addresses' => $this->addresses($payment->currency, $payment->types->transferCountry()),
            // A reserved domain that can never resolve: https://www.rfc-editor.org/rfc/rfc2606#section-2
            'hosted_instructions_url' => "https://stripe-fake.invalid/bank_transfers/{$payment->id}",
            'reference' => $this->reference($payment),
            'type' => $payment->types->transferType(),
        ]];
    }

    /** What the customer writes on the transfer, so that Stripe finds the payment. */
    public function reference(PaymentIntent $payment): string
    {
        return strtoupper(substr(hash('sha256', $payment->id), 0, 12));
    }

    public function now(string $customer, ?string $account): int
    {
        return $this->vault->timeOf($customer, $account);
    }

    /** @link https://docs.stripe.com/api/cash_balance/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $customer): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $balance = $this->find($customer, $request);
        $mode = is_array($given['settings'] ?? null) ? $given['settings']['reconciliation_mode'] ?? null : null;
        $this->reconcile($customer, $request->account(), is_string($mode) ? $mode : null);

        return new Response(200, $balance->toArray($version));
    }

    /**
     * @link https://docs.stripe.com/api/cash_balance/fund_cash_balance
     *
     * @param  Closure(string, ?string, int): void  $use  Gives money in this currency, with this reference and of this amount, to the payments that wait for it.
     */
    public function fund(RecordedRequest $request, ApiVersion $version, string $customer, Closure $use): Response
    {
        $given = Input::read($request, $version, self::FUND);
        $balance = $this->find($customer, $request);
        $currency = is_string($given['currency'] ?? null) ? $given['currency'] : '';
        $amount = is_int($given['amount'] ?? null) && $given['amount'] > 0 ? $given['amount'] : throw StripeError::rule('The amount has to be at least 1.', 'amount', 'parameter_invalid_integer');
        [$type] = self::TRANSFERS[$currency] ?? throw StripeError::rule("There are no bank transfers in {$currency}.");
        $from = match ($type) {
            // Checked in Stripe test mode on 2026-12-30, like the dollars.
            'eu_bank_transfer' => ['bic' => 'COBADEFFXXX', 'iban_last4' => '3000', 'sender_name' => 'Test Sender'],
            'gb_bank_transfer' => ['account_number_last4' => '2345', 'sender_name' => 'Test Sender', 'sort_code' => '108800'],
            'jp_bank_transfer' => ['sender_bank' => 'Test Bank', 'sender_branch' => 'Test', 'sender_name' => 'Test Sender'],
            'us_bank_transfer' => ['network' => 'ach', 'sender_name' => ''],
            default => null, // The specification has no details for Mexico.
        };
        $movement = $this->move($customer, $request->account(), $currency, $amount, 'funded', ['bank_transfer' => [...($from === null ? [] : [$type => $from]), 'reference' => $given['reference'] ?? null, 'type' => $type]]);
        $use($currency, is_string($given['reference'] ?? null) ? $given['reference'] : null, $amount);
        if (($balance->map('available')[$currency] ?? 0) > 0) { // Checked in Stripe test mode on 2026-12-28.
            $this->announce($customer, $request->account());
        }

        return new Response(200, $movement->toArray($version));
    }

    /** @param  array<string, mixed>|null  $details */
    private function move(string $customer, ?string $account, string $currency, int $amount, string $type, ?array $details = null): Record
    {
        $balance = $this->of($customer, $account);
        $available = array_filter($balance->map('available'), is_int(...));
        $available[$currency] = ($available[$currency] ?? 0) + $amount;
        $balance->values['available'] = $available;
        $movement = $this->library->add(new Record('customer_cash_balance_transaction', Id::make('ccsbtxn'), $account, [
            'currency' => $currency,
            'customer' => $customer,
            'ending_balance' => $available[$currency],
            ...($details === null ? [] : [$type => $details]),
            'net_amount' => $amount,
            'type' => $type,
        ]));
        $this->events->record('customer_cash_balance_transaction.created', $movement);

        return $movement;
    }

    /** @link https://docs.stripe.com/api/funding_instructions/create */
    private function instruct(RecordedRequest $request, ApiVersion $version, string $customer): Response
    {
        $given = Input::read($request, $version, self::INSTRUCTIONS);
        $this->find($customer, $request);
        $currency = is_string($given['currency'] ?? null) ? $given['currency'] : '';
        $wanted = is_array($given['bank_transfer'] ?? null) ? $given['bank_transfer'] : [];
        [$type, $country] = self::TRANSFERS[$currency] ?? [null, ''];
        if ($type !== ($wanted['type'] ?? null)) {
            throw StripeError::rule('This kind of bank transfer does not take the currency '.$currency.'.');
        }

        $wantedCountry = $type === 'eu_bank_transfer' && is_array($wanted[$type] ?? null) ? $wanted[$type]['country'] ?? null : null;
        if (is_string($wantedCountry) && ! in_array($wantedCountry, self::COUNTRIES, true)) {
            throw StripeError::refusedValue('The account for an eu_bank_transfer can be in '.implode(', ', self::COUNTRIES).'.', 'bank_transfer[eu_bank_transfer][country]');
        }
        $country = is_string($wantedCountry) ? $wantedCountry : $country;

        return new Response(200, Specification::complete('funding_instructions', [
            'object' => 'funding_instructions',
            'bank_transfer' => ['country' => $country, 'financial_addresses' => $this->addresses($currency, $country), 'type' => $type],
            'currency' => $currency,
            'funding_type' => 'bank_transfer',
        ], $version));
    }

    /**
     * All API versions show the same fields. Checked in Stripe test mode on 2026-12-28 with four versions from 2023-08-16 to 2026-12-16.endive.
     *
     * @return list<array<string, mixed>>
     */
    private function addresses(string $currency, ?string $wanted): array
    {
        [$type, $country, $addresses] = self::TRANSFERS[$currency] ?? [null, '', []];
        $country = $wanted ?? $country;
        $address = ['city' => 'Test', 'country' => $country, 'line1' => '1 Test Street', 'line2' => null, 'postal_code' => '00000', 'state' => 'Test'];
        $holder = ['country' => $type === 'eu_bank_transfer' ? 'IE' : $country] + $address; // Checked in Stripe test mode on 2026-12-30.
        $shown = [];
        foreach ($addresses as $kind => $networks) {
            $shown[] = [
                $kind => ['account_holder_address' => $holder, 'account_holder_name' => 'Test Holder', 'bank_address' => $address, ...self::ACCOUNTS[$kind], ...($kind === 'iban' ? ['bic' => "TEST{$country}FFXXX", 'country' => $country, 'iban' => $country.str_repeat('0', self::LENGTHS[$country] ?? 20)] : [])],
                'supported_networks' => $networks,
                'type' => $kind,
            ];
        }

        return $shown;
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        $customer = $this->vault->customer($id, $request->account());
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer($id, 404, 'customer');
        }

        return $this->of($id, $request->account());
    }

    private function of(string $id, ?string $account): Record
    {
        return $this->library->record('cash_balance', $id, $account) ?? $this->library->add(new Record('cash_balance', $id, $account, [
            'available' => null,
            'customer' => $id,
            'settings' => ['reconciliation_mode' => 'automatic', 'using_merchant_default' => true],
        ]));
    }
}
