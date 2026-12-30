<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Accounts below /v2: one object for a customer, for a business that takes payments, and for one that you pay.
 *
 * An account that takes payments or that you pay is also one of /v1, which is what the payments of the fake look at.
 * The answers and errors come from Stripe test mode, checked on 2026-12-29 with accounts in Great Britain whose losses are Stripe's. A rejection
 * follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/core/accounts
 * @link https://docs.stripe.com/connect/accounts-v2
 */
final class CoreAccounts implements Endpoints
{
    public const KIND = 'v2.core.account';

    private const PATH = '/v2/core/accounts';

    /** In the order in which Stripe shows them. */
    private const CONFIGURATIONS = ['customer', 'recipient', 'merchant'];

    private const SECTIONS = ['defaults', 'future_requirements', 'identity', 'requirements'];

    /** What the owner gives on the page of an account link, as /v1 names it, and where it belongs here. */
    private const GIVEN = [
        'business_profile.mcc' => 'configuration.merchant.mcc',
        'business_profile.product_description' => 'defaults.profile.product_description',
        'business_profile.support_phone' => 'configuration.merchant.support.phone',
        'business_profile.url' => 'defaults.profile.business_url',
        'business_type' => 'identity.entity_type',
        'country' => 'identity.country',
        'company.address' => 'identity.business_details.address',
        'company.documents' => 'identity.business_details.documents',
        'company.id_numbers' => 'identity.business_details.id_numbers',
        'company.name' => 'identity.business_details.registered_name',
        'company.phone' => 'identity.business_details.phone',
        'email' => 'contact_email',
    ];

    private const PERSON = ['dob' => 'date_of_birth', 'first_name' => 'given_name', 'last_name' => 'surname'];

    /** The customers that accounts are too. */
    public ?AccountCustomers $customers = null;

    /** Whether a person is being carried over between /v1 and /v2, which must not go back. */
    private bool $isSharing = false;

    private readonly CorePersons $persons;

    private readonly AccountTokens $tokens;

