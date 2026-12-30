<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\SignedWebhook;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\OpenApi;
use JonoBuilds\StripeFake\Tests\Version;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\Event;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\Util\ApiVersion;
use Stripe\Webhook;

/*
 * Which events are sent, and what is in them, was read from the events that Stripe test mode sent for the contract
 * scenarios on 2026-12-28, unless a comment names another source. Stripe describes each type here:
 * https://docs.stripe.com/api/events/types
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** What an application does with a webhook request. */
function received(WebhookEvent $event, string $secret = 'whsec_test'): Event
{
    $request = $event->signedWith($secret);

    return Webhook::constructEvent($request->payload, $request->signature, $secret);
}

/** @return array{status: string, paymentMethod: bool, error: bool} */
function eventState(string $type): array
{
    $object = received(test()->fake->lastEvent($type))->data->object;

    return ['status' => $object->status, 'paymentMethod' => $object->payment_method !== null, 'error' => ($object->last_payment_error ?? $object->last_setup_error ?? null) !== null];
}

// https://docs.stripe.com/webhooks#verify-manually
it('builds events that pass the signature check', function () {
    $id = paid();

    $event = received($this->fake->lastEvent('payment_intent.succeeded'));

    expect($event->type)->toBe('payment_intent.succeeded')
        ->and($event->id)->toStartWith('evt_')
        ->and($event->livemode)->toBeFalse()
        ->and($event->data->object)->toBeInstanceOf(PaymentIntent::class)
        ->and($event->data->object->id)->toBe($id)
        ->and($event->data->object->amount_received)->toBe(10000);
});

it('fails the signature check when something is wrong', function (callable $damage) {
    paid();
    $request = $this->fake->lastEvent('payment_intent.succeeded')->signedWith('whsec_test');
    [$payload, $signature, $secret] = $damage($request->payload, $request->signature);

    expect(fn () => Webhook::constructEvent($payload, $signature, $secret))->toThrow(SignatureVerificationException::class);
})->with([
    'another secret' => [fn (string $payload, string $signature) => [$payload, $signature, 'whsec_other']],
    'a changed payload' => [fn (string $payload, string $signature) => [str_replace('10000', '1', $payload), $signature, 'whsec_test']],
    'no signature' => [fn (string $payload) => [$payload, '', 'whsec_test']],
]);

// https://docs.stripe.com/webhooks#replay-attacks "a default tolerance of 5 minutes"
it('can be signed at an earlier time', function (int $age, bool $isAccepted) {
    paid();
    $request = $this->fake->lastEvent('payment_intent.succeeded')->signedWith('whsec_test', time() - $age);
    $check = fn () => Webhook::constructEvent($request->payload, $request->signature, 'whsec_test');

    $isAccepted ? expect($check()->type)->toBe('payment_intent.succeeded') : expect($check)->toThrow(SignatureVerificationException::class, 'tolerance');
})->with([[200, true], [400, false]]);

it('refuses to sign with an empty secret', function () {
    paid();

    expect(fn () => $this->fake->lastEvent('payment_intent.succeeded')->signedWith(' '))->toThrow(StripeFakeException::class, 'secret');
});

it('names the request that caused the event', function () {
    $payment = stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']);
    $event = received($this->fake->lastEvent('payment_intent.succeeded'));

    expect($event->request->id)->toBe($payment->getLastResponse()->headers['Request-Id'])
        ->and($event->request->idempotency_key)->toBe('order-7')
        ->and($event->api_version)->toBe(ApiVersion::CURRENT);
});

it('names no request for what happens later', function () {
    stripe()->refunds->create(['payment_intent' => paid()], ['idempotency_key' => 'refund-7']);
    $event = received($this->fake->lastRefund()->fails());

    expect($event->request->id)->toBeNull()->and($event->request->idempotency_key)->toBeNull();
});

it('sends no second event for a repeated request', function () {
    stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']);
    stripe()->paymentIntents->create(confirmed(), ['idempotency_key' => 'order-7']);

    expect(eventTypes())->toBe(['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded']);
});

it('sends the event although the response was lost', function () {
    $this->fake->nextConfirmation()->succeedsButLosesResponse();
    thrownBy(fn () => paid());

    expect(eventTypes())->toBe(['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded']);
});

