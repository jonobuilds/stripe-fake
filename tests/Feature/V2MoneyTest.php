<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;

const MONEY_BELOW_V2 = '/v2/money_management';

beforeEach(function () {
    onlySince('2026-10-28');
    $this->fake = StripeFake::install();
});

/** Somebody that you send payouts to. */
function payoutRecipient(string $country = 'us', array $capabilities = ['bank_accounts' => ['ach' => ['requested' => true]]], array $identity = []): array
{
    $address = $country === 'us' ? ['address' => ['country' => 'us', 'city' => 'Brothers', 'line1' => '27 Fredrick Ave', 'postal_code' => '97712', 'state' => 'OR']] : [];

    return belowV2('post', '/v2/core/accounts', [
        'contact_email' => 'jenny@example.com', 'include' => ['configuration.recipient', 'identity', 'requirements'],
        'identity' => $identity + ['country' => $country, 'entity_type' => 'individual', 'individual' => ['given_name' => 'Jenny', 'surname' => 'Rosen'] + $address],
        'configuration' => ['recipient' => ['capabilities' => $capabilities]],
    ]);
}

function payoutMethodOf(string $recipient, array $data = ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => '000123456789', 'routing_number' => '110000000']]): string
{
    return belowV2('post', MONEY_BELOW_V2.'/outbound_setup_intents', ['payout_method_data' => $data], ['stripe_context' => $recipient])['payout_method']['id'];
}

/** @return array{string, string} The recipient, who can be paid, and the payout method. */
function readyRecipient(StripeFake $fake): array
{
    $recipient = payoutRecipient()['id'];
    $fake->connectedAccount($recipient)->finishesOnboarding();

    return [$recipient, payoutMethodOf($recipient)];
}

/** One in Great Britain with the sort code that a payout from there needs. */
function britishMoney(StripeFake $fake, int $pence = 5000): string
{
    $id = $fake->hasFinancialAccount(['gbp' => $pence], 'GB');
    belowV2('post', MONEY_BELOW_V2.'/financial_addresses', ['financial_account' => $id, 'type' => 'bank_account', 'bank_account' => ['currency' => 'gbp', 'country' => 'gb']]);

    return $id;
}

/** @return array{string, string} */
function britishRecipient(string $number = '00012345', array $identity = []): array
{
    $recipient = payoutRecipient('gb', ['bank_accounts' => ['fps' => ['requested' => true]]], $identity)['id'];

    return [$recipient, payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'GB', 'currency' => 'gbp', 'account_number' => $number, 'routing_number' => '108800']])];
}

/** @return array{string, string} Somebody in another country with one of Stripe's test accounts there. */
function foreignRecipient(string $country, string $currency, string $number, array $with = [], string $network = 'local'): array
{
    $recipient = payoutRecipient(strtolower($country), ['bank_accounts' => [$network => ['requested' => true]]])['id'];
    test()->fake->connectedAccount($recipient)->finishesOnboarding();

    return [$recipient, payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => $country, 'currency' => $currency, 'account_number' => $number] + $with])];
}

function payoutOf(string $from, string $recipient, ?string $method, int $value = 1000, string $currency = 'usd', array $more = []): array
{
    return $more + [
        'amount' => ['value' => $value, 'currency' => $currency], 'from' => ['financial_account' => $from, 'currency' => $currency],
        'to' => array_filter(['recipient' => $recipient, 'payout_method' => $method, 'currency' => $currency]),
    ];
}

/** @return array<string, int> */
function partsOfBalance(string $id, string $currency = 'usd'): array
{
    return array_map(fn (array $part): int => $part[$currency]['value'], belowV2('get', MONEY_BELOW_V2."/financial_accounts/{$id}")['balance']);
}

/** @return list<string> */
function moneyEvents(string $about): array
{
    return array_reverse(array_values(array_map(
        fn (array $event): string => preg_replace('/^v2\.money_management\./', '', $event['type']),
        array_filter(thinEvents('?limit=100')['data'], fn (array $event): bool => ($event['related_object']['id'] ?? null) === $about),
    )));
}

/** @return array{int, string|null} */
function moneyError(Closure $call): array
{
    return array_slice(errorBelowV2($call), 0, 2);
}

// https://docs.stripe.com/global-payouts/recipient-creation Checked in Stripe test mode on 2026-12-29, except that a check ends.
describe('recipients of payouts below v2', function () {
    it('asks for what is missing', function (string $country, array $identity, array $needed, string $status) {
        $account = payoutRecipient($country, ['bank_accounts' => [$country === 'gb' ? 'fps' : 'ach' => ['requested' => true]]], $identity);

        expect(neededBelowV2($account))->toEqualCanonicalizing($needed)
            ->and($account['configuration']['recipient']['capabilities']['bank_accounts'][$country === 'gb' ? 'fps' : 'ach']['status'])->toBe($status);
    })->with([
        'nothing known' => ['gb', ['country' => 'gb', 'entity_type' => null, 'individual' => null], ['identity.entity_type'], 'restricted'],
        'a person without a name' => ['gb', ['country' => 'gb', 'entity_type' => 'individual', 'individual' => ['email' => 'sam@example.com']], ['identity.individual.given_name', 'identity.individual.surname'], 'restricted'],
        'a company without a name' => ['gb', ['country' => 'gb', 'entity_type' => 'company', 'individual' => null], ['identity.business_details.registered_name'], 'restricted'],
        'a person in Great Britain' => ['gb', [], [], 'active'],
        'a person in the US' => ['us', [], ['recipient.recipient_verification'], 'pending'],
        'a person in the US without an address' => ['us', ['country' => 'us', 'entity_type' => 'individual', 'individual' => ['given_name' => 'Jenny', 'surname' => 'Rosen']], [
            'identity.individual.address.city', 'identity.individual.address.line1', 'identity.individual.address.postal_code', 'identity.individual.address.state', 'recipient.recipient_verification',
        ], 'restricted'],
    ]);

    it('becomes active after the check', function () {
        $recipient = payoutRecipient()['id'];
        $this->fake->connectedAccount($recipient)->finishesOnboarding();
        $account = belowV2('get', "/v2/core/accounts/{$recipient}?include[0]=configuration.recipient&include[1]=requirements");

        expect($account['configuration']['recipient']['capabilities']['bank_accounts']['ach'])->toMatchArray(['status' => 'active', 'status_details' => []])
            ->and(neededBelowV2($account))->toBe([]);
    });

    it('cannot get another capability', function () {
        $call = fn () => payoutRecipient('gb', ['bank_accounts' => ['fps' => ['requested' => true]], 'stripe_balance' => ['stripe_transfers' => ['requested' => true]]]);

        expect(moneyError($call))->toBe([400, 'invalid_fields']);
    });

    it('says where a network does not work', function () {
        expect(payoutRecipient('gb', ['bank_accounts' => ['ach' => ['requested' => true]]])['configuration']['recipient']['capabilities']['bank_accounts']['ach'])
            ->toMatchArray(['status' => 'unsupported', 'status_details' => [['code' => 'unsupported_country', 'resolution' => 'no_resolution']]]);
    });

    it('is not an account of v1', function () {
        $recipient = payoutRecipient()['id'];

        expect(errorBelowV2(fn () => stripe()->accounts->retrieve($recipient))[1])->toBe('v2_account_missing_configuration');
    });

    it('keeps its payout methods to itself', function () {
        [$recipient, $method] = britishRecipient();

        expect(belowV2('get', MONEY_BELOW_V2.'/payout_methods', null, ['stripe_context' => $recipient])['data'])->toHaveCount(1)
            ->and(belowV2('get', MONEY_BELOW_V2.'/payout_methods')['data'])->toBe([])
            ->and(moneyError(fn () => belowV2('get', MONEY_BELOW_V2."/payout_methods/{$method}")))->toBe([404, 'invalid_object_id']);
    });

    it('has a payout method for each currency by default', function () {
        [$recipient, $method] = britishRecipient();
        $set = fn (string $id) => belowV2('post', "/v2/core/accounts/{$recipient}", ['defaults' => ['payout_methods' => ['gbp' => $id]], 'include' => ['defaults']]);

        expect(errorBelowV2(fn () => $set('gbba_test_none')))->toBe([400, 'invalid_fields', "Some fields in the request were invalid: 'defaults.payout_methods: Invalid payout method ID.'"])
            ->and($set($method)['defaults']['payout_methods'])->toBe(['gbp' => $method])
            ->and(moneyError(fn () => belowV2('post', MONEY_BELOW_V2."/payout_methods/{$method}/archive", null, ['stripe_context' => $recipient])))->toBe([400, 'default_payout_method_cannot_be_archived']);
    });

    it('is gone once it is closed', function () {
        [$recipient] = britishRecipient();
        belowV2('post', "/v2/core/accounts/{$recipient}/close", ['applied_configurations' => ['recipient']]);

        expect(moneyError(fn () => belowV2('get', MONEY_BELOW_V2.'/payout_methods', null, ['stripe_context' => $recipient])))->toBe([403, 'forbidden']);
    });
});

