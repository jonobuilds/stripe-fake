<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

/* Rules about refunds, disputes, Checkout and links that were checked in Stripe test mode on 2026-12-31, unless a test says otherwise. */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

it('refunds only the charge that took the money', function () {
    $id = stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp'] + methodTypes('card'))->id;
    thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_chargeDeclined']));
    $declined = stripe()->paymentIntents->retrieve($id)->latest_charge;
    $paid = stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa'])->latest_charge;

    expect(refusal(fn () => stripe()->refunds->create(['charge' => $declined]))[0])->toBe(400)
        ->and($this->fake->timesRefunded())->toBe(0)
        ->and(stripe()->refunds->create(['charge' => $paid])->amount)->toBe(500);
});

// https://docs.stripe.com/payments/affirm "within 120 days"
it('refunds some payment methods only for a while', function () {
    $id = madeBy('affirm', 'usd', ['amount' => 5000])->id;
    $this->fake->browser($id)->completesAuthentication();
    $this->fake->timePasses('121 days');

    expect(refusal(fn () => stripe()->refunds->create(['payment_intent' => $id]))[0])->toBe(400);
});

it('takes no more evidence for a closed dispute', function () {
    paid('pm_card_createDispute');
    $id = stripe()->disputes->all()->data[0]->id;
    stripe()->disputes->update($id, ['evidence' => ['uncategorized_text' => 'winning_evidence'], 'submit' => true]);
    $balance = stripe()->balanceTransactions->all()->count();

    expect(stripe()->disputes->retrieve($id)->status)->toBe('won')
        ->and(refusal(fn () => stripe()->disputes->update($id, ['submit' => true]))[0])->toBe(400)
        ->and(stripe()->disputes->retrieve($id)->status)->toBe('won')
        ->and(stripe()->balanceTransactions->all()->count())->toBe($balance);
});

it('leaves a dispute closed that you gave up', function () {
    paid('pm_card_createDispute');
    $id = stripe()->disputes->all()->data[0]->id;
    stripe()->disputes->close($id);

    expect(stripe()->disputes->update($id, ['submit' => true])->status)->toBe('lost');
});

it('keeps the rest of a Checkout line that gets another price', function () {
    $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;
    $price = fn (int $amount): string => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Desk']])->id;
    $sessions = stripe()->checkout->sessions;
    $metadata = ['metadata' => ['size' => 'L']];
    $session = $sessions->create([
        'mode' => 'payment', 'ui_mode' => Version::isBefore('2026-03-25.dahlia') ? 'custom' : 'elements', 'return_url' => 'https://example.com', 'expand' => ['line_items'],
        'line_items' => [['price' => $price(10000), 'quantity' => 2, 'tax_rates' => [$rate]] + $metadata],
    ]);
    $changed = $sessions->update($session->id, ['line_items' => [['id' => $session->line_items->data[0]->id, 'price' => $price(12000)]], 'expand' => ['line_items']]);

    expect($changed->amount_total)->toBe(28800)
        ->and($changed->line_items->data[0]->toArray())->toMatchArray($metadata);
})->skip(fn () => Version::isBefore('2026-02-25.clover'), 'Lines cannot change in this API version.');

it('sells nothing of an archived product', function (Closure $sell) {
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Desk']]);
    stripe()->products->update($price->product, ['active' => false]);

    expect(refusal(fn () => $sell($price->id))[0])->toBe(400);
})->with([
    'Checkout' => [fn (string $price) => session(['line_items' => [['price' => $price, 'quantity' => 1]]])],
    'payment link' => [fn (string $price) => stripe()->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]]])],
    'quote' => [fn (string $price) => stripe()->quotes->create(['customer' => customer(), 'line_items' => [['price' => $price]]])],
]);

it('gives the session of a link its extras and its ways to pay', function () {
    $price = fn (int $amount): string => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Desk']])->id;
    $link = stripe()->paymentLinks->create([
        'line_items' => [['price' => $price(1000), 'quantity' => 1]], 'payment_method_types' => ['card'],
        ...(Version::isBefore('2025-04-30.basil') ? [] : ['optional_items' => [['price' => $extra = $price(200), 'quantity' => 1]]]),
    ]);
    $session = $this->fake->openPaymentLink($link->id)->id;

    expect(stripe()->checkout->sessions->retrieve($session)->payment_method_types)->toBe(['card'])
        ->and(fn () => $this->fake->checkout($session)->completes('klarna'))->toThrow(StripeFakeException::class);
    if (isset($extra)) {
        $this->fake->checkout($session)->addsOptionalItem($extra);
        expect(stripe()->checkout->sessions->retrieve($session)->amount_total)->toBe(1200);
    }
});

