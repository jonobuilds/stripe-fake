<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests;

use cebe\openapi\Reader;
use cebe\openapi\spec\OpenApi as Spec;
use cebe\openapi\spec\Schema;
use JonoBuilds\StripeFake\ApiVersion as FakeVersion;
use JonoBuilds\StripeFake\Specification;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use League\OpenAPIValidation\Schema\SchemaValidator;
use Stripe\Util\ApiVersion;

/** Checks a raw response against Stripe's specification for the API version in use. */
final class OpenApi
{
    /** What Stripe shows although its specification does not have it, by object. */
    private const UNDOCUMENTED = ['payment_intent' => ['shared_payment_granted_token'], 'payment_method' => ['shared_payment_granted_token'], 'invoiceitem' => ['plan'], 'line_item' => ['plan'], 'subscription' => ['plan', 'quantity'], 'subscription_item' => ['plan']];

    private static ?Spec $spec = null;

    /** @var array<string, array{'x-parameters': array<string, list<string>>, 'x-expandable': array<string, array<string, string|null>>}> */
    private static array $extensions = [];

    /** @return list<string> The differences found. Empty when the response matches. */
    public static function differences(string $json, string $schemaName): array
    {
        $schema = self::spec()->components->schemas[$schemaName];
        assert($schema instanceof Schema);
        $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $differences = array_map(
            fn (string $field): string => "{$schemaName}.{$field} is not in the specification",
            array_values(array_diff(array_keys($body), array_keys($schema->properties), self::UNDOCUMENTED[$schemaName] ?? [])),
        );

        try {
            (new SchemaValidator)->validate($body, $schema);
        } catch (SchemaMismatch $mismatch) {
            $where = implode('.', $mismatch->dataBreadCrumb()?->buildChain() ?? []);
            $differences[] = "{$schemaName}.{$where}: {$mismatch->getMessage()}";
        }

        return $differences;
    }