// https://docs.stripe.com/global-payouts/manage-payouts The balances follow its table of transaction entries. Not checked in Stripe test mode.
describe('outbound payments below v2', function () {
    it('takes the money at once', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $payment = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method, more: ['metadata' => ['order' => '1']]));

        expect($payment)->toMatchArray([
            'amount' => ['value' => 1000, 'currency' => 'usd'], 'status' => 'processing', 'cancelable' => true, 'statement_descriptor' => 'STRIPE', 'metadata' => ['order' => '1'],
            'recipient_notification' => ['setting' => 'configured'], 'from' => ['debited' => ['value' => 1000, 'currency' => 'usd'], 'financial_account' => $from],
        ])->and($payment['id'])->toStartWith('obp_test_')
            ->and($payment['to'])->toMatchArray(['credited' => ['value' => 1000, 'currency' => 'usd'], 'payout_method' => $method, 'recipient' => $recipient])
            ->and(partsOfBalance($from))->toBe(['available' => 4000, 'inbound_pending' => 0, 'outbound_pending' => 1000]);
    });

    it('ends as the bank decides', function (Closure $end, string $status, ?array $details, array $balance, array $events) {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method))['id'];
        $end($this->fake->outboundPayment($id), $id);
        $payment = belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$id}");

        expect($payment['status'])->toBe($status)
            ->and($payment['cancelable'])->toBe($status === 'processing')
            ->and($payment['status_details'] === null ? null : array_filter($payment['status_details']))->toBe($details)
            ->and(partsOfBalance($from))->toBe(array_combine(['available', 'inbound_pending', 'outbound_pending'], $balance))
            ->and(moneyEvents($id))->toBe(array_map(fn (string $event): string => "outbound_payment.{$event}", ['created', ...$events]));
    })->with([
        'reviewed' => [fn ($payment) => $payment->isReviewed(), 'processing', ['processing' => ['reason' => 'under_review']], [4000, 0, 1000], ['under_review']],
        'posted' => [fn ($payment) => $payment->posts(), 'posted', null, [4000, 0, 0], ['posted']],
        'failed' => [fn ($payment) => $payment->fails(), 'failed', ['failed' => ['reason' => 'payout_method_declined']], [5000, 0, 0], ['failed']],
        'cancelled' => [fn ($payment, $id) => belowV2('post', MONEY_BELOW_V2."/outbound_payments/{$id}/cancel"), 'canceled', null, [5000, 0, 0], ['canceled']],
        'returned' => [function ($payment) {
            $payment->posts();
            $payment->isReturned('payout_method_closed');
        }, 'returned', ['returned' => ['reason' => 'payout_method_closed']], [5000, 0, 0], ['posted', 'returned']],
    ]);

    it('has a transaction for the payout and one for its return', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method))['id'];
        $this->fake->outboundPayment($id)->posts();
        $this->fake->outboundPayment($id)->isReturned();
        [$return, $payment] = belowV2('get', MONEY_BELOW_V2."/transactions?flow={$id}")['data'];
        $entries = belowV2('get', MONEY_BELOW_V2."/transaction_entries?transaction={$payment['id']}")['data'];

        expect([$payment['category'], $payment['status'], $payment['amount']['value']])->toBe(['outbound_payment', 'posted', -1000])
            ->and([$return['category'], $return['status'], $return['amount']['value']])->toBe(['outbound_payment_reversal', 'posted', 1000])
            ->and($entries)->toHaveCount(2);
    });

    it('is refused', function (Closure $change, string $code) {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $call = fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', $change(payoutOf($from, $recipient, $method)));

        expect(moneyError($call))->toBe([400, $code])->and(partsOfBalance($from)['available'])->toBe(5000);
    })->with([
        'too little money' => [fn ($given) => ['amount' => ['value' => 5001, 'currency' => 'usd']] + $given, 'insufficient_funds'],
        'no such financial account' => [fn ($given) => ['from' => ['financial_account' => 'fa_test_none', 'currency' => 'usd']] + $given, 'invalid_fields'],
        'no such recipient' => [fn ($given) => ['to' => ['recipient' => 'acct_none']] + $given, 'to_recipient_not_found'],
        'no such payout method' => [fn ($given) => array_replace_recursive($given, ['to' => ['payout_method' => 'usba_test_none']]), 'payout_method_invalid'],
        'no default' => [fn ($given) => ['to' => ['recipient' => $given['to']['recipient']]] + $given, 'default_payout_method_config_not_found'],
        'a network of another country' => [fn ($given) => array_replace_recursive($given, ['to' => ['payout_method_options' => ['bank_account' => ['preferred_networks' => ['fps']]]]]), 'network_not_supported_for_payout_method'],
        'a network that was not asked for' => [fn ($given) => array_replace_recursive($given, ['to' => ['payout_method_options' => ['bank_account' => ['preferred_networks' => ['rtp']]]]]), 'recipient_capability_not_active'],
        'an amount above the limit' => [fn ($given) => ['amount' => ['value' => 100_000_001, 'currency' => 'usd']] + $given, 'amount_too_large_for_payout_method'],
    ]);

    it('needs an active capability', function () {
        $recipient = payoutRecipient()['id'];
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $call = fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, payoutMethodOf($recipient)));

        expect(moneyError($call))->toBe([400, 'recipient_capability_not_active']);
    });

    it('is cancelled once, and not after it was posted', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $make = fn (): string => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method))['id'];
        $cancel = fn (string $id) => belowV2('post', MONEY_BELOW_V2."/outbound_payments/{$id}/cancel");
        [$cancelled, $posted] = [$make(), $make()];
        $cancel($cancelled);
        $this->fake->outboundPayment($posted)->posts();

        expect(moneyError(fn () => $cancel($cancelled)))->toBe([400, 'outbound_payment_already_canceled'])
            ->and(moneyError(fn () => $cancel($posted)))->toBe([400, 'outbound_payment_not_cancelable'])
            ->and(fn () => $this->fake->outboundPayment($posted)->fails())->toThrow(StripeFakeException::class)
            ->and(fn () => $this->fake->outboundPayment($posted)->isReturned('nonsense'))->toThrow(StripeFakeException::class, 'nonsense');
    });

    it('goes to a debit card', function () {
        onlySince('2026-12-16');
        $recipient = payoutRecipient('us', ['cards' => ['requested' => true]])['id'];
        $this->fake->connectedAccount($recipient)->finishesOnboarding();
        $debit = payoutMethodOf($recipient, ['type' => 'card', 'card' => ['number' => '4000056655665556', 'exp_month' => '12', 'exp_year' => '2040', 'currency' => 'usd']]);
        $credit = payoutMethodOf($recipient, ['type' => 'card', 'card' => ['number' => '4242424242424242', 'exp_month' => '12', 'exp_year' => '2040', 'currency' => 'usd']]);
        $from = $this->fake->hasFinancialAccount(['usd' => 2_000_000]);
        $pay = fn (string $card, int $value) => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $card, $value));

        expect($pay($debit, 999_900)['tracking_details'])->toMatchArray(['type' => 'card', 'status' => 'pending'])
            ->and(moneyError(fn () => $pay($debit, 999_901)))->toBe([400, 'amount_too_large_for_payout_method'])
            ->and(moneyError(fn () => $pay($credit, 100)))->toBe([400, 'card_payout_method_not_supported']);
    });

    it('changes the currency with the rate of the test', function () {
        [$recipient, $method] = foreignRecipient('FR', 'eur', 'FR1420041010050500013M02606');
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $pay = fn (string $currency = 'usd') => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method, more: [
            'amount' => ['value' => 1000, 'currency' => $currency], 'to' => ['recipient' => $recipient, 'payout_method' => $method],
        ]));

        $this->fake->hasExchangeRate('USD', 'EUR', '0.8000');
        $payment = $pay();
        expect($payment['from']['debited'])->toEqual(['value' => 1000, 'currency' => 'usd'])
            ->and($payment['to']['credited'])->toEqual(['value' => 800, 'currency' => 'eur'])
            ->and($pay('eur')['from']['debited'])->toEqual(['value' => 1250, 'currency' => 'usd'])
            ->and(partsOfBalance($from))->toBe(['available' => 2750, 'inbound_pending' => 0, 'outbound_pending' => 2250])
            ->and(fn () => $this->fake->hasExchangeRate('usd', 'eur', 'much'))->toThrow(StripeFakeException::class, 'not an exchange rate');
    });

    it('leaves Great Britain only with a payout intent', function () {
        [$recipient, $method] = foreignRecipient('DE', 'eur', 'DE89370400440532013000');
        $from = $this->fake->hasFinancialAccount(['eur' => 5000], 'GB');

        expect(fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method, currency: 'eur')))->toThrow(UnsupportedRequest::class, 'Create a payout intent');
        StripeFake::finish();
    });
});

