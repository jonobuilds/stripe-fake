<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Accounts;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Onboarding;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Upload;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\Tree;

/**
 * The page of an account link, where the owner of a connected account gives Stripe information.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/hosted-onboarding
 */
final readonly class OnboardingScreen
{
    private const TYPES = ['individual' => 'An individual', 'company' => 'A company', 'non_profit' => 'A non-profit organisation', 'government_entity' => 'A government body'];

    /** Some of https://docs.stripe.com/connect/setting-mcc */
    private const CATEGORIES = [
        '5734' => 'Software', '7392' => 'Consulting', '8999' => 'Professional services', '8299' => 'Education', '5812' => 'Restaurants', '5462' => 'Bakeries', '5691' => 'Clothing',
        '5942' => 'Books', '5947' => 'Gifts and crafts', '7230' => 'Hair and beauty', '7349' => 'Cleaning', '7011' => 'Hotels and places to stay', '4121' => 'Taxis', '5999' => 'Other shops', '7299' => 'Other services',
    ];

    /** @link https://docs.stripe.com/connect/testing The birthday and the address that Stripe's own tests accept. */
    private const TEST_DATA = [
        'website' => 'https://accessible.stripe.com', 'support_phone' => '0000000000', 'company_name' => 'Rosen Ltd', 'first_name' => 'Jenny', 'last_name' => 'Rosen',
        'email' => 'jenny@example.com', 'phone' => '0000000000', 'birthday' => '1901-01-01', 'line1' => 'address_full_match', 'city' => 'London', 'postal_code' => 'SW1A 1AA',
    ];

    private const AMERICAN = ['city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111'];

    /** The fields of the page, with what /v1 calls them. The representative goes by several names. */
    private const FIELDS = [
        'type' => 'business_type', 'category' => 'business_profile.mcc', 'website' => 'business_profile.url', 'description' => 'business_profile.product_description',
        'support_phone' => 'business_profile.support_phone', 'company_name' => 'company.name', 'first_name' => 'person.first_name', 'last_name' => 'person.last_name',
        'email' => 'person.email', 'phone' => 'person.phone', 'birthday' => 'person.dob', 'address' => 'person.address',
    ];

    public function __construct(private Onboarding $onboarding) {}

    /**
     * A link opens once. What the owner sends from the page then carries the name of that visit.
     *
     * @param  array<array-key, mixed>  $form
     */
    public function answer(Record $link, string $method, array $form): Answer
    {
        Words::speakToSeller($link->text('locale'));
        $account = $this->onboarding->account($link->text('account') ?? '');
        $visit = $link->text('visit');
        $isOpen = $method === 'POST'
            ? $visit !== null && hash_equals($visit, Html::text($form, 'visit'))
            : $visit === null && ! $link->is('was_left') && Clock::now() < $link->number('expires_at');
        if ($account === null || ! $isOpen) {
            $refresh = $link->text('refresh_url');

            return $refresh !== null ? Html::go($refresh) : Html::say('This link does not work any more', 'It opens once, and within five minutes. Ask for a new one.');
        }
        if ($visit === null) {
            $link->values['visit'] = bin2hex(random_bytes(12));
        }
        if ($this->onboarding->isRejected($account->id)) {
            return Html::page('Your account was rejected', '<div class="box"><h1>'.Html::in('Your account was rejected').'</h1><p>'.Html::in('Stripe asks for nothing more.').'</p>'.$this->leaveButton($link, 'Go back').'</div>', isNarrow: true);
        }
        if ($method !== 'POST') {
            return $this->show($link, $account, null);
        }
        try {
            return $this->act($link, $account, $form);
        } catch (Refused|StripeFakeException|StripeError $problem) {
            return $this->show($link, $account, $form, $problem->getMessage());
        }
    }

    /** @param  array<array-key, mixed>  $form */
    private function act(Record $link, Record $account, array $form): Answer
    {
        [$do, $which] = explode(':', Html::text($form, 'do').':');
        if (in_array($do, ['country', 'person', 'without'], true)) {
            $this->onboarding->save($account, $this->given($account, $form, false));
            match ($do) {
                'country' => $this->move($account, $form),
                'person' => $this->addPerson($account, $form),
                'without' => $this->onboarding->removePerson($account, $which),
            };

            return $this->show($link, $account, null);
        }
        if ($do === 'later') {
            $this->move($account, $form);
            $this->onboarding->save($account, $this->given($account, $form, false));
        } elseif ($do !== 'leave') {
            $result = Html::text($form, 'result');
            $this->move($account, $form);
            $this->ensureFilledIn($link, $account, $form);
            $this->addPerson($account, $form, isRequired: false);
            $this->addBank($account, $form);
            foreach ($this->others($account) as $name) {
                $this->onboarding->keep($account, $name, $this->answerFor($name, $form) ?? '');
            }
            $this->onboarding->submit($account, $this->given($account, $form, true), in_array($result, [Onboarding::ASKED, Onboarding::CHECKING], true) ? $result : Onboarding::APPROVED);
        }

        return $this->leave($link);
    }

    /** @param  array<array-key, mixed>  $form */
    private function move(Record $account, array $form): void
    {
        $country = Html::text($form, 'country');
        if ($country !== '' && $this->onboarding->choosesCountry($account) && $country !== Html::text($this->onboarding->known($account), 'country')) {
            $this->onboarding->move($account, in_array($country, Accounts::countries(), true) ? $country : throw new Refused('Choose a country.'));
        }
    }

    /**
     * Somebody next to the representative.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function addPerson(Record $account, array $form, bool $isRequired = true): void
    {
        $text = fn (string $name): string => Html::text($form, "someone.{$name}");
        if (! $isRequired && $text('first_name') === '' && $text('last_name') === '') {
            return;
        }
        $roles = array_values(array_intersect(Onboarding::ROLES, Tree::words($form, 'someone.roles')));
        if ($text('first_name') === '' || $text('last_name') === '' || $roles === []) {
            throw new Refused('Give the name of the other person, and what they are in the company.');
        }
        if ($text('email') !== '' && filter_var($text('email'), FILTER_VALIDATE_EMAIL) === false) {
            throw new Refused('This is no email address.');
        }
        $share = Words::typed($text('share'));
        if ($share !== '' && (! is_numeric($share) || $share < 0 || $share > 100)) {
            throw new Refused('Type how much of the company they own, from 0 to 100.');
        }
        $this->onboarding->addPerson($account, $text('first_name'), $text('last_name'), $text('email'), $roles, $share === '' ? null : (float) $share);
    }

    /**
     * An account of their own, instead of the one that the page adds.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function addBank(Record $account, array $form): void
    {
        $number = str_replace(' ', '', Html::text($form, 'bank.account_number'));
        if ($number === '' || ! $this->onboarding->hasBanks($account)) {
            return;
        }
        $country = Html::text($this->onboarding->known($account), 'country');
        $holder = trim(Html::text($form, 'company_name') ?: Html::text($form, 'first_name').' '.Html::text($form, 'last_name'));
        $this->onboarding->addBank($account, array_filter([
            'country' => $country === '' ? 'US' : $country, 'account_number' => $number, 'routing_number' => Html::text($form, 'bank.routing_number'),
            'account_holder_name' => $holder, 'account_holder_type' => $this->typeOf($account, $form) === 'individual' ? 'individual' : 'company',
        ], fn (string $text): bool => $text !== ''));
    }

    /**
     * What they typed for something without a field of its own, or the file that they chose.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function answerFor(string $name, array $form): string|Upload|null
    {
        $file = $form["more[{$name}]"] ?? null;
        if (self::isDocument($name)) {
            return match (true) {
                $file instanceof Upload && $file->size > 0 => $file,
                (Tree::map($form, 'test')[$name] ?? '') !== '' => new Upload('test-document.png', strlen(self::testDocument()), self::testDocument()),
                default => null,
            };
        }
        $typed = Tree::map($form, 'more')[$name] ?? null;

        return is_string($typed) && trim($typed) !== '' ? trim($typed) : null;
    }

    /** The smallest picture there is. */
    private static function testDocument(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    }

    /** Stripe sends the owner back without a word on whether they finished. */
    private function leave(Record $link): Answer
    {
        $link->values = ['visit' => null, 'was_left' => true] + $link->values;
        $return = $link->text('return_url');

        return $return === null ? Html::say('Thank you', 'You can close this page.') : Html::go($return);
    }

    /** @param  array<array-key, mixed>  $form */
    private function ensureFilledIn(Record $link, Record $account, array $form): void
    {
        $asked = $this->asked($link, $account);
        $names = [
            'type' => 'Kind of business', 'category' => 'What the business does', 'support_phone' => 'Phone number for customers', 'first_name' => 'First name',
            'last_name' => 'Last name', 'email' => 'Email', 'phone' => 'Phone', 'birthday' => 'Date of birth',
        ] + ($this->typeOf($account, $form) === 'individual' ? [] : ['company_name' => 'Business name']);
        foreach ($names as $field => $name) {
            if (in_array($field, $asked, true) && Html::text($form, $field) === '') {
                throw self::missing($name);
            }
        }
        if (in_array('website', $asked, true) && Html::text($form, 'website') === '' && Html::text($form, 'description') === '') {
            throw new Refused('Fill in the website, or say what the business sells.');
        }
        if (in_array('address', $asked, true)) {
            $isAmerican = Html::text($this->onboarding->known($account), 'country') === 'US';
            foreach (['line1', 'city', ...($isAmerican ? ['state'] : []), 'postal_code'] as $line) {
                if (Html::text($form, "address.{$line}") === '') {
                    throw new Refused('Fill in the whole address.');
                }
            }
        }
        foreach ($this->others($account) as $name) {
            if ($this->answerFor($name, $form) === null) {
                throw self::isDocument($name) ? new Refused('Add the document that Stripe asks for.') : self::missing(self::nameOf($name));
            }
        }
    }

    private static function missing(string $field): Refused
    {
        return new Refused(Words::in('Fill in this field: {name}', ['name' => Words::in($field)]));
    }

    /**
     * What the owner typed, named as in Onboarding.
     *
     * @param  array<array-key, mixed>  $form
     * @return array<string, mixed>
     */
    private function given(Record $account, array $form, bool $isEverything): array
    {
        $known = $this->onboarding->known($account);
        $given = [];
        foreach (self::FIELDS as $field => $path) {
            $value = Html::text($form, $field);
            if ($value === '' || $field === 'address') {
                continue;
            }
            $given = Tree::set($given, $path, match ($field) {
                'type' => isset(self::TYPES[$value]) ? $value : throw new Refused('Choose the kind of business.'),
                'category' => preg_match('/^\d{4}$/', $value) === 1 ? $value : throw new Refused('Choose what the business does.'),
                'email' => filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : throw new Refused('This is no email address.'),
                'website' => self::website($value),
                'birthday' => self::birthday($value),
                default => $value,
            });
        }
        if ($this->typeOf($account, $form) === 'individual') {
            $given = Tree::without($given, 'company'); // Typed before they chose another kind.
        }
        $address = array_filter(array_intersect_key(Tree::map($form, 'address'), ['line1' => 1, 'line2' => 1, 'city' => 1, 'state' => 1, 'postal_code' => 1]), fn (mixed $line): bool => is_string($line) && trim($line) !== '');
        if ($address !== []) {
            $given = Tree::set($given, 'person.address', ['country' => Html::text($known, 'country')] + $address);
            if ($this->typeOf($account, $form) !== 'individual') {
                $given = Tree::set($given, 'company.address', Tree::get($given, 'person.address'));
            }
        }
        if (Html::text($known, 'email') === '' && Html::text($given, 'person.email') !== '') {
            $given['email'] = Html::text($given, 'person.email');
        }
        if ($isEverything && Html::text($known, 'tos_acceptance.date') === '') {
            $given['tos_acceptance'] = ['date' => Clock::now(), 'ip' => '127.0.0.1'];
        }
        if ($isEverything && $account->kind === 'account' && $this->typeOf($account, $form) === 'company') {
            $given = array_replace_recursive($given, ['company' => ['directors_provided' => true, 'executives_provided' => true, 'owners_provided' => true]]);
        }
        $named = [];
        foreach ($given as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }

    private static function website(string $typed): string
    {
        $address = preg_match('#^https?://#i', $typed) === 1 ? $typed : "https://{$typed}";

        return filter_var($address, FILTER_VALIDATE_URL) !== false && str_contains((string) parse_url($address, PHP_URL_HOST), '.') ? $address : throw new Refused('This is no address of a website.');
    }

    /** @return array{day: int, month: int, year: int} */
    private static function birthday(string $typed): array
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $typed, $date) !== 1 || ! checkdate((int) $date[2], (int) $date[3], (int) $date[1]) || $typed > date('Y-m-d', Clock::now())) {
            throw new Refused('Type a date of birth in the past.');
        }

        return ['day' => (int) $date[3], 'month' => (int) $date[2], 'year' => (int) $date[1]];
    }

    /** @param  array<array-key, mixed>  $form */
    private function typeOf(Record $account, array $form): string
    {
        $type = Html::text($form, 'type');
        $type = $type === '' ? Html::text($this->onboarding->known($account), 'business_type') : $type;

        return $type === '' ? 'individual' : $type;
    }

    /**
     * The fields that the page has: what Stripe needs, and what the platform or the owner filled in before, to check or change it.
     *
     * @return list<string>
     */
    private function asked(Record $link, Record $account): array
    {
        $known = $this->onboarding->known($account);
        $representative = Html::text($known, 'person.id');
        $asked = array_map(fn (string $needed): ?string => self::fieldOf($needed, $representative), $this->onboarding->due($account));
        $isFirst = ! $this->onboarding->isSubmitted($account);
        foreach ($isFirst || $link->text('type') === 'account_update' ? self::FIELDS : [] as $field => $path) {
            $value = Tree::get($known, $path);
            if (is_array($value) ? array_filter($value) !== [] : $value !== null) {
                $asked[] = $field === 'description' ? 'website' : $field;
            }
        }
        if ($isFirst) {
            $asked = [...$asked, 'first_name', 'last_name', 'email'];
            // The rest follows from the kind of business, which they may choose on this page only.
            if (in_array('type', $asked, true) || Html::text($known, 'business_type') !== 'individual') {
                $asked[] = 'company_name';
            }
            if ($this->onboarding->isOnlyPaid($account) && Html::text($known, 'country') === 'US') {
                $asked[] = 'address';
            }
        }

        return array_values(array_intersect(array_keys(self::FIELDS), $asked));
    }

    /** The field for something that Stripe needs. Empty when the page does without one, and null when it is nothing usual. */
    private static function fieldOf(string $needed, string $representative): ?string
    {
        return match (true) {
            $needed === 'business_type' => 'type',
            preg_match('/^person_\w+\./', $needed) === 1 && ! str_starts_with($needed, "{$representative}.") => null,
            $needed === 'business_profile.mcc' => 'category',
            in_array($needed, ['business_profile.url', 'business_profile.product_description'], true) => 'website',
            $needed === 'business_profile.support_phone' => 'support_phone',
            in_array($needed, ['company.name', 'company.registered_name'], true) => 'company_name',
            $needed === 'company.phone' => 'phone',
            preg_match('/^company\.address\b/', $needed) === 1 => 'address',
            preg_match('/^(tos_acceptance|external_account|settings\.payments\.statement_descriptor$|(directors|executives|owners)\.|company\.(directors|executives|owners)_provided)/', $needed) === 1 => '',
            preg_match('/^(individual|representative|person_\w+)\.(first_name|last_name|email|phone|dob|address)\b/', $needed, $match) === 1 => $match[2] === 'dob' ? 'birthday' : $match[2],
            default => null,
        };
    }

    /** @return list<string> What Stripe needs that has no field of its own, such as a document. */
    private function others(Record $account): array
    {
        $representative = Html::text($this->onboarding->known($account), 'person.id');

        // The page takes the names of the others, and leaves the rest of them to your application, unless a test asks for something.
        $isAskedFor = fn (string $name): bool => $this->onboarding->isAskedAgain($account) || preg_match('/^person_\w+\./', $name) !== 1 || str_starts_with($name, "{$representative}.");

        return array_values(array_filter($this->onboarding->due($account), fn (string $name): bool => self::fieldOf($name, $representative) === null && $isAskedFor($name)));
    }

    private static function isDocument(string $name): bool
    {
        return str_contains($name, 'document');
    }

    /** Such as "ID number", or "Company: export license id" for what is rare. */
    private static function nameOf(string $needed): string
    {
        if (preg_match('/^(individual|representative|person_\w+)\.verification\.document/', $needed) === 1) {
            return 'Identity document';
        }
        $parts = explode('.', (string) preg_replace('/^person_\w+/', 'person', $needed), 2);
        $known = [
            'id_number' => 'ID number', 'ssn_last_4' => 'Last four digits of the Social Security number', 'tax_id' => 'Tax ID', 'relationship.title' => 'Job title', 'first_name' => 'First name', 'last_name' => 'Last name',
            'email' => 'Email', 'phone' => 'Phone', 'dob.day' => 'Date of birth', 'address.line1' => 'Address', 'address.city' => 'Town or city', 'address.state' => 'State or region', 'address.postal_code' => 'Postcode',
        ][$parts[1] ?? ''] ?? null;
        if ($known !== null) {
            return $known;
        }

        return ucfirst(str_replace('_', ' ', $parts[0])).(isset($parts[1]) ? ': '.str_replace(['.', '_'], ' ', $parts[1]) : '');
    }

    /** @param  array<array-key, mixed>|null  $form  What they typed, or null when the page opens. */
    private function show(Record $link, Record $account, ?array $form, ?string $problem = null): Answer
    {
        $asked = $this->asked($link, $account);
        $others = $this->others($account);
        $needsBank = in_array('external_account', $this->onboarding->due($account), true) || $this->onboarding->hasNoBank($account);
        $showsBank = $needsBank || ($link->text('type') === 'account_update' && $this->onboarding->hasBanks($account));
        if ($asked === [] && $others === [] && ! $showsBank) {
            return Html::page('Nothing more to do', '<div class="box"><h1>'.Html::in('Nothing more to do').'</h1><p>'.Html::in('Stripe needs no more information from you now.').'</p>'.$this->leaveButton($link, 'Continue').'</div>', isNarrow: true);
        }
        $known = $this->onboarding->known($account);
        $value = fn (string $field): string => $form === null ? self::shown($known, $field) : Html::text($form, $field);
        $has = fn (string $field): bool => in_array($field, $asked, true);
        $field = fn (string $label, string $name, string $type = 'text', string $autocomplete = 'off'): string => $has($name) ? self::field($label, $name, $value($name), ['type' => $type, 'autocomplete' => $autocomplete]) : '';

        $business = $has('type') ? $this->types($value('type'), Html::text($known, 'country')) : '';
        $company = $has('company_name') ? self::field('Name of the business', 'company_name', $value('company_name'), ['autocomplete' => 'organization', 'data-late' => 1]) : '';
        $business .= $has('type') && $company !== '' ? "<div class=\"only for-business\">{$company}</div>" : $company;
        if ($has('category')) {
            $business .= Html::select('What it does', 'category', Words::each(self::CATEGORIES) + ($value('category') === '' ? [] : [$value('category') => Words::in('Category {number}', ['number' => $value('category')])]), $value('category'));
        }
        if ($has('website')) {
            $business .= self::field('Website', 'website', $value('website'), ['inputmode' => 'url', 'autocomplete' => 'url', 'placeholder' => 'https://', 'data-late' => 1])
                .Html::field('Or what it sells, without a website', 'description', $value('description'), ['data-late' => 1]);
        }
        $business .= $field('Phone number for customers', 'support_phone', 'tel');

        $person = '';
        if ($has('first_name') || $has('last_name')) {
            $person .= '<div class="pair">'.$field('First name', 'first_name', autocomplete: 'given-name').$field('Last name', 'last_name', autocomplete: 'family-name').'</div>';
        }
        $person .= $field('Email', 'email', 'email', 'email').$field('Phone', 'phone', 'tel', 'tel').$field('Date of birth', 'birthday', 'date', 'bday');
        if ($has('address')) {
            $person .= $this->address($form === null ? Tree::map($known, 'person.address') : Tree::map($form, 'address'), Html::text($known, 'country') === 'US');
        }

        $documents = '';
        foreach ($others as $name) {
            $typed = Tree::map($form ?? [], 'more')[$name] ?? null;
            $typed = is_string($typed) ? $typed : '';
            $documents .= self::isDocument($name)
                ? '<label>'.Html::in(self::nameOf($name)).'<input type="file" name="more['.Html::e($name).']" accept="image/jpeg,image/png,application/pdf"></label><label class="choice"><input type="checkbox" name="test['.Html::e($name).']" value="yes"'.(isset(Tree::map($form ?? [], 'test')[$name]) ? ' checked' : '').'><span>'.Html::in('Use a test document instead').'</span></label>'
                : Html::field(self::nameOf($name), "more[{$name}]", $typed, ['data-test' => '000000000']);
        }

        $written = '';
        foreach (['Your business' => $this->countries($account).$business, 'About you' => $person, 'Owners and directors' => $has('company_name') ? $this->people($account, $form ?? []) : '', 'Stripe also asks for' => $documents, 'Payouts' => $showsBank ? $this->bank($account, $form ?? []) : ''] as $title => $part) {
            $isLate = $title === 'Owners and directors' && $has('type');
            $written .= $part === '' ? '' : ($isLate ? '<div class="only for-business">' : '').'<h2>'.Html::in($title)."</h2>{$part}".($isLate ? '</div>' : '');
        }

        return Html::page('Set up your account', '<h1>'.Html::in('Set up your account').'</h1><p>'.Html::in('Stripe needs this before it can pay you.').'</p>'.Html::problem($problem)
            .'<form method="post" class="box"'.($documents === '' ? '' : ' enctype="multipart/form-data"').'>'.Html::hidden(['visit' => $link->text('visit')]).'<button class="first" name="do" value="submit" tabindex="-1" aria-hidden="true">'.Html::in('Agree and submit').'</button>'
            .'<button type="button" data-fill>'.Html::in('Fill in test data').'</button>'.$written.$this->results($account, Html::text($form ?? [], 'result'))
            .'<p class="soft">'.Html::in('By submitting, you agree to the terms that Stripe has for connected accounts.').'</p>'
            .'<div class="actions"><button class="main" name="do" value="submit">'.Html::in('Agree and submit').'</button><button name="do" value="later" formnovalidate>'.Html::in('Save for later').'</button></div></form>', isNarrow: true);
    }

    private function countries(Record $account): string
    {
        if (! $this->onboarding->choosesCountry($account)) {
            return '';
        }
        $known = Html::text($this->onboarding->known($account), 'country');

        return '<label>'.Html::in('Country').'<select name="country" data-countries data-send="country">'.implode('', array_map(fn (string $country): string => "<option value=\"{$country}\"".($country === ($known === '' ? 'US' : $known) ? ' selected' : '').">{$country}</option>", Accounts::countries()))
            .'</select></label><p><button name="do" value="country" formnovalidate>'.Html::in('Use this country').'</button></p>';
    }

    /**
     * Stripe wants to know who owns and directs a company.
     *
     * @link https://docs.stripe.com/connect/handling-api-verification#business-relationships
     *
     * @param  array<array-key, mixed>  $form
     */
    private function people(Record $account, array $form): string
    {
        $written = '';
        foreach ($this->onboarding->people($account) as $id => $person) {
            $name = Html::e($person['name']);
            $written .= "<li class=\"row\"><span>{$name}<br><span class=\"soft\">".Html::e(implode(', ', array_map(Seller::words(...), $person['roles'])))."</span></span><button name=\"do\" value=\"without:{$id}\" formnovalidate>".Html::in('Remove {name}', ['name' => $person['name']]).'</button></li>';
        }
        $chosen = Tree::words($form, 'someone.roles');
        $roles = '';
        foreach (Onboarding::ROLES as $role) {
            $roles .= "<label class=\"choice\"><input type=\"checkbox\" name=\"someone[roles][]\" value=\"{$role}\"".(in_array($role, $chosen, true) ? ' checked' : '').'><span>'.Html::in(ucfirst($role)).'</span></label>';
        }

        return ($written === '' ? '' : "<ul class=\"rows\">{$written}</ul>").'<details'.($chosen === [] ? '' : ' open').'><summary>'.Html::in('Add somebody besides you').'</summary><div class="pair">'
            .Html::field('Their first name', 'someone[first_name]', Html::text($form, 'someone.first_name'), [], false).Html::field('Their last name', 'someone[last_name]', Html::text($form, 'someone.last_name'), [], false).'</div>'
            .Html::field('Their email', 'someone[email]', Html::text($form, 'someone.email'), ['type' => 'email'], false).'<fieldset><legend>'.Html::in('What they are')."</legend>{$roles}</fieldset>"
            .Html::field('How much they own, in percent', 'someone[share]', Html::text($form, 'someone.share'), ['inputmode' => 'decimal'], false).'<button name="do" value="person" formnovalidate>'.Html::in('Add this person').'</button></details>';
    }

    /** @param  array<array-key, mixed>  $form */
    private function bank(Record $account, array $form): string
    {
        $banks = $this->onboarding->hasBanks($account) ? $this->onboarding->banks($account) : [];
        $written = $banks === [] ? '<p>'.Html::in('A test bank account is added for you when you submit.').'</p>' : '<ul class="rows"><li>'.implode('</li><li>', array_map(fn (array $bank): string => Html::in('{name} ending in {digits}', ['name' => $bank['name'], 'digits' => $bank['last4']]).($bank['is_default'] ? ' ('.Html::in('Default').')' : ''), $banks)).'</li></ul>';
        if (! $this->onboarding->hasBanks($account)) {
            return $written;
        }
        $country = Html::text($this->onboarding->known($account), 'country');
        $code = ['US' => 'Routing number', 'GB' => 'Sort code', 'AU' => 'BSB', 'CA' => 'Transit and institution number'][$country === '' ? 'US' : $country] ?? null;

        return $written.'<details'.(Html::text($form, 'bank.account_number') === '' ? '' : ' open').'><summary>'.Html::in('Get payouts to another account').'</summary>'
            .($code === null ? '' : Html::field($code, 'bank[routing_number]', Html::text($form, 'bank.routing_number'), [], false))
            .Html::field($code === null ? 'IBAN or account number' : 'Account number', 'bank[account_number]', Html::text($form, 'bank.account_number'), [], false)
            .'<p class="soft">'.Html::in('Never type a real one.').' <a href="https://docs.stripe.com/connect/testing#account-numbers">'.Html::in('Test numbers of Stripe').'</a></p></details>';
    }

    /** @param  array<string, mixed>  $known */
    private static function shown(array $known, string $field): string
    {
        if ($field === 'birthday') {
            $date = Tree::map($known, 'person.dob');

            return Html::text($date, 'year') === '' ? '' : sprintf('%04d-%02d-%02d', Html::number($date, 'year'), Html::number($date, 'month'), Html::number($date, 'day'));
        }
        $value = Html::text($known, self::FIELDS[$field]);

        return $value === '' && $field === 'email' ? Html::text($known, 'email') : $value;
    }

    /** @param  array<string, string|int>  $attributes */
    private static function field(string $label, string $name, string $value, array $attributes, bool $isRequired = true): string
    {
        return Html::field($label, $name, $value, $attributes + ['data-test' => self::TEST_DATA[$name]], $isRequired);
    }

    private function types(string $chosen, string $country): string
    {
        $types = $country === 'US' ? self::TYPES : array_diff_key(self::TYPES, ['government_entity' => 1]);
        $chosen = isset($types[$chosen]) ? $chosen : 'individual';
        $written = '<fieldset><legend>'.Html::in('Kind of business').'</legend>';
        foreach ($types as $type => $text) {
            $written .= "<label class=\"choice\"><input type=\"radio\" name=\"type\" value=\"{$type}\"".($type === $chosen ? ' checked' : '').'><span>'.Html::in($text).'</span></label>';
        }

        return "{$written}</fieldset>";
    }

    /**
     * @param  array<array-key, mixed>  $values
     */
    private function address(array $values, bool $isAmerican): string
    {
        $line = fn (string $label, string $name, string $autocomplete, bool $isRequired = true): string => Html::field($label, "address[{$name}]", Html::text($values, $name), ['autocomplete' => $autocomplete] + ($isRequired ? ['data-test' => ($isAmerican ? self::AMERICAN[$name] ?? null : null) ?? self::TEST_DATA[$name] ?? ''] : []), $isRequired);

        return $line('Address', 'line1', 'address-line1').$line('Flat, building or floor', 'line2', 'address-line2', false)
            .'<div class="pair">'.$line('Town or city', 'city', 'address-level2').$line('State or region', 'state', 'address-level1', $isAmerican).'</div>'.$line('Postcode', 'postal_code', 'postal-code');
    }

    /** At Stripe this depends on what they typed, and on its checks. */
    private function results(Record $account, string $chosen): string
    {
        $results = [Onboarding::APPROVED => 'Everything is fine'] + ($this->onboarding->isOnlyPaid($account) ? [] : [Onboarding::ASKED => 'It asks for an identity document']) + [Onboarding::CHECKING => 'It is still checking'];
        $chosen = isset($results[$chosen]) ? $chosen : Onboarding::APPROVED;
        $written = '<h2>'.Html::in('What Stripe finds').'</h2><p class="soft">'.Html::in('Only stripe-fake has this question.').'</p><fieldset><legend>'.Html::in('After you submit').'</legend>';
        foreach ($results as $result => $text) {
            $written .= "<label class=\"choice\"><input type=\"radio\" name=\"result\" value=\"{$result}\"".($result === $chosen ? ' checked' : '').'><span>'.Html::in($text).'</span></label>';
        }

        return "{$written}</fieldset>";
    }

    private function leaveButton(Record $link, string $text): string
    {
        return Html::button($text, 'leave', ['visit' => $link->text('visit')], true);
    }
}
