<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The bank accounts that Stripe has for tests, and what a payment method or a charge says about them.
 *
 * Checked in Stripe test mode on 2026-12-28, those of Bacs and SEPA on 2026-12-29, and those of Canada on 2026-12-30. Of those of Australia
 * and New Zealand only the payment method was checked. How their payments go follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#test-integration
 * @link https://docs.stripe.com/testing#payment-methods-bank-debits
 */
final class TestBankAccounts
{
    /** One account of each kind whose debits go through. */
    public const SUCCESS = [
        PaymentTypes::BANK_ACCOUNT => 'pm_usBankAccount_success',
        PaymentTypes::BACS => 'pm_bacsDebit_success',
        PaymentTypes::SEPA => 'pm_sepaDebit_success_de',
        PaymentTypes::ACSS => 'pm_acssDebit_success',
        PaymentTypes::AU_BECS => 'pm_auBecsDebit_success',
        PaymentTypes::NZ_BANK_ACCOUNT => 'pm_nzBankAccount_success',
    ];

    /** A number of each kind that a customer can type. @link https://docs.stripe.com/testing#payment-methods-bank-debits */
    public const EXAMPLES = [
        PaymentTypes::BANK_ACCOUNT => '000123456789',
        PaymentTypes::BACS => '00012345',
        PaymentTypes::SEPA => 'DE89370400440532013000',
        PaymentTypes::ACSS => '000123456789',
        PaymentTypes::AU_BECS => '000123456',
        PaymentTypes::NZ_BANK_ACCOUNT => '0000000',
    ];

    /** It waits for microdeposits. By itself it fails a few seconds later, but until then they can be confirmed. */
    private const UNVERIFIED = 'pm_usBankAccount_failMicrodeposits';

    private const KINDS = [
        'pm_usBankAccount_' => PaymentTypes::BANK_ACCOUNT, 'pm_bacsDebit_' => PaymentTypes::BACS, 'pm_sepaDebit_' => PaymentTypes::SEPA,
        'pm_acssDebit_' => PaymentTypes::ACSS, 'pm_auBecsDebit_' => PaymentTypes::AU_BECS, 'pm_nzBankAccount_' => PaymentTypes::NZ_BANK_ACCOUNT,
    ];

    /** The last four digits, and why a debit fails days later. */
    private const ACCOUNTS = [
        'pm_usBankAccount_success' => ['6789', null],
        self::UNVERIFIED => ['6661', null],
        'pm_usBankAccount_accountClosed' => ['1113', 'account_closed'],
        'pm_usBankAccount_debitNotAuthorized' => ['3335', 'debit_not_authorized'],
        'pm_usBankAccount_insufficientFunds' => ['2227', 'insufficient_funds'],
        'pm_usBankAccount_noAccount' => ['1116', 'no_account'],
        'pm_bacsDebit_success' => ['2345', null],
        'pm_bacsDebit_debitNotAuthorized' => ['3335', 'debit_not_authorized'],
        'pm_bacsDebit_insufficientFunds' => ['2227', 'insufficient_funds'],
        'pm_acssDebit_success' => ['6789', null],
        'pm_acssDebit_accountClosed' => ['1113', 'bank_cannot_process'],
        'pm_acssDebit_debitNotAuthorized' => ['3335', 'bank_cannot_process'],
        'pm_acssDebit_insufficientFunds' => ['2227', 'insufficient_funds'],
        'pm_acssDebit_noAccount' => ['1116', 'bank_cannot_process'],
        'pm_auBecsDebit_success' => ['3456', null],
        'pm_auBecsDebit_successDelayed' => ['3456', null],
        'pm_auBecsDebit_accountClosed' => ['1113', 'account_closed'],
        'pm_auBecsDebit_debitNotAuthorized' => ['3335', 'debit_not_authorized'],
        'pm_auBecsDebit_noAccount' => ['1116', 'no_account'],
        'pm_auBecsDebit_referToCustomer' => ['2227', 'refer_to_customer'],
        'pm_auBecsDebit_referToCustomerDelayed' => ['2227', 'refer_to_customer'],
        'pm_nzBankAccount_success' => ['0000', null],
        'pm_nzBankAccount_debitNotAuthorized' => ['5555', 'debit_not_authorized'],
        'pm_nzBankAccount_insufficientFunds' => ['2222', 'insufficient_funds'],
        'pm_nzBankAccount_noAccount' => ['1111', 'no_account'],
        'pm_nzBankAccount_referToCustomer' => ['8888', 'refer_to_customer'],
    ];

