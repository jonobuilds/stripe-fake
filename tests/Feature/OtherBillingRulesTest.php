<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Service\Tax\CalculationService;

/* Rules of subscriptions, invoices and tax that were checked in Stripe test mode on 2026-12-31, unless a test says otherwise. */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

it('is past due when an older invoice was not paid in time', function () {
    $id = stripe()->subscriptions->create(['customer' => customer(), 'items' => [['price' => monthly()]], 'collection_method' => 'send_invoice', 'days_until_due' => 45])->id;
    $first = stripe()->subscriptions->retrieve($id)->latest_invoice;
    stripe()->invoices->finalizeInvoice($first);
    $status = fn (): string => stripe()->subscriptions->retrieve($id)->status;

    $this->fake->timePasses('44 days');
    expect($status())->toBe('active');
    $this->fake->timePasses('2 days');
    expect($status())->toBe('past_due');
    stripe()->invoices->pay($first, ['paid_out_of_band' => true]);
    expect($status())->toBe('active');
    $this->fake->timePasses('40 days');
    expect($status())->toBe('past_due');
    stripe()->invoices->pay(stripe()->subscriptions->retrieve($id)->latest_invoice, ['paid_out_of_band' => true]);
    expect($status())->toBe('active');
});

it('waits for the payment of a new item', function () {
    $customer = customer();
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()], ['price' => monthly(300)]], 'default_payment_method' => savedCard($customer)]);
    stripe()->subscriptions->update($subscription->id, ['default_payment_method' => savedCard($customer, 'pm_card_chargeCustomerFail')]);
    $waits = ['payment_behavior' => 'pending_if_incomplete', 'proration_behavior' => 'always_invoice'];
    $pending = fn (): array => array_map(fn ($item): array => [$item->id, $item->quantity], stripe()->subscriptions->retrieve($subscription->id)->pending_update->subscription_items);

    $first = $subscription->items->data[0]->id;
    expect(stripe()->subscriptionItems->update($first, ['quantity' => 3] + $waits)->quantity)->toBe(1)
        ->and($pending())->toBe([[$first, 3]]);

    $new = stripe()->subscriptionItems->create(['subscription' => $subscription->id, 'price' => monthly(5000), 'quantity' => 2] + $waits);
    expect($new->quantity)->toBe(2)
        ->and($pending())->toBe([[$new->id, 2]]);

    stripe()->invoices->pay(stripe()->subscriptions->retrieve($subscription->id)->latest_invoice, ['payment_method' => savedCard($customer)]);
    expect(array_column(stripe()->subscriptions->retrieve($subscription->id)->items->data, 'id'))->toContain($new->id)->toHaveCount(3)
        ->and(stripe()->subscriptionItems->delete($new->id, Version::isBefore('2026-02-25.clover') ? [] : ['payment_behavior' => 'pending_if_incomplete'])->deleted)->toBeTrue();
});

it('has a limit of items', function () {
    $items = fn (int $count): array => array_map(fn (): array => ['price' => monthly()], range(1, $count));
    $create = fn (int $count) => stripe()->subscriptions->create(['customer' => customer(), 'items' => $items($count), 'trial_period_days' => 7]);
    $most = Version::isBefore('2025-09-30.clover') ? 20 : 100;

    expect($create($most)->status)->toBe('trialing')
        ->and(refusal(fn () => $create($most + 1))[0])->toBe(400);
});

it('credits what the balance of the customer paid', function (int $amount, array $expected) {
    $customer = stripe()->customers->create(['balance' => -400])->id;
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'usd']);
    $invoice = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->id;
    stripe()->invoices->finalizeInvoice($invoice);
    $note = stripe()->creditNotes->create(['invoice' => $invoice, 'amount' => $amount]);
    $isOlder = Version::isBefore('2025-05-28.basil'); // Without the two fields of the note.
    $after = stripe()->invoices->retrieve($invoice);

    expect([$isOlder ? $expected[0] : $note->pre_payment_amount, $isOlder ? 0 : $note->post_payment_amount, $after->status, $after->amount_remaining, stripe()->customers->retrieve($customer)->balance])->toBe($expected)
        ->and(refusal(fn () => stripe()->creditNotes->create(['invoice' => $invoice, 'amount' => 1001 - $amount])))->toBe([400, null, null]);
})->with([
    'a part of the rest' => [500, [500, 0, 'open', 100, 0]],
    'more than the rest' => [700, [700, 0, 'paid', 0, -100]],
    'everything' => [1000, [1000, 0, 'paid', 0, -400]],
]);

