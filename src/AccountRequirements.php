<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What Stripe still asks the owner of an account below /v1 for: by its country, what it is going to do, its type of business, and what it gave.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/required-verification-information
 *
 * @phpstan-type Paths array<string, string>
 * @phpstan-type Wanted array{due: Paths, later: Paths, alternatives: list<array{Paths, Paths}>}
 * @phpstan-type Alternative array{alternative_fields_due: list<string>, original_fields_due: list<string>}
 * @phpstan-type Need array{due: list<string>, later: list<string>, alternatives: list<Alternative>}
 */
final class AccountRequirements
{
    public const NOTHING = ['due' => [], 'later' => [], 'alternatives' => []];

    /** Stripe never gives these back, and only says that it has them. */
    private const SECRET = [
        'business_vat_id_number' => 'vat_id_provided', 'id_number' => 'id_number_provided', 'id_number_secondary' => 'id_number_secondary_provided',
        'ssn_last_4' => 'ssn_last_4_provided', 'tax_id' => 'tax_id_provided',
    ];

    private const OWNERS = ['owners.address' => 'city line1 postal_code state', 'owners.dob' => 'day month year', 'owners' => 'ssn_last_4', 'representative.relationship' => 'executive'];

    private const COMPANY_IN_EUROPE = ['company.registration_date' => 'day month year', 'company' => 'vat_id', 'representative' => 'id_number'];

    private const REVENUE = ['business_profile.annual_revenue' => 'amount currency fiscal_year_end', 'business_profile' => 'estimated_worker_count', 'settings.card_issuing.tos_acceptance' => 'date ip'];

    private const TREASURY = ['settings.treasury.tos_acceptance' => 'date ip'];

    /**
     * What Stripe asks for only because of one capability, which does not keep the others from working.
     * Checked in Stripe test mode on 2027-01-01 with accounts in the United States, Great Britain, Germany, France, Australia and Japan.
     *
     * @var array<string, array{individual?: Paths, company?: Paths, later?: Paths}> Of 'later', only an individual is asked.
     */
    private const EXTRA = [
        'afterpay_clearpay_payments' => ['individual' => ['business_profile' => 'support_email support_phone'], 'company' => ['business_profile' => 'support_email support_phone', 'representative.relationship' => 'executive']],
        'app_distribution' => ['individual' => ['business_profile' => 'name']],
        'au_becs_debit_payments' => ['company' => ['representative.relationship' => 'executive']],
        'bacs_debit_payments' => ['individual' => ['business_profile' => 'support_email'], 'company' => ['business_profile' => 'support_email']],
        'bizum_payments' => ['individual' => ['individual' => 'id_number']],
        'card_issuing' => ['individual' => self::REVENUE, 'company' => self::REVENUE + self::OWNERS],
        'p24_payments' => ['later' => ['company' => 'vat_id']],
        'scalapay_payments' => ['later' => ['company' => 'vat_id']],
        'treasury' => ['individual' => self::TREASURY, 'company' => self::TREASURY + ['business_profile' => 'name', 'owners' => 'phone ssn_last_4', 'owners.relationship' => 'percent_ownership title'] + self::OWNERS],
        'vipps_payments' => ['individual' => ['company.address' => 'city line1 postal_code']],
    ];

    /** The same for accounts in Germany alone. */
    private const EXTRA_IN_GERMANY = [
        'bank_transfer_payments' => ['individual' => ['individual' => 'id_number'], 'company' => self::COMPANY_IN_EUROPE],
        'sepa_bank_transfer_payments' => ['individual' => ['individual' => 'id_number'], 'company' => self::COMPANY_IN_EUROPE],
    ];

    /** Forms for the tax office in the United States. These work at once, whatever is still missing. */
    private const TAX_FORMS = [
        'tax_reporting_us_1099_k' => [
            'individual' => ['individual.address' => 'city line1 postal_code state', 'individual' => 'first_name id_number last_name'],
            'company' => ['company.address' => 'city line1 postal_code state', 'company' => 'name tax_id'],
        ],
        'tax_reporting_us_1099_misc' => [
            'individual' => ['individual.address' => 'city line1 postal_code state'],
            'company' => ['company.address' => 'city line1 postal_code state'],
        ],
    ];

    private const PEOPLE = ['directors' => 'director', 'executives' => 'executive', 'owners' => 'owner', 'representative' => 'representative'];

    /** Stripe did not make an account in these for a platform in the United States, so they get the list of most of Europe. */
    private const OTHERS = 'AT';

    /** @var array{lists: list<Wanted>, countries: array<string, array<string, array<string, int>>>}|null */
    private static ?array $all = null;

    /**
     * @param  array<string, Record>  $people
     * @param  list<string>  $capabilities  Those that it asked for.
     */
    public function __construct(private readonly Record $account, private readonly array $people, private readonly bool $hasBank, public readonly array $capabilities) {}