// https://docs.stripe.com/global-payouts/testing#test-confirmation-of-payee Not checked in Stripe test mode, which needs a bank account number.
describe('the check of a name below v2', function () {
    it('answers as the test numbers say', function (string $number, array $names, string $result, ?string $matched) {
        [$recipient, $method] = britishRecipient($number, $names === [] ? [] : ['country' => 'gb', ...$names]);
        $check = belowV2('post', MONEY_BELOW_V2.'/recipient_verifications', ['recipient' => $recipient, 'payout_method' => $method]);

        expect($check)->toMatchArray(['match_result' => $result, 'status' => $result === 'match' ? 'verified' : 'awaiting_acknowledgement', 'recipient' => $recipient, 'payout_method' => $method])
            ->and($check['match_result_details']['matched_name'])->toBe($matched);
    })->with([
        'the right name' => ['00012345', [], 'match', 'Jenny Rosen'],
        'a similar name' => ['00012345', ['entity_type' => 'individual', 'individual' => ['given_name' => 'Jennifer', 'surname' => 'Rosen']], 'close_match', 'Jenny Rosen'],
        'the right name of a business' => ['00012345', ['entity_type' => 'company', 'business_details' => ['registered_name' => 'Best Cookie Co']], 'match', 'Best Cookie Co'],
        'a business with the name of a person' => ['00012345', ['entity_type' => 'company', 'business_details' => ['registered_name' => 'Jenny Rosen']], 'close_match', 'Jenny Rosen'],
        'another name' => ['00012345', ['entity_type' => 'individual', 'individual' => ['given_name' => 'Sam', 'surname' => 'Smith']], 'no_match', null],
        'a bank that does not answer' => ['90012345', [], 'unavailable', null],
        'another number' => ['12345678', [], 'match', 'Jenny Rosen'],
    ]);

    it('comes before a payout', function () {
        [$recipient, $method] = britishRecipient();
        $from = britishMoney($this->fake);
        $pay = fn (array $more = []) => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method, currency: 'gbp', more: $more));

        expect(moneyError(fn () => $pay()))->toBe([400, 'outbound_payment_recipient_verification_missing']);

        $check = belowV2('post', '/v2/test_helpers/money_management/recipient_verifications', ['recipient' => $recipient, 'payout_method' => $method, 'match_result' => 'close_match']);
        expect($check['match_result_details']['matched_name'])->toBe('Jenny Rosen close_match')
            ->and(moneyError(fn () => $pay(['recipient_verification' => $check['id']])))->toBe([400, 'outbound_payment_recipient_verification_awaiting_acknowledgement']);

        $acknowledge = fn () => belowV2('post', MONEY_BELOW_V2."/recipient_verifications/{$check['id']}/acknowledge");
        expect($acknowledge()['status'])->toBe('acknowledged')
            ->and(moneyError($acknowledge))->toBe([400, 'recipient_verification_not_acknowledgable'])
            ->and($pay(['recipient_verification' => $check['id']]))->toMatchArray(['status' => 'processing', 'recipient_verification' => $check['id']]);
    });

    it('expires when the name changes', function () {
        [$recipient, $method] = britishRecipient();
        $check = belowV2('post', MONEY_BELOW_V2.'/recipient_verifications', ['recipient' => $recipient, 'payout_method' => $method])['id'];
        belowV2('post', "/v2/core/accounts/{$recipient}", ['identity' => ['individual' => ['given_name' => 'Jen']]]);
        $from = britishMoney($this->fake);

        expect(belowV2('get', MONEY_BELOW_V2."/recipient_verifications/{$check}")['status'])->toBe('expired')
            ->and(moneyError(fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method, currency: 'gbp'))))->toBe([400, 'outbound_payment_recipient_verification_expired']);
    });
});