it('leaves it to Checkout to cancel its setup', function () {
    $session = stripe()->checkout->sessions->create(['mode' => 'setup', 'currency' => 'gbp', 'success_url' => 'https://example.com']);

    expect(refusal(fn () => stripe()->setupIntents->cancel($session->setup_intent))[0])->toBe(400);
    stripe()->checkout->sessions->expire($session->id);
    expect(stripe()->checkout->sessions->retrieve($session->id)->status)->toBe('expired');
});

it('sends nobody to another page when the application does not want that', function () {
    $setup = stripe()->setupIntents->create(['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'eur', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
    $confirm = fn () => stripe()->setupIntents->confirm($setup, ['payment_method_data' => ['type' => 'cashapp'], 'return_url' => 'https://example.com', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]]);

    expect(refusal($confirm))->toBe([400, 'setup_intent_invalid_parameter', null])
        ->and(fn () => $this->fake->browser($payment)->pays('ideal'))->toThrow(StripeFakeException::class, 'allow_redirects');
});

it('gives the money of a bank transfer back when the payment changes', function () {
    $customer = customer();
    $payment = stripe()->paymentIntents->create([
        'amount' => 5000, 'currency' => 'gbp', 'customer' => $customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'],
        'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]],
    ] + methodTypes('customer_balance'))->id;
    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => 3000, 'currency' => 'gbp']);
    $changed = stripe()->paymentIntents->update($payment, ['amount' => 2000]);

    expect($changed->status)->toBe('requires_confirmation')
        ->and(stripe()->customers->retrieveCashBalance($customer)->available->gbp)->toBe(3000)
        ->and(stripe()->customers->allCashBalanceTransactions($customer)->data[0]->type)->toBe('unapplied_from_payment');
});

// https://docs.stripe.com/api/confirmation_tokens/object#confirmation_token_object-expires_at
it('takes a confirmation token for twelve hours', function () {
    $token = stripe()->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa'])->id;
    $this->fake->timePasses('12 hours');

    expect(refusal(fn () => stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'confirm' => true, 'confirmation_token' => $token, 'automatic_payment_methods' => ['enabled' => true]])))
        ->toBe([400, 'payment_intent_confirmation_token_invalid', null]);
})->skip(fn () => Version::isBefore('2023-10-16'), 'There are no confirmation tokens in this API version.');

// https://docs.stripe.com/payments/pix/accept-a-payment
it('ends a payment by Pix that nobody made in time', function () {
    $id = madeBy('pix', 'brl', ['payment_method_options' => ['pix' => ['expires_after_seconds' => 3600]]])->id;
    $this->fake->timePasses('2 hours');
    $payment = stripe()->paymentIntents->retrieve($id);

    expect($payment->status)->toBe('requires_payment_method')
        ->and($payment->last_payment_error->code)->toBe('payment_intent_payment_attempt_expired');
});

it('charges nothing in a trial, whatever the quantity becomes', function () {
    $price = stripe()->prices->create([
        'currency' => 'gbp', 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Seats'],
        'tiers' => [['up_to' => 5, 'unit_amount' => 0], ['up_to' => 'inf', 'unit_amount' => 1000]],
    ])->id;
    $session = stripe()->checkout->sessions->create([
        'mode' => 'subscription', 'success_url' => 'https://example.com', 'subscription_data' => ['trial_period_days' => 7], 'expand' => ['line_items'],
        'line_items' => [['price' => $price, 'quantity' => 5, 'adjustable_quantity' => ['enabled' => true, 'maximum' => 10]]],
    ]);
    $this->fake->checkout($session->id)->choosesQuantity($session->line_items->data[0]->id, 7);

    expect(stripe()->checkout->sessions->retrieve($session->id)->amount_total)->toBe(0);
});

it('finds the value list of a connected account by what is in it', function () {
    $account = ['stripe_account' => $this->fake->connectAccount('acct_seller')->id];
    $list = stripe()->radar->valueLists->create(['alias' => 'bad', 'name' => 'Bad', 'item_type' => 'string'], $account);
    stripe()->radar->valueListItems->create(['value_list' => $list->id, 'value' => 'x'], $account);

    expect(stripe()->radar->valueLists->all(['contains' => 'x'], $account)->data[0]->id)->toBe($list->id);
});
