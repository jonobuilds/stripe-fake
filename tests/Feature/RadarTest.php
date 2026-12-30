<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Charge;
use Stripe\Exception\CardException;
use Stripe\PaymentIntent;

/** @param  array<string, mixed>  $with */
function payUnderRules(string $card = 'pm_card_visa', array $with = []): PaymentIntent
{
    return stripe()->paymentIntents->create($with + [
        'amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => $card, 'expand' => ['latest_charge.outcome.rule'],
        'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
    ]);
}

/** @param  array<string, mixed>  $with */
function blockedUnderRules(string $card = 'pm_card_visa', array $with = []): Charge
{
    try {
        payUnderRules($card, $with);
    } catch (CardException $error) {
        expect($error->getStripeCode())->toBe('card_declined')->and($error->getDeclineCode())->toBe('fraudulent');

        return stripe()->charges->retrieve((string) $error->getError()?->charge, ['expand' => ['outcome.rule']]);
    }

    throw new RuntimeException('The payment went through.');
}

it('blocks a payment that a rule is about', function () {
    $rule = StripeFake::install()->hasRadarRule("Block if :card_country: = 'FR'");

    $outcome = blockedUnderRules('pm_card_fr')->outcome;

    expect($outcome?->toArray())->toMatchArray([
        'type' => 'blocked', 'reason' => 'rule', 'network_status' => 'not_sent_to_network', 'risk_level' => 'normal',
        'rule' => ['id' => $rule, 'action' => 'block', 'predicate' => ":card_country: = 'FR'"],
    ])->and(payUnderRules()->status)->toBe('succeeded');
});

it('places a payment in review', function () {
    $fake = StripeFake::install();
    $rule = $fake->hasRadarRule('Review if :amount_in_gbp: >= 50 and ::order:: = "A-1"');

    $payment = payUnderRules(with: ['metadata' => ['order' => 'A-1']]);
    $review = stripe()->reviews->retrieve((string) stripe()->paymentIntents->retrieve($payment->id)->review);

    expect($payment->latest_charge->outcome->type)->toBe('manual_review')
        ->and($payment->latest_charge->outcome->rule->id)->toBe($rule)
        ->and($review->opened_reason)->toBe('rule')
        ->and($review->open)->toBeTrue()
        ->and($fake->lastEvent('review.opened')->decoded()->data->object->id)->toBe($review->id)
        ->and(payUnderRules(with: ['metadata' => ['order' => 'a-1']])->latest_charge->outcome->type)->toBe('authorized');
});

it('lets a payment through that another rule would block', function () {
    $fake = StripeFake::install();
    $fake->hasRadarRule('Block if :amount_in_gbp: > 10');
    $rule = $fake->hasRadarRule("Allow if :email_domain: = 'example.com'");

    $outcome = payUnderRules('pm_card_radarBlock', ['receipt_email' => 'jenny@example.com'])->latest_charge->outcome;

    expect($outcome->type)->toBe('authorized')->and($outcome->reason)->toBe('rule')->and($outcome->rule->id)->toBe($rule);
    blockedUnderRules();
});

