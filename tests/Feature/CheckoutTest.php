<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Webhook;

/*
 * What a session looks like, and what Stripe refuses, is compared with Stripe test mode in tests/Contract/CheckoutStories.php.
 * These tests are about what a test can do with the page.
 */

beforeEach(function (): void {
    $this->fake = StripeFake::install();
});

it('takes the money when the customer completes the page', function (): void {
    $id = session(['metadata' => ['order' => '7']])->id;

    $this->fake->checkout($id)->completes(details: ['email' => 'sam@example.com', 'name' => 'Sam']);

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent']]);
    expect($session->status)->toBe('complete')
        ->and($session->payment_status)->toBe('paid')
        ->and($session->url)->toBeNull()
        ->and($session->customer_details->email)->toBe('sam@example.com')
        ->and($session->payment_intent->amount_received)->toBe(3000)
        ->and($this->fake)->toHaveCaptured(3000, 'gbp')->toHaveCapturedOnce();
});

it('sends a signed event for the webhook of the application', function (): void {
    $id = session(['metadata' => ['order' => '7']])->id;
    $this->fake->checkout($id)->completes();

    $sent = $this->fake->lastEvent('checkout.session.completed');
    $request = $sent->signedWith('whsec_test');
    $event = Webhook::constructEvent($request->payload, $request->signature, 'whsec_test');

    expect($event->data->object->id)->toBe($id)
        ->and($event->data->object->payment_status)->toBe('paid')
        ->and($event->data->object->metadata->toArray())->toBe(['order' => '7']);
});

it('makes no payment before the customer completes the page', function (): void {
    session();

    expect(stripe()->paymentIntents->all()->data)->toBe([])
        ->and($this->fake)->toHaveCapturedTimes(0);
});

it('leaves the page open after a decline, so that the customer can try again', function (): void {
    $id = session()->id;

    $this->fake->checkout($id)->declines('insufficient_funds');

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent']]);
    expect($session->status)->toBe('open')
        ->and($session->payment_status)->toBe('unpaid')
        ->and($session->payment_intent->last_payment_error->decline_code)->toBe('insufficient_funds');

    $this->fake->checkout($id)->completes();

    expect(stripe()->checkout->sessions->retrieve($id)->payment_intent)->toBe($session->payment_intent->id)
        ->and($this->fake)->toHaveCapturedOnce();
});

it('starts a subscription that can renew', function (): void {
    $id = session(forPlan() + ['customer_email' => 'sam@example.com'])->id;
    $this->fake->checkout($id)->completes();

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['subscription', 'customer']]);
    expect($session->subscription->status)->toBe('active')
        ->and($session->subscription->default_payment_method)->toStartWith('pm_')
        ->and($session->customer->email)->toBe('sam@example.com');

    $this->fake->subscription($session->subscription->id)->renews();

    expect($this->fake)->toHaveCapturedTimes(2);
});

it('starts nothing when the first payment of a subscription is declined', function (): void {
    $id = session(forPlan() + ['customer' => customer()])->id;
    $this->fake->checkout($id)->declines();

    expect(stripe()->checkout->sessions->retrieve($id)->status)->toBe('open')
        ->and(stripe()->subscriptions->all(['status' => 'active'])->data)->toBe([]);

    $this->fake->checkout($id)->completes();

    expect(stripe()->subscriptions->all(['status' => 'active'])->data)->toHaveCount(1)
        ->and($this->fake)->toHaveCapturedOnce();
});

it('charges a fee with the first period of a subscription only', function (): void {
    $plan = forPlan();
    $plan['line_items'][] = ['price_data' => ['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Setup']], 'quantity' => 1];
    $id = session($plan + ['customer' => customer()])->id;
    $this->fake->checkout($id)->completes();
    $subscription = stripe()->checkout->sessions->retrieve($id)->subscription;

    expect($this->fake)->toHaveCaptured(1700, 'gbp');

    $this->fake->subscription($subscription)->renews();

    expect($this->fake)->toHaveCaptured(2900, 'gbp');
});

it('starts a trial without a card when the page does not ask for one', function (): void {
    $id = session(forPlan() + ['customer' => customer(), 'payment_method_collection' => 'if_required', 'subscription_data' => ['trial_period_days' => 14]])->id;

    $this->fake->checkout($id)->completes(null);

    $subscription = stripe()->checkout->sessions->retrieve($id, ['expand' => ['subscription']])->subscription;
    expect($subscription->status)->toBe('trialing')
        ->and($subscription->default_payment_method)->toBeNull();
});

