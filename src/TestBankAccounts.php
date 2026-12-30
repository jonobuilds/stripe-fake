<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * The bank accounts that Stripe has for tests, and what a payment method or a charge says about them.
 *
 * Checked in Stripe test mode on 2026-12-28, those of Bacs and SEPA on 2026-12-29, and those of Canada and Australia on 2026-12-30. Of
 * those of New Zealand only the payment method was checked. How their payments go follows the documentation.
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

    /** The same for Canada, where only its number names it. */
    private const UNVERIFIED_IN_CANADA = 'pm_acssDebit_failMicrodeposits';

    /** Only a token stands for it, which Stripe has for a currency that a bank account does not take. */
    private const OF_ANOTHER_CURRENCY = 'pm_usBankAccount_invalidCurrency';

    /**
     * Stripe's test tokens for a bank account: which account it is, and whether it is verified. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/connect/testing
     */
    private const TOKENS = [
        'btok_us' => ['pm_usBankAccount_success', 'new'],
        'btok_us_verified' => ['pm_usBankAccount_success', 'verified'],
        'btok_us_verified_accountClosed' => ['pm_usBankAccount_accountClosed', 'verified'],
        'btok_us_verified_debitNotAuthorized' => ['pm_usBankAccount_debitNotAuthorized', 'verified'],
        'btok_us_verified_insufficientFunds' => ['pm_usBankAccount_insufficientFunds', 'verified'],
        'btok_us_verified_invalidCurrency' => [self::OF_ANOTHER_CURRENCY, 'verified'],
        'btok_us_verified_noAccount' => ['pm_usBankAccount_noAccount', 'verified'],
    ];

    /** Radar blocks it. */
    private const RISKY = 'pm_usBankAccount_riskLevelHighest';

    /** Its payments stay processing until they are canceled. */
    private const ENDLESS = 'pm_usBankAccount_processing';

    /** Its bank refuses the mandate, so that nothing can be debited. */
    private const WITHOUT_MANDATE = 'pm_bacsDebit_mandateRefused';

    /** What the customer tells their bank about a payment that they dispute, by the kind of account. */
    private const DISPUTED_FOR = [
        PaymentTypes::BANK_ACCOUNT => 'debit_not_authorized', PaymentTypes::BACS => 'bank_cannot_process', PaymentTypes::SEPA => 'customer_initiated',
        PaymentTypes::ACSS => 'debit_not_authorized', PaymentTypes::AU_BECS => 'debit_not_authorized', PaymentTypes::NZ_BANK_ACCOUNT => 'debit_not_authorized',
    ];

    private const KINDS = [
        'pm_usBankAccount_' => PaymentTypes::BANK_ACCOUNT, 'pm_bacsDebit_' => PaymentTypes::BACS, 'pm_sepaDebit_' => PaymentTypes::SEPA,
        'pm_acssDebit_' => PaymentTypes::ACSS, 'pm_auBecsDebit_' => PaymentTypes::AU_BECS, 'pm_nzBankAccount_' => PaymentTypes::NZ_BANK_ACCOUNT,
    ];

    /** The last four digits, and why a debit fails days later. */
    private const ACCOUNTS = [
        'pm_usBankAccount' => ['6789', null],
        'pm_usBankAccount_success' => ['6789', null],
        self::UNVERIFIED => ['6661', null],
        'pm_usBankAccount_accountClosed' => ['1113', 'account_closed'],
        'pm_usBankAccount_debitNotAuthorized' => ['3335', 'debit_not_authorized'],
        'pm_usBankAccount_insufficientFunds' => ['2227', 'insufficient_funds'],
        'pm_usBankAccount_noAccount' => ['1116', 'no_account'],
        self::OF_ANOTHER_CURRENCY => ['4440', null],
        'pm_usBankAccount_dispute' => ['5559', null],
        'pm_usBankAccount_weeklyLimitExceeded' => ['7771', null],
        self::RISKY => ['4954', null],
        self::ENDLESS => ['0009', null],
        'pm_bacsDebit_success' => ['2345', null],
        'pm_bacsDebit_successDelayed' => ['2345', null],
        'pm_bacsDebit_debitNotAuthorized' => ['3335', 'debit_not_authorized'],
        'pm_bacsDebit_debitNotAuthorizedDelayed' => ['3335', 'debit_not_authorized'],
        'pm_bacsDebit_insufficientFunds' => ['2227', 'insufficient_funds'],
        'pm_bacsDebit_insufficientFundsDelayed' => ['2227', 'insufficient_funds'],
        'pm_bacsDebit_dispute' => ['5559', null],
        'pm_bacsDebit_exceedsTransactionLimit' => ['1212', null],
        'pm_bacsDebit_exceedsWeeklyLimit' => ['3434', null],
        self::WITHOUT_MANDATE => ['3333', null],
        'pm_acssDebit_success' => ['6789', null],
        'pm_acssDebit_accountClosed' => ['1113', 'bank_cannot_process'],
        'pm_acssDebit_debitNotAuthorized' => ['3335', 'bank_cannot_process'],
        'pm_acssDebit_insufficientFunds' => ['2227', 'insufficient_funds'],
        'pm_acssDebit_noAccount' => ['1116', 'bank_cannot_process'],
        'pm_acssDebit_dispute' => ['5559', null],
        'pm_auBecsDebit_success' => ['3456', null],
        'pm_auBecsDebit_successDelayed' => ['3456', null],
        'pm_auBecsDebit_accountClosed' => ['1113', 'account_closed'],
        'pm_auBecsDebit_debitNotAuthorized' => ['3335', 'debit_not_authorized'],
        'pm_auBecsDebit_noAccount' => ['1116', 'no_account'],
        'pm_auBecsDebit_referToCustomer' => ['2227', 'refer_to_customer'],
        'pm_auBecsDebit_referToCustomerDelayed' => ['2227', 'refer_to_customer'],
        'pm_auBecsDebit_dispute' => ['6660', null],
        'pm_auBecsDebit_exceedsTransactionLimit' => ['2121', null],
        'pm_auBecsDebit_exceedsWeeklyLimit' => ['4343', null],
        'pm_nzBankAccount_success' => ['0000', null],
        'pm_nzBankAccount_debitNotAuthorized' => ['5555', 'debit_not_authorized'],
        'pm_nzBankAccount_insufficientFunds' => ['2222', 'insufficient_funds'],
        'pm_nzBankAccount_noAccount' => ['1111', 'no_account'],
        'pm_nzBankAccount_referToCustomer' => ['8888', 'refer_to_customer'],
    ];

    /** Accounts that Stripe knows by their number only. @link https://docs.stripe.com/payments/acss-debit/accept-a-payment?payment-ui=direct-api#test-account-numbers */
    private const BY_NUMBER = [
        self::UNVERIFIED_IN_CANADA => ['6661', null],
        'pm_acssDebit_exceedsWeeklyLimit' => ['7771', null],
        'pm_acssDebit_exceedsTransactionLimit' => ['8881', null],
    ];

    /** The names of SEPA accounts end in one of these: the bank, the branch, and the last four digits for each of the first five results below. */
    private const SEPA_COUNTRIES = [
        'at' => ['19043', '', '3201', '3202', '3204', '3205', '3203'], 'be' => ['510', '', '7061', '7034', '7064', '7065', '7063'],
        'ch' => ['00762', '', '2957', '6497', '1553', '4438', '3069'], 'de' => ['37040044', '', '3000', '3001', '3003', '3004', '3002'],
        'ee' => ['22', '00', '5685', '5680', '5682', '5683', '5681'], 'es' => ['0012', '0345', '7890', '1332', '7893', '7894', '7892'],
        'fi' => ['123456', '', '0785', '0786', '0788', '0789', '0787'], 'fr' => ['20041', '01005', '2606', '2607', '2609', '2600', '2608'],
        'gb' => ['WEST', '123456', '5432', '5433', '5435', '5436', '5434'], 'gi' => ['MPFS', '', '3385', '7751', '4533', '3297', '4696'],
        'hr' => ['2402006', '', '7589', '9248', '6649', '7427', '3553'], 'ie' => ['AIBK', '931152', '5678', '5679', '5671', '5672', '5670'],
        'it' => ['05428', '11101', '3456', '3456', '3459', '3450', '3458'], 'li' => ['08800', '', '8777', '5626', '1369', '5566', '7723'],
        'lt' => ['10000', '', '1000', '1001', '1003', '1004', '1002'], 'lu' => ['001', '', '0000', '0001', '0003', '0004', '0002'],
        'nl' => ['RABO', '', '5264', '4300', '5267', '5268', '5266'], 'no' => ['8601', '', '7947', '7948', '7940', '7941', '7949'],
        'pt' => ['0002', '0123', '0154', '0155', '0157', '0158', '0156'], 'se' => ['500', '', '0003', '0004', '0006', '0007', '0005'],
    ];

    /** The end of each account number in New Zealand. */
    private const NZ_SUFFIXES = ['0000' => '010', '1111' => '016', '2222' => '027', '5555' => '059', '8888' => '000'];

    /** What fails with each kind of SEPA account. */
    private const SEPA_RESULTS = [
        'success' => null, 'failed' => 'incorrect_account_holder_name', 'successDelayed' => null, 'failedDelayed' => 'incorrect_account_holder_name', 'disputed' => null,
        'insufficientFunds' => 'insufficient_funds', 'mandateRevoked' => 'debit_not_authorized', 'exceedsWeeklyTransactionLimit' => null, 'exceedsWeeklyVolumeLimit' => null,
    ];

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

    /** Whether it is one of these accounts, also one that an application cannot name. */
    public static function isKnown(string $name): bool
    {
        return isset(self::BY_NUMBER[$name]) || $name === self::OF_ANOTHER_CURRENCY || self::isNamed($name);
    }

    /** @return array{string, string}|null The name of the account that a token stands for, and its status as a source. */
    public static function fromToken(string $token): ?array
    {
        return self::TOKENS[$token] ?? null;
    }

    /** Whether an application can send this name in place of a payment method. */
    public static function isNamed(string $name): bool
    {
        return ($name !== self::OF_ANOTHER_CURRENCY && isset(self::ACCOUNTS[$name])) || self::sepa($name) !== null;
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
            foreach (isset(self::SEPA_COUNTRIES[$country]) ? array_keys(self::SEPA_RESULTS) : [] as $result) {
                if (self::sepaDigits($result, $country) === $last4 && self::isKnown("pm_sepaDebit_{$result}_{$country}")) {
                    return "pm_sepaDebit_{$result}_{$country}";
                }
            }

            return null;
        }
        foreach (self::ACCOUNTS as $name => [$end]) {
            if (self::type($name) === $type && $end === $last4 && $name !== self::OF_ANOTHER_CURRENCY) {
                return $name;
            }
        }

        return null;
    }

    /**
     * The name of the test account that an application describes with its number and its bank, as in payment_method_data.
     *
     * @link https://docs.stripe.com/testing#non-card-payments
     */
    public static function fromDetails(string $type, Parameters $given): string
    {
        // Stripe's own banks for tests.
        $bank = match ($type) {
            PaymentTypes::BANK_ACCOUNT => ['routing_number' => '110000000'],
            PaymentTypes::BACS => ['sort_code' => '108800'],
            PaymentTypes::SEPA => [],
            PaymentTypes::AU_BECS => ['bsb_number' => '000000'],
            PaymentTypes::NZ_BANK_ACCOUNT => ['bank_code' => '11', 'branch_code' => '0000'],
            default => ['institution_number' => '000', 'transit_number' => '11000'],
        };
        if ($type === PaymentTypes::BANK_ACCOUNT) {
            $given->required('account_holder_type');
            $given->oneOf('account_holder_type', ['company', 'individual']);
            $given->oneOf('account_type', ['checking', 'savings']);
        }
        $read = fn (string $name): string => strtoupper((string) preg_replace('/[\s-]+/', '', $given->required($name)));
        $number = $read($type === PaymentTypes::SEPA ? 'iban' : 'account_number').($type === PaymentTypes::NZ_BANK_ACCOUNT ? $read('suffix') : '');
        $isTheirs = array_map($read, array_combine(array_keys($bank), array_keys($bank))) === $bank;
        /** @var array<string, array<array-key, string>> $all */
        $all = require __DIR__.'/test-account-numbers.php';

        return ($isTheirs ? $all[$type][$number] ?? null : null) ?? throw $given->unsupported('a bank account that is none of those on https://docs.stripe.com/testing#non-card-payments');
    }

    /** @return array<string, string> The accounts that a customer can choose, with what comes of a debit. */
    public static function choices(string $type): array
    {
        $names = $type === PaymentTypes::SEPA
            ? ['pm_sepaDebit_success_de', 'pm_sepaDebit_failed_de', 'pm_sepaDebit_insufficientFunds_de', 'pm_sepaDebit_mandateRevoked_de']
            : array_filter(array_keys(self::ACCOUNTS), fn (string $name): bool => self::type($name) === $type && $name !== self::OF_ANOTHER_CURRENCY && ! self::isUnverified($name) && ! str_ends_with($name, 'Delayed'));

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
        return $name === self::UNVERIFIED || $name === self::UNVERIFIED_IN_CANADA;
    }

    /** Whether nobody ever says how a debit of this account ends. */
    public static function isEndless(string $name): bool
    {
        return $name === self::ENDLESS;
    }

    public static function hasNoMandate(string $name): bool
    {
        return $name === self::WITHOUT_MANDATE;
    }

    /** Whether the customer disputes every payment from this account as soon as it is there. */
    public static function isDisputed(string $name): bool
    {
        return isset(self::ACCOUNTS[$name]) ? str_ends_with($name, '_dispute') : (self::sepa($name)[0] ?? null) === 'disputed';
    }

    /** @param  string  $type  One of the types in PaymentTypes. */
    public static function disputedFor(string $type): string
    {
        return self::DISPUTED_FOR[$type];
    }

    /**
     * Why Stripe does not even ask the bank, or null. The error of the payment, and what the outcome of the charge says. Checked in Stripe test
     * mode on 2026-12-30, except for Australia.
     *
     * @return array{error: array<string, string>, outcome: array<string, int|string>}|null
     */
    public static function refusal(string $name): ?array
    {
        $result = self::sepa($name)[0] ?? substr((string) strrchr($name, '_'), 1);
        $type = ['payment_method_type' => self::type($name)];
        $score = self::type($name) === PaymentTypes::BACS ? [] : ['risk_score' => 20];

        return match (self::isKnown($name) ? $result : '') {
            'exceedsTransactionLimit', 'exceedsWeeklyTransactionLimit' => [
                'error' => ['type' => 'invalid_request_error', 'code' => 'charge_exceeds_transaction_limit', 'message' => 'The amount is more than this bank account can pay at once.', 'param' => 'amount'] + $type,
                'outcome' => ['reason' => 'source_payment_too_large', 'risk_level' => 'not_assessed', 'seller_message' => 'The amount is more than this bank account can pay at once.', 'type' => 'invalid'],
            ],
            'exceedsWeeklyLimit', 'exceedsWeeklyVolumeLimit', 'weeklyLimitExceeded' => [
                'error' => ['type' => 'card_error', 'code' => 'charge_exceeds_source_limit', 'message' => 'The amount is more than this bank account can still pay this week.'] + $type,
                'outcome' => ['reason' => 'charge_exceeds_source_limit', 'risk_level' => 'normal', 'seller_message' => 'The amount is more than this bank account can still pay this week.', 'type' => 'invalid'] + $score,
            ],
            'riskLevelHighest' => [
                'error' => ['type' => 'invalid_request_error', 'code' => 'payment_intent_payment_attempt_failed', 'message' => 'The payment failed.'] + $type,
                'outcome' => ['reason' => 'rule', 'risk_level' => 'highest', 'risk_score' => 99, 'rule' => 'block_if_high_fraud_dispute_score', 'seller_message' => 'One of your rules blocked this payment.', 'type' => 'blocked'],
            ],
            default => null,
        };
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
     * @param  bool  $isRefused  Whether Stripe did not even ask the bank. Then only Bacs names the mandate. Checked in Stripe test mode on 2026-12-30.
     * @return array<string, mixed>
     */
    public static function charge(PaymentMethod $account, string $mandate, int $created, bool $isOver, bool $isRefused = false): array
    {
        $type = self::type($account->testCard);
        $reference = substr(hash('sha256', $mandate), 0, 32);

        return self::details($account) + ($isRefused && in_array($type, [PaymentTypes::BANK_ACCOUNT, PaymentTypes::AU_BECS], true) ? [] : ['mandate' => $isRefused && $type !== PaymentTypes::BACS ? null : $mandate]) + (self::type($account->testCard) === PaymentTypes::BANK_ACCOUNT
            ? ['payment_reference' => $isOver ? $reference : null]
            : ['expected_debit_date' => date('Y-m-d', $created), ...(in_array(self::type($account->testCard), [PaymentTypes::AU_BECS, PaymentTypes::NZ_BANK_ACCOUNT], true) ? [] : ['payment_reference' => $reference])]);
    }

    /** @return array<string, mixed> */
    private static function details(PaymentMethod $account): array
    {
        $name = $account->testCard;
        if (self::type($name) === PaymentTypes::SEPA) {
            [$result, $country] = self::sepa($name) ?? ['success', 'de'];
            [$bank, $branch] = self::SEPA_COUNTRIES[$country];

            return ['bank_code' => $bank, 'branch_code' => $branch, 'country' => strtoupper($country), 'fingerprint' => $account->fingerprint(), 'last4' => self::sepaDigits($result, $country)];
        }
        if (self::type($name) === PaymentTypes::BACS) {
            return ['fingerprint' => $account->fingerprint(), 'last4' => self::ACCOUNTS[$name][0], 'sort_code' => '108800']; // Stripe's own sort code for tests.
        }

        $last4 = (self::ACCOUNTS[$name] ?? self::BY_NUMBER[$name] ?? [''])[0];
        switch (self::type($name)) { // Stripe's own banks for tests.
            case PaymentTypes::ACSS:
                return ['bank_name' => 'STRIPE TEST BANK', 'fingerprint' => $account->fingerprint(), 'institution_number' => '000', 'last4' => $last4, 'transit_number' => '11000'];
            case PaymentTypes::AU_BECS:
                return ['bsb_number' => '000000', 'fingerprint' => $account->fingerprint(), 'last4' => $last4];
            case PaymentTypes::NZ_BANK_ACCOUNT:
                return ['account_holder_name' => $account->holder['account_holder_name'] ?? null, 'bank_code' => '11', 'bank_name' => 'STRIPE TEST BANK', 'branch_code' => '0000', 'last4' => $last4, 'suffix' => self::NZ_SUFFIXES[$last4] ?? '000'];
        }

        return [
            'account_holder_type' => $account->holder['account_holder_type'] ?? 'individual',
            'account_type' => $account->connected?->text('subcategory') === 'savings' ? 'savings' : $account->holder['account_type'] ?? 'checking',
            'bank_name' => $account->connected === null ? 'STRIPE TEST BANK' : $account->connected->text('institution_name'),
            'fingerprint' => $account->fingerprint(),
            'last4' => $account->connected === null ? self::ACCOUNTS[$name][0] : $account->connected->text('last4'),
            'routing_number' => '110000000', // Stripe's own routing number for tests.
        ];
    }

    private static function sepaDigits(string $result, string $country): string
    {
        return match ($result) {
            'insufficientFunds' => '2227',
            'mandateRevoked' => '4545',
            'exceedsWeeklyTransactionLimit' => '1212',
            'exceedsWeeklyVolumeLimit' => '3434',
            default => self::SEPA_COUNTRIES[$country][2 + (int) array_search($result, array_keys(self::SEPA_RESULTS), true)] ?? '',
        };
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