// https://docs.stripe.com/global-payouts/send-money#submit-a-payout-with-payoutintents Not checked in Stripe test mode.
describe('payout intents below v2', function () {
    it('goes from pending to posted', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $intent = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method));
        expect($intent['status'])->toBe('pending')->and($intent['id'])->toStartWith('poi_test_')->and(partsOfBalance($from)['available'])->toBe(5000);

        $this->fake->payoutIntent($intent['id'])->starts();
        $intent = belowV2('get', MONEY_BELOW_V2."/payout_intents/{$intent['id']}");
        expect($intent['status'])->toBe('processing')->and(partsOfBalance($from)['available'])->toBe(4000)
            ->and(belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$intent['latest_payout']['outbound_payment']}"))->toMatchArray(['payout_intent' => $intent['id'], 'status' => 'processing']);

        $this->fake->payoutIntent($intent['id'])->posts();
        expect(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$intent['id']}")['status'])->toBe('posted')
            ->and(moneyEvents($intent['id']))->toBe(['payout_intent.created', 'payout_intent.pending', 'payout_intent.processing', 'payout_intent.posted']);
    });

    it('is tried again after a failure', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method))['id'];
        $this->fake->payoutIntent($id)->fails('payout_method_does_not_exist');
        $intent = belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}");

        expect($intent['status'])->toBe('requires_action')
            ->and($intent['next_action'])->toMatchArray(['type' => 'handle_failure'])
            ->and($intent['next_action']['handle_failure']['failure_reason'])->toBe('payout_method_does_not_exist')
            ->and(partsOfBalance($from)['available'])->toBe(5000);

        $other = payoutMethodOf($recipient);
        $intent = belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}", ['to' => ['payout_method' => $other]]);
        expect($intent)->toMatchArray(['status' => 'pending', 'next_action' => null])->and($intent['to']['payout_method'])->toBe($other);
        $this->fake->payoutIntent($id)->posts();
        expect(belowV2('get', MONEY_BELOW_V2.'/outbound_payments')['data'])->toHaveCount(2);
    });

    it('needs the money when it starts', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 500]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method))['id'];
        $this->fake->payoutIntent($id)->starts();

        expect(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}")['next_action']['handle_failure']['failure_reason'])->toBe('insufficient_funds');
    });

    it('waits for you to confirm', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $intent = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, more: ['confirmation_method' => 'manual']));
        expect($intent['status'])->toBe('requires_action')->and($intent['next_action']['confirm'])->toBe(['fields_to_review' => ['estimated_fees'], 'reason' => 'manually_requested'])
            ->and(fn () => $this->fake->payoutIntent($intent['id'])->starts())->toThrow(StripeFakeException::class);

        $confirm = fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$intent['id']}/confirm");
        expect($confirm()['status'])->toBe('pending')->and(moneyError($confirm))->toBe([400, 'payout_intent_not_confirmable']);
    });

    it('checks the name itself', function () {
        [$recipient, $method] = britishRecipient('00012345', ['country' => 'gb', 'entity_type' => 'individual', 'individual' => ['given_name' => 'Jennifer', 'surname' => 'Rosen']]);
        $from = britishMoney($this->fake);
        $intent = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, currency: 'gbp'));

        expect($intent['next_action']['confirm'])->toBe(['fields_to_review' => ['recipient_verification'], 'reason' => 'automatically_required'])
            ->and($intent['recipient_verification']['match_result'])->toBe('close_match')
            ->and(belowV2('post', MONEY_BELOW_V2."/payout_intents/{$intent['id']}/confirm")['status'])->toBe('pending');
        $this->fake->payoutIntent($intent['id'])->posts();
        expect(partsOfBalance($from, 'gbp')['available'])->toBe(4000);
    });

    it('is cancelled', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method))['id'];
        $this->fake->payoutIntent($id)->starts();
        $cancel = fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}/cancel");

        expect($cancel()['status'])->toBe('canceled')->and(partsOfBalance($from)['available'])->toBe(5000)
            ->and(moneyError($cancel))->toBe([400, 'payout_intent_not_cancelable'])
            ->and(moneyError(fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}", ['description' => 'x'])))->toBe([400, 'payout_intent_cannot_be_modified']);
    });

    it('refuses a date', function (Closure $date, array $more, string $code) {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $call = fn () => belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, more: ['schedule_options' => ['execute_on' => $date()]] + $more));

        expect(moneyError($call))->toBe([400, $code]);
    })->with([
        'today' => [fn () => gmdate('Y-m-d'), [], 'payout_intent_scheduled_date_too_soon'],
        'after 180 days' => [fn () => gmdate('Y-m-d', time() + 182 * 86400), [], 'payout_intent_scheduled_date_exceed_maximum'],
        'with a confirmation' => [fn () => gmdate('Y-m-d', time() + 5 * 86400), ['confirmation_method' => 'manual'], 'manual_confirmation_not_supported_with_schedule_options'],
    ]);
});

