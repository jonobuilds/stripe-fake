<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests;

use cebe\openapi\Reader;
use cebe\openapi\spec\OpenApi as Spec;
use cebe\openapi\spec\Schema;
use League\OpenAPIValidation\Schema\Exception\SchemaMismatch;
use League\OpenAPIValidation\Schema\SchemaValidator;
use Stripe\Util\ApiVersion;

/** Checks a raw response against Stripe's specification for the API version in use. */
final class OpenApi
{
    private static ?Spec $spec = null;

    /** @return list<string> The differences found. Empty when the response matches. */
    public static function differences(string $json, string $schemaName): array
    {
        $schema = self::spec()->components->schemas[$schemaName];
        assert($schema instanceof Schema);
        $body = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $differences = array_map(
            fn (string $field): string => "{$schemaName}.{$field} is not in the specification",
            array_values(array_diff(array_keys($body), array_keys($schema->properties))),
        );

        try {
            (new SchemaValidator)->validate($body, $schema);
        } catch (SchemaMismatch $mismatch) {
            $where = implode('.', $mismatch->dataBreadCrumb()?->buildChain() ?? []);
            $differences[] = "{$schemaName}.{$where}: {$mismatch->getMessage()}";
        }

        return $differences;
    }

    /** @return list<string> */
    public static function fields(string $schemaName): array
    {
        $schema = self::spec()->components->schemas[$schemaName];
        assert($schema instanceof Schema);

        return array_keys($schema->properties);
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
        $known = $schema->properties === [] ? [] : array_intersect_key($value, $schema->properties);
        foreach ($known as $name => $part) {
            $known[$name] = self::documented($part, $schema->properties[$name]);
        }

        return $schema->properties === [] ? $value : $known;
    }

    /** @return array<string, list<string>> */
    public static function parameters(string $version): array
    {
        return json_decode((string) file_get_contents(self::path($version)), true, 512, JSON_THROW_ON_ERROR)['x-parameters'];
    }

    /**
     * What each object can expand, and the object that a field stands for when it holds an ID.
     *
     * @return array<string, array<string, string|null>>
     */
    public static function expandable(string $version): array
    {
        return json_decode((string) file_get_contents(self::path($version)), true, 512, JSON_THROW_ON_ERROR)['x-expandable'];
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
