<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What Stripe asks for in a bank account of each country that takes payouts. Checked in Stripe test mode on 2026-12-30, with every country code.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/money-management/payout-methods-bank-account-specs
 */
final readonly class BankAccountSpecs implements Endpoints
{
    private const PATH = '/v2/money_management/payout_methods_bank_account_spec';

    /** Countries that Stripe knows, and does not pay. It does not recognise any other code. */
    private const UNPAID = 'AD AF AI AQ AS AW AX BF BI BL BM BQ BV BY CC CD CF CG CK CM CU CV CW CX DJ DM EH ER FK FM FO GD GE GF GG GL GN GP GQ GS GU GW HM HT IM IO IQ IR JE KG KI KM KN KP LB LR LS LY ME MF MH ML MM MP MQ MR MS MV MW NC NF NP NR NU PF PM PN PR PS PW RE RU SB SC SD SH SJ SL SO SR SS ST SX SY SZ TC TD TF TG TJ TK TL TM TO TV UA UG UM VA VC VE VG VI VU WF WS YE YT ZM ZW';

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return ['GET '.self::PATH => $this->show(...)];
    }

    private function show(RecordedRequest $request, ApiVersion $version): Response
    {
        $asked = $request->params['countries'] ?? null;
        $given = JsonInput::read(is_string($asked) ? $request->without('countries')->with(['countries' => [$asked]]) : $request, $version, 'GET '.self::PATH);
        /** @var array<string, list<array{string, string, string, int, int, string, string, list<string>|null}>> $all */
        $all = require __DIR__.'/bank-account-fields.php';
        $wanted = array_values(array_unique(Tree::words($given, 'countries')));
        $unpaid = explode(' ', self::UNPAID);
        foreach ($wanted as $country) {
            if (! isset($all[$country]) && ! in_array($country, $unpaid, true)) {
                throw StripeError::invalidFields(['countries' => "Invalid or unrecognized country code {$country}. Must be a valid two-letter ISO 3166 alpha-2 country code."]);
            }
        }
        $refused = array_intersect($wanted, $unpaid);
        if ($refused !== []) {
            throw StripeError::belowV2(400, 'invalid_country_code', 'Country codes '.implode(', ', $refused).' are invalid or not supported.');
        }

        return new Response(200, [
            'object' => 'v2.money_management.payout_methods_bank_account_spec',
            'countries' => array_map(
                fn (array $fields): array => ['fields' => array_map(fn (array $field): array => [
                    'currencies' => $field[7], 'local_name' => $field[0], 'local_name_human' => ['content' => $field[1], 'localization_key' => "payout_methods.bank_account.{$field[0]}"],
                    'max_length' => $field[4], 'min_length' => $field[3], 'placeholder' => $field[5], 'stripe_name' => $field[2], 'validation_regex' => $field[6],
                ], $fields)],
                $wanted === [] ? $all : array_intersect_key($all, array_flip($wanted)),
            ),
            'livemode' => false,
        ]);
    }
}