it('sends nothing for a refused request or a lookup', function () {
    $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;
    thrownBy(fn () => stripe()->paymentIntents->capture($id));
    thrownBy(fn () => stripe()->paymentIntents->create(confirmed('pm_nope')));
    stripe()->paymentIntents->retrieve($id);

    expect(eventTypes())->toBe(['payment_intent.created']);
});

it('keeps an event as it was when the payment changes later', function () {
    $id = authorised();
    $held = $this->fake->lastEvent('payment_intent.amount_capturable_updated');
    stripe()->paymentIntents->capture($id, ['amount_to_capture' => 400]);

    expect(received($held)->data->object->status)->toBe('requires_capture')
        ->and(received($held)->data->object->amount_capturable)->toBe(10000)
        ->and(received($this->fake->lastEvent('payment_intent.succeeded'))->data->object->amount_received)->toBe(400);
});

it('sends the events of a payment', function (callable $act, array $types) {
    $act($this->fake);

    expect(eventTypes())->toBe($types);
})->with([
    'created' => [fn () => stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa']), ['payment_intent.created']],
    'paid' => [fn () => paid(), ['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded']],
    'authorised' => [fn () => authorised(), ['payment_intent.created', 'charge.succeeded', 'payment_intent.amount_capturable_updated']],
    'captured' => [fn () => stripe()->paymentIntents->capture(authorised()), ['payment_intent.created', 'charge.succeeded', 'payment_intent.amount_capturable_updated', 'charge.captured', 'payment_intent.succeeded']],
    'declined' => [fn () => thrownBy(fn () => paid('pm_card_visa_chargeDeclined')), ['payment_intent.created', 'charge.failed', 'payment_intent.payment_failed']],
    'needs authentication' => [fn () => paid('pm_card_authenticationRequired'), ['payment_intent.created', 'payment_intent.requires_action']],
    'canceled' => [fn () => stripe()->paymentIntents->cancel(stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id), ['payment_intent.created', 'payment_intent.canceled']],
    'updated' => [fn () => stripe()->paymentIntents->update(stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id, ['amount' => 200]), ['payment_intent.created']],
    'confirmed again while it waits' => [fn () => stripe()->paymentIntents->confirm(paid('pm_card_authenticationRequired')), ['payment_intent.created', 'payment_intent.requires_action']],
    // https://docs.stripe.com/payments/place-a-hold-on-a-payment-method "the funds are released and the payment status changes to canceled"
    'authorisation expired' => [function (StripeFake $fake) {
        $id = authorised();
        $fake->nextCapture()->isRejected();
        thrownBy(fn () => stripe()->paymentIntents->capture($id));
    }, ['payment_intent.created', 'charge.succeeded', 'payment_intent.amount_capturable_updated', ...(Version::isBefore('2025-03-31.basil') && ! Version::isBefore('2024-10-28.acacia') ? ['refund.created'] : []), 'charge.expired', ...(Version::isBefore('2025-03-31.basil') ? ['charge.refunded'] : []), 'payment_intent.canceled']],
    'card detached before it was confirmed' => [function () {
        $card = savedCard($customer = customer());
        $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => $card])->id;
        stripe()->paymentMethods->detach($card);
        thrownBy(fn () => stripe()->paymentIntents->confirm($id, ['return_url' => 'https://shop.test']));
    }, ['customer.created', 'payment_method.attached', 'payment_intent.created', 'payment_method.detached', 'payment_intent.payment_failed']],
]);

// https://docs.stripe.com/testing "payment_intent.processing, then payment_intent.succeeded", or payment_intent.payment_failed
it('sends the events of a payment that takes days', function (string $method, array $types) {
    $type = $types[array_key_last($types)];
    $this->fake->nextConfirmation()->staysProcessing();
    paid();
    $event = $this->fake->lastPayment()->{$method}();

    expect(eventTypes())->toBe(['payment_intent.created', 'payment_intent.processing', ...$types])
        ->and($event->type)->toBe($type)
        ->and(received($event)->request->id)->toBeNull();
})->with([['settles', ['charge.succeeded', 'payment_intent.succeeded']], ['failsToSettle', ['payment_intent.payment_failed']]]);