it('links only a refund of the invoice to its credit note', function () {
    $paid = function (): array {
        $customer = customer();
        stripe()->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
        $invoice = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->id;
        stripe()->invoices->pay($invoice, ['payment_method' => savedCard($customer)]);
        $payments = array_filter(stripe()->paymentIntents->all(['customer' => $customer])->data, fn ($one): bool => $one->status === 'succeeded');

        return [$invoice, stripe()->refunds->create(['payment_intent' => $payments[array_key_first($payments)]->id, 'amount' => 500])->id];
    };
    [$invoice, $refund] = $paid();
    [, $other] = $paid();
    $credit = fn (string $id) => stripe()->creditNotes->create(['invoice' => $invoice, 'amount' => 500] + (Version::isBefore('2025-03-31.basil') ? ['refund' => $id] : ['refunds' => [['refund' => $id, 'amount_refunded' => 500]]]));

    expect(refusal(fn () => $credit($other))[0])->toBe(400)
        ->and($credit($refund)->total)->toBe(500);
});

it('refuses a code that an invoice cannot have', function () {
    $code = promotionCode(['restrictions' => ['minimum_amount' => 100, 'minimum_amount_currency' => 'gbp']])->id;

    expect(refusal(fn () => stripe()->invoices->create(['customer' => customer(), 'discounts' => [['promotion_code' => $code]]]))[0])->toBe(400);
});

it('has no first payment after a trial', function () {
    $customer = customer();
    $trial = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 7])->id;
    stripe()->subscriptions->cancel($trial);
    $code = promotionCode(['restrictions' => ['first_time_transaction' => true]])->id;
    $discount = Version::isBefore('2024-06-20') ? ['promotion_code' => $code] : ['discounts' => [['promotion_code' => $code]]];

    expect(refusal(fn () => stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 7] + $discount)))->toBe([400, null, 'promotion_code']);
});

it('leaves a subscription past due while an older invoice is open', function () {
    $customer = customer();
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'default_payment_method' => savedCard($customer)]);
    stripe()->subscriptions->update($subscription->id, ['default_payment_method' => savedCard($customer, 'pm_card_chargeCustomerFail')]);
    stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'price' => monthly(9000)]], 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'allow_incomplete']);
    stripe()->invoiceItems->create(['customer' => $customer, 'subscription' => $subscription->id, 'amount' => 500, 'currency' => 'gbp']);
    $own = stripe()->invoices->create(['customer' => $customer, 'subscription' => $subscription->id])->id;

    expect(refusal(fn () => stripe()->invoices->delete($own))[0])->toBe(400);
    stripe()->invoices->finalizeInvoice($own);
    stripe()->invoices->voidInvoice($own);
    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('past_due');
});

it('bills a subscription in its own currency only', function () {
    $customer = customer();
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => monthly()]], 'trial_period_days' => 7])->id;

    expect(refusal(fn () => stripe()->invoiceItems->create(['customer' => $customer, 'subscription' => $subscription, 'amount' => 500, 'currency' => 'usd']))[0])->toBe(400);
});

it('rounds half a cent of tax up', function (float $rate, int $amount, int $total) {
    $customer = customer();
    stripe()->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'usd']);
    $rate = stripe()->taxRates->create(['display_name' => 'Tax', 'percentage' => $rate, 'inclusive' => false])->id;

    expect(stripe()->invoices->create(['customer' => $customer, 'default_tax_rates' => [$rate], 'pending_invoice_items_behavior' => 'include'])->total)->toBe($total);
})->with([[7.25, 200, 215], [7.25, 3000, 3218], [7.25, 1000, 1073], [8.875, 400, 436], [17.5, 20, 24]]);

