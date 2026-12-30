<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\Exception\InvalidRequestException;
use Stripe\Service\V2\Core\AccountService;

beforeEach(function () {
    if (! class_exists(AccountService::class)) {
        $this->markTestSkipped('This stripe-php has no accounts below /v2.');
    }
    $this->fake = StripeFake::install();
});

/** An account that is a customer. */
function customerBelowV2(array $configuration = [], array $more = []): array
{
    return belowV2('post', '/v2/core/accounts', $more + [
        'contact_email' => 'sam@example.com', 'display_name' => 'Sam', 'configuration' => ['customer' => $configuration === [] ? new stdClass : $configuration], 'include' => ['configuration.customer', 'requirements'],
    ]);
}

/** @return array{string|null, string|null, string} */
function customerError(Closure $call): array
{
    $error = thrownBy($call);
    expect($error)->toBeInstanceOf(InvalidRequestException::class);

    return [$error->getStripeCode(), $error->getStripeParam(), $error->getError()->message];
}

/** @return list<WebhookEvent> */
function customerEvents(StripeFake $fake, string $type): array
{
    return array_values(array_filter($fake->events(), fn (WebhookEvent $event): bool => $event->type === $type));
}

// https://docs.stripe.com/connect/use-accounts-as-customers Every answer was checked in Stripe test mode on 2026-12-30.
describe('an account below v2 as a customer', function () {
    it('is a customer of v1 too', function () {
        $account = customerBelowV2([
            'shipping' => ['name' => 'Ann', 'address' => ['country' => 'gb', 'city' => 'York']], 'automatic_indirect_tax' => ['exempt' => 'exempt'],
            'billing' => ['invoice' => ['prefix' => 'BOOKS1', 'next_sequence' => 7, 'footer' => 'Bye', 'custom_fields' => [['name' => 'PO', 'value' => '12']], 'rendering' => ['amount_tax_display' => 'exclude_tax']]],
        ], ['metadata' => ['a' => 'b'], 'defaults' => ['locales' => ['fr-FR']]]);
        $customer = stripe()->customers->retrieve($account['id']);

        expect($customer->id)->toStartWith('cus_')
            ->and($customer->customer_account)->toBe($account['id'])
            ->and($customer->toArray())->toMatchArray([
                'name' => 'Sam', 'email' => 'sam@example.com', 'metadata' => ['a' => 'b'], 'preferred_locales' => ['fr-FR'], 'tax_exempt' => 'exempt', 'invoice_prefix' => 'BOOKS1',
                'invoice_settings' => ['custom_fields' => [['name' => 'PO', 'value' => '12']], 'default_payment_method' => null, 'footer' => 'Bye', 'rendering_options' => ['amount_tax_display' => 'exclude_tax', 'template' => null]],
            ])
            ->and($customer->shipping->address->country)->toBe('GB')
            ->and(stripe()->customers->retrieve($customer->id)->customer_account)->toBe($account['id'])
            ->and(customerEvents($this->fake, 'customer.created'))->toHaveCount(1);

        stripe()->invoiceItems->create(['customer_account' => $account['id'], 'amount' => 500, 'currency' => 'gbp']);
        $invoice = stripe()->invoices->create(['customer_account' => $account['id'], 'pending_invoice_items_behavior' => 'include']);
        expect($invoice->toArray())->toMatchArray(['customer' => $customer->id, 'customer_account' => $account['id'], 'footer' => 'Bye', 'custom_fields' => [['name' => 'PO', 'value' => '12']]])
            ->and(stripe()->invoices->finalizeInvoice($invoice->id)->number)->toBe('BOOKS1-0007')
            ->and(belowV2('get', "/v2/core/accounts/{$account['id']}?include[0]=configuration.customer")['configuration']['customer']['billing']['invoice'])->toMatchArray(['next_sequence' => 8, 'prefix' => 'BOOKS1']);
    });

    it('changes on both sides', function () {
        $id = customerBelowV2()['id'];
        belowV2('post', "/v2/core/accounts/{$id}", ['display_name' => 'Kim', 'identity' => ['entity_type' => 'individual', 'individual' => ['phone' => '+441134960000', 'address' => ['country' => 'gb', 'city' => 'Leeds']]]]);
        expect(stripe()->customers->retrieve($id)->toArray())->toMatchArray(['name' => 'Kim', 'phone' => '+441134960000'])
            ->and(stripe()->customers->retrieve($id)->address->city)->toBe('Leeds');

        stripe()->customers->update($id, ['name' => 'Lee', 'phone' => '123', 'address' => ['city' => 'York'], 'preferred_locales' => ['de'], 'invoice_settings' => ['footer' => 'Foot'], 'description' => 'Only here']);
        $account = belowV2('get', "/v2/core/accounts/{$id}?include[0]=configuration.customer&include[1]=identity&include[2]=defaults");
        expect($account['display_name'])->toBe('Lee')
            ->and($account['identity']['individual'])->toMatchArray(['phone' => '123'])
            ->and($account['identity']['individual']['address']['city'])->toBe('York')
            ->and($account['defaults']['locales'])->toBe(['de'])
            ->and($account['configuration']['customer']['billing']['invoice']['footer'])->toBe('Foot')
            ->and(array_column(thinEvents('?limit=4')['data'], 'type'))->toContain('v2.core.account.updated', 'v2.core.account[identity].updated', 'v2.core.account[defaults].updated', 'v2.core.account[configuration.customer].updated');
    });

    it('takes a phone number for a person or a business', function (?string $type, string $path) {
        $id = customerBelowV2([], $type === null ? [] : ['identity' => ['entity_type' => $type]])['id'];
        stripe()->customers->update($id, ['phone' => '123']);

        expect(belowV2('get', "/v2/core/accounts/{$id}?include[0]=identity")['identity'][$path]['phone'])->toBe('123');
    })->with([[null, 'individual'], ['company', 'business_details']]);

    it('pays with its own payment method', function () {
        $id = customerBelowV2()['id'];
        $card = stripe()->paymentMethods->attach('pm_card_visa', ['customer_account' => $id]);
        $update = fn (string $method): array => belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['customer' => ['billing' => ['default_payment_method' => $method]]], 'include' => ['configuration.customer']]);

        expect($card->customer_account)->toBe($id)
            ->and($update($card->id)['configuration']['customer']['billing']['default_payment_method'])->toBe($card->id)
            ->and(stripe()->customers->retrieve($id)->invoice_settings->default_payment_method)->toBe($card->id)
            ->and(errorBelowV2(fn () => $update('pm_nope')))->toBe([400, 'default_payment_method_invalid', 'No such payment method / invalid payment method pm_nope']);

        $payment = stripe()->paymentIntents->create(['customer_account' => $id, 'amount' => 500, 'currency' => 'gbp', 'payment_method' => $card->id, 'confirm' => true, 'off_session' => true]);
        expect([$payment->status, $payment->customer_account])->toBe(['succeeded', $id])
            ->and(stripe()->paymentIntents->all(['customer_account' => $id])->data)->toHaveCount(1)
            ->and(customerEvents($this->fake, 'payment_intent.succeeded')[0]->decoded()->data->object->customer_account)->toBe($id);
    })->skip(fn (): bool => ! method_exists(AccountService::class, 'update'));

    it('is refused where the wrong one is named', function (Closure $params, array $error) {
        $id = customerBelowV2()['id'];
        $customer = stripe()->customers->retrieve($id)->id;

        expect(customerError(fn () => stripe()->setupIntents->create($params($id, $customer))))->toBe($error);
    })->with([
        'both' => [fn (string $account, string $customer) => ['customer' => $customer, 'customer_account' => $account], [null, 'customer', 'You may only specify one of these parameters: customer, customer_account.']],
        'the account as customer' => [fn (string $account) => ['customer' => $account], [null, 'customer', 'The customer supplied is not valid. Accounts configured as a Customer should be provided in the customer_account field.']],
        'an unknown one' => [fn () => ['customer_account' => 'acct_nope'], ['resource_missing', 'customer_account', "No such customer: 'acct_nope'."]],
        'one that is no customer' => [fn () => ['customer_account' => belowV2('post', '/v2/core/accounts', [])['id']], ['v2_account_missing_configuration', 'customer_account', 'This v2 account must be configured as a customer.']],
    ]);

    it('lives in the time of a test clock', function () {
        $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => time() + 86400]);
        $id = customerBelowV2(['test_clock' => $clock->id])['id'];

        expect(stripe()->customers->retrieve($id)->test_clock)->toBe($clock->id)
            ->and(errorBelowV2(fn () => customerBelowV2(['test_clock' => 'clock_nope'])))->toBe([400, 'test_clock_invalid', 'No such test clock / invalid test clock clock_nope'])
            ->and(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['customer' => ['test_clock' => $clock->id]]]))[2])->toContain('A test clock cannot be set on an existing customer configuration.');
    });

    it('needs a place for automatic tax', function (array $configuration, ?array $place, array $needed) {
        $account = customerBelowV2(['capabilities' => ['automatic_indirect_tax' => ['requested' => true]]] + $configuration);
        $tax = $account['configuration']['customer']['automatic_indirect_tax'];

        expect([$tax['location'], $tax['location_source']])->toBe($place ?? [null, null])
            ->and($account['configuration']['customer']['capabilities']['automatic_indirect_tax']['status'])->toBe($needed === [] ? 'active' : 'restricted')
            ->and(neededBelowV2($account))->toBe($needed);
    })->with([
        'no address' => [[], null, ['configuration.customer.shipping.address.country']],
        'too little of one' => [['shipping' => ['name' => 'A', 'address' => ['country' => 'us']]], null, ['configuration.customer.shipping.address.postal_code']],
        'an address' => [['shipping' => ['name' => 'A', 'address' => ['country' => 'gb', 'city' => 'York']]], [['country' => 'GB', 'state' => null], 'shipping_address'], []],
    ]);

    it('refuses what an invoice cannot have', function (array $invoice, string $message) {
        expect(errorBelowV2(fn () => customerBelowV2(['billing' => ['invoice' => $invoice]]))[2])->toContain($message);
    })->with([
        [['prefix' => 'AB'], 'String can not be less than length 3'],
        [['prefix' => 'a-b1'], 'prefix must be 1–12 uppercase letters or numbers'],
        [['next_sequence' => 0], 'Value must be greater than 0'],
        [['custom_fields' => array_fill(0, 5, ['name' => 'a', 'value' => 'b'])], 'Field must have at most 4 elements'],
        [['rendering' => ['template' => 'x']], 'No such invoice template / invalid invoice template x'],
    ]);

    it('ends on both sides', function (Closure $end) {
        $id = customerBelowV2()['id'];
        $end($id);

        expect(stripe()->customers->retrieve($id)->isDeleted())->toBeTrue()
            ->and(customerEvents($this->fake, 'customer.deleted'))->toHaveCount(1);
    })->with([
        'closed' => [function (string $id) {
            belowV2('post', "/v2/core/accounts/{$id}/close", ['applied_configurations' => ['customer']]);
        }],
        'no customer any more' => [function (string $id) {
            belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['customer' => ['applied' => false]]]);
        }],
        'deleted' => [function (string $id) {
            stripe()->customers->delete($id);
            expect(belowV2('get', "/v2/core/accounts/{$id}")['closed'])->toBeTrue();
        }],
    ]);
});

