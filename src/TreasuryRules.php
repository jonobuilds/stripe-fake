<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe says before it moves money from a financial account, and about the lists of what moved. Checked in Stripe test mode on 2027-01-01.
 *
 * @internal
 *
 * @link https://docs.stripe.com/treasury/connect/legacy/v1/moving-money
 */
final readonly class TreasuryRules
{
    private const TO = 'destination_payment_method';

    private const DATA = self::TO.'_data';

    private const OPTIONS = self::TO.'_options';

    private const BANK = self::DATA.'[us_bank_account]';

    /** @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#test-account-numbers */
    private const ACCOUNTS = ['000000000009', '000000000123', '000000000234', '000000004954', '000111111113', '000111111116', '000111111119', '000123456789', '000123457890',
        '000222222227', '000333333335', '000444444440', '000555555559', '000666666661', '000777777771', '000888888883'];

    private const ROUTING_NUMBERS = ['110000000'];

    /** Where the money of an outbound payment or transfer goes, in the words of the request. */
    public static function ensureOneDestination(RecordedRequest $request, bool $isPayment): void
    {
        $has = fn (string $name): bool => array_key_exists($name, $request->params);
        if ($has(self::TO) && $has(self::DATA)) {
            throw self::onlyOne(self::TO, self::DATA);
        }
        if (! $isPayment && $has(self::DATA) && $has(self::OPTIONS)) {
            throw self::onlyOne(self::DATA, self::OPTIONS);
        }
    }

    /** @param  array<string, mixed>  $given */
    public static function ensureDestination(array $given, bool $isPayment): void
    {
        $data = is_array($given[self::DATA] ?? null) ? $given[self::DATA] : null;
        if ($data === null) {
            if (! is_string($given[self::TO] ?? null)) {
                throw $isPayment
                    ? StripeError::rule('PaymentMethod information must be provided. Please pass in a PaymentMethod ID to destination_payment_method, or create a PaymentMethod using destination_payment_method_data.')
                    : StripeError::rule('Must provide destination_payment_method or destination_payment_method_data.', code: 'parameter_missing');
            }

            return;
        }
        $bank = is_array($data['us_bank_account'] ?? null) ? $data['us_bank_account'] : [];
        foreach (['financial_connections_account', 'token'] as $name) {
            if (isset($bank['account_holder_type'], $bank[$name])) {
                throw StripeError::rule("Received both us_bank_account[account_holder_type] and us_bank_account[{$name}] parameters. Please pass in only one.");
            }
        }
        if (($data['type'] ?? null) === 'financial_account') {
            if (! isset($data['financial_account'])) {
                throw StripeError::rule('Missing required param: '.self::DATA.'[financial_account].', $isPayment ? null : self::DATA.'[financial_account]', 'parameter_missing');
            }

            return;
        }
        if (isset($data['financial_account'])) {
            throw StripeError::rule('Received unknown parameter: financial_account', 'financial_account', 'parameter_unknown');
        }
        if (! isset($data['us_bank_account'])) {
            throw StripeError::missingParameter(self::BANK);
        }
        if (isset($bank['financial_connections_account']) || isset($bank['token'])) {
            return;
        }
        self::ensureNumber($bank, 'account_number', self::ACCOUNTS, 'account');
        self::ensureNumber($bank, 'routing_number', self::ROUTING_NUMBERS, 'routing');
        $billing = is_array($data['billing_details'] ?? null) ? $data['billing_details'] : [];
        if (! is_string($billing['name'] ?? null)) {
            throw StripeError::missingParameter(self::DATA.'[billing_details][name]');
        }
        if (! isset($bank['account_holder_type'])) {
            throw StripeError::missingParameter(self::BANK.'[account_holder_type]');
        }
    }

    /** @param  array{address: array<array-key, mixed>, email: mixed, name: mixed}  $billing */
    public static function ensureWireAddress(array $billing): void
    {
        $missing = array_filter(['line1', 'city', 'state', 'postal_code', 'country'], fn (string $part): bool => ! isset($billing['address'][$part]));
        if ($missing !== []) {
            throw StripeError::rule('To create an OutboundPayment with `us_domestic_wire` network, you must provide the `payment_method_data[billing_details][address]` information. Please provide the following missing field(s) in '
                .'`payment_method_data[billing_details][address]` and try again: '.implode(', ', $missing).'.', code: 'payment_method_billing_details_address_missing');
        }
    }

    /** What a test says about the way of the money on its network. */
    public static function ensureOneNetwork(RecordedRequest $request): void
    {
        $details = $request->params['tracking_details'] ?? null;
        if (! is_array($details)) {
            return;
        }
        if (isset($details['ach'], $details['us_domestic_wire'])) {
            throw StripeError::rule('You may only specify one of these parameters: ach, us_domestic_wire.', 'tracking_details[ach]');
        }
        foreach (['ach' => 'us_domestic_wire', 'us_domestic_wire' => 'ach'] as $name => $other) {
            if (isset($details[$name]) && ($details['type'] ?? null) === $other) {
                throw StripeError::rule("The provided `tracking_details[{$name}]` data does not correspond to the passed `type`, `{$other}`.", "tracking_details[{$name}]");
            }
        }
    }

    /**
     * What a list of transactions or of their entries needs beside some of its filters.
     *
     * @param  array<string, mixed>  $given
     */
    public static function ensureOrder(array $given): void
    {
        $order = $given['order_by'] ?? null;
        $isPosted = ($given['status'] ?? null) === 'posted';
        if (isset($given['effective_at']) && $order !== 'effective_at') {
            throw StripeError::rule('To filter transaction entries by `effective_at`, you must also specify `order_by=effective_at`.', 'order_by');
        }
        if (isset($given['status_transitions']) && (! $isPosted || $order !== 'posted_at')) {
            throw StripeError::rule('To filter by `status_transitions[posted_at]`, you must also specify `status=posted` and `order_by=posted_at`.', $order === 'posted_at' ? 'status' : 'order_by');
        }
        if ($order === 'posted_at' && ! $isPosted) {
            throw StripeError::rule('To order by `posted_at`, you must also specify `status=posted`.', 'status');
        }
    }

    /**
     * @param  array<array-key, mixed>  $bank
     * @param  list<string>  $known
     */
    private static function ensureNumber(array $bank, string $name, array $known, string $called): void
    {
        $number = $bank[$name] ?? null;
        if (! is_string($number)) {
            throw StripeError::missingParameter(self::BANK."[{$name}]");
        }
        if (! in_array($number, $known, true)) {
            throw StripeError::refusedValue(
                "Invalid test mode {$called} number ({$number}) used. See a list of the valid {$called} numbers at https://stripe.com/docs/payments/ach-direct-debit/accept-a-payment#test-account-numbers.",
                self::BANK."[{$name}]", 'payment_method_invalid_parameter_testmode',
            );
        }
    }

    private static function onlyOne(string $one, string $other): StripeError
    {
        return StripeError::rule("You may only specify one of these parameters: {$one}, {$other}.", $one);
    }
}