    /** The names of SEPA accounts end in one of these: the bank, the branch, and the last four digits of the account that works and of the one that fails. */
    private const SEPA_COUNTRIES = [
        'at' => ['19043', '', '3201', '3202'], 'be' => ['510', '', '7061', '7034'], 'ch' => ['00762', '', '2957', '6497'], 'de' => ['37040044', '', '3000', '3001'],
        'ee' => ['22', '00', '5685', '5680'], 'es' => ['0012', '0345', '7890', '1332'], 'fi' => ['123456', '', '0785', '0786'], 'fr' => ['20041', '01005', '2606', '2607'],
        'gb' => ['WEST', '123456', '5432', '5433'], 'gi' => ['MPFS', '', '3385', '7751'], 'hr' => ['2402006', '', '7589', '9248'], 'ie' => ['AIBK', '931152', '5678', '5679'],
        'it' => ['05428', '11101', '3456', '3456'], 'li' => ['08800', '', '8777', '5626'], 'lt' => ['10000', '', '1000', '1001'], 'lu' => ['001', '', '0000', '0001'],
        'nl' => ['RABO', '', '5264', '4300'], 'no' => ['8601', '', '7947', '7948'], 'pt' => ['0002', '0123', '0154', '0155'],
    ];

    /** The end of each account number in New Zealand. */
    private const NZ_SUFFIXES = ['0000' => '010', '1111' => '016', '2222' => '027', '5555' => '059', '8888' => '000'];

    /** What fails with each kind of SEPA account. */
    private const SEPA_RESULTS = ['success' => null, 'failed' => 'incorrect_account_holder_name', 'insufficientFunds' => 'insufficient_funds', 'mandateRevoked' => 'debit_not_authorized'];

    /** What the bank calls each problem. */
    private const NETWORK_CODES = [
        PaymentTypes::BANK_ACCOUNT => ['account_closed' => 'R02', 'debit_not_authorized' => 'R05', 'insufficient_funds' => 'R01', 'no_account' => 'R03'],
        PaymentTypes::BACS => ['debit_not_authorized' => '4', 'insufficient_funds' => '0'],
        PaymentTypes::SEPA => ['debit_not_authorized' => 'MD01', 'incorrect_account_holder_name' => 'RR01', 'insufficient_funds' => 'AM04'],
        PaymentTypes::ACSS => ['insufficient_funds' => 'Non-sufficient funds'],
    ];

    /** Canadian banks have one code for several problems, and the network tells them apart. */
    private const CANADIAN_CODES = ['pm_acssDebit_accountClosed' => '3', 'pm_acssDebit_debitNotAuthorized' => 'R05', 'pm_acssDebit_noAccount' => '5'];

    private const MESSAGES = [
        'account_closed' => 'The bank account was closed.',
        'bank_cannot_process' => 'The bank of the customer could not process this payment.',
        'debit_not_authorized' => 'The customer has told their bank that they did not agree to this payment.',
        'incorrect_account_holder_name' => 'The payment attempt failed.',
        'insufficient_funds' => 'The bank account does not have enough money.',
        'no_account' => 'There is no such bank account.',
        'refer_to_customer' => 'The bank refused the debit. Ask the customer to talk to their bank.',
    ];

    public static function isKnown(string $name): bool
    {
        return isset(self::ACCOUNTS[$name]) || self::sepa($name) !== null;
    }

    /**
     * The name of the test account with this number, or null. Stripe's test accounts of a country all end in other digits.
     *
     * @param  string  $type  One of the types in PaymentTypes.
     * @param  string  $number  The account number, or for SEPA the IBAN.
     */
    public static function fromNumber(string $type, string $number): ?string
    {
        $number = strtoupper((string) preg_replace('/[\s-]+/', '', $number));
        $last4 = substr($number, -4);
        if ($type === PaymentTypes::SEPA) {
            $country = strtolower(substr($number, 0, 2));
            [, , $works, $fails] = self::SEPA_COUNTRIES[$country] ?? ['', '', null, null];

            return match ($last4) {
                $works => "pm_sepaDebit_success_{$country}",
                $fails => "pm_sepaDebit_failed_{$country}",
                default => null,
            };
        }
        foreach (self::ACCOUNTS as $name => [$end]) {
            if (self::type($name) === $type && $end === $last4) {
                return $name;
            }
        }

        return null;
    }

