<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\ThreeDSecure\Authentication;

/*
 * What Stripe answers is compared in tests/Contract/MorePaymentStories.php. These tests are about what it means for the rest of the fake.
 */

beforeEach(function (): void {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/payment_intents/create#create_payment_intent-payment_method_options-card-capture_method
it('holds only a card, and takes the money of the others at once', function (): void {
    $held = fn (string $type): string => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true], 'payment_method_options' => ['card' => ['capture_method' => 'manual']]])->id;

    $this->fake->browser($card = $held('card'))->pays();
    $this->fake->browser($klarna = $held('klarna'))->pays('klarna');

    expect(stripe()->paymentIntents->retrieve($card)->status)->toBe('requires_capture')
        ->and(stripe()->paymentIntents->retrieve($klarna)->status)->toBe('succeeded');
});

it('does not take a payment method that the application left out', function (): void {
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'excluded_payment_method_types' => ['card']])->id;

    expect(thrownBy(fn () => stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com'])))->toBeInstanceOf(InvalidRequestException::class);
})->skip(fn () => Version::isBefore('2025-08-27.basil'), 'This API version has no excluded_payment_method_types.');

it('uses the options of a Checkout Session when the customer pays', function (): void {
    $id = session(['payment_method_options' => ['card' => ['capture_method' => 'manual', 'setup_future_usage' => 'off_session']], 'customer' => $customer = customer()])->id;
    $this->fake->checkout($id)->completes();

    $payment = stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent']])->payment_intent;
    expect($payment->status)->toBe('requires_capture')
        ->and(stripe()->paymentMethods->retrieve($payment->payment_method)->customer)->toBe($customer);
})->skip(fn () => Version::isBefore('2025-10-29.clover'), 'This API version has no capture_method for a card in Checkout.');

// https://docs.stripe.com/payments/checkout/customization/policies#restrict-card-brands
it('does not take a card in Checkout that the session blocks', function (array $restrictions, string $card, string $problem): void {
    $page = $this->fake->checkout(session(['payment_method_options' => ['card' => ['restrictions' => $restrictions]]])->id);

    expect(thrownBy(fn () => $page->completes($card)))->toBeInstanceOf(StripeFakeException::class)
        ->and(thrownBy(fn () => $page->completes($card))->getMessage())->toContain($problem);
    $page->completes('pm_card_mastercard');
})->with([
    'a brand' => [['brands_blocked' => ['american_express']], 'pm_card_amex', 'block the brand amex'],
    'brands of Discover' => [['brands_blocked' => ['discover_global_network']], 'pm_card_diners', 'block the brand diners'],
])->skip(fn () => Version::isBefore('2025-02-24.acacia'), 'This API version has no restrictions.');

it('does not take a type in Checkout that the session leaves out', function (): void {
    $page = $this->fake->checkout(session(['excluded_payment_method_types' => ['card']])->id);

    expect(thrownBy(fn () => $page->completes())->getMessage())->toContain('does not have the payment method type card');
})->skip(fn () => Version::isBefore('2025-10-29.clover'), 'This API version cannot leave types out in Checkout.');

it('charges what an open Checkout Session sells after a change', function (): void {
    $id = session(['ui_mode' => Version::isBefore('2026-03-25.dahlia') ? 'custom' : 'elements', 'success_url' => null, 'return_url' => 'https://example.com'])->id;
    $line = stripe()->checkout->sessions->allLineItems($id)->data[0]->id;
    stripe()->checkout->sessions->update($id, ['line_items' => [['id' => $line, 'quantity' => 5], ['price_data' => ['currency' => 'gbp', 'unit_amount' => 250, 'product_data' => ['name' => 'Card']], 'quantity' => 1]]]);
    $this->fake->checkout($id)->completes();

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent', 'line_items']]);
    expect($session->line_items->data[0]->id)->toBe($line)
        ->and($session->line_items->data[1]->description)->toBe('Card')
        ->and($session->payment_intent->amount_received)->toBe($session->amount_total)
        ->and($session->amount_total)->toBe($session->line_items->data[0]->amount_total + 250);
})->skip(fn () => Version::isBefore('2025-12-15.clover'), 'This API version cannot change line_items.');