it('sends the events of a payment in the browser', function (array $actions, array $types) {
    $id = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp'])->id;
    foreach ($actions as $action) {
        $this->fake->browser($id)->{$action}();
    }

    expect(eventTypes())->toBe(['payment_intent.created', ...(count($actions) > 1 ? ['payment_intent.requires_action'] : []), ...$types]);
})->with([
    [['pays'], ['charge.succeeded', 'payment_intent.succeeded']],
    [['declines'], ['charge.failed', 'payment_intent.payment_failed']],
    [['leaves'], ['payment_intent.requires_action']],
    [['staysProcessing'], ['payment_intent.processing']],
    [['leaves', 'completesAuthentication'], ['charge.succeeded', 'payment_intent.succeeded']],
    [['leaves', 'failsAuthentication'], ['payment_intent.payment_failed']],
]);

it('sends no event when a manual confirmation still has to follow', function () {
    $id = paid('pm_card_authenticationRequired');
    $manual = stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired', ['confirmation_method' => 'manual', 'return_url' => 'https://shop.test']))->id;
    $before = count($this->fake->events());
    $this->fake->browser($manual)->leaves();
    $this->fake->browser($manual)->completesAuthentication();

    expect($this->fake->events())->toHaveCount($before);
});

it('describes a new payment before the attempt', function () {
    stripe()->paymentIntents->create(confirmed(extra: ['customer' => customer()]));

    expect(eventState('payment_intent.created'))->toBe(['status' => 'requires_payment_method', 'paymentMethod' => false, 'error' => false])
        ->and(received($this->fake->lastEvent('payment_intent.created'))->data->object->customer)->toStartWith('cus_')
        ->and(eventState('payment_intent.succeeded'))->toBe(['status' => 'succeeded', 'paymentMethod' => true, 'error' => false]);
});

it('says why a payment failed', function () {
    thrownBy(fn () => paid('pm_card_visa_chargeDeclinedInsufficientFunds'));

    expect(eventState('payment_intent.payment_failed'))->toBe(['status' => 'requires_payment_method', 'paymentMethod' => false, 'error' => true])
        ->and(received($this->fake->lastEvent('payment_intent.payment_failed'))->data->object->last_payment_error->decline_code)->toBe('insufficient_funds');
});

it('sends the events of a setup', function (string $card, array $types, array $created) {
    $create = fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => $card, 'return_url' => 'https://shop.test']);
    $card === 'pm_card_visa_chargeDeclined' ? thrownBy($create) : $create();

    expect(eventTypes())->toBe($types)->and(array_values(eventState('setup_intent.created')))->toBe($created);
})->with([
    'saved' => ['pm_card_visa', ['setup_intent.created', 'setup_intent.succeeded'], ['succeeded', true, false]],
    'needs authentication' => ['pm_card_authenticationRequired', ['setup_intent.created', 'setup_intent.requires_action'], ['requires_action', true, false]],
    'declined' => ['pm_card_visa_chargeDeclined', ['setup_intent.created', 'setup_intent.setup_failed'], ['requires_confirmation', true, true]],
]);

it('sends the events of a setup in the browser', function (array $actions, array $types) {
    $id = stripe()->setupIntents->create()->id;
    foreach ($actions as $action) {
        $this->fake->browserSetup($id)->{$action}();
    }

    expect(eventTypes())->toBe(['setup_intent.created', ...$types]);
})->with([
    [['savesCard'], ['setup_intent.succeeded']],
    [['declines'], ['setup_intent.setup_failed']],
    [['leaves'], ['setup_intent.requires_action']],
    [['leaves', 'completesAuthentication'], ['setup_intent.requires_action', 'setup_intent.succeeded']],
    [['leaves', 'failsAuthentication'], ['setup_intent.requires_action', 'setup_intent.setup_failed']],
]);