    /** @return Need */
    public function ofAccount(): array
    {
        $all = [$this->filled(['due' => ['tos_acceptance' => 'date ip'], 'later' => [], 'alternatives' => []])];
        if ($this->capabilities !== []) {
            $all[] = $this->filled($this->wanted($this->takesPayments() ? 'payments' : 'transfers')); // Which holds everything that transfers need.
        }
        $due = self::sorted(array_merge(...array_column($all, 'due')));

        return [
            'due' => $due,
            'later' => self::sorted([...$due, ...array_merge(...array_column($all, 'later'))]),
            'alternatives' => array_values(array_unique(array_merge(...array_column($all, 'alternatives')), SORT_REGULAR)),
        ];
    }

    /** @return Need What it needs for all that it asked for, of which the part that only one capability needs does not keep the account from working. */
    public function ofEverything(): array
    {
        $need = $this->ofAccount();
        foreach ($this->capabilities as $name) {
            $extra = $this->filled($this->extra($name));
            $need = ['due' => self::sorted([...$need['due'], ...$extra['due']]), 'later' => self::sorted([...$need['later'], ...$extra['later']])] + $need;
        }

        return $need;
    }

    /** @return Need The money can go out later, so a capability needs no bank account. */
    public function ofCapability(string $name): array
    {
        if ($this->isTaxForm($name)) {
            return $this->filled($this->extra($name));
        }
        $wanted = $this->wanted($this->kind($name));
        if ($this->isSimple($name) && $this->takesPayments()) {
            $wanted['alternatives'] = [[['business_profile' => 'url'], ['business_profile' => 'product_description']]];
        }
        $need = $this->filled($wanted);
        $need['alternatives'] = $this->isSimple($name) ? [] : $need['alternatives'];
        $extra = $this->filled($this->extra($name));
        $need = ['due' => self::sorted([...$need['due'], ...$extra['due']]), 'later' => self::sorted([...$need['later'], ...$extra['later']])] + $need;

        return ['due' => array_values(array_diff($need['due'], ['external_account'])), 'later' => array_values(array_diff($need['later'], ['external_account']))] + $need;
    }

    public function isTaxForm(string $name): bool
    {
        return isset(self::TAX_FORMS[$name]);
    }

    /** Whether an account in the United States only gets transfers. Stripe asks for little then, and looks at it at once. */
    public function isSimple(string $name): bool
    {
        return $this->kind($name) === 'transfers';
    }

    public static function knows(string $country, string $business): bool
    {
        $known = self::all()['countries'][$country]['payments'] ?? null;

        return $known === null || isset($known[$business]) || $business === 'government_entity';
    }

    /** Until when an account in Canada has to give it, which Stripe says of no other new account. */
    public static function deadline(Record $account): ?int
    {
        return $account->text('country') === 'CA' && in_array($account->text('business_type'), ['company', 'non_profit'], true) ? $account->created + 30 * 86400 : null;
    }

    /**
     * What Stripe needs to know of the business itself, and not of the people in it.
     *
     * @param  list<string>  $due
     */
    public static function isSubmitted(array $due): bool
    {
        return array_filter($due, fn (string $name): bool => preg_match('/^(representative|owners|directors|executives|person_\w+)\.|^company\.\w+_provided$/', $name) !== 1) === [];
    }

    /** @return array{lists: list<Wanted>, countries: array<string, array<string, array<string, int>>>} */
    private static function all(): array
    {
        /** @var array{lists: list<Wanted>, countries: array<string, array<string, array<string, int>>>} $read */
        $read = self::$all ?? require __DIR__.'/account-requirements.php';
        self::$all = $read;

        return $read;
    }

    /** @return Wanted */
    private function extra(string $name): array
    {
        $extra = self::TAX_FORMS[$name] ?? self::EXTRA[$name] ?? ($this->account->text('country') === 'DE' ? self::EXTRA_IN_GERMANY[$name] ?? [] : []);
        $type = $this->account->text('business_type');
        $due = $extra[$type === 'individual' ? 'individual' : 'company'] ?? [];
        if ($type === null) { // Before that, Stripe cannot know which people it has to ask for.
            $due = array_filter($due, fn (string $inside): bool => preg_match('/^(business_profile|settings)\b/', $inside) === 1, ARRAY_FILTER_USE_KEY);
        }

        if ($name === 'vipps_payments' && isset($due['company.address'])) {
            $due = match ($this->account->text('country')) {
                'US', 'AU' => ['company.address' => 'city line1 postal_code state'],
                'JP' => array_fill_keys(['company.address_kana', 'company.address_kanji'], 'city line1 postal_code state town'),
                default => $due,
            };
        }

        return ['due' => $due, 'later' => $type === 'individual' ? $extra['later'] ?? [] : [], 'alternatives' => []];
    }

