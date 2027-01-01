<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Dispute;
use Stripe\PaymentIntent;

beforeEach(function () {
    $this->fake = StripeFake::install();
    $this->fake->acceptsCardNumbers();
});

/** A payment with a card that Stripe has no name for. */
function typed(string $number, array $extra = []): PaymentIntent
{
    return stripe()->paymentIntents->create([
        'payment_method_data' => ['type' => 'card', 'card' => ['number' => $number, 'exp_month' => 12, 'exp_year' => 2034, 'cvc' => '123'], ...$extra],
    ] + array_diff_key(confirmed(), ['payment_method' => 1]));
}

function disputeOf(PaymentIntent $payment): ?Dispute
{
    return stripe()->disputes->all(['payment_intent' => $payment->id])->data[0] ?? null;
}

// Typed on Stripe's own Checkout page on 2027-01-01.
it('takes cards that have only a number', function (string $number, array $expected) {
    $payment = typed($number);
    $card = stripe()->paymentMethods->retrieve($payment->payment_method)->card;

    expect($payment->status)->toBe('succeeded')
        ->and([$card->brand, $card->last4, $card->funding, $card->country, $card->three_d_secure_usage->supported])->toBe($expected);
})->with([
    ['6011981111111113', ['discover', '1113', 'debit', 'US', true]],
    ['6555900000604105', ['discover', '4105', 'credit', 'US', true]],
    ['36227206271667', ['diners', '1667', 'credit', 'US', false]],
    ['6200000000000047', ['unionpay', '0047', 'debit', 'CN', true]],
    ['6205500000000000004', ['unionpay', '0004', 'debit', 'US', true]],
    ['3530111333300000', ['jcb', '0000', 'credit', 'JP', false]],
    ['4000006820000007', ['visa', '0007', 'credit', 'SA', true]],
]);

it('says what 3D Secure found out without asking the customer', function (string $number, array $expected) {
    $secure = stripe()->charges->retrieve(typed($number)->latest_charge)->payment_method_details->card->three_d_secure;

    expect([$secure->authentication_flow, $secure->electronic_commerce_indicator, $secure->result])->toBe($expected);
})->with([
    ['4000000032200000', ['frictionless', '05', 'authenticated']],
    ['6200000000000047', [null, '06', 'attempt_acknowledged']],
]);

it('asks the customer with these', function (string $number) {
    $payment = typed($number);
    expect($payment->status)->toBe('requires_action');

    $this->fake->browser($payment->id)->completesAuthentication();
    expect(stripe()->paymentIntents->retrieve($payment->id)->status)->toBe('succeeded');
})->with(['4000008400000027', '4000582600000045', '4000582600000094', '4000582600000102', '4000582600000110']);

it('disputes payments with these', function (string $number, string $reason, string $status, string $code, int $refunded) {
    $payment = typed($number);
    $dispute = disputeOf($payment);

    expect([$dispute->reason, $dispute->status, $dispute->amount, $dispute->payment_method_details->card->network_reason_code])->toBe([$reason, $status, 10000, $code])
        ->and(stripe()->charges->retrieve($payment->latest_charge)->amount_refunded)->toBe($refunded);
})->with([
    ['4061219946393810', 'fraudulent', 'needs_response', '10.4', 0],
    ['6026507838377928', 'fraudulent', 'needs_response', '7030', 0],
    ['4054561192161907', 'product_not_received', 'needs_response', '13.1', 0],
    ['4000000001000050', 'fraudulent', 'needs_response', '10.4', 10000],
    ['4000000001000068', 'fraudulent', 'warning_needs_response', '10', 10000],
]);

it('disputes what is left after a refund', function () {
    $payment = typed('4000008400000795');
    expect(disputeOf($payment))->toBeNull();

    stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 3000]);
    expect(disputeOf($payment)->amount)->toBe(7000);
});

it('fills in the evidence that Stripe knows', function () {
    $address = ['line1' => '1 Main St', 'line2' => 'Flat 2', 'city' => 'Dublin', 'state' => 'CA', 'postal_code' => '94110', 'country' => 'US'];
    $this->fake->timeStartsAt('2027-01-01 01:59:36');
    $payment = typed('4000000001000050', ['billing_details' => ['name' => 'Ada', 'email' => 'ada@example.com', 'address' => $address]]);
    $evidence = disputeOf($payment)->evidence;

    expect($evidence->billing_address)->toBe("1 Main St\nFlat 2\nDublin, CA, 94110, US")
        ->and($evidence->customer_email_address)->toBe('ada@example.com')
        ->and($evidence->customer_name)->toBe('Ada')
        ->and($evidence->shipping_address)->toBeNull()
        ->and($evidence->refund_refusal_explanation)->toBe('This payment was refunded for £100.00 on 2027 01 Jan 01:59:36 UTC.');
});

it('takes what the evidence lacks from the customer and the payment', function () {
    $customer = stripe()->customers->create(['name' => 'Cus', 'email' => 'cus@example.com', 'address' => ['line1' => '9 Cust', 'country' => 'US']])->id;
    $evidence = fn (array $extra) => disputeOf(stripe()->paymentIntents->create(confirmed('pm_card_createDispute', ['customer' => $customer] + $extra)))->evidence;

    expect($evidence([]))->billing_address->toBe("9 Cust\nUS")->customer_email_address->toBe('cus@example.com')->customer_name->toBe('Cus')
        ->and($evidence(['receipt_email' => 'bob@example.com', 'shipping' => ['name' => 'Bob', 'address' => ['line1' => '2 Side St', 'city' => 'Cork', 'country' => 'IE'], 'carrier' => 'UPS', 'tracking_number' => '123']]))
        ->customer_email_address->toBe('bob@example.com')->shipping_address->toBe("2 Side St\nCork, IE")->shipping_carrier->toBe('UPS')->shipping_tracking_number->toBe('123');
});

// Checked in Stripe test mode on 2027-01-01.
it('declines payments with cards that can be saved', function (string $token, string $code, bool $canBeSaved) {
    $card = fn (): string => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => $token]])->id;
    $save = fn () => stripe()->paymentMethods->attach($card(), ['customer' => customer()])->id;

    expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card())))->getDeclineCode())->toBe($code);
    $canBeSaved ? expect($save())->toStartWith('pm_') : expect(thrownBy($save)->getDeclineCode())->toBe($code);
})->with([
    ['tok_visa_debit_chargeDeclinedInsufficientFunds', 'insufficient_funds', false],
    ['tok_visa_chargeCustomerFailLostCard', 'lost_card', true],
    ['tok_visa_chargeCustomerFailStolenCard', 'stolen_card', true],
]);