it('sends an event when a card is saved', function (callable $save) {
    $save(customer());

    $card = received($this->fake->lastEvent('payment_method.attached'))->data->object;
    expect($card->customer)->toStartWith('cus_')
        ->and($card->card->checks->cvc_check)->toBe('pass')
        ->and(array_count_values(eventTypes())['payment_method.attached'])->toBe(1);
})->with([
    'attached' => [fn (string $customer) => savedCard($customer)],
    'attached twice to the same customer' => [fn (string $customer) => stripe()->paymentMethods->attach(savedCard($customer), ['customer' => $customer])],
    'by a payment' => [fn (string $customer) => stripe()->paymentIntents->create(confirmed(extra: ['customer' => $customer, 'setup_future_usage' => 'off_session']))],
    'by a setup' => [fn (string $customer) => stripe()->setupIntents->create(['customer' => $customer, 'confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test'])],
    'paid with afterwards' => [fn (string $customer) => stripe()->paymentIntents->create(confirmed(savedCard($customer), ['customer' => $customer, 'setup_future_usage' => 'off_session']))],
]);

it('says which customer a card was detached from', function () {
    $card = savedCard($customer = customer());
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card]]);
    stripe()->paymentMethods->detach($card);

    $detached = received($this->fake->lastEvent('payment_method.detached'));
    $updated = received($this->fake->lastEvent('customer.updated'));

    expect($detached->data->object->customer)->toBeNull()
        ->and($detached->data->previous_attributes->toArray())->toBe(['customer' => $customer])
        ->and($updated->data->object->invoice_settings->default_payment_method)->toBeNull()
        ->and($updated->data->previous_attributes->toArray())->toBe(['invoice_settings' => ['default_payment_method' => $card]]);
});

it('says what changed on a customer', function () {
    $id = stripe()->customers->create(['name' => 'Sam', 'phone' => '1', 'metadata' => ['a' => 'b', 'd' => 'e'], 'address' => ['city' => 'Leeds', 'line1' => '1 High Street', 'country' => 'GB']])->id;
    stripe()->customers->update($id, ['name' => 'Alex', 'phone' => '', 'metadata' => ['a' => '', 'c' => 'd'], 'address' => ['city' => 'York', 'country' => 'GB']]);

    expect(received($this->fake->lastEvent('customer.updated'))->data->previous_attributes->toArray())->toEqual([
        'name' => 'Sam', 'phone' => '1', 'metadata' => ['a' => 'b', 'c' => null], 'address' => ['city' => 'Leeds', 'line1' => '1 High Street'],
    ]);
});

it('sends no event when an update changes nothing', function () {
    stripe()->customers->update(customer(), ['email' => 'sam@shop.test']);
    stripe()->refunds->update(stripe()->refunds->create(['payment_intent' => paid(), 'metadata' => ['a' => 'b']])->id, ['metadata' => ['a' => 'b']]);

    expect(eventTypes())->toBe(['customer.created', 'payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded', 'charge.refunded', ...(Version::isBefore('2024-10-28.acacia') ? [] : ['refund.created'])]);
});

it('describes a deleted customer as it was', function () {
    stripe()->customers->delete(customer());
    $customer = received($this->fake->lastEvent('customer.deleted'))->data->object;

    expect($customer->email)->toBe('sam@shop.test')->and($customer->toArray())->not->toHaveKey('deleted');
});

// https://docs.stripe.com/changelog/acacia/2024-10-28/refund-webhook-update Before that version card refunds only had charge.* events.
it('sends the events of a refund', function (callable $act, array $types) {
    $id = paid();
    $before = count($this->fake->events());
    $act($this->fake, $id);

    expect(array_slice(eventTypes(), $before))->toBe(Version::isBefore('2024-10-28.acacia') ? array_values(array_filter($types, fn (string $type) => str_starts_with($type, 'charge.'))) : $types);
})->with([
    'refunded' => [fn (StripeFake $fake, string $id) => stripe()->refunds->create(['payment_intent' => $id]), ['charge.refunded', 'refund.created']],
    'metadata changed' => [fn (StripeFake $fake, string $id) => stripe()->refunds->update(stripe()->refunds->create(['payment_intent' => $id])->id, ['metadata' => ['a' => 'b']]), ['charge.refunded', 'refund.created', 'refund.updated', 'charge.refund.updated']],
    'went through later' => [function (StripeFake $fake, string $id) {
        $fake->nextRefund()->staysPending();
        stripe()->refunds->create(['payment_intent' => $id]);
        $fake->lastRefund()->succeeds();
    }, ['charge.refunded', 'refund.created', 'refund.updated', 'charge.refund.updated']],
    'failed later' => [function (StripeFake $fake, string $id) {
        stripe()->refunds->create(['payment_intent' => $id]);
        $fake->lastRefund()->fails();
    }, ['charge.refunded', 'refund.created', 'refund.failed', 'charge.refund.updated']],
]);