it('saves a card for later payments', function (): void {
    $customer = customer();
    $id = session(['mode' => 'setup', 'line_items' => null, 'customer' => $customer, 'currency' => 'gbp'])->id;
    $this->fake->checkout($id)->completes();

    $card = stripe()->checkout->sessions->retrieve($id, ['expand' => ['setup_intent']])->setup_intent->payment_method;
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => $card, 'off_session' => true, 'confirm' => true, 'automatic_payment_methods' => ['enabled' => true]]);

    expect($payment->status)->toBe('succeeded');
});

it('keeps what the customer filled in', function (): void {
    $id = session(['custom_fields' => [['key' => 'engraving', 'type' => 'text', 'label' => ['type' => 'custom', 'custom' => 'Engraving']]]])->id;

    $this->fake->checkout($id)->completes(details: ['custom_fields' => ['engraving' => 'For Sam'], 'phone' => '+441134960000', 'address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']]);

    $session = stripe()->checkout->sessions->retrieve($id);
    expect($session->custom_fields[0]->text->value)->toBe('For Sam')
        ->and($session->customer_details->phone)->toBe('+441134960000')
        ->and($session->customer_details->address->postal_code)->toBe('LS1 1AA');
});

it('changes an existing customer only when customer_update says so', function (array $extra, ?string $name): void {
    $customer = stripe()->customers->create(['email' => 'sam@example.com'])->id;
    $id = session($extra + ['customer' => $customer])->id;
    $this->fake->checkout($id)->completes(details: ['name' => 'Sam']);

    expect(stripe()->customers->retrieve($customer)->name)->toBe($name);
})->with([
    'without it' => [[], null],
    'with it' => [['customer_update' => ['name' => 'auto']], 'Sam'],
]);

it('counts a coupon only when the customer has paid', function (): void {
    $coupon = stripe()->coupons->create(['percent_off' => 50])->id;
    $id = session(['discounts' => [['coupon' => $coupon]]])->id;

    expect(stripe()->coupons->retrieve($coupon)->times_redeemed)->toBe(0);

    $this->fake->checkout($id)->completes();

    expect(stripe()->coupons->retrieve($coupon)->times_redeemed)->toBe(1)
        ->and($this->fake)->toHaveCaptured(1500, 'gbp');
});

it('leaves outcomes alone that were planned for the application', function (): void {
    $this->fake->nextConfirmation()->declines();
    $id = session()->id;
    $this->fake->checkout($id)->completes();

    expect($this->fake)->toHaveCapturedOnce();

    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true]]);
    expect(thrownBy(fn () => stripe()->paymentIntents->confirm($payment->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']))->getMessage())->toContain('declined');
});

it('expires when nobody paid in time', function (): void {
    $id = session()->id;
    $this->fake->checkout($id)->expires();

    expect(stripe()->checkout->sessions->retrieve($id)->status)->toBe('expired')
        ->and($this->fake->lastEvent('checkout.session.expired')->type)->toBe('checkout.session.expired');
    thrownBy(fn () => stripe()->checkout->sessions->expire($id));
});

/** A plan of 7.00 a week that is billed in three days. */
function billedLater(array $data = [], array $extra = []): array
{
    return $extra + ['mode' => 'subscription', 'customer' => customer(), 'line_items' => [['price' => weekly(700), 'quantity' => 1]], 'subscription_data' => $data + ['billing_cycle_anchor' => time() + 3 * DAY]];
}

it('takes the days before the billing date, and then whole periods', function (): void {
    $terms = billedLater();
    $session = session($terms);
    $this->fake->checkout($session->id)->completes();
    $paid = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['subscription']]);

    expect($session->amount_total)->toBe(300)
        ->and($paid->payment_status)->toBe('paid')
        ->and(periodOf($paid->subscription)[1])->toBe($terms['subscription_data']['billing_cycle_anchor'])
        ->and($this->fake)->toHaveCaptured(300, 'gbp');

    $this->fake->subscription($paid->subscription->id)->renews();

    expect($this->fake)->toHaveCaptured(1000, 'gbp');
});

it('takes nothing before the billing date when the application says so, but keeps the card', function (): void {
    $session = session(billedLater(['proration_behavior' => 'none'], ['payment_method_collection' => 'if_required']));
    $this->fake->checkout($session->id)->completes();
    $done = stripe()->checkout->sessions->retrieve($session->id, ['expand' => ['subscription']]);

    expect([$session->amount_total, $done->payment_status, $done->invoice, $done->subscription->status])->toBe([0, 'no_payment_required', null, 'active'])
        ->and($this->fake)->toHaveCapturedTimes(0);

    $this->fake->subscription($done->subscription->id)->renews();

    expect($this->fake)->toHaveCaptured(700, 'gbp');
});