it('asks the customer to authenticate', function () {
    $fake = StripeFake::install();
    $fake->hasRadarRule("Request 3D Secure if :card_brand: = 'visa'");
    $fake->hasRadarRule('Block if NOT :is_3d_secure:');

    $payment = payUnderRules();
    expect($payment->status)->toBe('requires_action')->and($payment->latest_charge)->toBeNull();

    $fake->browser($payment->id)->completesAuthentication();
    expect(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('succeeded');
    blockedUnderRules('pm_card_mastercard');
});

it('blocks by the risk score that the test gives', function () {
    $fake = StripeFake::install();
    $fake->radarSees(['risk_score' => 82]);

    $outcome = blockedUnderRules()->outcome;
    expect($outcome?->risk_score)->toBe(82)->and($outcome?->risk_level)->toBe('highest')->and($outcome?->rule?->id)->toBe('block_if_high_fraud_dispute_score');

    $fake->radarSees(['risk_score' => 66]);
    expect(payUnderRules()->latest_charge->outcome->risk_level)->toBe('elevated');
});

it('blocks after the bank has checked the card', function () {
    StripeFake::install()->hasRadarRule("Block if :cvc_check: in ('fail', 'not_provided')");

    expect(blockedUnderRules('pm_card_cvcCheckFail')->outcome?->network_status)->toBe('reversed_after_approval')
        ->and(payUnderRules()->status)->toBe('succeeded');
});

it('reads a value list', function () {
    StripeFake::install()->hasRadarRule('Block if :email: in @bad_emails');
    $list = stripe()->radar->valueLists->create(['alias' => 'bad_emails', 'name' => 'Bad', 'item_type' => 'case_sensitive_string']);
    stripe()->radar->valueListItems->create(['value_list' => $list->id, 'value' => 'thief@example.com']);

    blockedUnderRules(with: ['receipt_email' => 'Thief@example.com']);
    expect(payUnderRules(with: ['receipt_email' => 'jenny@example.com'])->status)->toBe('succeeded');
});

it('counts the earlier payments', function () {
    $fake = StripeFake::install();
    $fake->hasRadarRule('Block if :declined_charges_per_card_number_hourly: >= 2');
    foreach ([1, 2] as $_) {
        $fake->nextConfirmation()->declines();
        expect(fn () => payUnderRules())->toThrow(CardException::class);
    }

    expect(blockedUnderRules()->outcome?->type)->toBe('blocked')
        ->and(payUnderRules('pm_card_mastercard')->status)->toBe('succeeded');
    $fake->timePasses('2 hours');
    expect(payUnderRules()->status)->toBe('succeeded');
});

it('keeps the page of Checkout open', function () {
    $fake = StripeFake::install();
    $fake->hasRadarRule("Block if :is_checkout: and :card_funding: = 'prepaid'");
    $session = stripe()->checkout->sessions->create([
        'mode' => 'payment', 'success_url' => 'https://example.com',
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 2000, 'product_data' => ['name' => 'Tea']]]],
    ]);

    $fake->checkout($session->id)->completes('pm_card_mastercard_prepaid');
    $open = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['payment_intent']]);
    expect($open->status)->toBe('open')->and($open->payment_intent->last_payment_error->decline_code)->toBe('fraudulent');

    $fake->checkout($session->id)->completes('pm_card_visa');
    expect(stripe()->checkout->sessions->retrieve($session->id)->status)->toBe('complete');
});

it('does not turn around what is missing', function (string $rule, bool $isBlocked) {
    StripeFake::install()->hasRadarRule($rule);

    $isBlocked ? expect(blockedUnderRules()->outcome?->type)->toBe('blocked') : expect(payUnderRules()->status)->toBe('succeeded');
})->with([
    ["Block if :email_domain: != 'example.com'", false],
    ["Block if NOT (:email_domain: = 'example.com')", false],
    ['Block if is_missing(:email_domain:)', true],
    ['Block if !(is_missing(::foo::))', false],
    ["Block if is_missing(:email:) || :email: like '%@example.com'", true],
    ["Block if :card_country: = 'us' and not :card_funding: = 'debit' or :amount_in_gbp: < 1", true],
    ["Block if (:card_brand: = 'visa' or :card_brand: = 'amex') and :card_bin: includes '4111'", false],
    ["Block if :card_country: != 'US' or :card_funding: IN ('prepaid', 'credit')", true],
]);

it('refuses a rule that Radar cannot read', function (string $rule) {
    expect(fn () => StripeFake::install()->hasRadarRule($rule))->toThrow(StripeFakeException::class, 'cannot read');
})->with([
    'Stop if :is_recurring:',
    "Block if :risk_level: < 'highest'",
    "Block if :ip_country: = 'Canada'",
    "Block if :amount_in_usd: >= 'one thousand dollars'",
    "Block if :is_anonymous_ip: = 'true'",
    'Block if :colour: = 1',
    'Block if :card_country:',
    'Block if (:is_recurring:',
]);