it('leaves an open Checkout Session as it was when Stripe refuses a change', function (): void {
    $id = session()->id;
    $before = stripe()->checkout->sessions->retrieve($id)->toArray();

    thrownBy(fn () => stripe()->checkout->sessions->update($id, ['metadata' => ['a' => 'b'], 'shipping_options' => [['shipping_rate' => 'shr_unknown']]]));

    expect(stripe()->checkout->sessions->retrieve($id)->toArray())->toBe($before);
})->skip(fn () => Version::isBefore('2025-03-31.basil'), 'This API version cannot change shipping_options.');

it('sends the order to the address that the application filled in', function (): void {
    $id = session([
        'ui_mode' => Version::isBefore('2026-03-25.dahlia') ? 'custom' : 'elements', 'success_url' => null, 'return_url' => 'https://example.com',
        'permissions' => ['update_shipping_details' => 'server_only'], 'shipping_address_collection' => ['allowed_countries' => ['GB']],
    ])->id;
    stripe()->checkout->sessions->update($id, ['collected_information' => ['shipping_details' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'country' => 'GB']]]]);
    $this->fake->checkout($id)->completes();

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent']]);
    expect($session->collected_information->shipping_details->name)->toBe('Sam')
        ->and($session->payment_intent->shipping->address->line1)->toBe('1 High Street');
})->skip(fn () => Version::isBefore('2025-03-31.basil'), 'This API version has no permissions.');

// https://docs.stripe.com/api/refunds/expire
it('lets a refund expire when the customer does not say where the money should go', function (): void {
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'jpy', 'automatic_payment_methods' => ['enabled' => true]])->id;
    $this->fake->browser($payment)->pays('konbini');
    $refund = stripe()->refunds->create(['payment_intent' => $payment, 'instructions_email' => 'sam@shop.test'])->id;

    $expired = stripe()->testHelpers->refunds->expire($refund);
    expect($expired->status)->toBe('failed')
        ->and($expired->failure_reason)->toBe('expired_or_canceled_card')
        ->and($this->fake->lastEvent('charge.refund.updated')->decoded()->data->object->id)->toBe($refund)
        ->and(thrownBy(fn () => stripe()->testHelpers->refunds->expire($refund)))->toBeInstanceOf(InvalidRequestException::class);
});

it('says that the bank account of a top-up can be charged', function (): void {
    $topUp = stripe()->topups->create(['amount' => 1000, 'currency' => 'usd', 'source' => 'btok_us_verified']);

    $source = $this->fake->lastEvent('source.chargeable')->decoded()->data->object;

    expect([$source->id, $source->ach_debit->last4, $source->status])->toBe([$topUp->source->id, '6789', 'chargeable']);
});

// https://docs.stripe.com/tax/payment-intent/simplified
it('records the tax of a payment with a calculation, and takes it back with a refund', function (): void {
    $this->fake->chargesTax(20);
    $calculation = stripe()->tax->calculations->create(['currency' => 'gbp', 'line_items' => [['amount' => 1000, 'reference' => 'mug']], 'customer_details' => ['address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA'], 'address_source' => 'shipping']]);
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['amount' => $calculation->amount_total, 'hooks' => ['inputs' => ['tax' => ['calculation' => $calculation->id]]]]));
    stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 600]);

    $attempts = stripe()->tax->associations->find(['payment_intent' => $payment->id])->tax_transaction_attempts;
    $recorded = stripe()->tax->transactions->retrieve($attempts[0]->committed->transaction, ['expand' => ['line_items']]);
    $reversed = stripe()->tax->transactions->retrieve($attempts[1]->committed->transaction);
    expect($calculation->tax_amount_exclusive)->toBe(200)
        ->and(array_column($attempts, 'status'))->toBe(['committed', 'committed'])
        ->and($recorded->reference)->toBe($payment->id)
        ->and($recorded->line_items->data[0]->amount_tax)->toBe(200)
        ->and($reversed->type)->toBe('reversal');

    $second = stripe()->paymentIntents->create(confirmed(extra: ['amount' => $calculation->amount_total, 'hooks' => ['inputs' => ['tax' => ['calculation' => $calculation->id]]]]));
    expect(stripe()->tax->associations->find(['payment_intent' => $second->id])->tax_transaction_attempts[0]->errored->reason)->toBe('another_payment_associated_with_calculation')
        ->and(thrownBy(fn () => stripe()->tax->associations->find(['payment_intent' => paid()])))->toBeInstanceOf(InvalidRequestException::class);
})->skip(fn () => Version::isBefore('2025-11-17.clover'), 'This API version has no tax associations.');