    /**
     * Everything that is wrong with an answer, and with each object that it was asked to expand.
     *
     * @param  array<array-key, mixed>  $object
     * @return list<string>
     */
    public static function faults(array $object): array
    {
        $faults = [];
        if (in_array($object['object'] ?? null, ['list', 'search_result'], true)) {
            return array_merge(...array_map(self::faults(...), $object['data']));
        }
        $kind = (string) ($object['object'] ?? '');
        $links = self::expandable(ApiVersion::CURRENT)[$kind] ?? [];
        foreach ($object as $field => $value) {
            // The specification in this repository has only the ID of a linked object, so each one is checked on its own.
            if (is_array($value) && isset($value['object'], $value['id']) && is_string($links[$field] ?? null)) {
                $faults = [...$faults, ...self::faults($value)];
                $object[$field] = $value['id'];
            }
            if ($field === 'discounts' && is_array($value) && isset($value[0]['object'])) {
                $faults = [...$faults, ...self::faults(['object' => 'list', 'data' => $value])];
                $object[$field] = array_column($value, 'id');
            }
        }
        if (is_array($object['outcome']['rule'] ?? null)) { // The one linked object that does not say what it is.
            $object['outcome']['rule'] = $object['outcome']['rule']['id'];
        }
        $object = self::withoutLinked($object, $kind, $faults);
        $object = self::withoutUnlistedTransfers($object);
        $schema = ($object['deleted'] ?? false) === true ? "deleted_{$kind}" : $kind;
        if ($schema === 'financial_connections.session' && Version::isBefore('2023-10-16')) { // Stripe takes and shows transactions here too. Checked in Stripe test mode on 2026-12-29.
            $object['prefetch'] = array_values(array_diff($object['prefetch'] ?? [], ['transactions']));
        }
        if (($object['payment_method_options']['card']['request_three_d_secure'] ?? null) === 'challenge' && Version::isBefore('2023-10-16')) { // Stripe takes and shows it here too. Checked in Stripe test mode on 2026-12-30.
            $object['payment_method_options']['card']['request_three_d_secure'] = 'any';
        }
        if ($schema === 'issuing.authorization') { // The reason of a limit, which no list of Stripe names. Checked in Stripe test mode on 2026-12-31.
            $object['request_history'] = array_map(fn (array $one): array => ($one['reason'] ?? null) === 'authorization_controls' ? ['reason' => 'spending_controls'] + $one : $one, $object['request_history'] ?? []);
        }
        if ($schema === 'treasury.financial_account' && Version::isBefore('2026-09-30.endive')) { // Stripe shows the newest network here too. Checked in Stripe test mode on 2026-12-31.
            foreach ($object['financial_addresses'] ?? [] as $position => $address) {
                $object['financial_addresses'][$position]['supported_networks'] = array_values(array_diff($address['supported_networks'], ['rtp']));
            }
        }
        if ($schema === 'deleted_terminal.reader' && Version::isBefore('2026-02-25.clover')) { // Older versions show these too. Checked in Stripe test mode on 2026-12-29.
            unset($object['device_type'], $object['serial_number']);
        }

        if ($schema === 'account' && ($object['settings']['sepa_debit_payments'] ?? null) === []) { // An empty object, which older releases of stripe-php turn into a list.
            $object['settings']['sepa_debit_payments'] = (object) [];
        }
        if ($schema === 'account' && Version::isBefore('2023-10-16') && array_key_exists('display_name', $object['settings']['bacs_debit_payments'] ?? []) && $object['settings']['bacs_debit_payments']['display_name'] === null) {
            unset($object['settings']['bacs_debit_payments']['display_name']); // Stripe shows null, which this specification does not allow. Checked in Stripe test mode on 2026-12-31.
        }
        if (in_array($schema, ['payment_record', 'payment_attempt_record'], true)) { // Stripe shows both, although the specification has no words for them. Checked in Stripe test mode on 2026-12-30.
            $object['processor_details'] = ($object['processor_details']['type'] ?? null) === 'stripe' ? ['type' => 'custom'] : $object['processor_details'];
            if (is_array($object['shipping_details'] ?? null)) {
                $object['shipping_details']['address'] ??= (object) [];
            }
        }

        if ($schema === 'invoice' && Version::isBefore('2026-03-25.dahlia')) { // Stripe shows it as soon as there are payment records. Checked in Stripe test mode on 2026-12-30.
            unset($object['amount_paid_off_stripe']);
            foreach (array_keys($object['payments']['data'] ?? []) as $place) {
                if (($object['payments']['data'][$place]['payment']['type'] ?? null) === 'payment_record') {
                    $object['payments']['data'][$place]['payment'] = ['type' => 'payment_intent'];
                }
            }
        }

        return isset(self::spec()->components->schemas[$schema])
            ? [...$faults, ...self::differences((string) json_encode($object), $schema)]
            : [...$faults, "{$schema} is not in the specification of this repository"];
    }