// https://docs.stripe.com/treasury/add-funds Not checked in Stripe test mode.
describe('money into a financial account below v2', function () {
    it('comes from your own bank account', function (Closure $end, array $history, array $balance) {
        $to = $this->fake->hasFinancialAccount(['usd' => 0]);
        $bank = belowV2('post', '/v2/core/vault/us_bank_accounts', ['account_number' => '000123456789', 'routing_number' => '110000000', 'currency' => 'usd'])['id'];
        $make = fn () => belowV2('post', MONEY_BELOW_V2.'/inbound_transfers', ['amount' => ['value' => 700, 'currency' => 'usd'], 'from' => ['payment_method' => $bank, 'currency' => 'usd'], 'to' => ['financial_account' => $to, 'currency' => 'usd']]);
        expect(moneyError($make))->toBe([400, 'inbound_transfer_from_payment_method_unverified']);

        belowV2('post', "/v2/core/vault/us_bank_accounts/{$bank}/send_microdeposits");
        belowV2('post', "/v2/core/vault/us_bank_accounts/{$bank}/confirm_microdeposits", ['descriptor_code' => 'SM11AA']);
        $id = $make()['id'];
        expect(partsOfBalance($to))->toBe(['available' => 0, 'inbound_pending' => 700, 'outbound_pending' => 0]);
        $end($this->fake->inboundTransfer($id));

        expect(array_column(belowV2('get', MONEY_BELOW_V2."/inbound_transfers/{$id}")['transfer_history'], 'type'))->toBe(array_map(fn (string $step): string => "bank_debit_{$step}", ['queued', 'processing', ...$history]))
            ->and(partsOfBalance($to))->toBe(array_combine(['available', 'inbound_pending', 'outbound_pending'], $balance));
    })->with([
        'paid' => [fn ($transfer) => $transfer->succeeds(), ['succeeded'], [700, 0, 0]],
        'not paid' => [fn ($transfer) => $transfer->fails(), ['failed'], [0, 0, 0]],
        'taken back' => [function ($transfer) {
            $transfer->succeeds();
            $transfer->isReturned();
        }, ['succeeded', 'returned'], [0, 0, 0]],
    ]);

    it('comes after some days', function (string $number, string $end, array $balance) {
        $to = $this->fake->hasFinancialAccount(['usd' => 0]);
        $bank = belowV2('post', '/v2/core/vault/us_bank_accounts', ['account_number' => $number, 'routing_number' => '110000000', 'currency' => 'usd'])['id'];
        belowV2('post', "/v2/core/vault/us_bank_accounts/{$bank}/send_microdeposits");
        belowV2('post', "/v2/core/vault/us_bank_accounts/{$bank}/confirm_microdeposits", ['descriptor_code' => 'SM11AA']);
        $id = belowV2('post', MONEY_BELOW_V2.'/inbound_transfers', ['amount' => ['value' => 700, 'currency' => 'usd'], 'from' => ['payment_method' => $bank, 'currency' => 'usd'], 'to' => ['financial_account' => $to, 'currency' => 'usd']])['id'];
        $this->fake->timePasses('4 days');
        expect(partsOfBalance($to)['inbound_pending'])->toBe(700);
        $this->fake->timePasses('2 days');

        expect(array_column(belowV2('get', MONEY_BELOW_V2."/inbound_transfers/{$id}")['transfer_history'], 'type'))->toContain("bank_debit_{$end}")
            ->and(array_values(partsOfBalance($to)))->toBe($balance);
    })->with([
        'paid' => ['000123456789', 'succeeded', [700, 0, 0]],
        'not paid' => ['000111111112', 'failed', [0, 0, 0]],
        'taken back' => ['000111111113', 'returned', [0, 0, 0]],
    ]);

    it('comes from somebody else', function () {
        $to = $this->fake->hasFinancialAccount(['usd' => 100]);
        $address = belowV2('post', MONEY_BELOW_V2.'/financial_addresses', ['financial_account' => $to, 'type' => 'bank_account', 'bank_account' => ['currency' => 'usd', 'country' => 'us']]);
        belowV2('post', "/v2/money_management/test_helpers/financial_addresses/{$address['id']}/credit", ['amount' => ['value' => 900, 'currency' => 'usd'], 'network' => 'ach']);

        expect(partsOfBalance($to)['available'])->toBe(1000)
            ->and(belowV2('get', MONEY_BELOW_V2.'/received_credits')['data'][0])->toMatchArray(['financial_account' => $to, 'status' => 'succeeded', 'amount' => ['value' => 900, 'currency' => 'usd']]);
    });
});

