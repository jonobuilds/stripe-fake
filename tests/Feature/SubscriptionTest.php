<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;

const CREATED = ['customer.updated', 'invoice.created', 'invoice.finalized'];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** Leaves the events of the customer, card and price out. */
function subscribeAndListen(?string $card = 'pm_card_visa', array $extra = []): array
{
    $customer = member($card);
    $price = monthly();
    $before = count(test()->fake->events());
    $subscription = stripe()->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => $price]]]);

    return [$subscription, sentAfter($before)];
}

it('starts a subscription and takes the first payment', function () {
    [$subscription, $events] = subscribeAndListen();
    $invoice = invoiceOf($subscription);
    $payment = paymentOf($subscription);

    expect($subscription->status)->toBe('active')
        ->and($subscription->items->data)->toHaveCount(1)
        ->and($subscription->items->data[0]->price->unit_amount)->toBe(1000)
        ->and($subscription->items->data[0]->quantity)->toBe(1)
        ->and([$invoice->status, $invoice->billing_reason, $invoice->amount_due, $invoice->amount_paid, $invoice->amount_remaining])->toBe(['paid', 'subscription_create', 1000, 1000, 0])
        ->and([$invoice->attempted, $invoice->attempt_count, $invoice->auto_advance])->toBe([true, 1, false])
        ->and([$payment->status, $payment->amount, $payment->customer, $payment->setup_future_usage, $payment->description])->toBe(['succeeded', 1000, $subscription->customer, 'off_session', 'Subscription creation'])
        ->and($this->fake)->toHaveCaptured(1000, 'gbp')
        ->and($events)->toBe(['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded', ...CREATED, 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.created']);
});

it('leaves the subscription incomplete when the first payment is declined', function () {
    [$subscription, $events] = subscribeAndListen('pm_card_chargeCustomerFail');
    $invoice = invoiceOf($subscription);

    expect($subscription->status)->toBe('incomplete')
        ->and([$invoice->status, $invoice->amount_paid, $invoice->amount_remaining, $invoice->attempted, $invoice->attempt_count, $invoice->auto_advance])->toBe(['open', 0, 1000, true, 1, true])
        ->and(paymentOf($subscription)->status)->toBe('requires_payment_method')
        ->and($this->fake->timesCaptured())->toBe(0)
        ->and($events)->toBe(['payment_intent.created', 'charge.failed', 'payment_intent.payment_failed', 'invoice.payment_failed', ...CREATED, 'customer.subscription.created']);
});

it('lets the test decide how the first payment goes', function () {
    $this->fake->nextConfirmation()->declines('insufficient_funds');

    $subscription = subscribe();

    expect($subscription->status)->toBe('incomplete')
        ->and(paymentOf($subscription)->last_payment_error->decline_code)->toBe('insufficient_funds');
});

it('waits for authentication', function () {
    [$subscription, $events] = subscribeAndListen('pm_card_authenticationRequired');
    $invoice = invoiceOf($subscription);

    expect($subscription->status)->toBe('incomplete')
        ->and([$invoice->status, $invoice->attempted, $invoice->attempt_count])->toBe(['open', true, 0])
        ->and(paymentOf($subscription)->status)->toBe('requires_action')
        ->and($events)->toBe(['payment_intent.created', 'payment_intent.requires_action', 'invoice.payment_failed', 'invoice.payment_action_required', ...CREATED, 'customer.subscription.created']);

    $before = count($this->fake->events());
    $this->fake->browser(paymentOf($subscription)->id)->completesAuthentication();

    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('active')
        ->and(invoiceOf($subscription)->status)->toBe('paid')
        ->and($this->fake)->toHaveCaptured(1000, 'gbp')
        ->and(sentAfter($before))->toBe(['charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.updated']);
});

it('waits for the customer to pay when the first payment is left to them', function () {
    [$subscription, $events] = subscribeAndListen(null, ['payment_behavior' => 'default_incomplete']);
    $invoice = invoiceOf($subscription);

    expect($subscription->status)->toBe('incomplete')
        ->and([$invoice->status, $invoice->attempted, $invoice->attempt_count, $invoice->auto_advance])->toBe(['open', false, 0, false])
        ->and(paymentOf($subscription)->status)->toBe('requires_payment_method')
        ->and($events)->toBe(['payment_intent.created', ...CREATED, 'customer.subscription.created']);
});

it('starts the subscription when the customer pays in the browser', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete', 'payment_settings' => ['save_default_payment_method' => 'on_subscription']]);
    $before = count($this->fake->events());

    $this->fake->browser(paymentOf($subscription)->id)->pays();

    $paid = stripe()->subscriptions->retrieve($subscription->id);
    expect($paid->status)->toBe('active')
        ->and($paid->default_payment_method)->toBe(paymentOf($subscription)->payment_method)
        ->and(sentAfter($before))->toBe(['payment_method.attached', 'charge.succeeded', 'payment_intent.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.updated'])
        ->and(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['data']['previous_attributes'])->toBe(['default_payment_method' => null, 'status' => 'incomplete'])
        ->and(json_decode($this->fake->lastEvent('invoice.updated')->payload, true)['data']['previous_attributes'])
        ->toBe(['amount_paid' => 0, 'amount_remaining' => 1000, 'attempt_count' => 0, 'attempted' => false, 'status' => 'open', 'status_transitions' => ['paid_at' => null]] + (Version::isBefore('2025-03-31.basil') ? ['paid' => false] : []));
});

it('stays incomplete when the customer is declined in the browser, and can still be paid', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
    $before = count($this->fake->events());

    $this->fake->browser(paymentOf($subscription)->id)->declines();

    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('incomplete')
        ->and([invoiceOf($subscription)->status, invoiceOf($subscription)->attempt_count, invoiceOf($subscription)->attempted])->toBe(['open', 1, true])
        ->and(stripe()->customers->retrieve($subscription->customer)->delinquent)->toBeTrue()
        ->and(sentAfter($before))->toBe(['charge.failed', 'payment_intent.payment_failed', 'invoice.payment_failed', 'invoice.updated', 'customer.updated']);

    stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);

    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('active')
        ->and(stripe()->customers->retrieve($subscription->customer)->delinquent)->toBeFalse();
});

