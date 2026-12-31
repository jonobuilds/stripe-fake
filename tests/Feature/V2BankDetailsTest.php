<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    onlySince('2026-10-28');
    $this->fake = StripeFake::install();
});

describe('what a bank account needs in each country', function () {
    beforeEach(function () {
        $this->path = '/v2/money_management/payout_methods_bank_account_spec';
    });

    it('names the fields', function () {
        $answer = belowV2('get', $this->path.'?'.http_build_query(['countries' => ['GB', 'US', 'US']]));

        expect(array_keys($answer['countries']))->toBe(['GB', 'US'])
            ->and($answer['livemode'])->toBeFalse()
            ->and($answer['countries']['US']['fields'][1])->toBe([
                'currencies' => null, 'local_name' => 'routing_number', 'local_name_human' => ['content' => 'Routing Number', 'localization_key' => 'payout_methods.bank_account.routing_number'],
                'max_length' => 9, 'min_length' => 9, 'placeholder' => '110000000', 'stripe_name' => 'routing_number',
                'validation_regex' => '\A(01|02|03|04|05|06|07|08|09|10|11|12|21|22|23|24|25|26|27|28|29|30|31|32)[0-9]{7}\z',
            ])
            ->and(belowV2('get', $this->path)['countries'])->toHaveCount(129);
    });

    it('refuses other countries', function (string $country, array $error) {
        expect(errorBelowV2(fn () => belowV2('get', $this->path.'?'.http_build_query(['countries' => ['US', $country]]))))->toBe($error);
    })->with([
        'no country' => ['ZZ', [400, 'invalid_fields', "Some fields in the request were invalid: 'countries: Invalid or unrecognized country code ZZ. Must be a valid two-letter ISO 3166 alpha-2 country code.'"]],
        'one that Stripe does not pay' => ['RU', [400, 'invalid_country_code', 'Country codes RU are invalid or not supported.']],
    ]);
});

it('gives a receipt once you ask for one', function () {
    $this->fake->hasFinancialAccount(['usd' => 5000]);
    $from = belowV2('get', '/v2/money_management/financial_accounts')['data'][0]['id'];
    $address = belowV2('post', '/v2/money_management/financial_addresses', ['financial_account' => $from, 'type' => 'bank_account', 'bank_account' => ['currency' => 'usd', 'country' => 'us']]);
    belowV2('post', "/v2/money_management/test_helpers/financial_addresses/{$address['id']}/credit", ['amount' => ['value' => 100, 'currency' => 'usd'], 'network' => 'ach']);
    [$transaction] = belowV2('get', '/v2/money_management/transactions')['data'];
    $path = "/v2/money_management/transactions/{$transaction['id']}";

    expect($transaction['regulatory_receipt'])->toMatchArray(['status' => 'not_applicable'])
        ->and(belowV2('post', "{$path}/refresh_regulatory_receipt")['regulatory_receipt'])->toHaveKeys(['url', 'url_expires_at'])->toMatchArray(['status' => 'available'])
        ->and(belowV2('get', '/v2/money_management/transactions')['data'][0]['regulatory_receipt']['status'])->toBe('available');

    $this->fake->timePasses('1 hour');
    expect(belowV2('get', $path)['regulatory_receipt']['status'])->toBe('url_expired');
});

it('says which money is insured', function (array $balance, string $country, array $insured) {
    $id = $this->fake->hasFinancialAccount($balance, $country);
    $path = "/v2/money_management/financial_accounts/{$id}";

    expect(belowV2('get', $path)['storage']['deposit_insurance_eligibility'] ?? null)->toBeNull()
        ->and(belowV2('get', "{$path}?include[0]=storage.deposit_insurance_eligibility")['storage']['deposit_insurance_eligibility'])->toBe($insured);
})->with([
    'dollars' => [['usd' => 1, 'eur' => 1], 'US', [['bank_name' => 'fifth_third', 'currencies' => ['usd'], 'type' => 'fdic_passthrough']]],
    'pounds' => [['gbp' => 1], 'GB', []],
]);

it('reads the bank details from a British IBAN', function () {
    $recipient = belowV2('post', '/v2/core/accounts', ['contact_email' => 'jenny@example.com', 'identity' => ['country' => 'gb', 'entity_type' => 'individual'], 'configuration' => ['recipient' => ['capabilities' => ['bank_accounts' => ['fps' => ['requested' => true]]]]]])['id'];
    $made = belowV2('post', '/v2/core/vault/gb_bank_accounts', ['iban' => 'GB82 STRP 1088 0000 0123 45', 'currency' => 'gbp'], ['stripe_context' => $recipient]);

    expect($made)->toMatchArray(['last4' => '2345', 'sort_code' => '108800']);
});

it('takes the amounts of the microdeposits', function (array $given, ?string $code) {
    $path = '/v2/core/vault/us_bank_accounts';
    $id = belowV2('post', $path, ['account_number' => '000123456789', 'routing_number' => '110000000', 'currency' => 'usd'])['id'];
    belowV2('post', "{$path}/{$id}/send_microdeposits");
    $confirm = fn (): array => belowV2('post', "{$path}/{$id}/confirm_microdeposits", $given);

    $code === null ? expect($confirm()['verification']['status'])->toBe('verified') : expect(errorBelowV2($confirm)[1])->toBe($code);
})->with([
    'right' => [['amounts' => [45, 32]], null],
    'wrong' => [['amounts' => [10, 11]], 'us_bank_account_confirm_microdeposits_failure'],
]);
