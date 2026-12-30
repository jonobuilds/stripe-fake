<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What kinds of things are sold, for taxes.
 *
 * Checked in Stripe test mode on 2026-12-30. The descriptions are the fake's own words.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/tax-codes
 */
final class TaxCodes implements Endpoints
{
    private const PATH = '/v1/tax_codes';

    /** What the names of the ones that are used most do not say. */
    private const DESCRIPTIONS = [
        'txcd_99999999' => 'Physical goods in general.',
        'txcd_20030000' => 'Services in general.',
        'txcd_10000000' => 'Services over the internet in general.',
        'txcd_10103000' => 'Online software for private people.',
        'txcd_10103001' => 'Online software for businesses.',
        'txcd_10401100' => 'Music and other sound to download and keep.',
        'txcd_35010000' => 'Printed books.',
        'txcd_92010001' => 'What it costs to send something.',
        'txcd_00000000' => 'Anything that is never taxed.',
    ];

    /** @var array<string, array{string, string|null}>|null */
    private static ?array $codes = null;

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::PATH);

                return Page::inOrder(
                    self::all(), fn (): bool => true, fn (Record $code): array => $code->toArray($version),
                    Parameters::ofPage($request), $request->path, fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'tax code', $id, $name),
                );
            },
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, self::show(self::ensure($id))->toArray($version));
            },
        ];
    }

    public static function ensure(string $code, string $param = 'tax_code'): string
    {
        return isset(self::codes()[$code]) ? $code : throw StripeError::rule("Invalid tax code `{$code}`. See https://stripe.com/docs/tax/tax-categories for the list of available tax codes.", $param); // Checked in Stripe test mode on 2026-12-30.
    }

    /** @return array<string, Record> */
    public static function all(): array
    {
        $all = [];
        foreach (array_keys(self::codes()) as $id) {
            $all[$id] = self::show($id);
        }

        return $all;
    }

    /** @return array<string, array{string, string|null}> The name of each, and whether where it is performed counts. */
    private static function codes(): array
    {
        /** @var array<string, array{string, string|null}> $codes */
        $codes = self::$codes ?? require __DIR__.'/tax-codes.php';

        return self::$codes = $codes;
    }

    private static function show(string $id): Record
    {
        [$name, $place] = self::codes()[$id];

        return new Record('tax_code', $id, null, ['name' => $name, 'description' => self::DESCRIPTIONS[$id] ?? "{$name}.", 'requirements' => $place === null ? null : ['performance_location' => $place]]);
    }
}