    /** @return array<string, string> The accounts that a customer can choose, with what comes of a debit. */
    public static function choices(string $type): array
    {
        $names = $type === PaymentTypes::SEPA
            ? ['pm_sepaDebit_success_de', 'pm_sepaDebit_failed_de', 'pm_sepaDebit_insufficientFunds_de', 'pm_sepaDebit_mandateRevoked_de']
            : array_filter(array_keys(self::ACCOUNTS), fn (string $name): bool => self::type($name) === $type && ! self::isUnverified($name) && ! str_ends_with($name, 'Delayed'));

        return array_map(fn (?string $problem): string => $problem === null ? 'Pays' : self::MESSAGES[$problem], array_combine($names, array_map(self::problem(...), $names)));
    }

    /** One of the types in PaymentTypes. */
    public static function type(string $name): string
    {
        foreach (self::KINDS as $start => $type) {
            if (str_starts_with($name, $start)) {
                return $type;
            }
        }

        return PaymentTypes::BANK_ACCOUNT;
    }

    public static function isUnverified(string $name): bool
    {
        return $name === self::UNVERIFIED;
    }

    /** Whether a debit of this account goes through in the end. */
    public static function pays(string $name): bool
    {
        return self::problem($name) === null;
    }

    /**
     * The error when the money does not come. An account that would pay has too little money then.
     *
     * @return array<string, string>
     */
    public static function failure(string $name): array
    {
        $type = self::type($name);
        $problem = self::problem($name) ?? ($type === PaymentTypes::AU_BECS ? 'refer_to_customer' : 'insufficient_funds');

        return [
            'type' => 'card_error',
            // Only these two have another code in the error of the payment than in the charge.
            'code' => in_array($problem, ['bank_cannot_process', 'incorrect_account_holder_name'], true) ? 'payment_intent_payment_attempt_failed' : $problem,
            'decline_code' => 'generic_decline',
            'failure_code' => $problem,
            'message' => self::MESSAGES[$problem],
            ...array_filter(['network_decline_code' => self::CANADIAN_CODES[$name] ?? self::NETWORK_CODES[$type][$problem] ?? null], is_string(...)),
            'payment_method_type' => $type,
        ];
    }

    public static function billingDetails(string $name): BillingDetails
    {
        foreach (['pm_acssDebit_' => 'acssDebit', 'pm_auBecsDebit_' => 'auBecsDebit', 'pm_nzBankAccount_' => 'nzBankAccount'] as $start => $kind) {
            if (str_starts_with($name, $start)) {
                return new BillingDetails(['email' => "{$kind}GeneratorTest+".substr($name, strlen($start)).'@stripe.com', 'name' => "Created from {$name}"]);
            }
        }
        [$email, $address] = match (self::type($name)) {
            PaymentTypes::BACS => ['bacsDebitGeneratorTest+'.substr($name, strlen('pm_bacsDebit_')).'@stripe.com', ['country' => 'GB', 'postal_code' => 'AB12 3CD']],
            PaymentTypes::SEPA => ['sepaDebitGeneratorTest+'.substr($name, strlen('pm_sepaDebit_')).'@stripe.com', ['country' => 'IE', 'postal_code' => '12345']],
            default => [substr($name, strlen('pm_usBankAccount_')).'@example.com', ['country' => 'US', 'postal_code' => '12345', 'state' => 'CA']],
        };

        return new BillingDetails(['email' => $email, 'name' => "Created from {$name}"], ['city' => 'city', 'country' => $address['country'], 'line1' => 'Test line1'] + $address);
    }

    /** @return array<string, mixed> */
    public static function method(PaymentMethod $account): array
    {
        return self::details($account) + match (self::type($account->testCard)) {
            PaymentTypes::ACSS, PaymentTypes::AU_BECS, PaymentTypes::BACS, PaymentTypes::NZ_BANK_ACCOUNT => [],
            PaymentTypes::SEPA => ['generated_from' => $account->generatedFrom + ['charge' => null, 'setup_attempt' => null]],
            default => [
                'financial_connections_account' => $account->connected?->id,
                'networks' => ['preferred' => 'ach', 'supported' => ['ach']],
                'status_details' => $account->isBlocked ? ['blocked' => ['network_code' => null, 'reason' => 'tokenized_account_number_deactivated']] : new stdClass,
            ],
        };
    }