it('counts one attempt however often the customer is declined', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
    foreach ([1, 2] as $try) {
        thrownBy(fn () => stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => 'pm_card_visa_chargeDeclined']));
    }

    expect(invoiceOf($subscription)->attempt_count)->toBe(1);
});

it('stops collecting once a declined subscription is paid', function () {
    $subscription = subscribe('pm_card_chargeCustomerFail');
    expect(invoiceOf($subscription)->auto_advance)->toBeTrue();

    stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test']);

    expect(invoiceOf($subscription)->auto_advance)->toBeFalse();
});

it('creates nothing when the application asks for an error instead', function (string $card, string $code, array $events) {
    $customer = member($card);
    $price = monthly();
    $before = count($this->fake->events());

    $error = thrownBy(fn () => stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'payment_behavior' => 'error_if_incomplete']));

    expect($error)->toBeInstanceOf(CardException::class)
        ->and([$error->getHttpStatus(), $error->getStripeCode()])->toBe([402, $code])
        ->and(stripe()->subscriptions->all(['customer' => $customer, 'status' => 'all'])->data)->toBe([])
        ->and(stripe()->invoices->all(['customer' => $customer])->data)->toBe([])
        ->and(json_decode($this->fake->lastEvent('payment_intent.canceled')->payload, true)['data']['object'])->toMatchArray(['cancellation_reason' => 'failed_invoice'] + (Version::isBefore('2025-03-31.basil') ? ['invoice' => null] : []))
        ->and(sentAfter($before))->toBe($events);
})->with([
    'declined' => ['pm_card_chargeCustomerFail', 'card_declined', ['payment_intent.created', 'charge.failed', 'payment_intent.payment_failed', 'payment_intent.canceled']],
    'needs authentication' => ['pm_card_authenticationRequired', 'subscription_payment_intent_requires_action', ['payment_intent.created', 'payment_intent.requires_action', 'payment_intent.canceled']],
]);

it('starts a trial without taking money', function () {
    [$subscription, $events] = subscribeAndListen(extra: ['trial_period_days' => 14]);
    $invoice = invoiceOf($subscription);

    expect($subscription->status)->toBe('trialing')
        ->and($subscription->trial_end - $subscription->trial_start)->toBe(14 * 86400)
        ->and($subscription->billing_cycle_anchor)->toBe($subscription->trial_end)
        ->and(Version::isBefore('2025-03-31.basil') ? $subscription->current_period_end : $subscription->items->data[0]->current_period_end)->toBe($subscription->trial_end)
        ->and($subscription->pending_setup_intent)->toBeNull()
        ->and([$invoice->status, $invoice->amount_due, $invoice->attempted, $invoice->attempt_count])->toBe(['paid', 0, true, 0])
        ->and($this->fake->timesCaptured())->toBe(0)
        ->and($events)->toBe(['setup_intent.created', 'setup_intent.succeeded', ...CREATED, 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.created']);
});

it('asks for a card during a trial that started without one', function () {
    [$subscription, $events] = subscribeAndListen(null, ['trial_period_days' => 14]);

    expect($subscription->status)->toBe('trialing')
        ->and(stripe()->setupIntents->retrieve($subscription->pending_setup_intent)->status)->toBe('requires_payment_method')
        ->and($events)->toBe(['setup_intent.created', ...CREATED, 'invoice.paid', 'invoice.payment_succeeded', 'customer.subscription.created']);
});

it('cancels at once', function () {
    $subscription = subscribe();
    $before = count($this->fake->events());

    $canceled = stripe()->subscriptions->cancel($subscription->id, ['cancellation_details' => ['comment' => 'Moving', 'feedback' => 'too_expensive']]);

    expect($canceled->status)->toBe('canceled')
        ->and($canceled->canceled_at)->toBeInt()
        ->and($canceled->ended_at)->toBeInt()
        ->and([$canceled->cancellation_details->comment, $canceled->cancellation_details->feedback, $canceled->cancellation_details->reason])->toBe(['Moving', 'too_expensive', 'cancellation_requested'])
        ->and(sentAfter($before))->toBe(['customer.subscription.deleted'])
        ->and(thrownBy(fn () => stripe()->subscriptions->cancel($subscription->id)))->toBeInstanceOf(InvalidRequestException::class);
});

it('gives up the open invoice when an unpaid subscription is cancelled', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
    $before = count($this->fake->events());

    expect(stripe()->subscriptions->cancel($subscription->id)->status)->toBe('incomplete_expired')
        ->and(invoiceOf($subscription)->status)->toBe('void')
        ->and(paymentOf($subscription)->status)->toBe('canceled')
        ->and(sentAfter($before))->toBe(['invoice.updated', 'invoice.voided', 'payment_intent.canceled', 'customer.subscription.updated']);
});

it('cancels at the end of the period, and can be kept until then', function () {
    $subscription = subscribe();
    $before = count($this->fake->events());

    $ending = stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => true]);
    expect([$ending->status, $ending->cancel_at_period_end, $ending->ended_at])->toBe(['active', true, null])
        ->and($ending->cancel_at)->toBe($ending->items->data[0]->current_period_end ?? $ending->current_period_end)
        ->and($ending->canceled_at)->toBeInt();

    $kept = stripe()->subscriptions->update($subscription->id, ['cancel_at_period_end' => false]);
    expect([$kept->status, $kept->cancel_at_period_end, $kept->cancel_at, $kept->canceled_at, $kept->cancellation_details->reason])->toBe(['active', false, null, null, null])
        ->and(sentAfter($before))->toBe(['customer.subscription.updated', 'customer.subscription.updated']);
});