it('fails the test when it does not know what a rule asks', function () {
    $fake = StripeFake::install();
    $fake->hasRadarRule("Block if :ip_country: = 'FR'");
    expect(fn () => payUnderRules())->toThrow(StripeFakeException::class, 'ip_country')
        ->and(StripeFake::finish())->toHaveCount(1); // It would fail the test.

    $fake = StripeFake::install();
    $fake->hasRadarRule("Block if :ip_country: = 'FR'");
    $fake->radarSees(['ip_country' => 'FR']);
    blockedUnderRules();
    $fake->radarSees(['ip_country' => null]);
    expect(payUnderRules()->status)->toBe('succeeded')
        ->and(fn () => $fake->radarSees(['ip_country' => 5]))->toThrow(StripeFakeException::class)
        ->and(fn () => $fake->radarSees(['colour' => 'red']))->toThrow(StripeFakeException::class);
});

it('evaluates a payment that is made elsewhere', function () {
    if (! Version::has('Radar\\PaymentEvaluation')) {
        $this->markTestSkipped('Payment evaluations are newer than this version.');
    }
    $fake = StripeFake::install();
    $evaluate = fn (string $card) => stripe()->radar->paymentEvaluations->create([
        'customer_details' => ['email' => 'jenny@example.com'],
        'payment_details' => ['amount' => 2000, 'currency' => 'gbp', 'payment_method_details' => ['payment_method' => $card]],
    ]);

    if (Version::isBefore('2026-03-25.dahlia')) {
        expect($evaluate('pm_card_riskLevelHighest')->insights->fraudulent_dispute->recommended_action)->toBe('block');

        return;
    }

    expect($evaluate('pm_card_visa')->recommended_action)->toBe('continue')
        ->and($evaluate('pm_card_riskLevelHighest')->recommended_action)->toBe('block');
    $fake->radarSees(['fraudulent_payment_score' => 68]);
    expect($evaluate('pm_card_visa')->signals->fraudulent_payment->risk_level)->toBe('elevated');
});

it('lists the exchange rates of the test', function () {
    $fake = StripeFake::install();
    $fake->hasExchangeRate('usd', 'gbp', '0.8');

    expect(stripe()->exchangeRates->retrieve('usd')->rates->toArray())->toBe(['gbp' => 0.8])
        ->and(stripe()->exchangeRates->all()->data[0]->toArray())->toMatchArray(['id' => 'gbp', 'object' => 'exchange_rate', 'rates' => ['usd' => 1.25]]);

    $fake->settlesIn('gbp', ['jpy' => 0.5]);
    expect(stripe()->exchangeRates->retrieve('jpy')->rates->toArray())->toBe(['gbp' => 0.005]);
});

it('lists what Stripe supports in each country', function () {
    StripeFake::install();

    expect(stripe()->countrySpecs->retrieve('GB')->default_currency)->toBe('gbp')
        ->and(stripe()->countrySpecs->all(['limit' => 3])->data)->toHaveCount(3);
});

// https://docs.stripe.com/radar/lists#default-lists Checked in Stripe test mode on 2026-12-30.
it('has the allow and block lists of Stripe', function () {
    StripeFake::install();
    $lists = stripe()->radar->valueLists->all(['limit' => 30])->data;
    $emails = stripe()->radar->valueLists->all(['alias' => 'email_blocklist'])->data[0];

    expect($lists)->toHaveCount(24)
        ->and($lists[0]->alias)->toBe('us_bank_account_fingerprint_allowlist')
        ->and($emails->name)->toBe('Email block list')
        ->and($emails->item_type)->toBe('email')
        ->and($emails->created_by)->toBe('Stripe')
        ->and(thrownBy(fn () => stripe()->radar->valueLists->update($emails->id, ['name' => 'Mine']))->getStripeParam())->toBe('list')
        ->and(thrownBy(fn () => stripe()->radar->valueLists->delete($emails->id))->getStripeParam())->toBe('list')
        ->and(thrownBy(fn () => stripe()->radar->valueLists->create(['alias' => 'email_blocklist', 'name' => 'x']))->getStripeParam())->toBe('alias');
});