    private function takesPayments(): bool
    {
        return array_filter($this->capabilities, fn (string $name): bool => ! $this->isSimple($name) && ! $this->isTaxForm($name)) !== [];
    }

    private function kind(string $capability): string
    {
        $isSmall = isset(self::all()['countries'][(string) $this->account->text('country')]['transfers']) || $this->isRecipient();

        return $capability === 'transfers' && $isSmall ? 'transfers' : 'payments';
    }

    /** One abroad that only gets transfers. No list of such an account was seen, so it gets that of one in the United States. */
    private function isRecipient(): bool
    {
        return Tree::get($this->account->map('tos_acceptance'), 'service_agreement') === 'recipient';
    }

    /** @return Wanted */
    private function wanted(string $kind): array
    {
        ['lists' => $lists, 'countries' => $countries] = self::all();
        $of = $countries[(string) $this->account->text('country')] ?? $countries[self::OTHERS];
        $of = $of[$kind] ?? $countries['US'][$kind];
        $wanted = $lists[$of[$this->account->text('business_type') ?? 'unknown'] ?? $of['company']];
        $dashboard = Tree::get($this->account->map('controller'), 'stripe_dashboard.type');

        if (isset($wanted['later']['owners.dob']) && $this->who('owner') !== []) {
            $wanted['later']['owners'] = trim(($wanted['later']['owners'] ?? '').' ssn_last_4'); // Only once it knows them.
        }

        // Stripe itself asks the owner, who gets a page that has no place for alternatives.
        return $dashboard !== 'full' ? $wanted : ['alternatives' => [], 'due' => ['business_profile' => 'mcc product_description support_phone url'] + $wanted['due']] + $wanted;
    }

    /**
     * @param  Wanted  $wanted
     * @return Need
     */
    private function filled(array $wanted): array
    {
        $due = $this->missing($wanted['due']);
        $later = $this->missing($wanted['later']);
        $alternatives = [];
        foreach ($wanted['alternatives'] as [$original, $alternative]) {
            $left = $this->missing($original);
            $instead = $this->missing($alternative);
            if ($left === [] || $instead === []) {
                $due = array_values(array_diff($due, $left));
                $later = array_values(array_diff($later, $left));
            } elseif (array_diff($left, $due) === []) {
                $alternatives[] = ['alternative_fields_due' => $instead, 'original_fields_due' => $left];
            }
        }

        return ['due' => $due, 'later' => self::sorted([...$due, ...$later]), 'alternatives' => $alternatives];
    }

    /**
     * @param  Paths  $paths  The last part of each field, below what comes before it.
     * @return list<string>
     */
    private function missing(array $paths): array
    {
        $missing = [];
        foreach ($paths as $inside => $names) {
            foreach (explode(' ', $names) as $name) {
                array_push($missing, ...$this->stillAsked($inside === '' ? $name : "{$inside}.{$name}"));
            }
        }

        return self::sorted($missing);
    }

    /** @return list<string> The field as Stripe names it now, which can be once for each person. */
    private function stillAsked(string $path): array
    {
        [$first, $rest] = explode('.', $path, 2) + [1 => ''];
        $isAlone = $first === 'individual';
        if ($isAlone || isset(self::PEOPLE[$first])) {
            $people = $this->who($isAlone ? 'representative' : self::PEOPLE[$first]);
            if ($people === []) {
                return $this->account->map('company')["{$first}_provided"] ?? false ? [] : [$path];
            }

            return array_values(array_map(
                fn (Record $person): string => ($isAlone ? 'individual' : $person->id).".{$rest}",
                array_filter($people, fn (Record $person): bool => ! self::has($person->values, $rest)),
            ));
        }
        if ($path === 'external_account') {
            return $this->hasBank ? [] : [$path];
        }

        return self::has($this->account->values, $path) ? [] : [$path];
    }

    /** @return array<string, Record> */
    private function who(string $role): array
    {
        return array_filter($this->people, fn (Record $person): bool => ($person->map('relationship')[$role] ?? null) === true);
    }

    /** @param  array<array-key, mixed>  $values */
    private static function has(array $values, string $path): bool
    {
        $at = strrpos($path, '.');
        $name = $at === false ? $path : substr($path, $at + 1);
        $path = isset(self::SECRET[$name]) ? substr($path, 0, strlen($path) - strlen($name)).self::SECRET[$name] : $path;
        if (str_ends_with($path, 'verification.document')) {
            return Tree::get($values, "{$path}.front") !== null;
        }

        return ! in_array(Tree::get($values, $path), [null, false], true);
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private static function sorted(array $names): array
    {
        $names = array_unique($names);
        sort($names);

        return $names;
    }
}
