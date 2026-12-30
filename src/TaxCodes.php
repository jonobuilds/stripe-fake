<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What kinds of things are sold, for taxes. Stripe has hundreds of them, and the fake shows the ones that are used most.
 *
 * Checked in Stripe test mode on 2026-12-28. The descriptions are the fake's own words.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/tax-codes
 */
final readonly class TaxCodes implements Endpoints
{
    private const PATH = '/v1/tax_codes';

    private const CODES = [
        'txcd_99999999' => ['General - Tangible Goods', 'Physical goods in general.'],
        'txcd_20030000' => ['General - Services', 'Services in general.'],
        'txcd_10000000' => ['General - Electronically Supplied Services', 'Services over the internet in general.'],
        'txcd_10103000' => ['Software as a service (SaaS) - personal use', 'Online software for private people.'],
        'txcd_10103001' => ['Software as a service (SaaS) - business use', 'Online software for businesses.'],
        'txcd_10401100' => ['Digital Audio Works - downloaded - non subscription - with permanent rights', 'Music and other sound to download and keep.'],
        'txcd_35010000' => ['Books', 'Printed books.'],
        'txcd_92010001' => ['Shipping', 'What it costs to send something.'],
        'txcd_00000000' => ['Nontaxable', 'Anything that is never taxed.'],
    ];

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::PATH);
                $all = array_map(fn (string $id): Record => self::show($id), array_keys(self::CODES));

                return Page::inOrder(
                    array_column($all, null, 'id'), fn (): bool => true, fn (Record $code): array => $code->toArray($version),
                    Parameters::ofPage($request), $request->path, fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'tax code', $id, $name),
                );
            },
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');
                if (! isset(self::CODES[self::ensure($id)])) {
                    throw Exceptions\UnsupportedRequest::endpoint($request->method, $request->path);
                }

                return new Response(200, self::show($id)->toArray($version));
            },
        ];
    }

    public static function ensure(string $code, string $param = 'tax_code'): string
    {
        return preg_match('/^txcd_\d{8}$/', $code) === 1 ? $code : throw StripeError::rule("{$code} is not a tax code. See https://docs.stripe.com/tax/tax-codes for all of them.", $param);
    }

    private static function show(string $id): Record
    {
        [$name, $description] = self::CODES[$id];

        return new Record('tax_code', $id, null, ['name' => $name, 'description' => $description, 'requirements' => $id === 'txcd_00000000' ? null : ['performance_location' => 'optional']]);
    }
}
