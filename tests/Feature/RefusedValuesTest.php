<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiErrorException;

/*
 * Requests that Stripe refused in test mode on 2027-01-01, each with one value that is wrong, and what it said about them. They are in
 * tests/Fixtures/refused-values.json, for the newest API version.
 */

beforeEach(function () {
    onlySince('2026-12-16');
    $this->fake = StripeFake::install();
});

/** @return array<string, string> What the requests of the fixture name with an "@". */
function namedThere(StripeFake $fake): array
{
    $seller = $fake->connectAccount(country: 'US')->id;
    $on = ['requested' => true];
    $send = fn (string $path, array $params): string => stripe()->request('post', $path, $params, ['stripe_account' => $seller])->id;
    $money = fn (): string => $send('/v1/treasury/financial_accounts', ['supported_currencies' => ['usd'], 'features' => [
        'card_issuing' => $on, 'financial_addresses' => ['aba' => $on], 'intra_stripe_flows' => $on, 'outbound_payments' => ['ach' => $on, 'us_domestic_wire' => $on], 'outbound_transfers' => ['ach' => $on, 'us_domestic_wire' => $on],
    ]]);
    $home = ['line1' => '1 Main St', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111', 'country' => 'US'];
    $named = ['seller' => $seller, 'money' => $money(), 'money2' => $money()];
    $send('/v1/test_helpers/treasury/received_credits', ['financial_account' => $named['money'], 'network' => 'ach', 'amount' => 5_000_000, 'currency' => 'usd']);
    $named['holder'] = $send('/v1/issuing/cardholders', ['name' => 'Jenny Rosen', 'email' => 'jenny@example.com', 'phone_number' => '+14155550123', 'billing' => ['address' => $home]]);
    $named['card'] = $send('/v1/issuing/cards', ['cardholder' => $named['holder'], 'currency' => 'usd', 'type' => 'virtual', 'status' => 'active', 'financial_account' => $named['money']]);
    $named['a'] = stripe()->accounts->create(['type' => 'custom', 'country' => 'US', 'capabilities' => ['card_payments' => $on, 'transfers' => $on]])->id;

    return $named;
}

it('refuses a value as Stripe does', function (string $request) {
    ['method' => $method, 'path' => $path, 'account' => $account, 'given' => $given, 'refused' => $refused] = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/refused-values.json'), true)[$request];
    $named = namedThere($this->fake);
    $filled = fn (string $text): string => str_replace(array_map(fn (string $name): string => "@{$name}", array_keys($named)), array_values($named), $text);
    krsort($named); // The longer of two names first.
    $wrong = [];
    foreach ($refused as [$change, $message]) {
        parse_str(strtr($filled($given), ['+' => '%2B']), $params);
        parse_str(strtr($filled($change), ['+' => '%2B']), $changed);
        $said = null;
        try {
            stripe()->request(strtolower($method), $filled($path), array_replace($params, $changed), $account === null ? [] : ['stripe_account' => $filled($account)]);
        } catch (ApiErrorException $error) {
            $said = $error->getJsonBody()['error']['message'] ?? null;
        }
        if ($said !== $filled($message)) {
            $wrong[$change] = ['said' => $said, 'Stripe' => $message];
        }
    }

    expect($wrong)->toBe([]);
})->with(['locations of Terminal', 'configurations of Terminal', 'cardholders', 'cards of Issuing', 'physical cards of Issuing', 'authorizations of Issuing', 'outbound payments', 'outbound transfers', 'the list of Treasury transactions', 'the list of outbound payments', 'a connected account', 'persons of a connected account']);