it('returns the event of a refund that fails later', function () {
    $refund = stripe()->refunds->create(['payment_intent' => paid()]);
    $event = received($this->fake->lastRefund()->fails('lost_or_stolen_card'));

    expect($event->type)->toBe(Version::isBefore('2024-10-28.acacia') ? 'charge.refund.updated' : 'refund.failed')
        ->and($event->data->object)->toBeInstanceOf(Refund::class)
        ->and($event->data->object->id)->toBe($refund->id)
        ->and($event->data->object->status)->toBe('failed')
        ->and($event->data->object->failure_reason)->toBe('lost_or_stolen_card')
        ->and($event->data->previous_attributes->toArray())->toEqual(['status' => 'succeeded', 'failure_reason' => null, 'failure_balance_transaction' => null]);
});

it('returns the event of a pending refund that goes through', function () {
    stripe()->refunds->create(['payment_intent' => paid('pm_card_pendingRefund')]);
    $event = received($this->fake->lastRefund()->succeeds());

    expect($event->type)->toBe(Version::isBefore('2024-10-28.acacia') ? 'charge.refund.updated' : 'refund.updated')
        ->and($event->data->previous_attributes->toArray())->toEqual(['status' => 'pending'] + (Version::isBefore('2025-04-30.basil') ? [] : ['pending_reason' => 'insufficient_funds']));
});

// https://docs.stripe.com/api/events/object#event_object-account
it('names the connected account', function () {
    stripe()->paymentIntents->create(confirmed(), ['stripe_account' => 'acct_123']);
    $connected = $this->fake->lastEvent('payment_intent.succeeded');
    paid();
    $own = $this->fake->lastEvent('payment_intent.succeeded');

    expect($connected->account)->toBe('acct_123')
        ->and(received($connected)->account)->toBe('acct_123')
        ->and($own->account)->toBeNull()
        ->and(received($own)->toArray())->not->toHaveKey('account');
});

it('explains why there is no such event', function (string $type, string $explanation) {
    paid();

    expect(fn () => $this->fake->lastEvent($type))->toThrow(StripeFakeException::class, $explanation);
})->with([
    'not sent yet' => ['payment_intent.payment_failed', 'payment_intent.created, charge.succeeded, payment_intent.succeeded'],
    'not built by the fake' => ['mandate.updated', "customEvent('mandate.updated'"],
]);

it('signs an event that the test describes itself', function () {
    $event = received($this->fake->customEvent('invoice.paid', ['id' => 'in_1', 'object' => 'invoice', 'total' => 500]));

    expect($event->type)->toBe('invoice.paid')
        ->and($event->data->object)->toBeInstanceOf(Invoice::class)
        ->and($event->data->object->total)->toBe(500)
        ->and($this->fake->events())->toBe([]);
});

it('refuses a custom event without an object', function () {
    expect(fn () => $this->fake->customEvent('invoice.paid', ['id' => 'in_1']))->toThrow(StripeFakeException::class, "'object'");
});