it('counts a coupon for one invoice only for the days before the billing date', function (): void {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'once'])->id;
    $session = session(billedLater([], ['discounts' => [['coupon' => $coupon]]]));
    $this->fake->checkout($session->id)->completes();

    expect([$session->amount_subtotal, $session->amount_total])->toBe([300, 150])
        ->and($this->fake)->toHaveCaptured(150, 'gbp');

    $this->fake->subscription(stripe()->checkout->sessions->retrieve($session->id)->subscription)->renews();

    expect($this->fake)->toHaveCaptured(850, 'gbp');
});

it('puts the issuer on the invoices of a subscription', function (): void {
    $account = $this->fake->connectAccount()->id;
    $id = session(billedLater(['invoice_settings' => ['issuer' => ['type' => 'account', 'account' => $account]]]))->id;
    $this->fake->checkout($id)->completes();
    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['invoice']]);

    expect($session->invoice->issuer->toArray())->toBe(['type' => 'account', 'account' => $account]);
})->skip(Version::isBefore('2023-10-16'), 'Not in this API version.');

it('explains what a customer cannot do', function (Closure $do, string $why): void {
    expect(fn () => $do($this->fake))->toThrow(StripeFakeException::class, $why);
})->with([
    'an unknown session' => [fn (StripeFake $fake) => $fake->checkout('cs_test_unknown')->completes(), "There is no Checkout Session 'cs_test_unknown'"],
    'an expired session' => [function (StripeFake $fake): void {
        $id = session()->id;
        $fake->checkout($id)->expires();
        $fake->checkout($id)->completes();
    }, 'is expired'],
    'paying twice' => [function (StripeFake $fake): void {
        $id = session()->id;
        $fake->checkout($id)->completes();
        $fake->checkout($id)->completes();
    }, 'is complete'],
    'paying without a card' => [fn (StripeFake $fake) => $fake->checkout(session()->id)->completes(null), 'asks for a card'],
    'paying with a card that is always declined' => [fn (StripeFake $fake) => $fake->checkout(session()->id)->completes('pm_card_visa_chargeDeclined'), 'Use declines()'],
    'paying with no test card' => [fn (StripeFake $fake) => $fake->checkout(session()->id)->completes('pm_123'), 'the name of a test card'],
    'declining a card that only is saved' => [fn (StripeFake $fake) => $fake->checkout(session(['mode' => 'setup', 'line_items' => null, 'currency' => 'gbp'])->id)->declines(), 'takes no payment'],
    'a code for an amount before the billing date' => [function (StripeFake $fake): void {
        $coupon = stripe()->coupons->create(['amount_off' => 100, 'currency' => 'gbp'])->id;
        stripe()->promotionCodes->create((Version::isBefore('2025-09-30.clover') ? ['coupon' => $coupon] : ['promotion' => ['type' => 'coupon', 'coupon' => $coupon]]) + ['code' => 'ONEOFF']);
        $fake->checkout(session(billedLater([], ['allow_promotion_codes' => true]))->id)->entersPromotionCode('ONEOFF');
    }, 'amount_off does not work with a billing cycle anchor'],
    'paying after the billing date' => [function (StripeFake $fake): void {
        $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => time()])->id;
        $customer = stripe()->customers->create(['test_clock' => $clock])->id;
        $id = session(billedLater([], ['customer' => $customer]))->id;
        stripe()->testHelpers->testClocks->advance($clock, ['frozen_time' => time() + 4 * DAY]);
        $fake->checkout($id)->completes();
    }, 'billing_cycle_anchor of the Checkout Session is over'],
    'an unknown payment link' => [function (StripeFake $fake): void {
        customer();
        $fake->openPaymentLink('plink_unknown');
    }, "There is no payment link 'plink_unknown'"],
]);

it('refuses what it does not have, and names it', function (array $extra, string $name): void {
    expect(thrownBy(fn () => session($extra)))->toBeInstanceOf(UnsupportedRequest::class)
        ->and(implode(' ', StripeFake::finish()))->toContain($name);
})->with([
    'a statement descriptor for the payment' => [['payment_intent_data' => ['statement_descriptor' => 'SHOP']], 'payment_intent_data[statement_descriptor]'],
]);

