<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;

beforeEach(fn () => $this->fake = StripeFake::install());

function post(Server $server, string $target, string $body, string $version = '2026-12-16.endive', string $method = 'POST'): stdClass
{
    $answer = $server->answer(new Request($method, $target, ['authorization' => 'Bearer sk_test_one', 'content-type' => 'application/x-www-form-urlencoded', 'stripe-version' => $version], $body));

    return json_decode((string) $answer?->body);
}

/** What the last event of a type shows in an API version. */
function shownIn(string $version, string $type, callable $do): stdClass
{
    test()->fake->webhooksHaveVersion($version);
    $do();

    return test()->fake->lastEvent($type)->decoded();
}

/** @return list<string> */
function fieldsOf(stdClass $object): array
{
    return array_keys((array) $object);
}

// All of these were checked in Stripe test mode on 2026-12-30, by reading the same objects in every API version.
it('shows the charges of a payment and the refunds of a charge before 2022-11-15', function () {
    $refund = fn () => stripe()->refunds->create(['payment_intent' => paid(), 'amount' => 400]);
    $new = shownIn('2022-11-15', 'payment_intent.succeeded', $refund);
    $event = shownIn('2022-08-01', 'payment_intent.succeeded', $refund);
    $refunded = $this->fake->lastEvent('charge.refunded')->decoded();
    $payment = $event->data->object;

    expect($new->api_version)->toBe('2022-11-15')
        ->and($new->data->object)->not->toHaveProperty('charges')
        ->and($event->api_version)->toBe('2022-08-01')
        ->and($payment->charges->data[0]->id)->toBe($payment->latest_charge)
        ->and([$payment->charges->total_count, $payment->charges->url])->toBe([1, "/v1/charges?payment_intent={$payment->id}"])
        ->and($payment->charges->data[0]->refunds->data)->toBe([])
        ->and($refunded->data->object->refunds->data[0]->amount)->toBe(400)
        ->and($refunded->data->previous_attributes->amount_refunded)->toBe(0)
        ->and($payment->metadata)->toBeInstanceOf(stdClass::class);
});