// https://docs.stripe.com/global-payouts/send-money Not checked in Stripe test mode, except the errors for a setup intent.
describe('changes around payouts below v2', function () {
    it('keeps a payout intent when it refuses a change', function () {
        [$recipient, $method] = britishRecipient('12345678');
        $from = britishMoney($this->fake);
        $date = gmdate('Y-m-d', time() + 5 * 86400);
        $intent = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, currency: 'gbp', more: ['schedule_options' => ['execute_on' => $date]]));
        $other = payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'GB', 'currency' => 'gbp', 'account_number' => '90012345', 'routing_number' => '108800']]);
        $change = fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$intent['id']}", ['to' => ['payout_method' => $other], 'metadata' => ['a' => 'b']]);

        expect(moneyError($change))->toBe([400, 'schedule_options_incompatible_with_confirmation_required'])
            ->and(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$intent['id']}"))->toBe($intent);
    });

    it('does not schedule a payout that has to be confirmed', function () {
        [$recipient, $method] = britishRecipient('90012345');
        $from = britishMoney($this->fake);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, currency: 'gbp'))['id'];

        expect(moneyError(fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}", ['schedule_options' => ['execute_on' => gmdate('Y-m-d', time() + 5 * 86400)]])))
            ->toBe([400, 'schedule_options_incompatible_with_confirmation_required']);
    });

    it('looks again before the money leaves', function (Closure $change, string $reason) {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method))['id'];
        $change($recipient, $method);
        $this->fake->payoutIntent($id)->starts();

        expect(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}")['next_action']['handle_failure']['failure_reason'])->toBe($reason)
            ->and(partsOfBalance($from)['available'])->toBe(5000);
    })->with([
        'an archived payout method' => [fn ($recipient, $method) => belowV2('post', MONEY_BELOW_V2."/payout_methods/{$method}/archive", null, ['stripe_context' => $recipient]), 'payout_method_invalid'],
        'a closed recipient' => [fn ($recipient) => belowV2('post', "/v2/core/accounts/{$recipient}/close", ['applied_configurations' => ['recipient']]), 'account_not_configured_as_recipient'],
    ]);

    it('needs another check after the name changed', function () {
        [$recipient, $method] = britishRecipient('12345678');
        $from = britishMoney($this->fake);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, currency: 'gbp'))['id'];
        belowV2('post', "/v2/core/accounts/{$recipient}", ['identity' => ['individual' => ['given_name' => 'Jen']]]);

        expect(fn () => $this->fake->payoutIntent($id)->starts())->toThrow(StripeFakeException::class, 'another name')
            ->and(belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}/refresh_recipient_verification")['recipient_verification'])->toMatchArray(['match_result' => 'match'])
            ->and(moneyError(fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}/refresh_fx_quote")))->toBe([400, 'fx_quote_invalid_for_payout_intent_without_fx']);
        $this->fake->payoutIntent($id)->posts();
        expect(partsOfBalance($from, 'gbp')['available'])->toBe(4000);
    });

    it('does not try a scheduled payout again', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, more: ['schedule_options' => ['execute_on' => gmdate('Y-m-d', time() + 5 * 86400)]]))['id'];
        $this->fake->payoutIntent($id)->fails();

        expect(fn () => belowV2('post', MONEY_BELOW_V2."/payout_intents/{$id}/confirm"))->toThrow(UnsupportedRequest::class, 'scheduled');
        StripeFake::finish();
    });

    it('needs a financial address in Great Britain', function () {
        [$recipient, $method] = britishRecipient();
        $from = $this->fake->hasFinancialAccount(['gbp' => 5000], 'GB');

        expect(moneyError(fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method, currency: 'gbp'))))->toBe([400, 'financial_address_creation_required']);
    });

    it('needs a bank account in the country of the recipient', function () {
        $recipient = payoutRecipient('us', ['bank_accounts' => ['local' => ['requested' => true]]])['id'];
        $this->fake->connectedAccount($recipient)->finishesOnboarding();
        $method = payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'GB', 'currency' => 'gbp', 'account_number' => '00012345', 'routing_number' => '108800']]);

        expect(moneyError(fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf(britishMoney($this->fake), $recipient, $method, currency: 'gbp'))))->toBe([400, 'invalid_payout_method_country'])
            ->and(moneyError(fn () => belowV2('post', MONEY_BELOW_V2.'/recipient_verifications', ['recipient' => $recipient, 'payout_method' => $method])))->toBe([400, 'recipient_verification_invalid_payout_method_country']);
    });

    it('sends a wire', function () {
        $recipient = payoutRecipient('us', ['bank_accounts' => ['fedwire' => ['requested' => true]]])['id'];
        $this->fake->connectedAccount($recipient)->finishesOnboarding();
        $from = $this->fake->hasFinancialAccount(['usd' => 200_000_000]);
        $wire = fn (string $method) => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', array_replace_recursive(
            payoutOf($from, $recipient, $method, 150_000_000), ['to' => ['payout_method_options' => ['bank_account' => ['preferred_networks' => ['fedwire']]]]],
        ));
        $without = payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => '007123456789', 'routing_number' => '110000000']]);

        expect($wire(payoutMethodOf($recipient))['status'])->toBe('processing')
            ->and(fn () => $wire($without))->toThrow(UnsupportedRequest::class, 'takes no wires');
        StripeFake::finish();
    });

    it('has setup intents that change and end', function () {
        $recipient = payoutRecipient()['id'];
        $as = ['stripe_context' => $recipient];
        $path = MONEY_BELOW_V2.'/outbound_setup_intents';
        $setup = belowV2('post', $path, [], $as);
        expect($setup)->toMatchArray(['status' => 'requires_payout_method', 'payout_method' => null, 'usage_intent' => 'payment'])
            ->and(moneyError(fn () => belowV2('post', "{$path}/{$setup['id']}", [], $as)))->toBe([400, 'invalid_fields']);

        belowV2('post', "{$path}/{$setup['id']}", ['payout_method' => payoutMethodOf($recipient)], $as);
        expect(belowV2('get', "{$path}/{$setup['id']}", null, $as)['status'])->toBe('succeeded')
            ->and(moneyError(fn () => belowV2('post', "{$path}/{$setup['id']}/cancel", [], $as)))->toBe([400, 'cannot_cancel_terminal_outbound_setup_intent']);

        $cancelled = belowV2('post', $path, [], $as)['id'];
        expect(belowV2('post', "{$path}/{$cancelled}/cancel", [], $as)['status'])->toBe('canceled')
            ->and(array_column(belowV2('get', $path, null, $as)['data'], 'id'))->not->toContain($cancelled)
            ->and(moneyError(fn () => belowV2('post', $path)))->toBe([403, 'forbidden']);
    });

    it('archives bank accounts in the vault', function () {
        $recipient = payoutRecipient('gb', ['bank_accounts' => ['fps' => ['requested' => true]]])['id'];
        $as = ['stripe_context' => $recipient];
        $path = '/v2/core/vault/gb_bank_accounts';
        $make = fn (): string => belowV2('post', $path, ['account_number' => '00012345', 'sort_code' => '108800', 'currency' => 'gbp'], $as)['id'];
        [$default, $other] = [$make(), $make()];
        belowV2('post', "/v2/core/accounts/{$recipient}", ['defaults' => ['payout_methods' => ['gbp' => $default]]]);
        expect(moneyError(fn () => belowV2('post', "{$path}/{$default}/archive", null, $as)))->toBe([400, 'default_gb_bank_account_cannot_be_archived']);

        belowV2('post', "{$path}/{$other}/archive", null, $as);
        expect(array_column(belowV2('get', $path, null, $as)['data'], 'id'))->toBe([$default]);
        belowV2('post', "{$path}/{$other}/unarchive", null, $as);
        expect(array_column(belowV2('get', $path, null, $as)['data'], 'id'))->toBe([$other, $default]);

        foreach (range(3, 10) as $ignored) {
            $make();
        }
        expect(moneyError($make))->toBe([400, 'limit_gb_bank_account']);
    });

    it('refuses a test account that Stripe blocks', function () {
        $account = ['account_number' => '000414141416', 'routing_number' => '110000000', 'currency' => 'usd'];
        $recipient = payoutRecipient()['id'];

        expect(moneyError(fn () => belowV2('post', '/v2/core/vault/us_bank_accounts', $account)))->toBe([400, 'blocked_us_bank_account'])
            ->and(moneyError(fn () => payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'US'] + $account])))->toBe([400, 'blocked_payout_method']);
    });

    it('takes the account from Stripe-Context before Stripe-Account', function () {
        [$one] = britishRecipient();
        [$two, $method] = britishRecipient();
        $list = belowV2('get', MONEY_BELOW_V2.'/payout_methods', null, ['stripe_account' => $one, 'stripe_context' => $two])['data'];

        expect(array_column($list, 'id'))->toBe([$method]);
    });

    it('describes financial accounts and transactions', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['USD' => 5000]);
        belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method));
        [$transaction] = belowV2('get', MONEY_BELOW_V2.'/transactions')['data'];

        expect(belowV2('post', MONEY_BELOW_V2."/financial_accounts/{$from}", ['display_name' => 'Main', 'metadata' => ['a' => 'b']]))->toMatchArray(['display_name' => 'Main', 'metadata' => ['a' => 'b']])
            ->and(partsOfBalance($from)['available'])->toBe(4000)
            ->and(belowV2('post', MONEY_BELOW_V2."/transactions/{$transaction['id']}", ['description' => 'Rent'])['description'])->toBe('Rent')
            ->and(belowV2('get', MONEY_BELOW_V2.'/transactions?flow=outbound_payment')['data'])->toBe([])
            ->and(belowV2('get', MONEY_BELOW_V2.'/adjustments')['data'])->toBe([])
            ->and(fn () => belowV2('get', MONEY_BELOW_V2.'/financial_accounts?limit=21'))->toThrow(UnsupportedRequest::class, 'above 20');
        StripeFake::finish();
    });
});

