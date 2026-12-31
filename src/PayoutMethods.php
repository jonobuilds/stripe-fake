<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use SensitiveParameter;

/**
 * Where payouts to other people go: bank accounts in the vault, debit cards, and the setup intents that make them ready.
 *
 * The errors for missing details, unknown IDs and your own account were checked in Stripe test mode on 2026-12-29, and so was an empty setup intent. The
 * rest follows the documentation, because the comparison may not send a bank account number to Stripe.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/money-management/payout-methods
 * @link https://docs.stripe.com/api/v2/core/vault/us-bank-accounts
 */
final readonly class PayoutMethods implements Endpoints
{
    public const KIND = MoneyObjects::MONEY.'payout_method';

    private const SETUP = MoneyObjects::MONEY.'outbound_setup_intent';

    private const VAULT = '/v2/core/vault';

    private const PATH = '/v2/money_management';

    /** "has exceeded the limit of 10" https://docs.stripe.com/api/v2/core/vault/us-bank-accounts/create */
    private const MOST = 10;

    /** The code on the statement of a test account: https://docs.stripe.com/global-payouts/testing#test-bank-account-numbers */
    private const STATEMENT_CODE = 'SM11AA';

    /** The two amounts that arrive at a test account: https://docs.stripe.com/payments/ach-direct-debit/accept-a-payment#test-microdeposits */
    private const STATEMENT_AMOUNTS = [32, 45];

    /** The debit cards that take payouts, and two cards that do not: https://docs.stripe.com/global-payouts/testing#test-debit-cards */
    private const CARDS = [
        '4000056655665556' => ['usd', true], '5200828282828210' => ['usd', true], '6011981111111113' => ['usd', true], '4000058260000203' => ['gbp', true],
        '5555058260000100' => ['gbp', true], '4000056655665572' => ['usd', true], '4000058400000279' => ['usd', true], '4000058400000006' => ['usd', true],
        '4000058260000211' => ['gbp', true], '4000058260000229' => ['gbp', true], '4242424242424242' => ['usd', false], '5105105105105100' => ['usd', false],
    ];

    public function __construct(private MoneyObjects $objects) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach (['US' => 'us_bank_accounts', 'GB' => 'gb_bank_accounts'] as $country => $name) {
            $path = self::VAULT."/{$name}";
            $routes += [
                "GET {$path}" => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(
                    self::KIND, "GET {$path}", $request, $version,
                    fn (Record $one, array $given): bool => $one->text('country') === $country && ! $one->is('archived') && in_array($given['verification_status'] ?? null, [null, $one->map('verification')['status'] ?? ''], true),
                    fn (Record $one): array => $this->inVault($one, $version),
                ),
                "POST {$path}" => function (RecordedRequest $request, ApiVersion $version) use ($country, $path): Response {
                    $given = JsonInput::read($request, $version, "POST {$path}");
                    if ($country === 'GB' && $request->account() === null) {
                        throw StripeError::onlyForConnectedAccounts();
                    }
                    // The number of a British account holds the sort code and the account number: https://docs.stripe.com/payments/account/iban
                    if (preg_match('/^GB\d{2}[A-Z]{4}(\d{6})(\d{8})$/D', is_string($given['iban'] ?? null) ? strtoupper(str_replace(' ', '', $given['iban'])) : '', $parts) === 1) {
                        $given += ['sort_code' => $parts[1], 'account_number' => $parts[2]];
                    }

                    return new Response(200, $this->inVault($this->bankAccount($country, ['routing_number' => $given['routing_number'] ?? $given['sort_code'] ?? null] + $given, $request), $version));
                },
                "GET {$path}/{id}" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onVault($request, $version, "GET {$path}/{id}", $id, $country),
                "POST {$path}/{id}/archive" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onVault($request, $version, "POST {$path}/{id}/archive", $id, $country, fn (Record $one) => $this->archive($one, true, $country === 'US' ? 'default_us_bank_account_cannot_be_archived' : 'default_gb_bank_account_cannot_be_archived')),
                "POST {$path}/{id}/unarchive" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onVault($request, $version, "POST {$path}/{id}/unarchive", $id, $country, function (Record $one, array $given, RecordedRequest $request): void {
                    $this->ensureRoom($one, $request);
                    $this->archive($one, false);
                }),
            ];
        }
        $us = 'POST '.self::VAULT.'/us_bank_accounts/{id}';

        return $routes + [
            $us => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onVault($request, $version, $us, $id, 'US', $this->addNumber(...)),
            "{$us}/send_microdeposits" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onVault($request, $version, "{$us}/send_microdeposits", $id, 'US', $this->sendMicrodeposits(...)),
            "{$us}/confirm_microdeposits" => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onVault($request, $version, "{$us}/confirm_microdeposits", $id, 'US', $this->confirmMicrodeposits(...)),
            'GET '.self::PATH.'/payout_methods' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(
                self::KIND, 'GET '.self::PATH.'/payout_methods', $request, $version, $this->isListed(...), fn (Record $one): array => $this->shown($one, $version),
            ),
            'GET '.self::PATH.'/payout_methods/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onMethod($request, $version, 'GET '.self::PATH.'/payout_methods/{id}', $id),
            'POST '.self::PATH.'/payout_methods/{id}/archive' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onMethod($request, $version, 'POST '.self::PATH.'/payout_methods/{id}/archive', $id, true),
            'POST '.self::PATH.'/payout_methods/{id}/unarchive' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->onMethod($request, $version, 'POST '.self::PATH.'/payout_methods/{id}/unarchive', $id, false),
            // Test mode left one out that was cancelled.
            'GET '.self::PATH.'/outbound_setup_intents' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(
                self::SETUP, 'GET '.self::PATH.'/outbound_setup_intents', $request, $version, fn (Record $one): bool => $one->text('status') !== 'canceled', fn (Record $one): array => $this->setup($one, $version),
            ),
            'POST '.self::PATH.'/outbound_setup_intents' => $this->create(...),
            'GET '.self::PATH.'/outbound_setup_intents/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/outbound_setup_intents/{id}');

                return new Response(200, $this->setup($this->objects->find(self::SETUP, $id, $request->account()), $version));
            },
            'POST '.self::PATH.'/outbound_setup_intents/{id}' => $this->update(...),
            'POST '.self::PATH.'/outbound_setup_intents/{id}/cancel' => $this->cancel(...),
        ];
    }

    /** One of an account that you pay, or one of your own. */
    public function known(string $id, ?string $account): ?Record
    {
        return $this->objects->library->record(self::KIND, $id, $account);
    }

    /** A check of the name of the recipient makes a British bank account ready: https://docs.stripe.com/global-payouts/send-money#confirmation-of-payee-outbound-payments */
    public function isChecked(Record $method): void
    {
        $method->values = ['payments' => 'eligible'] + $method->values;
        foreach ($this->objects->library->records(self::SETUP, $method->account) as $setup) {
            if ($setup->text('method') === $method->id && $setup->text('status') === 'requires_action') {
                $setup->values = ['status' => 'succeeded'] + $setup->values;
            }
        }
        $this->objects->tell($method, 'updated', self::PATH.'/payout_methods', isAsked: false);
    }

    /** @param  array<string, mixed>  $given */
    private function isListed(Record $one, array $given): bool
    {
        foreach (['payments', 'transfers'] as $use) {
            $wanted = Tree::words($given, "usage_status.{$use}");
            if ($wanted !== [] && ! in_array($one->text($use), $wanted, true)) {
                return false;
            }
        }

        // "Archiving [...] omits it from normal list results."
        return ! $one->is('archived');
    }

    /**
     * @param  array<array-key, mixed>  $given  With the sort code of a British one as its routing number.
     */
    private function bankAccount(string $country, #[SensitiveParameter] array $given, RecordedRequest $request): Record
    {
        [$name, $currency, $error, $what] = $country === 'US' ? ['usba', 'usd', 'invalid_us_bank_account', 'USBankAccount'] : ['gbba', 'gbp', 'invalid_gb_bank_account', 'GBBankAccount'];
        $type = $country === 'US' ? 'invalid_payment_method' : 'invalid_vaulted_credential';
        $number = is_string($given['account_number'] ?? null) ? $given['account_number'] : '';
        $asked = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : '';
        $routing = is_string($given['routing_number'] ?? null) ? str_replace('-', '', $given['routing_number']) : null;
        $wire = is_string($given['fedwire_routing_number'] ?? null) ? $given['fedwire_routing_number'] : null;
        $refuse = fn (string $why, string $told, string $param): StripeError => StripeError::belowV2(400, $error, "Invalid {$what}: {$why}", ['invalid_param' => $param, 'type' => $type, 'user_message' => $told]);
        if (preg_match('/^[a-z]{3}$/D', $asked) !== 1) {
            throw $refuse('The currency is invalid. It does not correspond to a valid ISO currency code.', 'The currency you have provided is invalid. Please try again.', 'currency');
        }
        if ($number === '') {
            throw $refuse('Too short', 'The Account Number you have provided is invalid. Please try again.', 'account_number');
        }
        if ($asked !== $currency) {
            throw UnsupportedRequest::detail($request->method, $request->path, "a bank account in {$country} with {$asked}");
        }
        // The documentation does not say what a number has to look like, except by its test numbers.
        $isValid = $country === 'US'
            ? preg_match('/^\d{4,17}$/D', $number) === 1 && ($routing ?? $wire) !== null && preg_match('/^(\d{9})?$/D', (string) $routing) === 1 && preg_match('/^(\d{9})?$/D', (string) $wire) === 1
            : preg_match('/^\d{8}$/D', $number) === 1 && preg_match('/^\d{6}$/D', (string) $routing) === 1;
        if (! $isValid) {
            throw UnsupportedRequest::detail($request->method, $request->path, $country === 'US' ? 'a bank account in the US without an account number of 4 to 17 digits and a routing number of 9' : 'a bank account in Great Britain without an account number of 8 digits and a sort code of 6');
        }
        // "Creates a US bank account that fails with an error code `blocked_payout_method`."
        if ($country === 'US' && $number === '000414141416') {
            throw str_starts_with($request->path, self::VAULT)
                ? StripeError::documentedBelowV2('blocked_us_bank_account', 'Returned in cases where the bank account cannot be used due to suspicious activity.')
                : StripeError::documentedBelowV2('blocked_payout_method', 'Returned when a payout method is blocked by Stripe.');
        }
        if ($this->count($country, $request) >= self::MOST) {
            if (! str_starts_with($request->path, self::VAULT)) {
                throw UnsupportedRequest::detail($request->method, $request->path, 'more than '.self::MOST.' bank accounts of a country for one recipient, because the documentation does not say how many payout methods Stripe allows');
            }
            throw StripeError::documentedBelowV2($country === 'US' ? 'limit_us_bank_account' : 'limit_gb_bank_account', "The number of {$what} objects has exceeded the limit of ".self::MOST.'.', ['type' => 'quota_exceeded']);
        }
        $method = $this->objects->add(self::KIND, $name, $request->account(), [
            'type' => 'bank_account', 'archived' => false, 'country' => $country, 'currency' => $currency, 'last4' => substr($number, -4), 'number' => $number, 'routing_number' => $routing, 'fedwire_routing_number' => $wire,
            'bank_account_type' => $given['bank_account_type'] ?? 'checking', 'payments' => 'requires_action', 'transfers' => 'eligible', 'verification' => ['status' => 'unverified', 'microdeposit_verification_details' => null],
        ]);
        $this->objects->tell($method, 'created', self::PATH.'/payout_methods');

        return $method;
    }

    /**
     * One of Stripe's test accounts in another country. What else Stripe accepts there is not documented.
     *
     * @link https://docs.stripe.com/global-payouts/testing#test-bank-account-numbers
     *
     * @param  array<array-key, mixed>  $given
     */
    private function foreignAccount(string $country, #[SensitiveParameter] array $given, RecordedRequest $request): Record
    {
        $known = PayoutCountries::find($country) ?? throw UnsupportedRequest::detail($request->method, $request->path, "a bank account in {$country}, for which Stripe has no test accounts");
        $number = is_string($given['account_number'] ?? null) ? $given['account_number'] : '';
        $currency = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : '';
        if ($currency !== $known['currency']) {
            throw UnsupportedRequest::detail($request->method, $request->path, "a bank account in {$country} with {$currency}. The fake pays out in {$known['currency']} there");
        }
        $parts = array_filter(array_intersect_key($given, ['routing_number' => 1, 'branch_number' => 1, 'swift_code' => 1]), is_string(...));
        if (! isset($known['accounts'][$number]) || array_diff_assoc($known['with'], $parts) !== [] || array_diff_key($parts, $known['with']) !== []) {
            $with = implode(' and ', array_map(fn (string $name, string $value): string => "the {$name} {$value}", array_keys($known['with']), $known['with']));
            throw UnsupportedRequest::detail($request->method, $request->path, "a bank account in {$country} that is not one of Stripe's test accounts. The number ".array_key_first($known['accounts']).($with === '' ? '' : " with {$with}").' works');
        }
        if ($this->count($country, $request) >= self::MOST) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'more than '.self::MOST.' bank accounts of a country for one recipient, because the documentation does not say how many payout methods Stripe allows');
        }
        $method = $this->objects->add(self::KIND, 'ba', $request->account(), $known['with'] + [
            'type' => 'bank_account', 'archived' => false, 'country' => $country, 'currency' => $currency, 'last4' => substr($number, -4), 'number' => $number,
            'bank_account_type' => $given['bank_account_type'] ?? 'checking', 'payments' => 'requires_action', 'transfers' => 'eligible',
        ]);
        $this->objects->tell($method, 'created', self::PATH.'/payout_methods');

        return $method;
    }

    private function count(string $country, RecordedRequest $request): int
    {
        return count(array_filter($this->objects->library->records(self::KIND, $request->account()), fn (Record $one): bool => $one->text('country') === $country && ! $one->is('archived')));
    }

    private function ensureRoom(Record $method, RecordedRequest $request): void
    {
        $country = $method->text('country');
        if ($country !== null && $method->is('archived') && $this->count($country, $request) >= self::MOST) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'unarchiving when there are '.self::MOST.' bank accounts already');
        }
    }

    private function card(#[SensitiveParameter] mixed $data, RecordedRequest $request): Record
    {
        $data = is_array($data) ? $data : [];
        $number = is_string($data['number'] ?? null) ? str_replace(' ', '', $data['number']) : '';
        [$currency, $isDebit] = self::CARDS[$number] ?? throw UnsupportedRequest::detail($request->method, $request->path, 'a card that is not one of Stripe\'s test cards for payouts in the US and Great Britain');
        if (($data['currency'] ?? null) !== $currency) {
            throw UnsupportedRequest::detail($request->method, $request->path, "this test card with another currency than {$currency}");
        }
        $method = $this->objects->add(self::KIND, 'card', $request->account(), [
            'type' => 'card', 'archived' => false, 'currency' => $currency, 'number' => $number, 'last4' => substr($number, -4), 'exp_month' => $data['exp_month'] ?? '', 'exp_year' => $data['exp_year'] ?? '',
            'fingerprint' => substr(hash('sha256', $number), 0, 16), 'is_debit' => $isDebit, 'payments' => 'eligible', 'transfers' => 'eligible',
        ]);
        $this->objects->tell($method, 'created', self::PATH.'/payout_methods');

        return $method;
    }

    private function archive(Record $method, bool $isArchived, string $code = 'default_payout_method_cannot_be_archived'): void
    {
        $account = $method->account === null ? null : $this->objects->library->onAnyAccount(CoreAccounts::KIND, $method->account);
        if ($isArchived && $account !== null && in_array($method->id, Tree::map($account->values, 'defaults.payout_methods'), true)) {
            throw StripeError::documentedBelowV2($code, 'Returned when the PayoutMethod object is set as default_for_currency and cannot be archived.', ['type' => 'cannot_proceed']);
        }
        $method->values = ['archived' => $isArchived] + $method->values;
        $this->objects->tell($method, 'updated', self::PATH.'/payout_methods');
    }

    /** @param  Closure(Record, array<string, mixed>, RecordedRequest): void|null  $change */
    private function onVault(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id, string $country, ?Closure $change = null): Response
    {
        $given = JsonInput::read($request, $version, $endpoint);
        $method = $this->objects->find(self::KIND, $id, $request->account());
        if ($method->text('country') !== $country) {
            throw StripeError::unknownIdBelowV2();
        }
        if ($change !== null) {
            $change($method, $given, $request);
        }

        return new Response(200, $this->inVault($method, $version));
    }

    private function onMethod(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id, ?bool $isArchived = null): Response
    {
        JsonInput::read($request, $version, $endpoint);
        $method = $this->objects->find(self::KIND, $id, $request->account());
        if ($isArchived === false) {
            $this->ensureRoom($method, $request);
        }
        if ($isArchived !== null) {
            $this->archive($method, $isArchived);
        }

        return new Response(200, $this->shown($method, $version));
    }

    /**
     * "This is limited to supplying a previously empty `routing_number` or `fedwire_routing_number` field."
     *
     * @link https://docs.stripe.com/api/v2/core/vault/us-bank-accounts/update
     *
     * @param  array<string, mixed>  $given
     */
    private function addNumber(Record $method, array $given, RecordedRequest $request): void
    {
        $this->ensureNotArchived($method);
        foreach ($given as $name => $value) {
            if ($method->text($name) !== null) {
                throw StripeError::documentedBelowV2('us_bank_account_field_already_exists', 'Returned in cases where the bank account cannot be updated due to requesting to update a field that already exists.', ['invalid_field' => $name]);
            }
            if (! is_string($value) || preg_match('/^\d{9}$/D', $value) !== 1) {
                throw UnsupportedRequest::detail($request->method, $request->path, "a {$name} that has not 9 digits");
            }
        }
        $method->values = $given + $method->values;
        $this->objects->tell($method, 'updated', self::PATH.'/payout_methods');
    }

    /** @link https://docs.stripe.com/api/v2/core/vault/us-bank-accounts/send-microdeposits */
    private function sendMicrodeposits(Record $method): void
    {
        $this->ensureNotArchived($method);
        if (($method->map('verification')['status'] ?? null) === 'verified') {
            throw StripeError::documentedBelowV2('us_bank_account_microdeposits_cannot_be_sent', 'Returned when microdeposits cannot be sent to the US bank account in its current state.');
        }
        if ($method->text('routing_number') === null) {
            throw StripeError::documentedBelowV2('us_bank_account_microdeposits_requires_routing_number', 'Returned when microdeposits cannot be sent because the US bank account does not have a routing number.', ['type' => 'cannot_proceed']);
        }
        // How long they are valid is not documented here. On /v1 it is ten days: https://docs.stripe.com/payments/ach-direct-debit
        $method->values = ['verification' => ['status' => 'awaiting_verification', 'microdeposit_verification_details' => [
            'expires' => JsonInput::moment(Clock::now() + 10 * 86400), 'microdeposit_type' => 'descriptor_code', 'sent' => JsonInput::moment(Clock::now()),
        ]]] + $method->values;
    }

    /**
     * @link https://docs.stripe.com/api/v2/core/vault/us-bank-accounts/confirm-microdeposits
     *
     * @param  array<string, mixed>  $given
     */
    private function confirmMicrodeposits(Record $method, array $given, RecordedRequest $request): void
    {
        $this->ensureNotArchived($method);
        $status = $method->map('verification')['status'] ?? null;
        if ($status !== 'awaiting_verification') {
            throw $status === 'verified'
                ? StripeError::documentedBelowV2('us_bank_account_microdeposits_cannot_be_confirmed', 'Returned when microdeposits cannot be confirmed for the US bank account in its current state.')
                : StripeError::documentedBelowV2('us_bank_account_microdeposits_not_sent_before_confirming', 'Returned when an attempt is made to confirm microdeposits before the microdeposits have been sent.', ['type' => 'verification_not_initiated', 'verification_status' => $status]);
        }
        $amounts = $given['amounts'] ?? null;
        if (! isset($given['descriptor_code']) && ! is_array($amounts)) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'microdeposits without a descriptor_code or amounts');
        }
        if (is_array($amounts)) {
            sort($amounts);
        }
        if (($given['descriptor_code'] ?? self::STATEMENT_CODE) !== self::STATEMENT_CODE || ($amounts ?? self::STATEMENT_AMOUNTS) !== self::STATEMENT_AMOUNTS) {
            throw StripeError::documentedBelowV2('us_bank_account_confirm_microdeposits_failure', 'Returned when the wrong values were provided to confirm microdeposits.', ['type' => 'verification_attempt_failed', 'verification_status' => $status]);
        }
        $method->values = ['verification' => ['status' => 'verified', 'microdeposit_verification_details' => null]] + $method->values;
    }

    private function ensureNotArchived(Record $method): void
    {
        if ($method->is('archived')) {
            throw StripeError::documentedBelowV2('archived_us_bank_account', 'Returned in cases where the bank account cannot be updated due to being archived.');
        }
    }

    /** @link https://docs.stripe.com/api/v2/money-management/outbound-setup-intents/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/outbound_setup_intents');
        if ($request->account() === null) {
            throw StripeError::onlyForConnectedAccounts();
        }
        $method = $this->method($given, $request);
        $setup = $this->objects->add(self::SETUP, 'osi', $request->account(), ['usage_intent' => $given['usage_intent'] ?? 'payment', 'status' => 'requires_payout_method', 'method' => null]);
        $this->fill($setup, $method);

        return new Response(200, $this->setup($setup, $version));
    }

    /** @link https://docs.stripe.com/api/v2/money-management/outbound-setup-intents/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/outbound_setup_intents/{id}');
        $setup = $this->objects->find(self::SETUP, $id, $request->account());
        if (! isset($given['payout_method']) && ! isset($given['payout_method_data'])) {
            $why = 'At least one of the following params must be supplied: payout_method, payout_method_data.';
            throw StripeError::invalidFields(['payout_method' => $why, 'payout_method_data' => $why]);
        }
        if (in_array($setup->text('status'), ['canceled', 'succeeded'], true)) {
            throw StripeError::documentedBelowV2('cannot_update_terminal_outbound_setup_intent', 'You cannot update an outbound setup intent in a terminal state (canceled or succeeded).');
        }
        $this->fill($setup, $this->method($given, $request));

        return new Response(200, $this->setup($setup, $version));
    }

    /** The error comes from Stripe test mode, checked on 2026-12-29. */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        JsonInput::read($request, $version, 'POST '.self::PATH.'/outbound_setup_intents/{id}/cancel');
        $setup = $this->objects->find(self::SETUP, $id, $request->account());
        if (in_array($setup->text('status'), ['canceled', 'succeeded'], true)) {
            throw StripeError::belowV2(400, 'cannot_cancel_terminal_outbound_setup_intent', 'You cannot cancel an outbound setup intent in a terminal state (canceled or succeeded).');
        }
        $setup->values = ['status' => 'canceled'] + $setup->values;

        return new Response(200, $this->setup($setup, $version));
    }

    /**
     * The payout method that a setup intent is for, if the request gives one.
     *
     * @param  array<string, mixed>  $given
     */
    private function method(array $given, RecordedRequest $request): ?Record
    {
        $data = is_array($given['payout_method_data'] ?? null) ? $given['payout_method_data'] : null;
        if (is_string($given['payout_method'] ?? null)) {
            $method = $this->known($given['payout_method'], $request->account()) ?? throw StripeError::resourceNotFound();
            if ($data !== null) {
                throw UnsupportedRequest::detail($request->method, $request->path, 'payout_method_data together with payout_method');
            }
            if ($method->is('archived')) {
                throw StripeError::documentedBelowV2('archived_payout_method', 'Returned when the credential ID provided corresponds to an archived Payout Method.');
            }

            return $method;
        }
        if ($data === null) {
            return null;
        }
        $type = is_string($data['type'] ?? null) ? $data['type'] : '';
        if (! isset($data[$type])) {
            throw StripeError::invalidFields(["payout_method_data.{$type}" => "Required request field missing for payout_method_data with type={$type}."]);
        }
        if ($type === 'card') {
            return $this->card($data['card'], $request);
        }
        $bank = is_array($data['bank_account'] ?? null) ? $data['bank_account'] : [];
        $country = is_string($bank['country'] ?? null) ? strtoupper($bank['country']) : '';
        if (! in_array($country, ['US', 'GB'], true)) {
            return $this->foreignAccount($country, $bank, $request);
        }
        foreach (['branch_number', 'swift_code'] as $name) {
            if (isset($bank[$name])) {
                throw UnsupportedRequest::detail($request->method, $request->path, "{$name} for a bank account in {$country}");
            }
        }

        return $this->bankAccount($country, $bank, $request);
    }

    private function fill(Record $setup, ?Record $method): void
    {
        if ($method === null) {
            return;
        }
        // A payment to a British bank account waits for a check of the name: https://docs.stripe.com/api/v2/money-management/outbound-setup-intents/create
        $isWaiting = $method->text('country') === 'GB' && $setup->text('usage_intent') === 'payment' && $method->text('payments') !== 'eligible';
        $method->values = ['latest' => $setup->id] + ($isWaiting || $setup->text('usage_intent') !== 'payment' ? [] : ['payments' => 'eligible']) + $method->values;
        $setup->values = ['status' => $isWaiting ? 'requires_action' : 'succeeded', 'method' => $method->id] + $setup->values;
    }

    /** @return array<string, mixed> */
    private function setup(Record $setup, ApiVersion $version): array
    {
        $method = $this->known((string) $setup->text('method'), $setup->account);
        $shown = new Record(self::SETUP, $setup->id, null, ['payout_method' => $method === null ? null : $this->shown($method, $version)] + $setup->values);

        return $shown->toArray($version);
    }

    /** @return array<string, mixed> */
    private function shown(Record $method, ApiVersion $version): array
    {
        $values = $method->values;
        $isCard = $method->text('type') === 'card';
        $shown = new Record(self::KIND, $method->id, null, [
            'archived' => $method->is('archived'), 'created' => $values['created'], 'latest_outbound_setup_intent' => $method->text('latest'), 'restricted' => false, 'type' => $method->text('type'),
            'usage_status' => ['payments' => $method->text('payments'), 'transfers' => $method->text('transfers')], 'supported_currencies' => [$method->text('currency')],
            $isCard ? 'card' : 'bank_account' => ['supported_currencies' => [$method->text('currency')]] + ($isCard ? [] : ['bank_name' => 'STRIPE TEST BANK']) + $values,
        ]);

        return $shown->toArray($version);
    }

    /** @return array<string, mixed> */
    private function inVault(Record $method, ApiVersion $version): array
    {
        $isUs = $method->text('country') === 'US';
        $shown = new Record('v2.core.vault.'.($isUs ? 'us' : 'gb').'_bank_account', $method->id, null, [
            'bank_name' => 'STRIPE TEST BANK', 'restricted' => false, 'sort_code' => $method->text('routing_number'), 'supported_currencies' => [$method->text('currency')],
        ] + array_diff_key($method->values, ['number' => 1]));

        return $shown->toArray($version);
    }
}