it('only changes the details and metadata of a subscription that was cancelled', function () {
    $id = subscribe()->id;
    stripe()->subscriptions->cancel($id);

    expect(stripe()->subscriptions->update($id, ['metadata' => ['a' => 'b']])->metadata->toArray())->toBe(['a' => 'b'])
        ->and(thrownBy(fn () => stripe()->subscriptions->update($id, ['cancel_at_period_end' => true]))->getStripeCode())->toBe('invalid_canceled_subscription_fields');
});

it('cancels the subscriptions of a customer who is deleted', function () {
    $subscription = subscribe();
    $before = count($this->fake->events());

    stripe()->customers->delete($subscription->customer);

    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('canceled')
        ->and(sentAfter($before))->toBe(['customer.deleted', 'customer.subscription.deleted']);
});

it('ends an unpaid subscription as cancelled when its customer is deleted', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);

    stripe()->customers->delete($subscription->customer);

    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('canceled')
        ->and(json_decode($this->fake->lastEvent('customer.subscription.updated')->payload, true)['data']['object']['status'])->toBe('incomplete_expired');
});

it('numbers the invoices of a customer', function () {
    $customer = member();
    $numbers = array_map(fn () => invoiceOf(subscribe(extra: ['customer' => $customer]))->number, [1, 2]);

    expect($numbers[0])->toEndWith('-0001')->and($numbers[1])->toEndWith('-0002');
});

it('describes the payment as the subscription', function () {
    expect(paymentOf(subscribe(extra: ['description' => 'Gold plan']))->description)->toBe('Gold plan');
});

it('forgets a card that is detached', function () {
    $customer = member();
    $card = stripe()->customers->retrieve($customer)->invoice_settings->default_payment_method;
    $id = subscribe(extra: ['customer' => $customer, 'default_payment_method' => $card])->id;

    stripe()->paymentMethods->detach($card);

    expect(stripe()->subscriptions->retrieve($id)->default_payment_method)->toBeNull();
});

it('does not let the application change or cancel the payment of an invoice', function (callable $change) {
    $payment = paymentOf(subscribe(null, ['payment_behavior' => 'default_incomplete']));

    expect(thrownBy(fn () => $change($payment->id)))->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->paymentIntents->retrieve($payment->id)->toArray())->toBe($payment->toArray());
})->with([
    'cancel' => [fn (string $id) => stripe()->paymentIntents->cancel($id)],
    'change the amount' => [fn (string $id) => stripe()->paymentIntents->update($id, ['amount' => 5])],
]);

// https://docs.stripe.com/billing/subscriptions/webhooks "Sent when the invoice requires customer authentication."
it('says that the customer has to authenticate a payment that they made themselves', function () {
    $subscription = subscribe(null, ['payment_behavior' => 'default_incomplete']);
    expect(invoiceOf($subscription)->attempted)->toBeFalse();

    $events = listenTo(fn () => stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => 'pm_card_authenticationRequired', 'return_url' => 'https://shop.test/back']));

    expect($events)->toContain('payment_intent.requires_action', 'invoice.payment_action_required')
        ->and(invoiceOf($subscription)->attempted)->toBeTrue()
        ->and(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('incomplete');
});