function putInList(string $alias, string $value): object
{
    return stripe()->radar->valueListItems->create(['value_list' => stripe()->radar->valueLists->all(['alias' => $alias])->data[0]->id, 'value' => $value]);
}

function payAs(array $more, string $card = 'pm_card_visa'): object
{
    return stripe()->paymentIntents->create($more + ['amount' => 700, 'currency' => 'usd', 'payment_method' => $card, 'confirm' => true, 'return_url' => 'https://example.com', 'expand' => ['latest_charge.outcome.rule']]);
}

it('blocks a payment that is in a block list', function (string $list, string $value, array $payment) {
    StripeFake::install();
    $item = putInList($list, $value);
    $error = thrownBy(fn () => payAs($payment));
    $charge = stripe()->charges->retrieve($error->getError()->charge, ['expand' => ['outcome.rule']]);

    expect($error->getDeclineCode())->toBe('generic_decline')
        ->and($charge->outcome->type)->toBe('blocked')
        ->and($charge->outcome->reason)->toBe('blocklist')
        ->and($charge->outcome->network_status)->toBe('not_sent_to_network')
        ->and($charge->outcome->rule->id)->toBe('block_if_in_blocklist')
        ->and($charge->outcome->rule->predicate)->toStartWith(':charge_description: in @charge_description_blocklist or :ip_country:');

    stripe()->radar->valueListItems->delete($item->id);

    expect(payAs($payment)->status)->toBe('succeeded');
})->with([
    'email' => ['email_blocklist', 'ada@example.com', ['receipt_email' => 'Ada@example.com']],
    'domain' => ['email_domain_blocklist', 'example.com', ['receipt_email' => 'ada@example.com']],
    'country' => ['card_country_blocklist', 'US', []],
]);

it('allows what is in an allow list, also what would be blocked', function () {
    StripeFake::install();
    putInList('email_allowlist', 'ada@example.com');
    putInList('email_blocklist', 'ada@example.com');
    $risky = payAs(['receipt_email' => 'ada@example.com'], 'pm_card_radarBlock')->latest_charge->outcome;
    putInList('email_allowlist', 'bob@example.com');
    $good = payAs(['receipt_email' => 'bob@example.com'])->latest_charge->outcome;

    expect([$risky->type, $risky->reason, $risky->rule->id])->toBe(['authorized', 'rule', 'allow_if_in_allowlist'])
        ->and([$good->type, $good->reason, $good->rule->id])->toBe(['authorized', null, 'allow_if_in_allowlist']);
});

it('blocks a customer after a refund for fraud', function () {
    StripeFake::install();
    $customer = stripe()->customers->create(['email' => 'eve@example.com']);
    $charge = payAs(['customer' => $customer->id])->latest_charge;
    stripe()->refunds->create(['charge' => $charge->id, 'reason' => 'fraudulent']);

    expect(stripe()->charges->retrieve($charge->id)->fraud_details->user_report)->toBe('fraudulent')
        ->and(thrownBy(fn () => payAs(['customer' => $customer->id], 'pm_card_mastercard'))->getDeclineCode())->toBe('generic_decline')
        ->and(thrownBy(fn () => payAs([]))->getDeclineCode())->toBe('generic_decline')
        ->and(payAs([], 'pm_card_mastercard')->status)->toBe('succeeded');
});

it('allows a customer whose payment was called safe', function () {
    StripeFake::install();
    $charge = payAs(['receipt_email' => 'ada@example.com'])->latest_charge;
    stripe()->charges->update($charge->id, ['fraud_details' => ['user_report' => 'safe']]);

    expect(payAs(['receipt_email' => 'ada@example.com'], 'pm_card_radarBlock')->latest_charge->outcome->rule->id)->toBe('allow_if_in_allowlist');
});

it('says that Stripe took a blocked payment for fraud', function () {
    StripeFake::install();
    $error = thrownBy(fn () => payAs([], 'pm_card_radarBlock'));

    expect(stripe()->charges->retrieve($error->getError()->charge)->fraud_details->stripe_report)->toBe('fraudulent');
});