    private readonly PayoutCapabilities $payouts;

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly ThinEvents $thinEvents, private readonly Accounts $accounts)
    {
        $this->tokens = new AccountTokens($library);
        $this->payouts = new PayoutCapabilities($library);
        $accounts->approve = $this->approve(...);
        $this->persons = new CorePersons($library, $thinEvents, $this, $this->tokens);
        $accounts->watch(function (Record $changed, Closure $change): void {
            $account = $this->library->onAnyAccount(self::KIND, $changed->id);
            $account === null || $account->is('closed') ? $change() : $this->follow($account, function () use ($account, $changed, $change): void {
                $before = $changed->values;
                $wanted = $this->wantedInV1($changed);
                $change();
                $account->values = SharedAccounts::belowV2($before, $changed->values, $account->values);
                $this->carryCapabilities($account, $wanted, $this->wantedInV1($changed));
            }, false);
        }, function (Record $known): ?array {
            $account = $this->library->onAnyAccount(self::KIND, $known->id);

            return $account === null || $account->is(SharedAccounts::FROM_V1) ? null : AccountNeeds::inV1(AccountNeeds::of($account->values, $this->persons->representative($account)?->values, $this->library->records('bank_account', $known->id) !== []));
        }, fn (Record $gone) => $this->tell($gone, 'disconnected', '', isAsked: false), $this->adopt(...));
        $accounts->end = $this->end(...);
        $accounts->sharePerson = function (Record $person, bool $isGone): void {
            $account = $this->library->onAnyAccount(self::KIND, (string) $person->account);
            if ($account !== null) {
                $this->share(fn () => $this->persons->share($account, $person, $isGone));
            }
        };
    }

    /**
     * An account that was made with /v1 is one below /v2 too.
     *
     * @link https://docs.stripe.com/connect/accounts-v2/migrate-integration
     */
    private function adopt(Record $known, bool $isNew): void
    {
        $controller = $known->map('controller');
        $account = new Record(self::KIND, $known->id, null, [
            SharedAccounts::FROM_V1 => true, 'applied_configurations' => [], 'closed' => false, 'created' => JsonInput::moment($known->created), 'dashboard' => Tree::get($controller, 'stripe_dashboard.type'),
            'defaults' => ['responsibilities' => [
                'fees_collector' => Tree::get($controller, 'fees.payer') === 'account' ? 'stripe' : Tree::get($controller, 'fees.payer'),
                'losses_collector' => Tree::get($controller, 'losses.payments'),
            ]],
            'metadata' => [], 'wanted' => [],
        ]);
        $account->values = SharedAccounts::belowV2([], $known->values, $account->values);
        $this->library->add($account);
        $this->carryCapabilities($account, [], $this->wantedInV1($known), $known->text('type') === 'standard');
        foreach ($this->library->records('person', $known->id) as $person) {
            $this->share(fn () => $this->persons->share($account, $person, false));
        }
        if ($isNew) {
            $this->tellOfNew($account);
        }
    }

    /** @return list<string> */
    private function wantedInV1(Record $known): array
    {
        return array_values(array_filter(array_map(fn (Record $capability): ?string => $capability->is('requested') ? $capability->text('id') : null, $this->library->records('capability', $known->id))));
    }

    /**
     * @param  array<int, string>  $names  Of capabilities in /v1.
     * @return list<string>
     */
    private static function inV2(array $names): array
    {
        return array_values(array_map(fn (string $name): string => $name === 'transfers' ? 'stripe_balance.stripe_transfers' : $name, $names));
    }

    /** @return list<string> The capabilities to take payments that /v1 and /v2 both know. */
    private function sharedCapabilities(): array
    {
        $versions = ApiVersion::cases();

        return array_values(array_filter(array_keys(Tree::map(Specification::inside(self::KIND, 'configuration', $versions[count($versions) - 1]), 'merchant.1.capabilities.1')), is_string(...)));
    }

    /**
     * An account takes payments with every capability of /v1 but transfers, which is for one that you pay. A standard one takes payments anyway.
     *
     * @param  list<string>  $before
     * @param  list<string>  $after
     */
    private function carryCapabilities(Record $account, array $before, array $after, bool $isMerchant = false): void
    {
        $known = $this->sharedCapabilities();
        foreach (['merchant' => fn (string $name): bool => in_array($name, $known, true), 'recipient' => fn (string $name): bool => $name === 'transfers'] as $configuration => $isOne) {
            $new = array_filter(array_diff($after, $before), $isOne);
            $gone = array_filter(array_diff($before, $after), $isOne);
            if ($new === [] && $gone === [] && ! ($configuration === 'merchant' && $isMerchant)) {
                continue;
            }
            $wanted = array_diff(Tree::words($account->values, "wanted.{$configuration}"), self::inV2($gone), self::inV2($new));
            $account->values = Library::named(Tree::set($account->values, "wanted.{$configuration}", [...array_values($wanted), ...self::inV2($new)]));
            $applied = self::applied($account);
            if (! in_array($configuration, $applied, true) && ($new !== [] || $isMerchant)) {
                $account->values['applied_configurations'] = array_values(array_intersect(self::CONFIGURATIONS, [...$applied, $configuration]));
                $account->values = Library::named(Tree::set($account->values, "configuration.{$configuration}.applied", true));
            }
        }
    }

    /**
     * What is carried over from /v1 to /v2, or back, does not return.
     *
     * @param  Closure(): void  $carry
     */
    private function share(Closure $carry): void
    {
        if ($this->isSharing) {
            return;
        }
        $this->isSharing = true;
        try {
            $carry();
        } finally {
            $this->isSharing = false;
        }
    }

    /** A person below /v2 who was made, changed or deleted. */
    public function sharePerson(Record $account, Record $person, bool $isGone = false): void
    {
        $known = $this->library->onAnyAccount('account', $account->id);
        if ($known !== null) {
            $this->share(fn () => $this->accounts->sharePerson($known, $person, $isGone));
        }
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...$this->persons->routes(),
            'GET '.self::PATH => $this->list(...),
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                $given = JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->shown($this->find($id, $request), $given, $version));
            },
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'POST '.self::PATH.'/{id}/close' => $this->close(...),
            'POST '.self::PATH.'/{id}/reject' => $this->reject(...),
            'POST '.self::PATH.'/{id}/unreject' => $this->unreject(...),
            'POST /v2/core/account_tokens' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->tokens->create($request, $version, 'POST /v2/core/account_tokens', AccountTokens::OF_ACCOUNT),
            'GET /v2/core/account_tokens/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->tokens->retrieve($request, $version, 'GET /v2/core/account_tokens/{id}', AccountTokens::OF_ACCOUNT, $id),
            'POST /v2/core/account_links' => $this->link(...),
        ];
    }

    /** One that your platform can use. A closed one can only be read. */
    public function find(string $id, RecordedRequest $request, bool $isChanged = false): Record
    {
        $account = $this->library->onAnyAccount(self::KIND, $id);

        return $account !== null && ! ($isChanged && $account->is('closed')) ? $account : throw StripeError::forbiddenBelowV2($id);
    }

    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'GET '.self::PATH);
        $wanted = Tree::words($given, 'applied_configurations');
        $found = array_filter(array_reverse($this->library->records(self::KIND, $request->account())), fn (Record $account): bool => array_diff($wanted, self::applied($account)) === []
            && ($given['closed'] ?? false) === $account->is('closed'));

        return TokenPage::of(array_map(fn (Record $account): array => $this->shown($account, [], $version), $found), $request, $given);
    }

    /** @link https://docs.stripe.com/api/v2/core/accounts/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH);
        $account = new Record(self::KIND, 'acct_'.substr(Id::make(''), 1, 16), $request->account(), [
            'applied_configurations' => [], 'closed' => false, 'created' => JsonInput::moment(Clock::now()), 'metadata' => [], 'wanted' => [],
        ]);
        $this->change($account, $given, $request);
        $this->library->add($account);
        $this->sync($account);
        $this->tellOfNew($account);
        $this->tokens->use($request, 'account_token', AccountTokens::OF_ACCOUNT);

        return new Response(200, $this->shown($account, $given, $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/accounts/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $account = $this->find($id, $request, true);
        $given = self::withoutNulls(Tree::merge($this->read($request, $version, 'POST '.self::PATH.'/{id}'), Tree::nulls(array_diff_key($request->params, ['include' => 1]))));
        $this->ensureChangeable($account, $given, $request);
        $this->follow($account, function () use ($account, $given, $request): void {
            $this->change($account, $given, $request);
            $known = $this->library->onAnyAccount('account', $account->id);
            // The events of /v1 too. Checked in Stripe test mode on 2026-12-30.
            $known === null ? $this->sync($account) : $this->accounts->tell($known, fn () => $this->sync($account));
        });
        $this->tokens->use($request, 'account_token', AccountTokens::OF_ACCOUNT);

        return new Response(200, $this->shown($account, $given, $version));
    }

    /**
     * The errors come from Stripe test mode, checked on 2026-12-29.
     *
     * @param  array<array-key, mixed>  $given
     */
    private function ensureChangeable(Record $account, array $given, RecordedRequest $request): void
    {
        $problems = [];
        foreach (self::CONFIGURATIONS as $name) {
            $configuration = Tree::map($given, 'configuration');
            if (array_key_exists($name, $configuration) && $configuration[$name] === null) {
                $problems["configuration.{$name}"] = "You passed a null for 'configuration.{$name}'. We assume null values are an attempt to deactivate {$name} configuration, but in order to do that, you should pass in 'applied: false' instead. Otherwise, You should remove 'configuration.{$name}' from your request or supply a non-null value.";
            }
        }
        foreach (['dashboard', 'defaults.responsibilities.fees_collector', 'defaults.responsibilities.losses_collector'] as $path) {
            $old = Tree::get($account->values, $path);
            $new = Tree::get($given, $path);
            if ($old !== null && $new !== null && $new !== $old) {
                $problems[$path] = "You cannot change {$path} via API once it has been set.";
            }
        }
        if (Tree::has($given, 'identity.country') && Tree::get($given, 'identity.country') === null) {
            $problems['identity.country'] = 'Cannot be reset by setting null.';
        }
        if ($problems !== []) {
            throw StripeError::invalidFields($problems);
        }
    }

    /**
     * Stripe leaves these as they are when a request has null for them. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function withoutNulls(array $given): array
    {
        foreach (['configuration', 'configuration.customer.capabilities', 'configuration.merchant.capabilities', 'configuration.recipient.capabilities', 'dashboard', 'defaults', 'defaults.responsibilities', 'identity', 'identity.individual'] as $path) {
            $given = Tree::has($given, $path) && Tree::get($given, $path) === null ? Tree::without($given, $path) : $given;
        }

        return $given;
    }

    /** @return array<array-key, mixed> */
    private function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $given = $this->tokens->spend(JsonInput::read($request, $version, $endpoint), 'account_token', AccountTokens::OF_ACCOUNT, $request);
        // Stripe never gives a number back.
        $numbers = Tree::map($given, 'identity.business_details.id_numbers');

        return $numbers === [] ? $given : Tree::set($given, 'identity.business_details.id_numbers', array_map(CorePersons::withoutValue(...), $numbers));
    }

    /**
     * Fails before anything changes.
     *
     * @param  array<array-key, mixed>  $given
     */
    private function change(Record $account, array $given, RecordedRequest $request): void
    {
        $person = Tree::map($given, 'identity.individual');
        $given = Tree::without($given, 'identity.individual');
        $new = array_diff_key(Tree::merge($account->values, array_diff_key($given, ['include' => 1, 'metadata' => 1])), ['include' => 1]);
        $isCleared = array_key_exists('metadata', $given) && $given['metadata'] === null;
        $new['metadata'] = array_filter(Tree::merge($isCleared ? [] : $account->map('metadata'), Tree::map($given, 'metadata')), fn (mixed $value): bool => $value !== null);
        $applied = self::applied($account);
        $wanted = $account->map('wanted');
        foreach (self::CONFIGURATIONS as $name) {
            $configuration = Tree::get($given, "configuration.{$name}");
            if (! is_array($configuration)) {
                continue;
            }
            $isApplied = ($configuration['applied'] ?? true) !== false;
            $wanted[$name] = $isApplied ? self::wanted(Tree::map($configuration, 'capabilities'), Tree::map($wanted, $name)) : [];
            $applied = $isApplied ? (in_array($name, $applied, true) ? $applied : [$name, ...$applied]) : array_values(array_diff($applied, [$name]));
            $new = Tree::set($new, "configuration.{$name}.applied", $isApplied);
            $new = Tree::without($new, "configuration.{$name}.capabilities");
        }
        $new = self::withCustomer($new);
        $new['applied_configurations'] = self::applied($account) === [] ? array_values(array_intersect(self::CONFIGURATIONS, $applied)) : $applied;
        $new['wanted'] = $wanted;
        $country = Tree::get($new, 'identity.country');
        if (is_string($country)) {
            $new = Tree::set($new, 'identity.country', strtoupper($country));
        }
        $this->ensureValid($new, $given, $request);
        $this->ensureOwnMethods($account, $given);
        $this->customers?->ensureValid($account, $given);
        JapanesePayments::ensureValid($given);
        $documents = new AccountDocuments($this->library);
        $isBusiness = array_intersect(['merchant', 'recipient'], Tree::words($new, 'applied_configurations')) !== [];
        $documents->ensureValid(Tree::map($given, 'identity.business_details.documents'), 'identity.business_details.documents', $account, $isBusiness);
        $documents->ensureValid(Tree::map($person, 'documents'), 'identity.individual.documents', $account, $isBusiness);
        $account->values = Library::named($new);
        if ($person !== []) {
            $this->persons->represent($account, $person);
        }
    }

    /**
     * A customer that is none any more keeps nothing, and the numbers of their invoices belong to the customer of /v1.
     *
     * @param  array<array-key, mixed>  $new
     * @return array<array-key, mixed>
     */
    private static function withCustomer(array $new): array
    {
        $path = 'configuration.customer';
        if (Tree::get($new, "{$path}.applied") === false) {
            return Tree::set($new, $path, ['applied' => false]);
        }
        $new['asked_prefix'] = Tree::get($new, "{$path}.billing.invoice.prefix");
        $new['asked_sequence'] = Tree::get($new, "{$path}.billing.invoice.next_sequence");
        $new = Tree::without(Tree::without($new, "{$path}.billing.invoice.prefix"), "{$path}.billing.invoice.next_sequence");
        $country = Tree::get($new, "{$path}.shipping.address.country");

        return is_string($country) ? Tree::set($new, "{$path}.shipping.address.country", strtoupper($country)) : $new;
    }

    /**
     * The capabilities that are asked for, such as card_payments and stripe_balance.stripe_transfers.
     *
     * @param  array<array-key, mixed>  $given
     * @param  array<array-key, mixed>  $before
     * @return list<string>
     */
    private static function wanted(array $given, array $before, string $parent = ''): array
    {
        $wanted = array_values(array_filter($before, is_string(...)));
        foreach ($given as $name => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (! array_key_exists('requested', $value)) {
                $wanted = self::wanted($value, $wanted, "{$parent}{$name}.");
            } else {
                $wanted = array_values(array_diff($wanted, ["{$parent}{$name}"]));
                if ($value['requested'] === true) {
                    $wanted[] = "{$parent}{$name}";
                }
            }
        }

        return $wanted;
    }

    /**
     * @param  array<array-key, mixed>  $account
     * @param  array<array-key, mixed>  $given
     */
    private function ensureValid(array $account, array $given, RecordedRequest $request): void
    {
        $applied = Tree::map($account, 'applied_configurations');
        $isMerchant = in_array('merchant', $applied, true);
        $isPaid = in_array('stripe_balance.stripe_transfers', Tree::map($account, 'wanted.recipient'), true);
        $this->ensureOnlyPayouts($account, $given, $request);
        $when = 'when the account is configured as a merchant or a recipient with the stripe_balance.stripe_transfers capability.';
        $missing = [];
        foreach ($isMerchant || $isPaid ? ['dashboard', 'defaults.responsibilities.losses_collector', 'defaults.responsibilities.fees_collector'] : [] as $path) {
            if (Tree::get($account, $path) === null) {
                $missing[$path] = "You must set {$path} {$when}";
            }
        }
        if ($missing !== []) {
            throw StripeError::invalidFields($missing);
        }
        $country = Tree::get($account, 'identity.country');
        if ($applied !== [] && $applied !== ['customer'] && $country === null) {
            $name = $isMerchant ? 'merchant' : 'recipient';
            throw StripeError::belowV2(400, 'identity_country_required', "The field identity.country is required before setting configuration.{$name}.", ['param' => "configuration.{$name}"]);
        }
        $isOnlyPaidOut = $applied === ['recipient'] && ! $isPaid && PayoutCountries::find((string) (is_string($country) ? $country : '')) !== null;
        if (is_string($country) && ! Accounts::knowsCountry($country) && ! $isOnlyPaidOut) {
            throw self::unavailable($country, $isMerchant ? 'v2 Account creation with configuration.merchant' : 'configuration.recipient.capabilities.stripe_balance.stripe_transfers');
        }
        if ($isPaid && ! $isMerchant && Tree::get($account, 'defaults.responsibilities.losses_collector') === 'stripe') {
            throw StripeError::invalidFields(['defaults.responsibilities.losses_collector' => 'Losses collector can only be "application" for the set of configurations this account has.']);
        }
        CorePersons::ensureEmail($given['contact_email'] ?? null, 'contact_email');
        CorePersons::ensureEmail(Tree::get($request->params, 'identity.individual.email'), 'identity.individual.email');
        $url = Tree::get($given, 'defaults.profile.business_url');
        // Stripe refuses https://example.com, and accepted https://accessible.stripe.com.
        if (is_string($url) && (preg_match('#^https?://[^/]+\.[^/]+#', $url) !== 1 || filter_var($url, FILTER_VALIDATE_URL) === false || preg_match('#^https?://(www\.)?example\.com(/|$)#', $url) === 1)) {
            throw StripeError::toldBelowV2('url_invalid', 'Invalid URL.', ['param' => 'defaults.profile.business_url']);
        }
        if (Tree::get($request->params, 'identity.attestations.terms_of_service.account') !== null && ($isMerchant || $isPaid) && self::collector($account) === 'stripe') {
            throw StripeError::belowV2(400, 'tos_acceptance_on_behalf_not_allowed', 'You cannot accept the Terms of Service on behalf of accounts where requirement collection is owned by Stripe.');
        }
    }

    /** Checked in Stripe test mode on 2026-12-30 for every country, with a platform in the United States. */
    private static function unavailable(string $country, string $what): StripeError
    {
        return match (true) {
            preg_match('/^[A-Z]{2}$/', $country) !== 1, in_array($country, ['XX', 'QZ'], true) => StripeError::invalidFields(['identity.country' => 'Country must be a valid ISO 3166-1 alpha-2 country code.']),
            $country === 'MD' => StripeError::crossBorder($country),
            default => StripeError::belowV2(400, null, "Error: {$what} is currently unavailable in {$country} for your platform."),
        };
    }

    /**
     * An account that gets payouts can be nothing else. The messages come from Stripe test mode, checked on 2026-12-29.
     *
     * @param  array<array-key, mixed>  $account
     * @param  array<array-key, mixed>  $given
     */
    private function ensureOnlyPayouts(array $account, array $given, RecordedRequest $request): void
    {
        $wanted = Tree::words($account, 'wanted.recipient');
        $payouts = array_filter($wanted, PayoutCapabilities::isOne(...));
        foreach ($payouts as $capability) {
            if (! PayoutCapabilities::isKnown($capability)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the capability {$capability}");
            }
        }
        $problems = [];
        if ($payouts !== [] && count($payouts) < count($wanted)) {
            $why = 'A v2 account with Global Payouts capabilities may not have any other capabilities or configurations at this time.';
            $problems = array_fill_keys(array_map(fn (string $name): string => "configuration.recipient.capabilities.{$name}", [...$payouts, 'stripe_balance']), $why);
        }
        foreach ($payouts === [] ? [] : array_diff(Tree::words($account, 'applied_configurations'), ['recipient']) as $name) {
            $problems["configuration.{$name}"] = 'You must use the latest preview API version to add other capabilities or configurations to a v2 account with Global Payouts capabilities';
        }
        if ($problems !== []) {
            throw StripeError::invalidFields($problems);
        }
    }

    /**
     * The payout methods that payouts go to when a request names none. The error comes from Stripe test mode, checked on 2026-12-29.
     *
     * @param  array<array-key, mixed>  $given
     */
    private function ensureOwnMethods(Record $account, array $given): void
    {
        foreach (array_filter(Tree::map($given, 'defaults.payout_methods'), fn (mixed $id): bool => $id !== null) as $currency => $id) {
            $method = $this->library->record(PayoutMethods::KIND, is_string($id) ? $id : '', $account->id);
            if ($method === null || $method->is('archived') || $method->text('currency') !== $currency) {
                throw StripeError::invalidFields(['defaults.payout_methods' => 'Invalid payout method ID.']);
            }
        }
    }

    /**
     * Who asks the owner for information.
     *
     * @link https://docs.stripe.com/connect/accounts-v2/connected-account-configuration
     *
     * @param  array<array-key, mixed>  $account
     */
    private static function collector(array $account): string
    {
        $responsibilities = Tree::map($account, 'defaults.responsibilities');

        return ! isset($responsibilities['losses_collector']) || ($responsibilities['losses_collector'] === 'application' && ($account['dashboard'] ?? null) === 'none') ? 'application' : 'stripe';
    }

    /** An account that stands for a customer, where a request names one instead of a customer. */
    public static function ensureCustomer(Library $library, string $id, string $param): void
    {
        $account = $library->onAnyAccount(self::KIND, $id);
        if ($account === null || ! in_array('customer', self::applied($account), true)) {
            throw StripeError::noSuchCustomer($id, 400, $param); // Checked in Stripe test mode on 2026-12-30.
        }
    }

    /** @return list<string> */
    public static function applied(Record $account): array
    {
        return Tree::words($account->values, 'applied_configurations');
    }

    /** Stripe has checked an account that you only send payouts to: https://docs.stripe.com/global-payouts/recipient-creation#confirm-recipient-is-enabled */
    private function approve(string $id): bool
    {
        $account = $this->library->onAnyAccount(self::KIND, $id);
        if ($account === null || ! PayoutCapabilities::isWanted($account)) {
            return false;
        }
        $missing = array_column(array_filter($this->payouts->requirements($account), fn (array $entry): bool => $entry['awaiting_action_from'] === 'user'), 'description');
        if ($missing !== []) {
            throw new StripeFakeException("The account {$id} gets payouts, and has not given Stripe ".implode(', ', array_filter($missing, is_string(...))).'. Update it first.');
        }
        $this->follow($account, function () use ($account): void {
            $account->values = ['is_checked' => true] + $account->values;
        }, false);

        return true;
    }

    /** @return list<string> What the owner of an account that you only send payouts to still has to give, as /v1 names it. */
    public function neededForPayouts(Record $account): array
    {
        $needed = array_filter($this->payouts->requirements($account), fn (array $entry): bool => $entry['awaiting_action_from'] === 'user');

        return AccountNeeds::inV1(array_values(array_filter(array_column($needed, 'description'), is_string(...))));
    }

    /**
     * What the owner gives on the page of an account link.
     *
     * @param  array<string, mixed>  $given  Named as in Onboarding.
     */
    public function give(Record $account, array $given, bool $isEverything): void
    {
        if (PayoutCapabilities::isWanted($account)) {
            $this->follow($account, fn () => $this->fill($account, $given), false);

            return;
        }
        $known = $this->library->onAnyAccount('account', $account->id)
            ?? throw new StripeFakeException("The account {$account->id} neither takes payments nor gets money, so Stripe asks its owner for nothing.");
        $this->accounts->give($known, fn () => $this->fill($account, $given), $isEverything);
    }

    /** Whether an account has a place for something that /v1 calls so. */
    public static function takes(string $name): bool
    {
        return isset(self::GIVEN[$name]) || str_starts_with($name, 'company.address.');
    }

    /** What /v1 calls so about somebody in the company. False when a person has no such field. */
    public function tellOfPerson(Record $person, string $what, int|string $value): bool
    {
        [$first, $rest] = explode('.', $what, 2) + [1 => null];
        $name = self::PERSON[$first] ?? $first;
        if (! in_array($name, ['address', 'date_of_birth', 'email', 'given_name', 'phone', 'surname'], true)) {
            return false;
        }
        $person->values = Library::named(Tree::set($person->values, $rest === null ? $name : "{$name}.{$rest}", $value));

        return true;
    }

    /** @param  array<string, mixed>  $given */
    private function fill(Record $account, array $given): void
    {
        foreach (self::GIVEN as $name => $path) {
            $value = Tree::get($given, $name);
            if ($value !== null) {
                $account->values = Library::named(Tree::set($account->values, $path, $value));
            }
        }
        $terms = Tree::get($given, 'tos_acceptance.date');
        if (is_int($terms)) {
            $account->values = Library::named(Tree::set($account->values, 'identity.attestations.terms_of_service.account', ['date' => JsonInput::moment($terms), 'ip' => Tree::get($given, 'tos_acceptance.ip')]));
        }
        $person = Tree::map($given, 'person');
        if ($person !== []) {
            $this->persons->represent($account, self::renamed($person, self::PERSON));
        }
        $this->sync($account);
    }

    /** @return array<string, mixed> What is known of an account, named as in Onboarding. */
    public function given(Record $account): array
    {
        $person = $this->persons->representative($account);
        $given = ['country' => Tree::get($account->values, 'identity.country'), 'person' => $person === null ? [] : ['id' => $person->id] + self::renamed($person->values, array_flip(self::PERSON))];
        foreach (self::GIVEN as $name => $path) {
            $given = Tree::set($given, $name, Tree::get($account->values, $path));
        }
        $terms = Tree::get($account->values, 'identity.attestations.terms_of_service.account.date');

        return Library::named(Tree::set($given, 'tos_acceptance.date', is_string($terms) ? strtotime($terms) : null));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  array<array-key, string>  $names
     * @return array<string, mixed>
     */
    private static function renamed(array $values, array $names): array
    {
        $renamed = [];
        foreach ($values as $name => $value) {
            $renamed[$names[$name] ?? (string) $name] = $value;
        }

        return $renamed;
    }

    /** What /v1 knows of an account that takes payments or that you pay. Checked in Stripe test mode on 2026-12-29. */
    private function sync(Record $account): void
    {
        $this->customers?->push($account);
        if (PayoutCapabilities::isWanted($account)) {
            return;
        }
        $values = $account->values;
        $known = $this->library->onAnyAccount('account', $account->id);
        if ($known === null && array_intersect(['merchant', 'recipient'], self::applied($account)) === []) {
            return;
        }
        $known ??= $this->accounts->make(['country' => Tree::get($values, 'identity.country'), 'controller' => [
            'fees' => ['payer' => Tree::get($values, 'defaults.responsibilities.fees_collector') === 'stripe' ? 'account' : Tree::get($values, 'defaults.responsibilities.fees_collector') ?? 'application'],
            'losses' => ['payments' => Tree::get($values, 'defaults.responsibilities.losses_collector') ?? 'application'],
            'requirement_collection' => self::collector($values),
            'stripe_dashboard' => ['type' => $values['dashboard'] ?? 'none'],
        ]], $account->id, $account->account);
        $isNew = $known->map('metadata') === [] && ! $known->is('is_shared');
        $type = $known->text('business_type');
        $known->values = ['is_shared' => true] + SharedAccounts::inV1($values, $known->values);
        $known->values['business_type'] ??= $known->is('is_ready') ? $type : null;
        foreach ($isNew ? $this->library->records(CorePersons::KIND, $account->id) : [] as $person) {
            $this->sharePerson($account, $person);
        }
        $this->accounts->showIndividual($known);
        $this->accounts->allow($known, array_values(array_filter([
            ...Tree::map($values, 'wanted.merchant'),
            in_array('stripe_balance.stripe_transfers', Tree::map($values, 'wanted.recipient'), true) ? 'transfers' : null,
            ...array_diff($this->wantedInV1($known), $this->sharedCapabilities(), ['transfers']),
        ], is_string(...))));
        $this->refresh($account);
    }

    /** What Stripe needs changes with the persons and the bank account too. */
    public function refresh(Record $account): void
    {
        $this->customers?->push($account);
        $known = $this->library->onAnyAccount('account', $account->id);
        if ($known !== null) {
            $this->accounts->refresh($known);
        }
    }

    /** @link https://docs.stripe.com/api/v2/core/accounts/close */
    private function close(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/close');
        $account = $this->find($id, $request, true);
        $named = Tree::words($given, 'applied_configurations');
        $applied = self::applied($account);
        if (array_diff($applied, $named) !== [] || array_diff($named, $applied) !== []) {
            throw StripeError::toldBelowV2('configs_must_match_to_close', 'You must correctly specify the applied configurations on the account in order to close it.', ['param' => 'applied_configurations', 'applied_configurations' => $applied]);
        }
        $this->end($account);

        return new Response(200, $this->shown($account, $given, $version, true));
    }

    /** Closed by a request, or because its customer was deleted. */
    public function end(Record $account): void
    {
        $before = $this->plain($account);
        $account->values['closed'] = true;
        $this->customers?->push($account);
        $known = $this->library->onAnyAccount('account', $account->id);
        if ($known !== null) {
            $this->library->forget($known);
        }
        $this->tell($account, 'closed', '', ['before' => $before, 'after' => null]);
        $this->tell($account, 'disconnected', '');
    }

    /**
     * The address or the phone number that a request to /v1 gave the customer. Without a business it is a person's.
     *
     * @param  array<string, mixed>  $changed
     */
    public function moves(Record $account, array $changed): void
    {
        $isBusiness = AccountCustomers::isBusiness($account);
        foreach ($isBusiness ? $changed : ['entity_type' => 'individual'] as $name => $value) {
            $account->values = Library::named(Tree::set($account->values, $isBusiness ? "identity.business_details.{$name}" : "identity.{$name}", $value));
        }
        if (! $isBusiness) {
            $this->persons->represent($account, $changed);
        }
    }

    /** @link https://docs.stripe.com/api/v2/core/accounts/reject */
    private function reject(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/reject');
        $account = $this->find($id, $request, true);
        if (Tree::get($account->values, 'defaults.responsibilities.losses_collector') === 'stripe' || $this->library->onAnyAccount('account', $id) === null) {
            throw StripeError::rejectionNotPermitted();
        }
        $known = $this->accounts->find($id, $request);
        $reason = is_string($given['reason']) ? $given['reason'] : 'other';
        $this->follow($account, function () use ($account, $known, $reason, $given): void {
            $account->values['rejection'] = ['platform_rejection' => ['reason' => $reason]];
            $this->accounts->refuse($known, $reason, in_array('payouts', Tree::map($given, 'preserve_operations'), true));
        });

        return new Response(200, $this->shown($account, $given, $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/accounts/unreject */
    private function unreject(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/{id}/unreject');
        $account = $this->find($id, $request, true);
        if (Tree::get($account->values, 'defaults.responsibilities.losses_collector') === 'stripe') {
            throw StripeError::rejectionNotPermitted();
        }
        if ($account->map('rejection') === []) {
            throw StripeError::belowV2(400, 'account_not_rejected_by_platform', 'This Account cannot be unrejected because it is not currently rejected by your platform. This endpoint does not remove restrictions applied by Stripe.');
        }
        $known = $this->accounts->find($id, $request);
        $this->follow($account, function () use ($account, $known): void {
            $account->values['rejection'] = null;
            $this->accounts->refuse($known, null, false);
        });

        return new Response(200, $this->shown($account, $given, $version));
    }

    /** @link https://docs.stripe.com/api/v2/core/account-links/create */
    private function link(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST /v2/core/account_links');
        $account = $this->find(is_string($given['account']) ? $given['account'] : '', $request, true);
        $type = Tree::get($given, 'use_case.type');
        $type = is_string($type) ? $type : '';
        $use = Tree::get($given, "use_case.{$type}");
        if (! is_array($use)) {
            throw StripeError::invalidFields(["use_case.{$type}" => "You must populate information for the link type you are creating: {$type}."]);
        }
        if ($type === 'account_update' && ! isset($use['return_url'])) {
            throw StripeError::invalidFields(['use_case.account_update.return_url or use_case.account_update.refresh_url' => 'You must pass in both return_url and refresh_url to create an account link for the configurations you specified.']);
        }
        if ($type === 'account_dashboard' && ! in_array($account->text('dashboard'), ['express', 'full'], true)) {
            throw StripeError::toldBelowV2('account_dashboard_not_supported', "The account doesn't have access to the Express or Standard Dashboard.");
        }
        if ($type !== 'account_dashboard') {
            $use['collection_options'] = Tree::map($use, 'collection_options') + ['fields' => 'currently_due', 'future_requirements' => 'omit'];
        }

        $link = $this->accounts->addLink($account->id, $use, $type);

        return new Response(200, Specification::complete('v2.core.account_link', [
            'object' => 'v2.core.account_link', 'account' => $account->id, 'created' => JsonInput::moment($link->created), 'expires_at' => JsonInput::moment($link->number('expires_at')),
            'url' => $link->text('url'), 'use_case' => [$type => $use, 'type' => $type],
        ], $version));
    }

    /**
     * What a request or a test does to an account, with the events that Stripe sends for it.
     *
     * @param  Closure(): void  $change
     */
    public function follow(Record $account, Closure $change, bool $isAsked = true): void
    {
        $before = $this->everything($account);
        $change();
        $this->refresh($account);
        $after = $this->everything($account);
        $main = self::difference($this->mainOf($before), $this->mainOf($after));
        if ($main !== null) {
            $this->tell($account, 'updated', '', $main, isAsked: $isAsked);
        }
        foreach (['identity', 'defaults', 'requirements'] as $section) {
            // Versions without accounts below /v2 show no sections.
            [$old, $new] = [$before[$section] ?? null, $after[$section] ?? null];
            if ($old !== $new) {
                $this->tell($account, 'updated', $section, ['before' => [$section => $old], 'after' => [$section => $new]], isAsked: false);
            }
        }
        foreach (self::CONFIGURATIONS as $name) {
            $this->tellOfConfiguration($account, $name, Tree::map($before, "configuration.{$name}"), Tree::map($after, "configuration.{$name}"), $isAsked);
        }
    }

    private function tellOfNew(Record $account): void
    {
        $all = $this->everything($account);
        $this->tell($account, 'created', '', ['before' => null, 'after' => $this->mainOf($all)]);
        foreach (self::CONFIGURATIONS as $name) {
            $this->tellOfConfiguration($account, $name, [], Tree::map($all, "configuration.{$name}"), true);
        }
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     */
    private function tellOfConfiguration(Record $account, string $name, array $before, array $after, bool $isAsked): void
    {
        $was = self::flat(Tree::map($before, 'capabilities'));
        $is = self::flat(Tree::map($after, 'capabilities'));
        foreach (array_unique([...array_keys($was), ...array_keys($is)]) as $capability) {
            if (($was[$capability] ?? null) !== ($is[$capability] ?? null)) {
                $shown = fn (?array $status): array => ['configuration' => [$name => ['applied' => true, 'capabilities' => $status === null ? (object) [] : Tree::set([], $capability, $status)]]];
                $this->tell($account, 'capability_status_updated', "configuration.{$name}", ['before' => $shown($was[$capability] ?? null), 'after' => $shown($is[$capability] ?? null)], ['updated_capability' => $capability], false);
            }
        }
        unset($before['capabilities'], $after['capabilities']);
        if ($before !== $after) {
            $this->tell($account, 'updated', "configuration.{$name}", ['before' => $before === [] ? (object) [] : ['configuration' => [$name => $before]], 'after' => ['configuration' => [$name => $after]]], isAsked: $isAsked);
        }
    }

    /**
     * @param  array<string, mixed>|null  $changes
     * @param  array<string, mixed>  $data
     */
    private function tell(Record $account, string $what, string $part, ?array $changes = null, array $data = [], bool $isAsked = true): void
    {
        $this->thinEvents->record(self::KIND.($part === '' ? '' : "[{$part}]").".{$what}", [
            'id' => $account->id, 'type' => self::KIND, 'url' => self::PATH."/{$account->id}".($part === '' ? '' : "?include={$part}"),
        ], $account->account, $data, $changes, $isAsked);
    }

    /**
     * Each capability by its path.
     *
     * @param  array<array-key, mixed>  $capabilities
     * @return array<string, array<array-key, mixed>>
     */
    private static function flat(array $capabilities, string $parent = ''): array
    {
        $flat = [];
        foreach ($capabilities as $name => $value) {
            if (is_array($value)) {
                $flat += isset($value['status']) ? ["{$parent}{$name}" => $value] : self::flat($value, "{$parent}{$name}.");
            }
        }

        return $flat;
    }

    /**
     * @param  array<array-key, mixed>  $before
     * @param  array<array-key, mixed>  $after
     * @return array{before: array<array-key, mixed>, after: array<array-key, mixed>}|null
     */
    private static function difference(array $before, array $after): ?array
    {
        $names = array_filter(array_keys($after), fn (int|string $name): bool => json_encode($before[$name] ?? null) !== json_encode($after[$name]));

        return $names === [] ? null : ['before' => array_intersect_key($before, array_flip($names)), 'after' => array_intersect_key($after, array_flip($names))];
    }

    /** @return array<string, mixed> */
    private function everything(Record $account): array
    {
        return $this->shown($account, ['include' => [...array_map(fn (string $name): string => "configuration.{$name}", self::CONFIGURATIONS), ...self::SECTIONS]], $this->events->version());
    }

    /** @return array<array-key, mixed> */
    private function plain(Record $account): array
    {
        return $this->mainOf($this->everything($account));
    }

    /**
     * What an event about the account itself shows of it.
     *
     * @param  array<string, mixed>  $all
     * @return array<array-key, mixed>
     */
    private function mainOf(array $all): array
    {
        return array_diff_key($all, array_flip(['object', 'livemode', 'configuration', 'rejection', ...self::SECTIONS]));
    }

    /**
     * Most of it is only there when "include" asks for it.
     *
     * @link https://docs.stripe.com/api-v2-overview#include-response-values
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private function shown(Record $account, array $given, ApiVersion $version, bool $isEnding = false): array
    {
        if ($account->is('closed') && ! $isEnding) {
            // Checked in Stripe test mode on 2026-12-30. The answer to the request that closes an account still shows them.
            return (new Record(self::KIND, $account->id, null, ['metadata' => null] + array_intersect_key($account->values, ['applied_configurations' => 1, 'closed' => 1, 'created' => 1])))->toArray($version);
        }
        $include = Tree::map($given, 'include');
        $known = $this->library->onAnyAccount('account', $account->id);
        $configuration = [];
        foreach (self::CONFIGURATIONS as $name) {
            if (in_array("configuration.{$name}", $include, true) && Tree::get($account->values, "configuration.{$name}.applied") !== null) {
                $configuration[$name] = $this->configuration($account, $name, $known);
            }
        }
        $values = $account->values;
        $parts = [
            'configuration' => array_filter($include, fn (mixed $name): bool => is_string($name) && str_starts_with($name, 'configuration.')) === [] ? null : $configuration + ['customer' => null, 'merchant' => null, 'recipient' => null],
            'defaults' => $this->defaults($values, $known),
            'future_requirements' => ['alternatives' => [], 'entries' => [], 'minimum_transition_date' => null, 'summary' => null],
            'identity' => $this->identity($account, $known, $version),
            'requirements' => $this->requirements($account, $known),
        ];
        foreach (self::SECTIONS as $section) {
            $parts[$section] = in_array($section, $include, true) ? $parts[$section] : null;
        }
        $shown = new Record(self::KIND, $account->id, null, ['rejection' => $account->values['rejection'] ?? null] + $parts + array_diff_key($values, [SharedAccounts::FROM_V1 => 1, 'wanted' => 1, 'is_checked' => 1, 'asked_prefix' => 1, 'asked_sequence' => 1]));

        return $shown->toArray($version);
    }

    /** @return array<string, mixed> */
    private function configuration(Record $account, string $name, ?Record $known): array
    {
        $own = Tree::map($account->values, "configuration.{$name}");
        if (($own['applied'] ?? null) !== true) {
            return ['applied' => false, 'capabilities' => null];
        }
        $own = $name === 'merchant' ? JapanesePayments::shown($own) : $own;
        $capabilities = [];
        $wanted = Tree::words($account->values, "wanted.{$name}");
        // Stripe adds payouts to an account that has money.
        if ($name === 'recipient' && PayoutCapabilities::isWanted($account)) {
            foreach ($wanted as $capability) {
                $capabilities = Tree::set($capabilities, $capability, $this->payouts->status($account, $capability));
            }
            $wanted = [];
        }
        if ($name === 'customer' && in_array('automatic_indirect_tax', $wanted, true) && $this->customers !== null) {
            $capabilities['automatic_indirect_tax'] = $this->customers->status($account);
        }
        foreach ($wanted === [] || $name === 'customer' ? [] : [...$wanted, 'stripe_balance.payouts'] as $capability) {
            $capabilities = Tree::set($capabilities, $capability, $this->status($known, $capability === 'stripe_balance.payouts' ? 'payouts_enabled' : 'charges_enabled'));
        }

        return Library::named(['applied' => true, 'capabilities' => $capabilities === [] ? null : $capabilities] + Tree::merge(match ($name) {
            'merchant' => [
                'branding' => ['icon' => null],
                'card_payments' => ['decline_on' => ['avs_failure' => false, 'cvc_failure' => false]],
                'script_statement_descriptor' => ['kana' => ['descriptor' => null], 'kanji' => ['descriptor' => null]],
                'sepa_debit_payments' => ['creditor_id' => null],
                'statement_descriptor' => ['descriptor' => null],
                'support' => ['address' => ['city' => null]],
            ],
            'customer' => Tree::merge(['automatic_indirect_tax' => ['exempt' => 'none'], 'billing' => ['invoice' => ['custom_fields' => []]]], $this->customers?->shown($account) ?? []),
            default => [],
        }, $own));
    }

    /** @return array{status: string, status_details: list<array{code: string, resolution: string}>} */
    private function status(?Record $known, string $isEnabled): array
    {
        $needs = $known?->map('requirements')['currently_due'] ?? [];
        $rejection = $known?->text('is_rejected');

        return match (true) {
            $known === null || $known->is($isEnabled) => ['status' => 'active', 'status_details' => []],
            $rejection !== null => ['status' => 'rejected', 'status_details' => [[
                'code' => 'rejected_'.substr($rejection, strlen('rejected.')), 'resolution' => 'no_resolution',
            ]]],
            $needs !== [] => ['status' => 'restricted', 'status_details' => [['code' => 'requirements_past_due', 'resolution' => 'provide_info']]],
            default => ['status' => 'pending', 'status_details' => [['code' => 'requirements_pending_verification', 'resolution' => 'no_resolution']]],
        };
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    private function defaults(array $values, ?Record $known): array
    {
        $own = Tree::map($values, 'defaults');

        return Library::named(['responsibilities' => [
            'application_controller' => 'self', ...Tree::map($own, 'responsibilities'), 'requirements_collector' => self::collector($values),
        ]] + Tree::merge(['currency' => $known?->text('default_currency'), 'locales' => [], 'profile' => ['business_url' => null]], $own));
    }

    /** @return array<string, mixed> */
    private function identity(Record $account, ?Record $known, ApiVersion $version): array
    {
        $identity = Tree::merge(['attestations' => [
            'persons_provided' => ['directors' => false, 'executives' => false, 'owners' => false], 'terms_of_service' => ['account' => null],
        ]], Tree::map($account->values, 'identity'));
        $identity['entity_type'] ??= $known?->is('is_ready') === true ? $known->text('business_type') : null;
        if (is_array($identity['business_details'] ?? null)) {
            $identity['business_details'] += ['additional_addresses' => [], 'id_numbers' => []];
        }
        $identity['individual'] = $identity['entity_type'] === 'individual' && ($person = $this->persons->representative($account)) !== null
            ? array_diff_key($person->toArray($version), ['livemode' => 1])
            : null;

        return Library::named($identity);
    }

    /** @return array<string, mixed> */
    private function requirements(Record $account, ?Record $known): array
    {
        $entries = $this->payouts->requirements($account);
        $deadline = ['status' => 'past_due'];
        foreach (array_filter(is_array($due = $known?->map('requirements')['currently_due'] ?? null) ? $due : [], is_string(...)) as $name) {
            $restricted = [];
            foreach (['merchant', 'recipient'] as $configuration) {
                $wanted = Tree::map($account->values, "wanted.{$configuration}");
                foreach ($wanted === [] ? [] : [...($name === 'external_account' ? [] : $wanted), 'stripe_balance.payouts'] as $capability) {
                    $restricted[] = ['capability' => $capability, 'configuration' => $configuration, 'deadline' => $deadline];
                }
            }
            $entries[] = [
                'awaiting_action_from' => 'user', 'description' => AccountNeeds::belowV2($name), 'errors' => [], 'impact' => ['restricts_capabilities' => $restricted],
                'minimum_deadline' => $deadline, 'reference' => null, 'requested_reasons' => [['code' => 'routine_onboarding']],
            ];
        }

        $needed = $this->customers?->needed($account);
        if ($needed !== null) {
            $entries[] = [
                'awaiting_action_from' => 'user', 'description' => $needed, 'errors' => [],
                'impact' => ['restricts_capabilities' => [['capability' => 'automatic_indirect_tax', 'configuration' => 'customer', 'deadline' => $deadline]]],
                'minimum_deadline' => $deadline, 'reference' => null, 'requested_reasons' => [['code' => 'routine_onboarding']],
            ];
        }

        return ['alternatives' => [], 'entries' => $entries, 'summary' => $entries === [] ? null : ['minimum_deadline' => ['status' => 'past_due', 'time' => null]]];
    }
}