it('has no price below nothing for shipping', function (array $amount) {
    expect(refusal(fn () => stripe()->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => $amount + ['amount' => 100, 'currency' => 'gbp']]))[0])->toBe(400);
})->with([[['amount' => -1]], [['currency_options' => ['usd' => ['amount' => -1]]]]]);

it('knows what tax IDs look like', function (string $type, string $value, ?string $country) {
    $make = fn () => stripe()->customers->createTaxId(customer(), ['type' => $type, 'value' => $value]);

    $country === null ? expect(refusal($make))->toBe([400, 'tax_id_invalid', 'value']) : expect($make()->country)->toBe($country);
})->with([
    ['eu_vat', 'DE123456789', 'DE'], ['eu_vat', 'de 123456789', 'DE'], ['eu_vat', 'EL123456789', 'GR'], ['eu_vat', 'XI123456789', 'GB'], ['eu_vat', 'US123456789', null], ['eu_vat', 'DE12', null],
    ...(Version::isBefore('2024-12-18.acacia') ? [] : [['de_stn', '123/456/78901', 'DE'], ['de_stn', '!!', null]]), ['gb_vat', 'XI123456789', null], ['br_cnpj', '01.234.456/5432-10', 'BR'], ['jp_trn', '1234567891234', null], ['za_vat', '1123456789', null],
]);

it('keeps the lookup key of a price when an update is refused', function () {
    $create = fn (array $more = []) => stripe()->prices->create(['product_data' => ['name' => 'Desk'], 'currency' => 'usd', 'unit_amount' => 100] + $more)->id;
    $first = $create(['lookup_key' => 'desk']);
    $second = $create();

    expect(refusal(fn () => stripe()->prices->update($second, ['lookup_key' => 'desk', 'transfer_lookup_key' => true, 'currency_options' => ['usd' => ['unit_amount' => 5]]]))[0])->toBe(400)
        ->and(stripe()->prices->retrieve($first)->lookup_key)->toBe('desk');
});

// https://docs.stripe.com/billing/subscriptions/usage-based/recording-usage-api#cancel-usage-events
it('takes a meter event back for a day', function (string $time, bool $isRefused) {
    stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']]);
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'identifier' => 'one', 'payload' => ['stripe_customer_id' => customer(), 'value' => '3']]);
    $this->fake->timePasses($time);
    $cancel = fn () => stripe()->billing->meterEventAdjustments->create(['event_name' => 'calls', 'type' => 'cancel', 'cancel' => ['identifier' => 'one']]);

    $isRefused ? expect(refusal($cancel)[0])->toBe(400) : expect($cancel()->status)->toBe('complete');
})->with([['23 hours', false], ['25 hours', true]])->skip(fn () => Version::isBefore('2024-06-20'), 'There are no meters in this API version.');