// https://docs.stripe.com/payments/3d-secure/standalone-three-d-secure
describe('3D Secure without a payment', function (): void {
    beforeEach(fn () => $this->waits = fn (string $card = 'pm_card_threeDSecure2Required'): Authentication => stripe()->threeDSecure->authentications->create([
        'amount' => 1000, 'currency' => 'eur', 'message_category' => 'payment_authentication', 'payment_method' => $card, 'submit' => 'always',
        'channel' => ['type' => 'browser', 'browser' => ['accept_header' => 'text/html', 'ip_address' => '192.0.2.1', 'javascript_enabled' => false, 'language' => 'en', 'user_agent' => 'Mozilla/5.0']],
    ]));

    it('says what the bank answers after the customer', function (bool $passes, array $expected): void {
        $id = ($this->waits)()->id;
        $browser = $this->fake->browserAuthentication($id);
        $passes ? $browser->completes() : $browser->fails();

        $done = stripe()->threeDSecure->authentications->retrieve($id, ['expand' => ['outcome_details']]);
        expect([$done->status, $done->outcome, $done->outcome_details->eci, isset($done->outcome_details->cryptogram)])->toBe($expected)
            ->and($this->fake->lastEvent('three_d_secure.authentication.'.$expected[0])->decoded()->data->object->id)->toBe($id)
            ->and($this->fake->lastEvent('three_d_secure.authentication.challenge_started')->decoded()->data->object->status)->toBe('requires_challenge');
    })->with([[true, ['succeeded', 'authenticated', '05', true]], [false, ['failed', 'denied', '07', false]]]);

    it('says when the bank does not ask', function (): void {
        $id = ($this->waits)('pm_card_visa')->id;

        expect(thrownBy(fn () => $this->fake->browserAuthentication($id)->completes()))->toBeInstanceOf(StripeFakeException::class)
            ->and(thrownBy(fn () => $this->fake->browserAuthentication('tdsa_unknown')->fails()))->toBeInstanceOf(StripeFakeException::class);
    });

    it('has the page of the bank on the local server', function (): void {
        $server = new Server;
        $made = stripeApi($server, 'POST', '/v1/three_d_secure/authentications', [
            'amount' => 1000, 'currency' => 'eur', 'message_category' => 'payment_authentication', 'payment_method' => 'pm_card_threeDSecure2Required',
            'channel' => ['type' => 'browser', 'browser' => ['accept_header' => 'text/html', 'ip_address' => '192.0.2.1', 'javascript_enabled' => 'false', 'language' => 'en', 'user_agent' => 'Mozilla/5.0']],
        ]);
        $fingerprint = browse($server, $made->fingerprinting_url);
        $asked = stripeApi($server, 'POST', "/v1/three_d_secure/authentications/{$made->id}/submit");
        $page = browse($server, $asked->challenge_url);
        browse($server, $asked->challenge_url, ['do' => 'approve']);

        expect($fingerprint->status)->toBe(200)
            ->and($page->body)->toContain('€10.00')
            ->and($page->headers['Content-Security-Policy'])->toContain('frame-ancestors *')
            ->and(stripeApi($server, 'GET', "/v1/three_d_secure/authentications/{$made->id}")->outcome)->toBe('authenticated')
            ->and(browse($server, $asked->challenge_url)->body)->toContain('succeeded');
    });
})->skip(fn () => Version::isBefore('2026-09-30.endive'), 'This API version has no 3D Secure without a payment.');
