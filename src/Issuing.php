<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Cards that an application gives to people: the people, the cards, their designs, their delivery and their use in a digital wallet.
 *
 * Compared with an account in the US on 2026-12-31, whose cards spend a financial account. Cards that spend the Issuing balance, tokens of wallets
 * and offline PINs follow Stripe's documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/issuing
 */
final readonly class Issuing implements Deadlines, Endpoints
{
    public const CARD = 'issuing.card';

    private const HOLDER = 'issuing.cardholder';

    private const NEEDED = ['individual.card_issuing.user_terms_acceptance.ip', 'individual.card_issuing.user_terms_acceptance.date', 'individual.first_name', 'individual.last_name'];

    /** How many seconds Stripe took to review a new cardholder in test mode on 2026-12-31, about. */
    private const REVIEWS_FOR = 4;

    private const LISTS = [
        'allowed_card_presences', 'allowed_categories', 'allowed_merchant_countries', 'blocked_card_presences', 'blocked_categories', 'blocked_merchant_countries',
    ];

    private const DESIGN = 'issuing.personalization_design';

    private const BUNDLE = 'issuing.physical_bundle';

    /** The standard cards in the US. Stripe has other IDs for them. Checked in Stripe test mode on 2026-12-31. */
    private const BUNDLES = ['ics_standard_black' => 'US Visa Credit Black Celtic', 'ics_standard_white' => 'US Visa Credit White Celtic'];

    private const TOKEN = 'issuing.token';

    private const PATH = '/v1/issuing';

    private const HELPERS = '/v1/test_helpers/issuing';

    /** A card without limits of its own gets this one. @link https://docs.stripe.com/issuing/controls/spending-controls#spending-limits */
    private const DAILY_LIMIT = 50000;

    /** The next state of a delivery, and those that it can come from. Checked in Stripe test mode on 2026-12-31. */
    private const DELIVERY = [
        'submit' => ['submitted', ['pending']],
        'ship' => ['shipped', ['pending', 'submitted']],
        'deliver' => ['delivered', ['shipped']],
        'return' => ['returned', ['shipped']],
        'fail' => ['failure', ['pending', 'submitted', 'shipped']],
    ];

    /** Who brings a card, and the days that it takes. Checked in Stripe test mode on 2026-12-31. */
    private const SERVICES = ['standard' => ['usps', 14], 'express' => ['fedex', 8], 'priority' => ['fedex', 6]];

    /** The names of the test helpers for a design, and the status after each. */
    private const REVIEWS = ['activate' => 'active', 'deactivate' => 'inactive', 'reject' => 'rejected'];

    /** Those that a design can come from. Checked in Stripe test mode on 2026-12-31. */
    private const REVIEWED = ['activate' => ['review', 'inactive'], 'deactivate' => ['review', 'active'], 'reject' => ['review']];

    private Resource $holders;

    private Resource $cards;

    private Resource $designs;

    public function __construct(private Library $library, private Events $events, private IssuingRules $rules)
    {
        $path = self::PATH;
        $this->holders = new Resource(
            $library, $events, self::HOLDER, "{$path}/cardholders", 'ich', 'cardholder',
            create: $this->holder(...), update: $this->changeHolder(...), announced: ['created', 'updated'], eventName: 'issuing_cardholder', called: 'issuing cardholder',
            filters: ['email' => 'email', 'phone_number' => 'phone_number', 'status' => 'status', 'type' => 'type'],
        );
        $this->cards = new Resource(
            $library, $events, self::CARD, "{$path}/cards", 'ic', 'card',
            create: $this->card(...), update: $this->changeCard(...), announced: ['created', 'updated'], eventName: 'issuing_card', called: 'issuing card', handled: ['pin', 'second_line'],
            filters: ['cardholder' => '', 'exp_month' => 'exp_month', 'exp_year' => 'exp_year', 'last4' => 'last4', 'personalization_design' => 'personalization_design', 'status' => 'status', 'type' => 'type'],
            isListed: self::isListed(...),
        );
        $this->designs = new Resource(
            $library, $events, self::DESIGN, "{$path}/personalization_designs", 'ipcd', 'personalization_design',
            create: $this->design(...), update: $this->changeDesign(...), announced: ['updated'], eventName: 'issuing_personalization_design', called: 'personalization design',
            handled: ['transfer_lookup_key'], filters: ['preferences' => 'preferences', 'status' => 'status', 'lookup_keys' => ''], isListed: self::isListedDesign(...),
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [
            ...$this->holders->routes(),
            ...$this->cards->routes(),
            ...$this->designs->routes(),
            'POST '.self::PATH.'/personalization_designs/{id}' => $this->updateDesign(...),
            'GET '.self::PATH.'/physical_bundles' => function (RecordedRequest $request, ApiVersion $version): Response {
                $this->bundles($request->account());

                return (new Lists($this->library))->list($request, $version, 'GET '.self::PATH.'/physical_bundles', self::BUNDLE, ['status' => 'status', 'type' => 'type']);
            },
            'GET '.self::PATH.'/physical_bundles/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/physical_bundles/{id}');

                return new Response(200, $this->bundle($id, $request->account())->toArray($version));
            },
            'GET '.self::PATH.'/tokens' => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH.'/tokens', self::TOKEN, ['card' => 'card', 'status' => 'status']),
            'GET '.self::PATH.'/tokens/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/tokens/{id}');

                return new Response(200, $this->token($id, $request->account())->toArray($version));
            },
            'POST '.self::PATH.'/tokens/{id}' => $this->changeToken(...),
        ];
        foreach (array_keys(self::DELIVERY) as $step) {
            $routes["POST {$this->helper("cards/{id}/shipping/{$step}")}"] = fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->deliver($request, $version, $id, $step);
        }
        foreach (array_keys(self::REVIEWS) as $step) {
            $routes["POST {$this->helper("personalization_designs/{id}/{$step}")}"] = fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->review($request, $version, $id, $step);
        }

        return $routes;
    }

    private function helper(string $path): string
    {
        return self::HELPERS."/{$path}";
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::CARD, $id);
    }

    /** The person adds the card to a wallet, for which the card network makes a number of its own. @link https://docs.stripe.com/issuing/controls/token-management */
    public function addToWallet(Record $card, string $wallet): WebhookEvent
    {
        $token = $this->library->add(new Record(self::TOKEN, Id::make('intok'), $card->account, [
            'card' => $card->id,
            'last4' => self::digits(4),
            'network' => 'visa',
            'network_data' => ['type' => 'visa', 'visa' => ['card_reference_id' => null, 'token_reference_id' => self::digits(16), 'token_requestor_id' => self::digits(11)]],
            'network_updated_at' => Clock::now(),
            'status' => 'active',
            'wallet_provider' => $wallet,
        ]));
        $this->events->afterwards(function () use ($token): void {
            $this->events->record('issuing_token.created', $token);
        });

        return $this->events->last('issuing_token.created');
    }

    /**
     * @link https://docs.stripe.com/api/issuing/cardholders/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function holder(array $given): array
    {
        $name = $given['name'] ?? '';
        if (is_string($name) && strlen($name) > 24) {
            throw StripeError::refusedValue('The name of a cardholder has at most 24 characters.', 'name');
        }

        return [
            'preferred_locales' => [],
            ...$this->checkHolder($given),
            'requirements' => $this->rules->checksCardholders ? ['disabled_reason' => 'under_review', 'past_due' => $this->missing($given)] : self::requirements([]),
            'spending_controls' => self::controls(self::given($given, 'spending_controls'), array_fill_keys(self::LISTS, []), []),
            '_isNew' => $this->rules->checksCardholders,
            'status' => $given['status'] ?? 'active',
            'type' => $given['type'] ?? 'individual',
        ];
    }

    /**
     * @link https://docs.stripe.com/api/issuing/cardholders/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function changeHolder(array $given, Record $holder): array
    {
        $values = Input::merge($holder->values, $this->checkHolder($given, $holder));
        $needed = $holder->map('requirements')['past_due'] ?? [];
        $missing = array_values(array_filter(is_array($needed) ? $needed : [], fn (mixed $field): bool => is_string($field) && ! self::isGiven($given, $field)));
        if ($missing !== $needed) {
            $values['requirements'] = self::requirements($missing);
            if ($missing === [] && $holder->is('_isNew')) {
                $values['requirements']['disabled_reason'] = 'under_review';
            }
        }

        return [...$values, 'spending_controls' => self::controls(self::given($given, 'spending_controls'), $holder->map('spending_controls'), [])];
    }

    /**
     * @param  list<string>  $missing
     * @return array{disabled_reason: string|null, past_due: list<string>}
     */
    private static function requirements(array $missing): array
    {
        return ['disabled_reason' => $missing === [] ? null : 'requirements.past_due', 'past_due' => $missing];
    }

    /**
     * What Stripe still needs before it activates cards of a person.
     *
     * @link https://docs.stripe.com/issuing/cards/virtual/issue-cards#individual-type-cardholder-requirements
     *
     * @param  array<string, mixed>  $given
     * @return list<string>
     */
    private function missing(array $given): array
    {
        return ($given['type'] ?? 'individual') === 'individual' ? array_values(array_filter(self::NEEDED, fn (string $field): bool => ! self::isGiven($given, $field))) : [];
    }

    /** Whether Stripe has not looked at the cardholder for the first time yet. */
    public static function isNew(Record $holder): bool
    {
        return $holder->is('_isNew');
    }

    /** Stripe looks at each new cardholder. */
    public function deadlines(): array
    {
        $deadlines = [];
        foreach ($this->library->everywhere(self::HOLDER) as $holder) {
            if ($holder->is('_isNew')) {
                $deadlines[] = [$holder->created + self::REVIEWS_FOR, function () use ($holder): void {
                    $before = clone $holder;
                    $missing = $holder->map('requirements')['past_due'] ?? [];
                    $holder->values['_isNew'] = false;
                    $holder->values['requirements'] = self::requirements(array_values(array_filter(is_array($missing) ? $missing : [], is_string(...))));
                    if ($holder->values['requirements'] !== $before->values['requirements']) {
                        $this->events->afterwards(fn () => $this->events->changed('issuing_cardholder.updated', $before, $holder));
                    }
                }];
            }
        }

        return $deadlines;
    }

    /** "Past-due requirements block card activation." @link https://docs.stripe.com/issuing/cards/physical/issue-cards#activate-the-card */
    private function ensureComplete(mixed $holder): void
    {
        $missing = $holder instanceof Record ? $holder->map('requirements')['past_due'] ?? [] : [];
        if ($holder instanceof Record && is_array($missing) && $missing !== []) {
            throw StripeError::rule("The cards of {$holder->id} cannot be active yet, because Stripe still needs: ".implode(', ', array_filter($missing, is_string(...))).'.', 'status');
        }
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @param  string  $field  Such as individual.dob.day.
     */
    private static function isGiven(array $given, string $field): bool
    {
        if (str_contains($field, 'user_terms_acceptance')) { // Stripe is content with either of the two.
            $field = 'individual.card_issuing.user_terms_acceptance';
        }
        $value = $given;
        foreach (explode('.', $field === 'individual.verification.document' ? "{$field}.front" : $field) as $part) {
            $value = is_array($value) ? $value[$part] ?? null : null;
        }

        return $value !== null;
    }

    public function holderNamed(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::HOLDER, $id);
    }

    /** @param  list<string>  $fields */
    public function require(Record $holder, ?string $reason, array $fields): WebhookEvent
    {
        $before = clone $holder;
        $holder->values['requirements'] = ['disabled_reason' => $reason, 'past_due' => $fields];
        $holder->values['_isNew'] = false;
        $this->events->afterwards(fn () => $this->events->changed('issuing_cardholder.updated', $before, $holder));

        return $this->events->last('issuing_cardholder.updated');
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function checkHolder(array $given, ?Record $holder = null): array
    {
        $email = $given['email'] ?? null;
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw StripeError::invalidEmail($email, 'email');
        }
        $name = $given['name'] ?? null;
        if (is_string($name) && preg_match('/\d/', $name) === 1) {
            throw StripeError::rule("The 'name' field must not contain special characters or numbers.", 'name');
        }
        $phone = $given['phone_number'] ?? null;
        if (is_string($phone) && $phone !== '' && strlen((string) preg_replace('/\D/', '', $phone)) < 8) {
            throw StripeError::rule("\"{$phone}\" is an invalid phone number. Enter a complete phone number.", 'phone_number');
        }
        $type = $given['type'] ?? $holder?->text('type') ?? 'individual';
        if ($type === 'individual' && isset($given['company'])) {
            throw StripeError::rule('Cardholder of type `individual` can only accept additional information of type `individual`.');
        }
        if ($type === 'company' && isset($given['individual'])) {
            throw StripeError::rule('Cardholder of type `company` can only accept additional information of type `company`.');
        }
        $address = self::given(self::given($given, 'billing'), 'address');
        if ($address !== []) {
            $given['billing'] = ['address' => [...array_fill_keys(['line2', 'state'], null), ...self::address($address)]];
        }
        if (is_array($given['individual'] ?? null)) {
            $given['individual'] = $this->person($given['individual'], $holder?->map('individual') ?? []);
        }
        if (is_array($given['company'] ?? null)) { // Stripe never shows the number itself.
            $given['company'] = ['tax_id_provided' => isset($given['company']['tax_id'])];
        }

        return $given;
    }

    /**
     * @param  array<array-key, mixed>  $address
     * @return array<array-key, mixed>
     */
    private static function address(array $address): array
    {
        $country = $address['country'] ?? null;
        if (is_string($country) && ! Countries::has($country)) {
            throw StripeError::refusedCountry($country, 'billing[address][country]');
        }
        if ($country === 'US') { // Stripe answers with the code.
            $address['state'] = Tax::stateCode(is_string($address['state'] ?? null) ? $address['state'] : '') ?? throw StripeError::rule('Invalid US state or province', 'billing[address]');
        }

        return $address;
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @param  array<array-key, mixed>  $before
     * @return array<array-key, mixed>
     */
    private function person(array $given, array $before): array
    {
        if (is_array($birth = $given['dob'] ?? null)) {
            [$day, $month, $year] = array_map(fn (string $part): int => is_int($birth[$part] ?? null) ? $birth[$part] : 0, ['day', 'month', 'year']);
            if (! checkdate($month, $day, $year)) {
                throw StripeError::rule('Not a valid day', 'individual[dob][day]');
            }
            if (sprintf('%04d-%02d-%02d', $year, $month, $day) > gmdate('Y-m-d', (int) strtotime('-13 years', Clock::now()))) {
                throw StripeError::rule('Must be at least 13 years of age to use Stripe', 'year');
            }
        }
        $terms = self::given(self::given($given, 'card_issuing'), 'user_terms_acceptance');
        $files = self::given(self::given($given, 'verification'), 'document');
        foreach ($files as $side => $file) {
            if (is_string($file) && $this->library->onAnyAccount('file', $file) === null) {
                throw StripeError::noSuch(400, 'file upload', $file, "individual[verification][document][{$side}]");
            }
        }
        if ($terms !== []) {
            $given['card_issuing'] = ['user_terms_acceptance' => [...array_fill_keys(['date', 'ip', 'user_agent'], null), ...$terms]];
        }
        if ($files !== []) {
            $given['verification'] = ['document' => [...array_fill_keys(['back', 'front'], null), ...$files]];
        }

        return [
            'card_issuing' => ['user_terms_acceptance' => null], 'dob' => null, 'first_name' => null, 'last_name' => null,
            'verification' => ['document' => ['back' => null, 'front' => null]], ...$before, ...$given,
        ];
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private static function given(array $given, string $name): array
    {
        return is_array($given[$name] ?? null) ? $given[$name] : [];
    }

    /**
     * @link https://docs.stripe.com/api/issuing/cards/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function card(array $given, RecordedRequest $request, ApiVersion $version): array
    {
        if (isset($given['financial_account'])) {
            $this->ensureSpendable($given['financial_account'], $request->account());
        }
        if (isset($given['lifecycle_controls']) && $given['type'] !== 'virtual') {
            throw StripeError::rule('payment_count lifecycle control cannot be set for a physical card.');
        }
        $currency = is_string($given['currency']) ? strtolower($given['currency']) : '';
        if ($this->spendsFinancialAccounts($request->account())) { // Checked in Stripe test mode on 2026-12-31.
            if ($currency !== 'usd') {
                throw StripeError::rule('The currency of a card for a financial account can only be usd.', 'currency');
            }
            $given['financial_account'] ??= throw StripeError::rule('The financial account id must be specified.', 'financial_account', 'parameter_missing');
        }
        foreach (['exp_month' => 'exp_year', 'exp_year' => 'exp_month'] as $one => $other) {
            if (isset($given[$one]) && ! isset($given[$other])) {
                throw StripeError::rule("Must provide {$other} if you provide {$one}.");
            }
        }
        $replaced = $this->replaced($given, $request->account());
        $holder = isset($given['cardholder']) || $replaced === null
            ? $this->library->record(self::HOLDER, $id = is_string($given['cardholder'] ?? null) ? $given['cardholder'] : throw StripeError::missingParameter('cardholder'), $request->account()) ?? throw StripeError::noSuch(400, 'issuing cardholder', $id, 'cardholder')
            : $replaced->values['cardholder'];
        if (($given['status'] ?? null) === 'active') {
            $this->ensureComplete($holder);
        }
        $isPhysical = $given['type'] === 'physical';
        $given['personalization_design'] = $this->designOf($given, $isPhysical, $request->account());
        $isSameNumber = $replaced !== null && in_array($given['replacement_reason'] ?? null, ['damaged', 'expired'], true);
        $number = $isSameNumber ? $replaced->text('number') ?? $replaced->text('_number') ?? self::number() : self::number();
        $values = [
            ...$given,
            'brand' => 'Visa',
            'cardholder' => $holder,
            'currency' => $currency,
            'exp_month' => $given['exp_month'] ?? (int) date('n', Clock::now()),
            'exp_year' => $given['exp_year'] ?? (int) date('Y', Clock::now()) + 3,
            'last4' => substr($number, -4),
            'shipping' => $this->shipping($given['shipping'] ?? null, $isPhysical, $currency, $version),
            'spending_controls' => self::controls(is_array($given['spending_controls'] ?? null) ? $given['spending_controls'] : [], [], [['amount' => self::DAILY_LIMIT, 'categories' => [], 'interval' => 'daily']], $currency),
            'status' => $given['status'] ?? 'inactive',
            'wallets' => self::wallets($holder),
            // Stripe only shows the number and the CVC of a virtual card.
            ...($isPhysical ? ['_number' => $number] : ['number' => $number, 'cvc' => self::digits(3)]),
        ];
        unset($values['pin']);
        $values['id'] = $id = Id::make('ic');
        if ($replaced !== null) {
            $before = clone $replaced;
            $replaced->values['replaced_by'] = $id;
            if ($values['status'] === 'active' && $replaced->text('status') !== 'canceled') {
                $this->cancelReplaced($replaced, $before);
            } else {
                $this->events->changed('issuing_card.updated', $before, $replaced);
            }
        }

        return $values;
    }

    /**
     * @link https://docs.stripe.com/api/issuing/cards/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function changeCard(array $given, Record $card, RecordedRequest $request, ApiVersion $version): array
    {
        $status = $given['status'] ?? null;
        if ($card->text('status') === 'canceled' && $status !== null) {
            throw StripeError::rule("Cards with status 'canceled' cannot be updated.", 'status');
        }
        if (isset($given['cancellation_reason']) && ($status ?? $card->text('status')) !== 'canceled') {
            throw StripeError::rule('The `status` of this card must be `canceled` if `cancellation_reason` is provided.');
        }
        if (isset($given['financial_account'])) {
            if ($card->text('financial_account') === null) {
                throw StripeError::rule('This card spends the Issuing balance, so it cannot move to a financial account.', 'financial_account');
            }
            $this->ensureSpendable($given['financial_account'], $request->account());
        }
        if (isset($given['personalization_design'])) {
            $given['personalization_design'] = $this->designOf($given, $card->text('type') === 'physical', $request->account());
        }
        if (isset($given['shipping'])) {
            if ($card->text('type') !== 'physical') {
                $this->shipping($given['shipping'], false, (string) $card->text('currency'), $version);
            }
            if (($card->map('shipping')['status'] ?? null) !== 'pending') {
                throw StripeError::rule('The card is no longer pending shipment. You can only update card shipments with `pending` status.');
            }
            $given['shipping'] = $this->shipping($given['shipping'], true, (string) $card->text('currency'), $version);
        }
        $replaced = $status === 'active' ? $this->library->record(self::CARD, $card->text('replacement_for') ?? '', $card->account) : null;
        if ($replaced !== null) {
            $this->cancelReplaced($replaced, clone $replaced);
        }
        if ($status === 'active' && $card->text('status') === 'inactive') {
            $this->ensureComplete($card->values['cardholder']);
        }
        $values = Input::merge($card->values, array_diff_key($given, ['pin' => 1]));
        if ($status === 'active') {
            $values['_wrongOnlinePins'] = 0;
        }
        if (isset($given['pin'])) {
            $values['_wrongOfflinePins'] = 0;
        }

        return [
            ...$values,
            'spending_controls' => self::controls(is_array($given['spending_controls'] ?? null) ? $given['spending_controls'] : [], $card->map('spending_controls'), [], $card->text('currency')),
        ];
    }

    /** Whether the cards of an account spend one of its financial accounts, so that a new card has to name it. */
    private function spendsFinancialAccounts(?string $account): bool
    {
        foreach ($this->library->records(Treasury::ACCOUNT, $account) as $one) {
            if ($one->text('status') === 'open' && ($one->map('_features')['card_issuing'] ?? null) === 'active') {
                return true;
            }
        }

        return false;
    }

    /** @link https://docs.stripe.com/treasury/connect/legacy/v1/account-management/issuing-cards */
    private function ensureSpendable(mixed $id, ?string $account): void
    {
        $id = is_string($id) ? $id : '';
        $from = $this->library->record(Treasury::ACCOUNT, $id, $account) ?? throw StripeError::noSuch(400, 'financial_account', $id, 'financial_account');
        if ($from->text('status') !== 'open' || ($from->map('_features')['card_issuing'] ?? null) !== 'active') {
            throw StripeError::rule("The financial account {$id} has to be open and needs the feature card_issuing for this.", 'financial_account');
        }
    }

    /** @link https://docs.stripe.com/issuing/cards/replacements */
    private function cancelReplaced(Record $card, Record $before): void
    {
        if ($card->text('status') === 'canceled') {
            return;
        }
        $card->values['status'] = 'canceled';
        $this->events->changed('issuing_card.updated', $before, $card);
    }

    /** @param  array<string, mixed>  $given */
    private function replaced(array $given, ?string $account): ?Record
    {
        $id = $given['replacement_for'] ?? null;
        $reason = $given['replacement_reason'] ?? null;
        if (! is_string($id)) {
            return $reason === null ? null : throw StripeError::missingParameter('replacement_for');
        }
        $card = $this->library->record(self::CARD, $id, $account) ?? throw StripeError::noSuch(400, 'issuing card', $id, 'replacement_for');
        if ($reason === null) {
            throw StripeError::missingParameter('replacement_reason');
        }
        if ($card->text('replaced_by') !== null) {
            throw StripeError::rule("This card ({$id}) cannot be replaced because it has already been replaced by another card ({$card->text('replaced_by')}).");
        }
        if ($reason === 'damaged' && $card->text('type') === 'virtual') {
            throw StripeError::rule('Cards with a `type` of `virtual` cannot be replaced with reason `damaged`.');
        }
        if (in_array($reason, ['lost', 'stolen'], true) && $card->text('cancellation_reason') !== $reason) {
            throw StripeError::rule("Before creating this card with a `replacement_reason` of `{$reason}`, the card it is replacing ({$id}) must have a `cancellation_reason` of `{$reason}`.");
        }

        return $card;
    }

    /** @param  array<string, mixed>  $given */
    private function designOf(array $given, bool $isPhysical, ?string $account): ?string
    {
        $id = $given['personalization_design'] ?? null;
        if (! is_string($id)) {
            $design = null;
            foreach ($isPhysical ? $this->library->records(self::DESIGN, $account) : [] as $one) {
                $preferences = $one->map('preferences');
                $isUsable = in_array($one->text('status'), ['active', 'review'], true);
                if ($isUsable && ($preferences['is_default'] ?? false) === true) {
                    return $one->id;
                }
                $design = $isUsable && ($preferences['is_platform_default'] ?? false) === true ? $one : $design;
            }

            return $isPhysical ? ($design ?? $this->plainDesign($account))->id : null;
        }
        $design = $this->library->record(self::DESIGN, $id, $account) ?? throw StripeError::noSuch(404, 'issuing personalization design', $id, 'personalization_design');
        if (! in_array($design->text('status'), ['active', 'review'], true)) {
            throw StripeError::rule("Personalization design `{$id}` is {$design->text('status')}. Only active or in review personalization designs can be used to create cards.");
        }

        return $id;
    }

    /** The design that Stripe makes for an account by itself, for cards that name none. Checked in Stripe test mode on 2026-12-31. */
    private function plainDesign(?string $account): Record
    {
        $this->bundles($account);

        return $this->library->add(new Record(self::DESIGN, Id::make('ipcd'), $account, [
            'card_logo' => null,
            'carrier_text' => null,
            'name' => 'Auto-generated Business Name Card Design',
            'physical_bundle' => 'ics_standard_black',
            'preferences' => ['is_default' => false, 'is_platform_default' => true],
            'rejection_reasons' => ['card_logo' => [], 'carrier_text' => []],
            'status' => 'active',
        ]));
    }

    /** @return array<array-key, mixed>|null */
    private function shipping(mixed $given, bool $isPhysical, string $currency, ApiVersion $version): ?array
    {
        if (! is_array($given)) {
            return $isPhysical ? throw StripeError::missingParameter('shipping') : null;
        }
        $country = self::given($given, 'address')['country'] ?? null;
        if (is_string($country)) {
            OtherValueRules::ensureCountry($country, 'shipping[address][country]');
        }
        if ($country === 'US' && Tax::stateCode(is_string($state = self::given($given, 'address')['state'] ?? null) ? $state : '') === null) {
            throw StripeError::rule('Invalid US state or province', 'shipping[address]');
        }
        if (! $isPhysical) {
            throw StripeError::rule('You cannot specify the shipping parameter when creating virtual cards.', 'shipping');
        }

        $service = is_string($given['service'] ?? null) ? $given['service'] : 'standard';
        [$carrier, $days] = self::SERVICES[$service] ?? self::SERVICES['standard'];
        $address = self::given($given, 'address');
        if ($service === 'standard' && ($address['country'] ?? 'US') !== 'US' && $currency === 'usd') {
            throw StripeError::rule('International shipments must be sent with a shipping service level of `priority` or `express`.', 'shipping');
        }
        if ($service === 'standard' && ($given['require_signature'] ?? false) === true) {
            throw StripeError::rule("Signature requirement is not supported for 'standard'. Please use \"express\" or \"priority\" if you want signature upon delivery.");
        }
        if ($service === 'standard' && ($given['type'] ?? null) === 'bulk') {
            $carrier = 'fedex'; // Checked in Stripe test mode on 2027-01-01.
        }
        $mode = self::given($given, 'address_validation')['mode'] ?? ($version->isBefore(ApiVersion::September2024) ? 'normalization_only' : 'validation_and_normalization'); // Checked in Stripe test mode on 2026-12-31.

        return [
            'require_signature' => false,
            ...$given,
            'address_validation' => [
                'mode' => $mode,
                'normalized_address' => $mode === 'disabled' ? null : array_map(fn (mixed $line): mixed => is_string($line) ? strtoupper($line) : $line, $address + ['line2' => null, 'state' => null]),
                'result' => $mode === 'disabled' ? null : 'likely_deliverable',
            ],
            'carrier' => $carrier,
            'customs' => ['eori_number' => null, ...self::given($given, 'customs')],
            'eta' => self::endOfDay($days),
            'service' => $service,
            'status' => 'pending',
            'type' => $given['type'] ?? 'individual',
        ];
    }

    /** The end of a day at Stripe, which is in California. */
    private static function endOfDay(int $days): int
    {
        return (new DateTimeImmutable('@'.Clock::now()))->setTimezone(new DateTimeZone('America/Los_Angeles'))->modify("+{$days} days")->setTime(23, 59, 59)->getTimestamp();
    }

    private function deliver(RecordedRequest $request, ApiVersion $version, string $id, string $step): Response
    {
        Input::read($request, $version, 'POST '.$this->helper("cards/{id}/shipping/{$step}"));
        $card = $this->library->record(self::CARD, $id, $request->account()) ?? throw StripeError::noSuch(404, 'issuing card', $id, 'card');
        [$next, $from] = self::DELIVERY[$step];
        $shipping = $card->map('shipping');
        if (! in_array($shipping['status'] ?? null, $from, true)) {
            throw StripeError::rule('The provided shipping status is unavailable to this card. To see which shipping status values are supported, refer to our `api documentation` here: https://stripe.com/docs/api/issuing/cards/object#issuing_card_object-shipping-status.');
        }
        $before = clone $card;
        $card->values['shipping'] = [...$shipping, 'status' => $next] + match ($step) {
            'ship' => ['shipped_at' => Clock::now()],
            'deliver' => ['delivered_at' => Clock::now()],
            default => [],
        };
        $this->events->changed('issuing_card.updated', $before, $card);

        return new Response(200, $card->toArray($version));
    }

    /** @return array<string, mixed> */
    private static function wallets(mixed $holder): array
    {
        $canBeReached = $holder instanceof Record && ($holder->text('email') !== null || $holder->text('phone_number') !== null);
        $wallet = ['eligible' => $canBeReached, 'ineligible_reason' => $canBeReached ? null : 'missing_cardholder_contact'];

        return ['apple_pay' => $wallet, 'google_pay' => $wallet, 'primary_account_identifier' => null];
    }

    /**
     * What a request leaves out stays as it was.
     *
     * @param  array<array-key, mixed>  $given
     * @param  array<array-key, mixed>  $before
     * @param  list<array<string, mixed>>  $limits
     * @return array<array-key, mixed>
     */
    private static function controls(array $given, array $before, array $limits, ?string $currency = null): array
    {
        $values = [...$before, ...$given];
        $values['spending_limits'] ??= $limits;
        $values['spending_limits_currency'] = $currency ?? $values['spending_limits_currency'] ?? null;
        $all = is_array($values['spending_limits']) ? $values['spending_limits'] : [];
        foreach (array_values($all) as $at => $limit) {
            if (is_array($limit) && is_int($limit['amount'] ?? null) && $limit['amount'] < 1) {
                throw StripeError::rule('This value must be greater than or equal to 1.', "spending_controls[spending_limits][{$at}][amount]", 'parameter_invalid_integer');
            }
        }
        if ($all !== []) {
            $values['spending_limits_currency'] ??= 'usd';
        }
        $values['spending_limits'] = array_map(fn (mixed $limit): array => ['categories' => [], ...(is_array($limit) ? $limit : [])], $all);
        foreach (['allowed_merchant_countries', 'blocked_merchant_countries'] as $list) {
            foreach (array_values(self::given($given, $list)) as $at => $country) {
                if (is_string($country) && ! Countries::has(strtoupper($country))) {
                    throw StripeError::refusedCountry($country, "spending_controls[{$list}][{$at}]");
                }
            }
        }
        foreach (['categories', 'merchant_countries', 'card_presences'] as $what) {
            [$allowed, $blocked] = ["authorization_controls[allowed_{$what}]", "authorization_controls[blocked_{$what}]"]; // Stripe uses an old name.
            if (($given["allowed_{$what}"] ?? []) !== [] && ($given["blocked_{$what}"] ?? []) !== []) {
                throw StripeError::rule("You may only specify one of these parameters: {$allowed}, {$blocked}.", $allowed);
            }
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $card
     * @param  array<string, mixed>  $given
     */
    private static function isListed(array $card, array $given): bool
    {
        $holder = $card['cardholder'] ?? null;

        return ! isset($given['cardholder']) || (is_array($holder) ? $holder['id'] ?? null : null) === $given['cardholder'];
    }

    /**
     * @link https://docs.stripe.com/api/issuing/personalization_designs/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function design(array $given, RecordedRequest $request): array
    {
        $values = $this->checkDesign($given, $request->account(), null);

        return [...$values, 'preferences' => $this->preferences($given, $request->account(), ['is_default' => false, 'is_platform_default' => false], 'review'), 'rejection_reasons' => ['card_logo' => [], 'carrier_text' => []], 'status' => 'review'];
    }

    /** Stripe looks again at a design that it rejected, a moment after its picture or text changed. Checked in Stripe test mode on 2026-12-31. */
    private function updateDesign(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $response = $this->designs->routes()['POST '.self::PATH.'/personalization_designs/{id}']($request, $version, $id, '');
        $design = $this->library->record(self::DESIGN, $id, $request->account());
        if ($design?->text('status') === 'rejected' && array_intersect_key($request->params, ['card_logo' => 1, 'carrier_text' => 1, 'physical_bundle' => 1]) !== []) {
            $before = clone $design;
            $design->values['status'] = 'review';
            $this->events->afterwards(fn () => $this->events->changed('issuing_personalization_design.updated', $before, $design));
        }

        return $response;
    }

    /**
     * Only a design that Stripe rejected can get another picture or text, and Stripe looks at it again then. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/issuing/personalization_designs/update
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function changeDesign(array $given, Record $design, RecordedRequest $request): array
    {
        $new = array_intersect_key($given, ['card_logo' => 1, 'carrier_text' => 1, 'physical_bundle' => 1]);
        $given = $this->checkDesign($given, $request->account(), $design);
        if ($new !== [] && $design->text('status') !== 'rejected') {
            throw StripeError::rule("Parameters `physical_bundle`, `card_logo`, and `carrier_text` are only mutable when status='rejected'.");
        }

        return [
            ...Input::merge($design->values, $given),
            'preferences' => $this->preferences($given, $request->account(), $design->map('preferences'), (string) $design->text('status'), $design->id),
            'rejection_reasons' => [...$design->map('rejection_reasons'), ...array_fill_keys(array_keys(array_diff_key($new, ['physical_bundle' => 1])), [])],
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function checkDesign(array $given, ?string $account, ?Record $design): array
    {
        if (is_string($given['physical_bundle'] ?? null)) {
            $this->bundle($given['physical_bundle'], $account);
        }
        if (is_string($given['card_logo'] ?? null) && $this->library->record('file', $given['card_logo'], $account) === null) {
            throw StripeError::noSuch(400, 'file_upload', $given['card_logo'], 'card_logo');
        }
        $bundle = $this->bundle((string) (is_string($given['physical_bundle'] ?? null) ? $given['physical_bundle'] : $design?->text('physical_bundle')), $account);
        foreach (['card_logo', 'carrier_text'] as $part) {
            $isMissing = array_key_exists($part, $given) ? in_array($given[$part], [null, '', []], true) : $design === null;
            if ($isMissing && ($bundle->map('features')[$part] ?? null) === 'required') {
                throw StripeError::rule("`{$part}` is required because physical bundle `{$bundle->id}` requires ".($part === 'card_logo' ? 'card logos' : 'carrier text').'.', code: 'parameter_missing');
            }
        }
        if (is_array($given['carrier_text'] ?? null) && array_filter($given['carrier_text'], is_string(...)) === []) {
            throw StripeError::rule('At least one of `carrier_text.header_title`, `carrier_text.header_body`, `carrier_text.footer_title`, `carrier_text.footer_body` is required.', code: 'parameter_missing');
        }
        foreach (is_string($given['lookup_key'] ?? null) ? $this->library->records(self::DESIGN, $account) : [] as $other) {
            if ($other->id !== $design?->id && $other->text('lookup_key') === $given['lookup_key']) {
                if (($given['transfer_lookup_key'] ?? false) !== true) {
                    throw StripeError::rule("The design '{$other->id}' already uses this lookup_key. Send transfer_lookup_key to move it.", 'lookup_key');
                }
                $other->values['lookup_key'] = null;
            }
        }
        unset($given['transfer_lookup_key']);

        return $given;
    }

    /**
     * Only one design is the default.
     *
     * @param  array<string, mixed>  $given
     * @param  array<array-key, mixed>  $before
     * @return array<array-key, mixed>
     */
    private function preferences(array $given, ?string $account, array $before, string $status, string $id = ''): array
    {
        $isDefault = is_array($given['preferences'] ?? null) ? $given['preferences']['is_default'] ?? null : null;
        if ($isDefault === true) {
            if (! in_array($status, ['active', 'review'], true)) {
                throw StripeError::rule("Personalization design `{$id}` is {$status}. Only active or in review personalization designs can be set as the default.");
            }
            foreach ($this->library->records(self::DESIGN, $account) as $other) {
                $other->values['preferences'] = [...$other->map('preferences'), 'is_default' => false];
            }
        }

        return $isDefault === null ? $before : [...$before, 'is_default' => $isDefault];
    }

    private function review(RecordedRequest $request, ApiVersion $version, string $id, string $step): Response
    {
        $given = Input::read($request, $version, 'POST '.$this->helper("personalization_designs/{id}/{$step}"));
        $design = $this->library->record(self::DESIGN, $id, $request->account()) ?? throw StripeError::noSuch(404, 'personalization design', $id, 'personalization_design');
        if (! in_array($design->text('status'), self::REVIEWED[$step], true)) {
            throw StripeError::rule('The provided status is unavailable to this card design.');
        }
        $status = self::REVIEWS[$step];
        $before = clone $design;
        $design->values['status'] = $status;
        $this->events->changed('issuing_personalization_design.updated', $before, $design);
        $design->values['rejection_reasons'] = ['card_logo' => [], 'carrier_text' => [], ...(is_array($given['rejection_reasons'] ?? null) ? $given['rejection_reasons'] : [])];
        $this->events->record('issuing_personalization_design.'.['active' => 'activated', 'inactive' => 'deactivated', 'rejected' => 'rejected'][$status], $design, ['status' => $before->text('status')]);

        return new Response(200, $design->toArray($version));
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, mixed>  $given
     */
    private static function isListedDesign(array $design, array $given): bool
    {
        $keys = $given['lookup_keys'] ?? null;

        return ! is_array($keys) || in_array($design['lookup_key'] ?? null, $keys, true);
    }

    private function bundle(string $id, ?string $account): Record
    {
        $this->bundles($account);

        return $this->library->record(self::BUNDLE, $id, $account) ?? throw StripeError::noSuch(404, 'issuing physical bundle', $id, 'physical_bundle');
    }

    /** Every account can use the standard cards of Stripe. Custom ones are arranged with Stripe. @link https://docs.stripe.com/issuing/cards/physical */
    private function bundles(?string $account): void
    {
        if ($this->library->records(self::BUNDLE, $account) !== []) {
            return;
        }
        foreach (self::BUNDLES as $id => $name) {
            $this->library->add(new Record(self::BUNDLE, $id, $account, [
                'features' => ['card_logo' => 'required', 'carrier_text' => 'required', 'second_line' => 'optional'],
                'name' => $name,
                'status' => 'active',
                'type' => 'standard',
            ]));
        }
    }

    private function token(string $id, ?string $account): Record
    {
        return $this->library->record(self::TOKEN, $id, $account) ?? throw StripeError::noSuch(404, 'issuing token', $id, 'token');
    }

    /** @link https://docs.stripe.com/api/issuing/tokens/update */
    private function changeToken(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/tokens/{id}');
        $token = $this->token($id, $request->account());
        if ($token->text('status') === 'deleted') {
            throw StripeError::rule('This token was deleted, so its status cannot change any more.', 'status');
        }
        $before = clone $token;
        $token->values = [...$token->values, 'status' => $given['status'], 'network_updated_at' => Clock::now()];
        $this->events->changed('issuing_token.updated', $before, $token);

        return new Response(200, $token->toArray($version));
    }

    private static function digits(int $count): string
    {
        return implode('', array_map(fn (): string => (string) random_int(0, 9), range(1, $count)));
    }

    /** Starts as the numbers of test mode do, and ends in the right check digit. */
    private static function number(): string
    {
        $number = '400000999'.self::digits(6);
        $sum = 0;
        foreach (array_reverse(str_split($number)) as $place => $digit) {
            $sum += $place % 2 === 0 ? array_sum(str_split((string) ((int) $digit * 2))) : (int) $digit;
        }

        return $number.((10 - $sum % 10) % 10);
    }
}