it('sends events in the shape that the OpenAPI specification gives', function () {
    $card = savedCard($customer = customer());
    stripe()->customers->update($customer, ['name' => 'Sam', 'invoice_settings' => ['default_payment_method' => $card]]);
    stripe()->paymentIntents->create(confirmed($card, ['customer' => $customer]), ['idempotency_key' => 'a', 'stripe_account' => null]);
    stripe()->refunds->create(['payment_intent' => paid()]);
    $this->fake->lastRefund()->fails();
    thrownBy(fn () => paid('pm_card_visa_chargeDeclined'));
    thrownBy(fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa_chargeDeclined', 'return_url' => 'https://shop.test']));
    stripe()->paymentMethods->detach($card);
    stripe()->customers->delete($customer);

    foreach ([...$this->fake->events(), $this->fake->customEvent('invoice.paid', ['object' => 'invoice'])] as $event) {
        $object = json_decode($event->payload)->data->object;
        expect(OpenApi::differences($event->payload, 'event'))->toBe([]);
        if ($object->object !== 'invoice') {
            expect(OpenApi::differences((string) json_encode($object), $object->object))->toBe([]);
        }
    }
});

// An application that makes an invoice paid and then a note about it, as real ones do.
it('delivers every event in order, also those that the application causes', function () {
    $sent = [];
    $deliver = function (SignedWebhook $webhook, WebhookEvent $event) use (&$sent): void {
        $sent[] = Webhook::constructEvent($webhook->payload, $webhook->signature, 'whsec_test')->type;
        if ($event->type === 'customer.created') {
            stripe()->customers->update($event->decoded()->data->object->id, ['name' => 'Ada']);
        }
    };
    stripe()->customers->create();
    stripe()->products->create(['name' => 'Pro']);
    $delivered = $this->fake->deliverWebhooks($deliver);

    expect($sent)->toBe(['customer.created', 'product.created', 'customer.updated'])
        ->and(array_map(fn (WebhookEvent $event): string => $event->type, $delivered))->toBe($sent)
        ->and($this->fake->deliverWebhooks($deliver))->toBe([]);

    stripe()->customers->create();
    stripe()->products->create(['name' => 'Basic']);
    expect($this->fake->deliverWebhooks(fn () => null, types: ['product.created']))->toHaveCount(1)
        ->and($this->fake->deliverWebhooks($deliver))->toBe([]);
});

it('begins again with a webhook that the application refused', function () {
    stripe()->customers->create();
    stripe()->products->create(['name' => 'Pro']);
    $sent = [];
    $deliver = function (SignedWebhook $webhook, WebhookEvent $event) use (&$sent): void {
        $sent[] = $event->type;
        count($sent) === 2 && throw new RuntimeException('500');
    };

    expect(fn () => $this->fake->deliverWebhooks($deliver))->toThrow(RuntimeException::class);
    $this->fake->deliverWebhooks($deliver);
    expect($sent)->toBe(['customer.created', 'product.created', 'product.created']);
});

it('leaves a delivery inside another one to that', function () {
    stripe()->customers->create();
    stripe()->products->create(['name' => 'Pro']);
    $sent = [];
    $deliver = function (SignedWebhook $webhook, WebhookEvent $event) use (&$sent, &$deliver): void {
        $sent[] = $event->type;
        expect($this->fake->deliverWebhooks($deliver))->toBe([]);
    };
    $this->fake->deliverWebhooks($deliver);

    expect($sent)->toBe(['customer.created', 'product.created']);
});

// https://docs.stripe.com/webhooks/versioning
it('shows events in the version of the webhook endpoint', function () {
    $this->fake->webhooksHaveVersion('2024-06-20');
    stripe()->refunds->create(['payment_intent' => paid()]);
    $event = $this->fake->lastEvent('payment_intent.succeeded')->decoded();

    expect($event->api_version)->toBe('2024-06-20')
        ->and($event->data->object)->toHaveProperty('invoice')
        ->and(eventTypes())->not->toContain('refund.created')
        ->and($this->fake->lastEvent('charge.refunded')->decoded()->data->previous_attributes->amount_refunded)->toBe(0)
        ->and(fn () => $this->fake->webhooksHaveVersion('2016-07-06'))->toThrow(StripeFakeException::class, '2017-04-06');
});

// https://docs.stripe.com/payments/cards/overview#automatic-card-updates "If the card update includes a new card number, the fingerprint changes."
it('renews a saved card', function () {
    $id = savedCard(customer());
    $before = stripe()->paymentMethods->retrieve($id)->card;
    $year = (int) date('Y') + 5;
    $event = $this->fake->renewCard($id, 6, $year, '9876');
    $card = stripe()->paymentMethods->retrieve($id)->card;

    expect([$event->type, $card->exp_month, $card->exp_year, $card->last4])->toBe(['payment_method.automatically_updated', 6, $year, '9876'])
        ->and($card->fingerprint)->not->toBe($before->fingerprint)
        ->and($event->decoded()->data->previous_attributes->card->last4)->toBe('4242')
        ->and($event->decoded()->request->id)->toBeNull()
        ->and(fn () => $this->fake->renewCard('pm_none', 1, $year))->toThrow(StripeFakeException::class, 'pm_none')
        ->and(fn () => $this->fake->renewCard($id, 13, $year))->toThrow(StripeFakeException::class, 'month');
});