it('gives every customer of a payment link a session of their own', function (): void {
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'Mug']])->id;
    $link = stripe()->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]], 'metadata' => ['campaign' => 'spring']])->id;

    $first = $this->fake->openPaymentLink($link);
    $second = $this->fake->openPaymentLink($link);
    $first->completes();

    $session = stripe()->checkout->sessions->retrieve($first->id);
    expect($first->id)->not->toBe($second->id)
        ->and($session->payment_link)->toBe($link)
        ->and($session->payment_status)->toBe('paid')
        ->and($session->metadata->toArray())->toBe(['campaign' => 'spring'])
        ->and(stripe()->checkout->sessions->all(['payment_link' => $link])->data)->toHaveCount(2)
        ->and($this->fake)->toHaveCaptured(1500, 'gbp');
});

it('starts a trial from a payment link', function (): void {
    $plan = forPlan();
    $link = stripe()->paymentLinks->create(['line_items' => $plan['line_items'], 'subscription_data' => ['trial_period_days' => 7]])->id;
    $page = $this->fake->openPaymentLink($link);
    $page->completes();

    expect(stripe()->checkout->sessions->retrieve($page->id, ['expand' => ['subscription']])->subscription->status)->toBe('trialing')
        ->and($this->fake)->toHaveCapturedTimes(0);
});

it('does not open a payment link that is not active', function (): void {
    $link = stripe()->paymentLinks->create(['line_items' => forPlan()['line_items']])->id;
    stripe()->paymentLinks->update($link, ['active' => false]);

    expect(fn () => $this->fake->openPaymentLink($link))->toThrow(StripeFakeException::class, 'is not active');
});

it('uses the default settings of the customer portal when a session names none', function (): void {
    $visit = stripe()->billingPortal->sessions->create(['customer' => customer(), 'return_url' => 'https://shop.test/account']);

    expect($visit->url)->toStartWith('https://billing.stripe.com/')
        ->and(stripe()->billingPortal->configurations->retrieve($visit->configuration)->is_default)->toBeTrue()
        ->and(stripe()->billingPortal->configurations->all()->data)->toHaveCount(1);
});

it('keeps the sessions of connected accounts apart', function (): void {
    $id = stripe()->checkout->sessions->create([
        'mode' => 'payment', 'success_url' => 'https://shop.test', 'line_items' => [['price_data' => ['currency' => 'gbp', 'unit_amount' => 900, 'product_data' => ['name' => 'Mug']], 'quantity' => 1]],
    ], ['stripe_account' => 'acct_shop'])->id;
    $this->fake->checkout($id)->completes();

    expect(fn () => stripe()->checkout->sessions->retrieve($id))->toThrow(InvalidRequestException::class)
        ->and($this->fake->captured('gbp', 'acct_shop'))->toBe(900)
        ->and($this->fake->captured('gbp'))->toBe(0);
});

// Checked in Stripe test mode on 2026-12-30. https://docs.stripe.com/payments/checkout/free-trials
it('refuses a trial that ends too soon or too late', function (array $trial, string $param): void {
    $error = thrownBy(fn () => session(forPlan() + ['customer' => customer(), 'subscription_data' => $trial]));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getHttpStatus())->toBe(400)
        ->and($error->getError()->param)->toBe($param);
})->with([
    'in the past' => [fn (): array => ['trial_end' => time() - 86400], 'subscription_data[trial_end]'],
    'a day away' => [fn (): array => ['trial_end' => time() + 86400], 'subscription_data[trial_end]'],
    'after more than two years' => [fn (): array => ['trial_end' => time() + 731 * 86400], 'subscription_data[trial_end]'],
    'too many days' => [['trial_period_days' => 731], 'subscription_data[trial_period_days]'],
    'both' => [fn (): array => ['trial_end' => time() + 5 * 86400, 'trial_period_days' => 5], 'subscription_data[trial_end]'],
]);

it('takes a trial of two days or two years', function (int $days): void {
    $id = session(forPlan() + ['customer' => customer(), 'subscription_data' => ['trial_end' => time() + $days * 86400 + ($days === 2 ? 5 : -5)]])->id;
    $this->fake->checkout($id)->completes();

    expect(stripe()->checkout->sessions->retrieve($id, ['expand' => ['subscription']])->subscription->status)->toBe('trialing');
})->with([2, 730]);

it('is found by the address that the application sent the customer to', function (): void {
    $url = session()->url;
    $this->fake->checkout($url)->completes();
    $this->fake->checkout(session()->url.'#fid')->completes();

    $link = stripe()->paymentLinks->create(['line_items' => [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'Mug']])->id, 'quantity' => 1]]]);
    $this->fake->openPaymentLink($link->url.'?prefilled_email=sam%40example.com')->completes();

    expect($this->fake)->toHaveCapturedTimes(3)
        ->and(fn () => $this->fake->checkout('https://checkout.stripe.com/c/pay/cs_test_unknown')->completes())->toThrow(StripeFakeException::class);
});