    /**
     * @param  bool  $isOver  Whether the bank has answered. In the United States the reference comes then.
     * @param  int  $created  When the debit began. In Stripe test mode the bank is debited on the same day.
     * @return array<string, mixed>
     */
    public static function charge(PaymentMethod $account, string $mandate, int $created, bool $isOver): array
    {
        $reference = substr(hash('sha256', $mandate), 0, 32);

        return self::details($account) + ['mandate' => $mandate] + (self::type($account->testCard) === PaymentTypes::BANK_ACCOUNT
            ? ['payment_reference' => $isOver ? $reference : null]
            : ['expected_debit_date' => date('Y-m-d', $created), ...(in_array(self::type($account->testCard), [PaymentTypes::AU_BECS, PaymentTypes::NZ_BANK_ACCOUNT], true) ? [] : ['payment_reference' => $reference])]);
    }

    /** @return array<string, mixed> */
    private static function details(PaymentMethod $account): array
    {
        $name = $account->testCard;
        if (self::type($name) === PaymentTypes::SEPA) {
            [$result, $country] = self::sepa($name) ?? ['success', 'de'];
            [$bank, $branch, $last4, $failing] = self::SEPA_COUNTRIES[$country];

            return ['bank_code' => $bank, 'branch_code' => $branch, 'country' => strtoupper($country), 'fingerprint' => $account->fingerprint(), 'last4' => match ($result) {
                'failed' => $failing,
                'insufficientFunds' => '2227',
                'mandateRevoked' => '4545',
                default => $last4,
            }];
        }
        if (self::type($name) === PaymentTypes::BACS) {
            return ['fingerprint' => $account->fingerprint(), 'last4' => self::ACCOUNTS[$name][0], 'sort_code' => '108800']; // Stripe's own sort code for tests.
        }

        $last4 = self::ACCOUNTS[$name][0] ?? '';
        switch (self::type($name)) { // Stripe's own banks for tests.
            case PaymentTypes::ACSS:
                return ['bank_name' => 'STRIPE TEST BANK', 'fingerprint' => $account->fingerprint(), 'institution_number' => '000', 'last4' => $last4, 'transit_number' => '11000'];
            case PaymentTypes::AU_BECS:
                return ['bsb_number' => '000000', 'fingerprint' => $account->fingerprint(), 'last4' => $last4];
            case PaymentTypes::NZ_BANK_ACCOUNT:
                return ['account_holder_name' => null, 'bank_code' => '11', 'bank_name' => 'STRIPE TEST BANK', 'branch_code' => '0000', 'last4' => $last4, 'suffix' => self::NZ_SUFFIXES[$last4] ?? '000'];
        }

        return [
            'account_holder_type' => 'individual',
            'account_type' => $account->connected?->text('subcategory') === 'savings' ? 'savings' : 'checking',
            'bank_name' => $account->connected === null ? 'STRIPE TEST BANK' : $account->connected->text('institution_name'),
            'fingerprint' => $account->fingerprint(),
            'last4' => $account->connected === null ? self::ACCOUNTS[$name][0] : $account->connected->text('last4'),
            'routing_number' => '110000000', // Stripe's own routing number for tests.
        ];
    }

    private static function problem(string $name): ?string
    {
        return self::ACCOUNTS[$name][1] ?? self::SEPA_RESULTS[self::sepa($name)[0] ?? 'success'];
    }

    /** @return array{string, string}|null What happens to a debit of this SEPA account, and its country. */
    private static function sepa(string $name): ?array
    {
        return preg_match('/^pm_sepaDebit_([A-Za-z]+)_([a-z]{2})$/', $name, $parts) === 1 && array_key_exists($parts[1], self::SEPA_RESULTS) && isset(self::SEPA_COUNTRIES[$parts[2]]) && $name !== 'pm_sepaDebit_insufficientFunds_it' // Stripe has no such account.
            ? [$parts[1], $parts[2]]
            : null;
    }
}