// Checked in Stripe test mode on 2026-12-30.
it('gives a customer of v1 the look and the numbers of their invoices', function () {
    $customer = stripe()->customers->create(['invoice_prefix' => 'PRB7Q', 'next_invoice_sequence' => 12, 'invoice_settings' => ['custom_fields' => [['name' => 'PO', 'value' => '7']], 'footer' => 'Foot', 'rendering_options' => ['amount_tax_display' => 'include_inclusive_tax']]]);
    stripe()->invoiceItems->create(['customer' => $customer->id, 'amount' => 500, 'currency' => 'gbp']);
    $invoice = stripe()->invoices->create(['customer' => $customer->id, 'pending_invoice_items_behavior' => 'include']);
    $update = fn (array $params) => customerError(fn () => stripe()->customers->update($customer->id, $params))[2];

    expect($invoice->rendering->toArray())->toMatchArray(['amount_tax_display' => 'include_inclusive_tax', 'pdf' => ['page_size' => 'auto']])
        ->and($invoice->custom_fields[0]->toArray())->toBe(['name' => 'PO', 'value' => '7'])
        ->and(stripe()->invoices->finalizeInvoice($invoice->id)->number)->toBe('PRB7Q-0012')
        ->and($update(['invoice_prefix' => 'a-b']))->toContain('Invoice number prefix must be 1–12 uppercase letters or numbers.')
        ->and($update(['next_invoice_sequence' => 0]))->toContain('This value must be greater than or equal to 1.')
        ->and($update(['invoice_settings' => ['custom_fields' => array_fill(0, 5, ['name' => 'a', 'value' => 'b'])]]))->toContain('exceeded maximum 4 allowed elements')
        ->and($update(['invoice_settings' => ['custom_fields' => [['name' => str_repeat('x', 41), 'value' => 'b']]]]))->toContain('must be at most 40 characters')
        ->and($update(['invoice_settings' => ['rendering_options' => ['template' => 'inrtem_1']]]))->toContain('No such invoice rendering template')
        ->and(customerError(fn () => stripe()->customers->create(['invoice_prefix' => 'PRB7Q']))[2])->toContain("is taken by customer: {$customer->id}");
});