    /**
     * Stripe names this network in every API version, but the specifications before 2026-07-29.dahlia do not list it. Checked in Stripe test
     * mode on 2026-12-28. The first specification also lacks the ways to send euros and dollars, which Stripe names there too. Checked on
     * 2026-12-30.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function withoutUnlistedTransfers(array $values): array
    {
        $isFirst = Version::isBefore('2023-10-16');
        $unlisted = ['chaps', ...($isFirst ? ['ach', 'domestic_wire_us', 'swift'] : [])];
        foreach ($values as $name => $value) {
            $values[$name] = match (true) {
                ! is_array($value) => $value,
                $name === 'supported_networks' && Version::isBefore('2026-07-29.dahlia') => array_values(array_diff($value, $unlisted)),
                $name === 'financial_addresses' && $isFirst && array_is_list($value) => self::withoutUnlistedTransfers(array_values(array_filter($value, fn (mixed $address): bool => ! in_array($address['type'] ?? null, ['aba', 'swift'], true)))),
                default => self::withoutUnlistedTransfers($value),
            };
        }

        return $values;
    }

    /**
     * The same for a linked object that is deeper in the answer, such as the rate of the shipping cost.
     *
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $faults
     * @return array<array-key, mixed>
     */
    private static function withoutLinked(array $values, string $path, array &$faults): array
    {
        $links = Specification::links($path, FakeVersion::from(ApiVersion::CURRENT)) ?? [];
        foreach ($values as $name => $value) {
            if (! is_array($value)) {
                continue;
            }
            if (isset($value['object'], $value['id']) && ! is_string($links[$name] ?? null)) { // A part of the answer, which can have links of its own.
                $values[$name] = self::withoutLinked($value, (string) $value['object'], $faults);
            } elseif (isset($value['object'], $value['id'])) {
                $faults = [...$faults, ...self::faults($value)];
                $values[$name] = $value['id'];
            } else {
                $values[$name] = self::withoutLinked($value, is_int($name) ? $path : "{$path}.{$name}", $faults);
            }
        }

        return $values;
    }

    /** @return list<string> */
    public static function fields(string $schemaName): array
    {
        $schema = self::spec()->components->schemas[$schemaName];
        assert($schema instanceof Schema);

        return array_keys($schema->properties);
    }

    /** Previews of Stripe are not in the specification. */
    public static function has(string $schemaName): bool
    {
        return isset(self::spec()->components->schemas[$schemaName]);
    }

    /** The part of a value that the specification has, all the way down. Stripe sends more than it documents. */
    public static function documented(mixed $value, string|Schema $schema): mixed
    {
        $schema = is_string($schema) ? self::spec()->components->schemas[$schema] : $schema;
        if (! is_array($value) || ! $schema instanceof Schema) {
            return $value;
        }
        if (array_is_list($value) && $schema->items instanceof Schema) {
            return array_map(fn (mixed $item): mixed => self::documented($item, $schema->items), $value);
        }
        foreach ($schema->anyOf ?? [] as $option) {
            if ($option instanceof Schema && $option->properties !== []) {
                return self::documented($value, $option);
            }
        }
        // An expanded object, of which the specification in this repository has only the ID.
        $own = self::spec()->components->schemas[(string) (is_string($value['object'] ?? null) ? $value['object'] : '')] ?? null;
        $schema = $schema->properties === [] && $own instanceof Schema ? $own : $schema;
        $known = $schema->properties === [] ? [] : array_intersect_key($value, $schema->properties);
        foreach ($known as $name => $part) {
            $known[$name] = self::documented($part, $schema->properties[$name]);
        }

        return $schema->properties === [] ? $value : $known;
    }

    /** @return array<string, list<string>> */
    public static function parameters(string $version): array
    {
        return self::extensions($version)['x-parameters'];
    }

    /**
     * What each object can expand, and the object that a field stands for when it holds an ID.
     *
     * @return array<string, array<string, string|null>>
     */
    public static function expandable(string $version): array
    {
        return self::extensions($version)['x-expandable'];
    }

    /**
     * What this repository added to a specification. It is kept, because reading a whole specification for every object is slow.
     *
     * @return array{'x-parameters': array<string, list<string>>, 'x-expandable': array<string, array<string, string|null>>}
     */
    private static function extensions(string $version): array
    {
        return self::$extensions[$version] ??= array_intersect_key(
            json_decode((string) file_get_contents(self::path($version)), true, 512, JSON_THROW_ON_ERROR),
            ['x-parameters' => true, 'x-expandable' => true],
        );
    }

    private static function spec(): Spec
    {
        return self::$spec ??= Reader::readFromJsonFile(self::path(ApiVersion::CURRENT));
    }

    private static function path(string $version): string
    {
        return __DIR__."/Fixtures/openapi/{$version}.json";
    }
}