describe('Stripe Tax', function () {
    beforeEach(function () {
        $this->fake->chargesTax(20);
        $this->calculate = fn (array $more = []) => stripe()->tax->calculations->create($more + ['currency' => 'gbp', 'line_items' => [['amount' => 1000, 'reference' => 'desk']], 'customer_details' => ['address' => ['country' => 'GB', 'postal_code' => 'SW1A 1AA'], 'address_source' => 'shipping']]);
    });

    it('finds a customer by their IP address', function () {
        $this->fake->locatesIpAddress('8.8.8.8', 'GB');
        $found = ($this->calculate)(['customer_details' => ['ip_address' => '8.8.8.8']]);

        expect([$found->tax_amount_exclusive, $found->tax_breakdown[0]->tax_rate_details->country])->toBe([200, 'GB'])
            ->and(refusal(fn () => ($this->calculate)(['customer_details' => ['ip_address' => '127.0.0.1']])))->toBe([400, null, 'customer_details[ip_address]']);
    });

    it('counts a day up to 31 days from now', function () {
        expect(refusal(fn () => ($this->calculate)(['tax_date' => time() + 32 * 86400])))->toBe([400, null, 'tax_date'])
            ->and(($this->calculate)(['tax_date' => time() + 30 * 86400])->object)->toBe('tax.calculation');
    });

    it('takes no transaction from before its calculation', function (int $days) {
        $id = ($this->calculate)()->id;

        expect(refusal(fn () => stripe()->tax->transactions->createFromCalculation(['calculation' => $id, 'reference' => 'a', 'posted_at' => time() + $days * 86400])))->toBe([400, null, 'posted_at']);
    })->with([-5, 5])->skip(fn () => Version::isBefore('2024-06-20'), 'The parameter does not exist in this API version yet.');

    // https://docs.stripe.com/api/tax/calculations/retrieve
    it('forgets a calculation after 90 days', function () {
        $id = ($this->calculate)()->id;
        $this->fake->timePasses('91 days');

        expect(refusal(fn () => stripe()->tax->calculations->retrieve($id))[0])->toBe(404)
            ->and(refusal(fn () => stripe()->tax->transactions->createFromCalculation(['calculation' => $id, 'reference' => 'a']))[0])->toBe(400);
    })->skip(fn () => ! method_exists(CalculationService::class, 'retrieve'), 'This stripe-php cannot read a calculation.');

    it('reverses a line once in a reversal, and on the day of that', function () {
        $sale = stripe()->tax->transactions->createFromCalculation(['calculation' => ($this->calculate)()->id, 'reference' => 'a', 'expand' => ['line_items']]);
        $this->fake->timePasses('3 days');
        $line = ['original_line_item' => $sale->line_items->data[0]->id, 'amount' => -100, 'amount_tax' => 0, 'reference' => 'b'];
        $reverse = fn (array $lines) => stripe()->tax->transactions->createReversal(['mode' => 'partial', 'original_transaction' => $sale->id, 'reference' => 'c', 'line_items' => $lines]);

        expect(refusal(fn () => $reverse([$line, $line])))->toBe([400, null, 'line_items[1][original_line_item]'])
            ->and($reverse([$line])->posted_at)->toBeGreaterThan($sale->posted_at + 2 * 86400);
    })->skip(fn () => Version::isBefore('2024-06-20'), 'A transaction has no posted_at in this API version yet.');

    it('counts a shipping rate in another currency', function () {
        $rate = stripe()->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'tax_behavior' => 'exclusive', 'fixed_amount' => ['amount' => 100, 'currency' => 'usd', 'currency_options' => ['gbp' => ['amount' => 80]]]])->id;

        expect(($this->calculate)(['shipping_cost' => ['shipping_rate' => $rate]])->shipping_cost->amount)->toBe(80);
    });
});

describe('entitlements', function () {
    beforeEach(function () {
        $this->feature = fn (string $key): string => stripe()->entitlements->features->create(['name' => $key, 'lookup_key' => $key])->id;
        $this->product = stripe()->products->create(['name' => 'Plan'])->id;
        $this->customer = customer();
        $this->subscribe = fn () => stripe()->subscriptions->create(['customer' => $this->customer, 'trial_period_days' => 7, 'items' => [['price' => stripe()->prices->create(['product' => $this->product, 'currency' => 'gbp', 'unit_amount' => 100, 'recurring' => ['interval' => 'month']])->id]]])->id;
        $this->active = fn (): array => array_column(stripe()->entitlements->activeEntitlements->all(['customer' => $this->customer])->data, 'lookup_key');
    });

    it('ends with the subscription, also when the product lost the feature', function () {
        $attached = stripe()->products->createFeature($this->product, ['entitlement_feature' => ($this->feature)('sync')])->id;
        $id = ($this->subscribe)();
        stripe()->products->deleteFeature($this->product, $attached);
        expect(($this->active)())->toBe(['sync']);
        stripe()->subscriptions->cancel($id);
        expect(($this->active)())->toBe([]);
    });

    it('gives an archived feature that the product has already', function () {
        stripe()->products->createFeature($this->product, ['entitlement_feature' => $id = ($this->feature)('sync')]);
        stripe()->entitlements->features->update($id, ['active' => false]);
        ($this->subscribe)();
        $other = stripe()->products->create(['name' => 'Other'])->id;

        expect(($this->active)())->toBe(['sync'])
            ->and(refusal(fn () => stripe()->products->createFeature($other, ['entitlement_feature' => $id])))->toBe([400, null, 'entitlement_feature'])
            ->and(($this->feature)('sync'))->not->toBe($id);
    });
})->skip(fn () => Version::isBefore('2024-04-10'), 'There are no features in this API version.');
