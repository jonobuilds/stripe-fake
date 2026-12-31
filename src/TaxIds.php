<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The tax IDs of customers and of your own account. Stripe checks some of them with a government later, which the fake leaves at pending until a test says how it ended.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/customer/tax-ids
 */
final readonly class TaxIds implements Endpoints
{
    private const PATH = '/v1/tax_ids';

    private const OF_CUSTOMER = '/v1/customers/{id}/tax_ids';

    /** Those that Stripe checks with a government. The others stay unavailable. */
    private const VERIFIED = ['au_abn', 'eu_vat', 'gb_vat'];

    /** Prefixes of VAT numbers that are not the code of a country. */
    private const COUNTRIES = ['EL' => 'GR', 'XI' => 'GB'];

    /**
     * What a value has to look like. Of each type, one that Stripe takes and one that it refuses were checked in test mode on 2026-12-31. Spaces,
     * dots, dashes and slashes do not count, and neither do capitals. Any other type takes everything with a letter or a digit.
     *
     * @link https://docs.stripe.com/billing/customer/tax-ids#supported-tax-id
     */
    private const PATTERNS = [
        'ae_trn' => '\d{15}', 'au_abn' => '\d{11}', 'au_arn' => '\d{12}', 'bg_uic' => '\d{9}(\d{4})?', 'br_cnpj' => '[A-Z0-9]{12}\d{2}', 'br_cpf' => '\d{11}', 'ca_bn' => '\d{9}',
        'ca_gst_hst' => '\d{9}RT\d{4}', 'ca_qst' => '\d{10}TQ\d{4}', 'ch_uid' => 'CHE\d{9}(HR)?', 'ch_vat' => 'CHE\d{9}(MWST|TVA|IVA)', 'cl_tin' => '\d{7,8}[0-9K]', 'co_nit' => '\d{9,10}',
        'es_cif' => '[A-Z]\d{7}[A-Z0-9]', 'eu_oss_vat' => 'EU\d{9}', 'eu_vat' => self::EU_VAT, 'gb_vat' => '(GB)?(\d{9}|\d{12}|GD\d{3}|HA\d{3})', 'hk_br' => '\d{8}', 'hr_oib' => '\d{11}', 'hu_tin' => '\d{11}',
        'id_npwp' => '\d{15,16}', 'il_vat' => '\d{9}', 'in_gst' => '\d{2}[A-Z]{5}\d{4}[A-Z][A-Z0-9]{3}', 'is_vat' => '\d{5,6}', 'jp_cn' => '\d{13}', 'jp_rn' => '\d{5}', 'jp_trn' => 'T\d{13}', 'kr_brn' => '\d{10}',
        'li_uid' => 'CHE\d{9}', 'mx_rfc' => '[A-ZÑ&]{3,4}\d{6}[A-Z0-9]{3}', 'my_sst' => '[A-Z]\d{14}', 'no_vat' => '\d{9}MVA', 'nz_gst' => '\d{8,9}', 'ro_tin' => '\d{13}', 'ru_inn' => '\d{10}(\d{2})?', 'sa_vat' => '\d{15}',
        'sg_gst' => 'M\d{8}X', 'sg_uen' => '(\d{8,9}|[TSR]\d{2}[A-Z]{2}\d{4})[A-Z]', 'si_tin' => '\d{8}', 'th_vat' => '\d{13}', 'tr_tin' => '\d{10}', 'tw_vat' => '\d{8}', 'ua_vat' => '\d{9}|\d{12}', 'us_ein' => '\d{9}',
        'za_vat' => '4\d{9}',
    ];

    /** The numbers of each country in the EU, and of the United Kingdom, for which Stripe takes them too. */
    private const EU_VAT = 'ATU\d{8}|BE[01]\d{9}|BG\d{9,10}|CY\d{8}[A-Z]|CZ\d{8,10}|DE\d{9}|DK\d{8}|EE\d{9}|EL\d{9}|ES[A-Z0-9]\d{7}[A-Z0-9]|FI\d{8}|FR[A-Z0-9]{2}\d{9}|HR\d{11}|HU\d{8}'
        .'|IE\d[A-Z0-9]\d{5}[A-Z]{1,2}|IT\d{11}|LT(\d{9}|\d{12})|LU\d{8}|LV\d{11}|MT\d{8}|NL[A-Z0-9]{9}B[A-Z0-9]{2}|PL\d{10}|PT\d{9}|RO\d{2,10}|SE\d{12}|SI\d{8}|SK\d{10}|(GB|XI)(\d{9}|\d{12}|GD\d{3}|HA\d{3})';

    /** That a customer has. Checked in Stripe test mode on 2026-12-31. */
    public const MOST = 5;

    public function __construct(private Library $library, private Vault $vault, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::OF_CUSTOMER => fn (RecordedRequest $request, ApiVersion $version, string $customer): Response => $this->create($request, $version, 'POST '.self::OF_CUSTOMER, $customer),
            'GET '.self::OF_CUSTOMER => function (RecordedRequest $request, ApiVersion $version, string $customer): Response {
                $this->customer($customer, $request->account(), 404);

                return (new Lists($this->library))->list($request, $version, 'GET '.self::OF_CUSTOMER, 'tax_id', [], fn (array $id): bool => $id['customer'] === $customer);
            },
            'GET '.self::OF_CUSTOMER.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $customer, string $id): Response => $this->retrieve($request, $version, 'GET '.self::OF_CUSTOMER.'/{id}', $id, $customer),
            'DELETE '.self::OF_CUSTOMER.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $customer, string $id): Response => $this->delete($request, $version, 'DELETE '.self::OF_CUSTOMER.'/{id}', $id, $customer),
            'POST '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version, 'POST '.self::PATH, null),
            'GET '.self::PATH => $this->list(...),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, 'GET '.self::PATH.'/{id}', $id, null),
            'DELETE '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->delete($request, $version, 'DELETE '.self::PATH.'/{id}', $id, null),
        ];
    }

    /** @return list<Record> Oldest first. */
    public function of(string $customer, ?string $account): array
    {
        return array_values(array_filter($this->library->records('tax_id', $account), fn (Record $id): bool => $id->text('customer') === $customer));
    }

    /** @link https://docs.stripe.com/api/tax_ids/customer_create */
    private function create(RecordedRequest $request, ApiVersion $version, string $endpoint, ?string $customer): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $owner = is_array($given['owner'] ?? null) ? $given['owner'] : ['type' => 'self'];
        if ($customer === null && $owner['type'] === 'customer') {
            $customer = is_string($owner['customer'] ?? null) ? $owner['customer'] : throw StripeError::missingParameter('owner[customer]');
            $this->customer($customer, $request->account(), 400, 'owner[customer]');
        } elseif ($customer !== null) {
            $this->customer($customer, $request->account(), 404);
        }
        $made = $this->make((string) (is_string($given['type'] ?? null) ? $given['type'] : ''), (string) (is_string($given['value'] ?? null) ? $given['value'] : ''), $customer, $request->account(), $owner);
        $this->announce('created', $made);

        return new Response(200, $made->toArray($version));
    }

    /**
     * @param  array<array-key, mixed>  $owner
     * @param  string  $param  Which one of the request it came in.
     */
    public function make(string $type, string $value, ?string $customer, ?string $account, array $owner = [], string $param = 'value'): Record
    {
        $made = $this->draw($type, $value, $customer, $account, $owner, $param);
        $others = $customer === null ? [] : $this->of($customer, $account);
        foreach ($others as $other) {
            if ($other->text('type') === $type && $other->text('value') === $value) {
                throw StripeError::rule('The customer has this tax ID already.', code: 'resource_already_exists');
            }
        }
        if (count($others) >= self::MOST) {
            throw StripeError::refusedValue("Customer {$customer} has ".self::MOST.' tax IDs already, which is the most.');
        }

        return $this->library->add($made);
    }

    /** @param  array<array-key, mixed>  $owner */
    public function draw(string $type, string $value, ?string $customer, ?string $account, array $owner = [], string $param = 'value'): Record
    {
        self::ensureValid($type, $value, $param);

        return new Record('tax_id', Id::make('txi'), $account, [
            'country' => $type === 'eu_vat' ? self::COUNTRIES[$prefix = strtoupper(substr($value, 0, 2))] ?? $prefix : strtoupper(substr($type, 0, 2)),
            'customer' => $customer,
            'owner' => $customer === null ? $owner : ['customer' => $customer, 'type' => 'customer'],
            'type' => $type,
            'value' => $value,
            'verification' => ['status' => in_array($type, self::VERIFIED, true) ? 'pending' : 'unavailable', 'verified_address' => null, 'verified_name' => null],
        ]);
    }

    public static function ensureValid(string $type, string $value, string $param): void
    {
        $plain = (string) preg_replace('/[\s.\-\/]/', '', $value);
        if (preg_match('/^('.(self::PATTERNS[$type] ?? '.*[a-z0-9].*').')$/iu', $plain) !== 1) {
            throw StripeError::rule("Invalid value for {$type}.", $param, 'tax_id_invalid');
        }
    }

    /** The government has answered. Stripe leaves tax IDs at pending in test mode, so this follows its documentation. */
    public function verify(string $id, string $status, ?string $name, ?string $address): void
    {
        $found = $this->library->onAnyAccount('tax_id', $id) ?? throw new StripeFakeException("There is no tax ID {$id} in this test.");
        if (! in_array($found->text('type'), self::VERIFIED, true)) {
            throw new StripeFakeException("Stripe does not check tax IDs of the type {$found->text('type')}. It checks ".implode(', ', self::VERIFIED).'.');
        }
        if (! in_array($status, ['pending', 'unavailable', 'unverified', 'verified'], true)) {
            throw new StripeFakeException("'{$status}' is not a status of a tax ID. Use verified, unverified, unavailable or pending.");
        }
        $before = clone $found;
        $found->values['verification'] = ['status' => $status, 'verified_address' => $address, 'verified_name' => $name];
        if ($found->text('customer') !== null) {
            $this->events->changed('customer.tax_id.updated', $before, $found);
        }
    }

    /** Stripe only sends events about the tax IDs of customers. */
    public function announce(string $what, Record $id): void
    {
        if ($id->text('customer') !== null) {
            $this->events->record("customer.tax_id.{$what}", $id);
        }
    }

    /** @link https://docs.stripe.com/api/tax_ids/list */
    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $owner = $request->params['owner'] ?? [];
        $owner = is_array($owner) ? $owner : [];

        return (new Lists($this->library))->list(
            $request, $version, 'GET '.self::PATH, 'tax_id', ['owner' => ''],
            fn (array $id): bool => $id['customer'] === (($owner['type'] ?? 'self') === 'customer' ? $owner['customer'] ?? null : null),
        );
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id, ?string $customer): Response
    {
        Input::read($request, $version, $endpoint);

        return new Response(200, $this->find($id, $customer, $request)->toArray($version));
    }

    private function delete(RecordedRequest $request, ApiVersion $version, string $endpoint, string $id, ?string $customer): Response
    {
        Input::read($request, $version, $endpoint);
        $found = $this->find($id, $customer, $request);
        $this->announce('deleted', $found);
        $this->library->forget($found);
        $found->isDeleted = true;

        return new Response(200, $found->toArray($version));
    }

    private function customer(string $id, ?string $account, int $status, string $param = 'customer'): void
    {
        $customer = $this->vault->customer($id, $account);
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer($id, $status, $param);
        }
    }

    private function find(string $id, ?string $customer, RecordedRequest $request): Record
    {
        $found = $this->library->record('tax_id', $id, $request->account());

        return $found !== null && ($customer === null || $found->text('customer') === $customer) ? $found : throw StripeError::noSuch(404, 'tax ID', $id, 'id');
    }
}