// https://docs.stripe.com/global-payouts/testing The states follow the documentation, and the times are those of the fake. Not checked in Stripe test mode.
describe('payouts below v2 when time passes', function () {
    it('goes as the test account says', function (string $number, array $after, array $events) {
        [$recipient] = readyRecipient($this->fake);
        $method = payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => $number, 'routing_number' => '110000000']]);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($from, $recipient, $method))['id'];
        $seen = [];
        foreach ($after as $time => $state) {
            $this->fake->timePasses($time);
            $payment = belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$id}");
            $seen[$time] = [$payment['status'], $payment['status_details'][$payment['status']]['reason'] ?? null];
        }

        expect($seen)->toBe($after)
            ->and(moneyEvents($id))->toBe(array_map(fn (string $event): string => "outbound_payment.{$event}", ['created', ...$events]));
    })->with([
        'arrives' => ['000123456789', ['2 days' => ['posted', null]], ['posted']],
        'fails' => ['000111111112', ['2 days' => ['failed', 'unknown_failure']], ['failed']],
        'comes back' => ['000111111113', ['1 day' => ['posted', null], '2 days' => ['returned', 'unknown_failure']], ['posted', 'returned']],
        'stays' => ['000666666662', ['30 days' => ['processing', null]], []],
        'is approved' => ['006723456782', ['1 minute' => ['processing', null], '2 days' => ['posted', null]], ['under_review', 'posted']],
        'is refused' => ['006823456783', ['1 minute' => ['failed', 'review_rejected']], ['under_review', 'failed']],
        'is approved a day later' => ['006923456784', ['1 hour' => ['processing', 'under_review'], '24 hours' => ['processing', null], '1 day' => ['posted', null]], ['under_review', 'posted']],
        'is refused a day later' => ['006523456785', ['1 hour' => ['processing', 'under_review'], '1 day' => ['failed', 'review_rejected']], ['under_review', 'failed']],
    ]);

    it('takes a minute to a debit card', function (string $number, string $status) {
        onlySince('2026-12-16');
        $recipient = payoutRecipient('us', ['cards' => ['requested' => true]])['id'];
        $this->fake->connectedAccount($recipient)->finishesOnboarding();
        $card = payoutMethodOf($recipient, ['type' => 'card', 'card' => ['number' => $number, 'exp_month' => '12', 'exp_year' => '2040', 'currency' => 'usd']]);
        $id = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($this->fake->hasFinancialAccount(['usd' => 5000]), $recipient, $card))['id'];
        $this->fake->timePasses('1 minute');

        expect(belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$id}")['status'])->toBe($status);
    })->with([['4000056655665556', 'posted'], ['4000056655665572', 'failed'], ['4000058400000006', 'posted']]);

    it('starts a payout intent', function () {
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method))['id'];
        $this->fake->timePasses('1 second');
        expect(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}")['status'])->toBe('processing');

        $this->fake->timePasses('1 day');
        expect(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}")['status'])->toBe('posted');
    });

    it('starts a planned payout intent on its day at nine in the morning', function () {
        $this->fake->timeStartsAt('2026-12-30 12:00 America/New_York');
        [$recipient, $method] = readyRecipient($this->fake);
        $from = $this->fake->hasFinancialAccount(['usd' => 5000]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($from, $recipient, $method, more: ['schedule_options' => ['execute_on' => '2027-01-04']]))['id'];
        $status = fn (): string => belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}")['status'];
        $this->fake->timePasses('116 hours');
        expect($status())->toBe('pending');

        $this->fake->timePasses('1 hour');
        expect($status())->toBe('processing');
    });

    it('needs somebody to act when the payout of an intent fails', function () {
        [$recipient] = readyRecipient($this->fake);
        $method = payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => '000111111112', 'routing_number' => '110000000']]);
        $id = belowV2('post', MONEY_BELOW_V2.'/payout_intents', payoutOf($this->fake->hasFinancialAccount(['usd' => 5000]), $recipient, $method))['id'];
        $this->fake->timePasses('3 days');

        expect(belowV2('get', MONEY_BELOW_V2."/payout_intents/{$id}"))->toMatchArray(['status' => 'requires_action'])
            ->and(moneyEvents($id))->toBe(['payout_intent.created', 'payout_intent.pending', 'payout_intent.processing', 'payout_intent.requires_action']);
    });
});

// https://docs.stripe.com/global-payouts/testing Not checked in Stripe test mode, which needs a bank account number.
describe('payouts below v2 to other countries', function () {
    it('goes there', function (string $country, string $currency, string $number, array $with, string $network, int $credited) {
        [$recipient, $method] = foreignRecipient($country, $currency, $number, $with, $network);
        $from = $this->fake->hasFinancialAccount(['usd' => 50_000]);
        $this->fake->hasExchangeRate('usd', $currency, '20.5');
        $payment = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', ['to' => ['recipient' => $recipient, 'payout_method' => $method]] + payoutOf($from, $recipient, $method, 10_000));
        $this->fake->timePasses('2 days');

        expect($payment['to']['credited'])->toEqual(['value' => $credited, 'currency' => $currency])
            ->and(belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$payment['id']}")['status'])->toBe('posted')
            ->and(belowV2('get', MONEY_BELOW_V2."/payout_methods/{$method}", null, ['stripe_context' => $recipient])['bank_account'])->toMatchArray(['country' => $country, 'supported_currencies' => [$currency]] + $with);
    })->with([
        'Canada' => ['CA', 'cad', '000123456789', ['routing_number' => '11000', 'branch_number' => '000'], 'local', 205_000],
        'Côte d\'Ivoire, without cents' => ['CI', 'xof', 'CI93CI0080111301134291200589', [], 'local', 2_050],
        'Bahrain, with three digits' => ['BH', 'bhd', 'BH29BMAG1299123456BH00', ['swift_code' => 'AAAABHBMXYZ'], 'swift', 2_050_000],
    ]);

    // https://docs.stripe.com/api/v2/money-management/payout-intents/object
    it('says what it costs, as the test says', function () {
        [$recipient, $method] = foreignRecipient('DE', 'eur', 'DE89370400440532013000');
        $this->fake->hasExchangeRate('usd', 'eur', '0.9');
        $create = fn (): array => belowV2('post', MONEY_BELOW_V2.'/payout_intents', ['to' => ['recipient' => $recipient, 'payout_method' => $method]] + payoutOf($this->fake->hasFinancialAccount(['usd' => 5000]), $recipient, $method));
        $free = $create()['estimated_fees'];
        $this->fake->hasPayoutFee(150);
        $this->fake->hasPayoutFee(90, 'USD', 'foreign_exchange_fee');
        $this->fake->hasPayoutFee(20, 'usd', 'network_fee');
        $this->fake->hasPayoutFee(800, 'usd', 'wire_payout_fee');
        $fees = $create()['estimated_fees'];

        expect($free)->toBe([])
            ->and(array_map(fn (array $fee): array => [$fee['type'], $fee['amount']['value'], $fee['amount']['currency']], $fees))->toBe([['standard_payout_fee', 150, 'usd'], ['foreign_exchange_fee', 90, 'usd'], ['network_fee', 20, 'usd']])
            ->and($fees[2]['network_fee_details']['network'])->toBe('local')
            ->and(fn () => $this->fake->hasPayoutFee(1, 'usd', 'tip'))->toThrow(StripeFakeException::class, 'no fee tip')
            ->and(fn () => $this->fake->hasPayoutFee(-1))->toThrow(StripeFakeException::class, 'less than 0');
    });

    it('says when it arrives, until it does not', function (string $number, bool $isKept) {
        [$recipient, $method] = foreignRecipient('DE', 'eur', $number);
        $this->fake->hasExchangeRate('usd', 'eur', '0.9');
        $payment = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', ['to' => ['recipient' => $recipient, 'payout_method' => $method]] + payoutOf($this->fake->hasFinancialAccount(['usd' => 5000]), $recipient, $method));
        $this->fake->timePasses('2 days');
        $later = belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$payment['id']}")['expected_arrival_date'];

        expect(strtotime($payment['expected_arrival_date']) - strtotime($payment['created']))->toBe(86400)
            ->and($later)->toBe($isKept ? $payment['expected_arrival_date'] : null);
    })->with(['one that arrives' => ['DE89370400440532013000', true], 'one that fails' => ['DE97370400440130010130', false]]);

    it('fails for a test account that fails', function () {
        [$recipient, $method] = foreignRecipient('DE', 'eur', 'DE97370400440130010130');
        $this->fake->hasExchangeRate('usd', 'eur', '0.9');
        $id = belowV2('post', MONEY_BELOW_V2.'/outbound_payments', ['to' => ['recipient' => $recipient, 'payout_method' => $method]] + payoutOf($this->fake->hasFinancialAccount(['usd' => 5000]), $recipient, $method))['id'];
        $this->fake->timePasses('2 days');

        expect(array_filter(belowV2('get', MONEY_BELOW_V2."/outbound_payments/{$id}")['status_details']))->toBe(['failed' => ['reason' => 'payout_method_does_not_exist']]);
    });

    it('stops for anything that is not documented', function (Closure $do, string $why) {
        expect(fn () => $do($this->fake))->toThrow(UnsupportedRequest::class, $why);
        StripeFake::finish();
    })->with([
        'another number' => [fn () => foreignRecipient('FR', 'eur', 'FR7630006000011234567890189'), 'FR1420041010050500013M02606'],
        'another code of the bank' => [fn () => foreignRecipient('CA', 'cad', '000123456789', ['routing_number' => '12000', 'branch_number' => '000']), 'the routing_number 11000'],
        'another currency' => [fn () => foreignRecipient('FR', 'usd', 'FR1420041010050500013M02606'), 'in eur there'],
        'a country without payouts' => [fn () => foreignRecipient('RU', 'rub', '1'), 'an account in RU'],
        'a change of the currency without a rate' => [function (StripeFake $fake) {
            [$recipient, $method] = foreignRecipient('FR', 'eur', 'FR1420041010050500013M02606');
            belowV2('post', MONEY_BELOW_V2.'/outbound_payments', ['to' => ['recipient' => $recipient, 'payout_method' => $method]] + payoutOf($fake->hasFinancialAccount(), $recipient, $method));
        }, "hasExchangeRate('usd', 'eur'"],
        'too little for the country' => [function (StripeFake $fake) {
            [$recipient, $method] = foreignRecipient('EC', 'usd', '000123456789', ['swift_code' => 'AAAAECE1XXX'], 'swift');
            belowV2('post', MONEY_BELOW_V2.'/outbound_payments', payoutOf($fake->hasFinancialAccount(['usd' => 5000]), $recipient, $method, 99));
        }, 'no less than 100'],
    ]);

    it('is reviewed first when it comes from Great Britain', function () {
        [$recipient, $method] = foreignRecipient('DE', 'eur', 'DE89370400440532013000');
        $from = britishMoney($this->fake);
        $this->fake->hasExchangeRate('gbp', 'eur', '1.2000');
        $given = ['to' => ['recipient' => $recipient, 'payout_method' => $method]] + payoutOf($from, $recipient, $method, currency: 'gbp');
        $intent = belowV2('post', MONEY_BELOW_V2.'/payout_intents', $given);
        $path = MONEY_BELOW_V2."/payout_intents/{$intent['id']}";

        expect($intent['status'])->toBe('requires_action')
            ->and($intent['next_action']['confirm'])->toBe(['fields_to_review' => ['estimated_fees', 'fx_quote'], 'reason' => 'automatically_required'])
            ->and($intent['fx_quote'])->toMatchArray(['lock_status' => 'active', 'lock_duration' => 'five_minutes', 'rates' => ['gbp' => ['exchange_rate' => '1.2000']], 'to_currency' => 'eur'])
            ->and($intent['to']['credited'])->toEqual(['value' => 1200, 'currency' => 'eur'])
            ->and(moneyError(fn () => belowV2('post', MONEY_BELOW_V2.'/payout_intents', $given + ['schedule_options' => ['execute_on' => gmdate('Y-m-d', time() + 5 * 86400)]])))->toBe([400, 'schedule_options_incompatible_with_confirmation_required']);

        $this->fake->timePasses('5 minutes');
        $this->fake->hasExchangeRate('gbp', 'eur', '1.3000');
        expect(belowV2('get', $path)['fx_quote']['lock_status'])->toBe('expired')
            ->and(moneyError(fn () => belowV2('post', "{$path}/confirm")))->toBe([400, 'payout_intent_fx_quote_expired'])
            ->and(belowV2('post', "{$path}/refresh_fx_quote")['to']['credited']['value'])->toBe(1300)
            ->and(belowV2('post', "{$path}/confirm")['status'])->toBe('pending');

        $this->fake->timePasses('2 days');
        expect(belowV2('get', $path)['status'])->toBe('posted')->and(partsOfBalance($from, 'gbp')['available'])->toBe(4000);
    });
});