it('calls the statuses of a payment what they were before 2019-02-11', function () {
    $event = shownIn('2018-11-08', 'payment_intent.requires_action', fn () => stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired')))->data->object;
    thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_card_visa_chargeDeclined')));

    expect([$event->status, $event->allowed_source_types])->toBe(['requires_source_action', $event->payment_method_types])
        ->and($event->next_source_action)->toEqual($event->next_action)
        ->and($this->fake->lastEvent('payment_intent.payment_failed')->decoded()->data->object->status)->toBe('requires_source');
});

it('shows a customer with their lists before 2020-08-27', function () {
    $change = function (): void {
        $subscription = subscribe();
        stripe()->taxIds->create(['type' => 'eu_vat', 'value' => 'DE123456789', 'owner' => ['type' => 'customer', 'customer' => $subscription->customer]]);
        stripe()->customers->update($subscription->customer, ['name' => 'Ada']);
        stripe()->customers->delete($subscription->customer);
    };
    $new = shownIn('2020-08-27', 'customer.updated', $change)->data->object;
    $event = shownIn('2019-10-08', 'customer.updated', $change);
    $customer = $event->data->object;

    expect($new->default_currency)->toBe('gbp')
        ->and($new)->not->toHaveProperty('subscriptions')
        ->and([$customer->subscriptions->total_count, $customer->tax_ids->total_count, $customer->sources->total_count, $customer->account_balance])->toBe([1, 1, 0, 0])
        ->and($customer->subscriptions->data[0]->billing)->toBe('charge_automatically')
        ->and($customer->tax_info)->toBeNull()
        ->and((array) $event->data->previous_attributes)->toBe(['name' => null]);
});

it('shows subscriptions, plans and invoices as they were', function () {
    $version = '2017-08-15';
    $subscription = shownIn($version, 'customer.subscription.created', fn () => subscribe())->data->object;
    $invoice = $this->fake->lastEvent('invoice.payment_succeeded')->decoded()->data->object;
    $line = $invoice->lines->data[0];

    expect([$subscription->billing, $subscription->start, $subscription->tax_percent])->toBe(['charge_automatically', $subscription->start_date, null])
        ->and($subscription->items->data[0]->plan->name)->toBeString()
        ->and($subscription->items->data[0]->plan->tiers)->toBeNull()
        ->and([$invoice->billing_reason, $invoice->closed, $invoice->forgiven, $invoice->date])->toBe(['subscription_update', true, false, $invoice->created])
        ->and($invoice->finalized_at)->toBe($invoice->status_transitions->finalized_at)
        ->and($invoice)->not->toHaveProperty('application_fee_amount')
        ->and([$line->id, $line->subscription, $line->description])->toBe([$subscription->id, null, null])
        ->and($line->unique_id)->toStartWith('il_');
});

it('shows the lines of an invoice and a credit note by their items before 2019-12-03', function () {
    $credit = function (): void {
        $invoice = invoiced([700]);
        stripe()->invoices->finalizeInvoice((string) $invoice->id);
        stripe()->creditNotes->create(['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[0]->id, 'quantity' => 1]]]);
    };
    $note = shownIn('2019-11-05', 'credit_note.created', $credit)->data->object->lines->data[0];
    $line = $this->fake->lastEvent('invoice.finalized')->decoded()->data->object->lines->data[0];

    expect($line->id)->toStartWith('ii_')->toBe($line->invoice_item)
        ->and([$note->invoice_line_item, $note->invoice_line_item_unique_id])->toBe([$line->id, $line->unique_id]);
});

it('shows a schedule with its plans before 2020-08-27', function () {
    $schedule = shownIn('2019-10-08', 'subscription_schedule.created', fn () => stripe()->subscriptionSchedules->create([
        'customer' => member(), 'start_date' => 'now', 'end_behavior' => 'cancel', 'phases' => [['items' => [['price' => monthly()]]] + (ApiVersion::from(Stripe\Util\ApiVersion::CURRENT)->isBefore(ApiVersion::September2025) ? ['iterations' => 1] : ['duration' => ['interval' => 'month']])],
    ]))->data->object;
    $phase = $schedule->phases[0];

    expect($phase->plans)->toHaveCount(1)
        ->and($phase)->not->toHaveProperty('items')
        ->and([$phase->prorate, $phase->tax_percent])->toBe([true, null])
        ->and([$schedule->renewal_behavior, $schedule->renewal_interval, $schedule->billing])->toBe(['cancel', null, 'charge_automatically'])
        ->and($schedule->invoice_settings)->toEqual($schedule->default_settings->invoice_settings);
});

it('shows coupons, products, tiers and sessions as they were', function () {
    $make = function (): void {
        stripe()->coupons->create(['percent_off' => 25.5, 'duration' => 'once']);
        $product = stripe()->products->create(['name' => 'Seat']);
        stripe()->prices->create(['currency' => 'gbp', 'product' => $product->id, 'recurring' => ['interval' => 'month'], 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => [['up_to' => 5, 'unit_amount' => 300], ['up_to' => 'inf', 'unit_amount' => 200]]]);
        $this->fake->checkout(session()->id)->completes();
    };
    $coupon = shownIn('2018-05-21', 'coupon.created', $make)->data->object;
    $plan = $this->fake->lastEvent('plan.created')->decoded()->data->object;
    $session = $this->fake->lastEvent('checkout.session.completed')->decoded()->data->object;

    expect([$coupon->percent_off, $coupon->percent_off_precise])->toBe([26, 25.5])
        ->and([$plan->tiers[0]->amount, $plan->tiers[1]->unit_amount])->toBe([300, 200])
        ->and($session->shipping)->toBeNull()
        ->and(fieldsOf($session))->not->toContain('shipping_details')
        ->and(shownIn('2018-02-28', 'product.created', $make)->data->object->skus->data)->toBe([]);
});

it('calls the event of a renewed card what it was before 2020-08-27', function () {
    $card = savedCard(customer());
    $this->fake->webhooksHaveVersion('2020-03-02');

    expect($this->fake->renewCard($card, 4, 2031)->decoded()->type)->toBe('payment_method.card_automatically_updated');
});

it('delivers an endpoint of the server its events in an older version', function () {
    $server = new Server;
    post($server, '/v1/webhook_endpoints', 'url=http://localhost/old&enabled_events[]=payment_intent.succeeded&enabled_events[]=refund.created&api_version=2020-08-27');
    post($server, '/v1/webhook_endpoints', 'url=http://localhost/new&enabled_events[]=payment_intent.succeeded');
    post($server, '/v1/refunds', 'payment_intent='.post($server, '/v1/payment_intents', 'amount=500&currency=gbp&confirm=true&payment_method=pm_card_visa&automatic_payment_methods[enabled]=true&automatic_payment_methods[allow_redirects]=never')->id);
    $sent = [];
    while (($due = $server->due()) !== []) {
        foreach ($due as $delivery) {
            $delivery->start();
            $delivery->end(200);
            $event = json_decode($delivery->event->payload);
            $sent[basename($delivery->url)][] = [$event->type, $event->api_version, property_exists($event->data->object, 'charges')];
        }
    }

    expect($sent['old'])->toBe([['payment_intent.succeeded', '2020-08-27', true]])
        ->and($sent['new'][0][2])->toBeFalse();
});

it('refuses an endpoint with a version from before payouts', function () {
    saysUnsupported('2017-04-06', fn () => stripe()->webhookEndpoints->create(['url' => 'https://example.com/hook', 'enabled_events' => ['*'], 'api_version' => '2016-07-06']));
});

// https://docs.stripe.com/changelog/acacia/2024-10-28/refund-webhook-update
it('sends the events of a refund to an endpoint with a later version than the request', function () {
    $server = new Server;
    post($server, '/v1/webhook_endpoints', 'url=http://localhost/new&enabled_events[]=refund.created&api_version=2025-04-30.basil');
    $payment = post($server, '/v1/payment_intents', 'amount=500&currency=gbp&confirm=true&payment_method=pm_card_visa&payment_method_types[]=card', '2024-06-20')->id;
    post($server, '/v1/refunds', "payment_intent={$payment}", '2024-06-20');

    expect(array_map(fn ($delivery): string => $delivery->event->type, $server->due()))->toBe(['refund.created'])
        ->and(json_encode(post($server, '/v1/events', '', '2024-06-20', 'GET')))->not->toContain('refund.created');
});

// https://docs.stripe.com/changelog/basil/2025-04-30/additional-context-organization-events "Connect events include both the context and account fields."
it('names the connected account in the context of its events', function () {
    $account = $this->fake->connectAccount()->id;
    stripe()->customers->create();
    $own = $this->fake->lastEvent('customer.created')->decoded();
    stripe()->customers->create([], ['stripe_account' => $account]);
    $event = $this->fake->lastEvent('customer.created')->decoded();

    expect($own)->not->toHaveProperty('context')
        ->and($event->account)->toBe($account)
        ->and($event->context ?? null)->toBe(ApiVersion::from(Stripe\Util\ApiVersion::CURRENT)->isBefore(ApiVersion::April2025) ? null : $account);
});
