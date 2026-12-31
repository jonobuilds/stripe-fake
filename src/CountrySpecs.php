<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What Stripe supports in each country, as an account in the United States sees it.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/country_specs
 */
final class CountrySpecs implements Endpoints
{
    private const PATH = '/v1/country_specs';

    /** Every code of ISO 3166-1, and the one that Stripe has for Kosovo. */
    private const COUNTRIES = 'AC AD AE AF AG AI AL AM AO AQ AR AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CD CF CG CH CI CK CL CM CN CO CR CV CW CY CZ '
        .'DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HN HR HT HU ID IE IL IM IN IO IQ IS IT JE JM JO JP KE KG KH KI KM KN KR KW KY KZ '
        .'LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MK ML MM MN MO MQ MR MS MT MU MV MW MX MY MZ NA NC NE NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PY QA RE RO RS RU RW '
        .'SA SB SC SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SZ TA TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG US UY UZ VA VC VE VG VN VU WF WS XK YE YT ZA ZM ZW';

    /** @var array{currencies: string, countries: string, banks: list<array<string, string>>, needs: list<array<string, array<string, string>>>, specs: array<string, array{string, string, string, int, int, string}>}|null */
    private static ?array $data = null;

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => function (RecordedRequest $request, ApiVersion $version): Response {
                Input::read($request, $version, 'GET '.self::PATH);

                return Page::inOrder(
                    self::all(), fn (): bool => true, fn (Record $spec): array => $spec->toArray($version),
                    Parameters::ofPage($request), $request->path, fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'country spec', $id, $name),
                );
            },
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');
                $code = strtoupper($id);
                if (! self::isCountry($code)) {
                    throw StripeError::unknownCountry($id);
                }

                return new Response(200, (self::all()[$code] ?? throw StripeError::rule("Stripe does not support {$code} for your account.", 'country'))->toArray($version));
            },
        ];
    }

    /** Whether it is the code of a country, whatever Stripe supports there. */
    public static function isCountry(string $code): bool
    {
        return preg_match('/^[A-Z]{2}$/D', strtoupper($code)) === 1 && str_contains(self::COUNTRIES, strtoupper($code));
    }

    /** @return array<string, Record> By code, in the order of Stripe. */
    public static function all(): array
    {
        $data = self::data();
        $all = [];
        foreach ($data['specs'] as $code => [$currency, $currencies, $countries, $banks, $needs, $methods]) {
            $all[$code] = new Record('country_spec', $code, null, [
                'default_currency' => $currency,
                'supported_bank_account_currencies' => (object) array_map(self::words(...), $data['banks'][$banks]),
                'supported_payment_currencies' => self::read($currencies, $data['currencies']),
                'supported_payment_methods' => self::words($methods),
                'supported_transfer_countries' => self::read($countries, $data['countries']),
                'verification_fields' => array_map(fn (array $of): array => array_map(self::words(...), $of), $data['needs'][$needs]),
            ]);
        }

        return $all;
    }

    /** @return array{currencies: string, countries: string, banks: list<array<string, string>>, needs: list<array<string, array<string, string>>>, specs: array<string, array{string, string, string, int, int, string}>} */
    private static function data(): array
    {
        /** @var array{currencies: string, countries: string, banks: list<array<string, string>>, needs: list<array<string, array<string, string>>>, specs: array<string, array{string, string, string, int, int, string}>} $data */
        $data = self::$data ?? require __DIR__.'/country-specs.php';

        return self::$data = $data;
    }

    /** @return list<string> */
    private static function read(string $list, string $all): array
    {
        if ($list[0] === '=') {
            return self::words(substr($list, 1));
        }
        [$first, $missing] = explode('-', $list, 2);

        return [...self::words($first), ...array_values(array_diff(self::words($all), self::words($first), self::words($missing)))];
    }

    /** @return list<string> */
    private static function words(string $list): array
    {
        return $list === '' ? [] : explode(' ', $list);
    }
}