it('refuses what the test accounts for refusals say', function (string $number, array $options, string $code) {
    $recipient = payoutRecipient('us', ['bank_accounts' => ['ach' => ['requested' => true], 'rtp' => ['requested' => true]]])['id'];
    $this->fake->connectedAccount($recipient)->finishesOnboarding();
    $method = payoutMethodOf($recipient, ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => $number, 'routing_number' => '110000000']]);
    $from = $this->fake->hasFinancialAccount(['usd' => 5000]);

    expect(moneyError(fn () => belowV2('post', MONEY_BELOW_V2.'/outbound_payments', array_replace_recursive(payoutOf($from, $recipient, $method), ['to' => $options]))))->toBe([400, $code])
        ->and(partsOfBalance($from)['available'])->toBe(5000);
})->with([
    'refused before it is made' => ['006623456781', [], 'outbound_payment_cannot_be_processed'],
    'no instant payouts' => ['000888888883', ['payout_method_options' => ['bank_account' => ['preferred_networks' => ['rtp']]]], 'preferred_networks_not_available'],
]);

it('pays somebody with the services of stripe-php', function () {
    $from = $this->fake->hasFinancialAccount(['usd' => 50000]);
    $recipient = stripe()->v2->core->accounts->create([
        'contact_email' => 'jenny@example.com',
        'identity' => ['country' => 'us', 'entity_type' => 'individual', 'individual' => [
            'given_name' => 'Jenny', 'surname' => 'Rosen',
            'address' => ['country' => 'us', 'line1' => '27 Fredrick Ave', 'city' => 'Brothers', 'state' => 'OR', 'postal_code' => '97712'],
        ]],
        'configuration' => ['recipient' => ['capabilities' => ['bank_accounts' => ['ach' => ['requested' => true]]]]],
    ]);
    $this->fake->connectedAccount($recipient->id)->finishesOnboarding();
    $money = stripe()->v2->moneyManagement;
    $setup = $money->outboundSetupIntents->create([
        'payout_method_data' => ['type' => 'bank_account', 'bank_account' => ['country' => 'US', 'currency' => 'usd', 'account_number' => '000123456789', 'routing_number' => '110000000']],
    ], ['stripe_context' => $recipient->id]);
    $payout = $money->payoutIntents->create([
        'amount' => ['value' => 1000, 'currency' => 'usd'],
        'from' => ['financial_account' => $from, 'currency' => 'usd'],
        'to' => ['recipient' => $recipient->id, 'payout_method' => $setup->payout_method->id, 'currency' => 'usd'],
    ]);
    $this->fake->payoutIntent($payout->id)->starts();
    $this->fake->payoutIntent($payout->id)->posts();
    $this->fake->payoutIntent($payout->id)->isReturned();

    expect($money->payoutIntents->retrieve($payout->id)->status)->toBe('requires_action')
        ->and($money->financialAccounts->retrieve($from)->balance->available->usd->value)->toBe(50000)
        ->and($this->fake->lastEvent('v2.money_management.payout_intent.requires_action')->type)->toBe('v2.money_management.payout_intent.requires_action');
});
