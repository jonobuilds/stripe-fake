<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

/** @return list<string> The types of the thin events about an object, the oldest first. */
function changesOf(string $id): array
{
    return array_reverse(array_column(belowV2('get', "/v2/core/events?object_id={$id}&limit=100")['data'], 'type'));
}

// https://docs.stripe.com/api/v2/core/events/event-types Checked in Stripe test mode on 2026-12-30.
describe('events that only v2 has', function () {
    beforeEach(function () {
        onlySince('2025-12-15');
        $this->fake = StripeFake::install();
    });

    it('says what changed about a price and a product', function () {
        $product = stripe()->products->create(['name' => 'Plan'])->id;
        $price = stripe()->prices->create(['product' => $product, 'currency' => 'usd', 'unit_amount' => 500])->id;
        stripe()->prices->update($price, ['active' => false, 'lookup_key' => 'new']);
        stripe()->prices->update($price, ['active' => true, 'tax_behavior' => 'exclusive']);
        stripe()->products->update($product, ['default_price' => $price, 'tax_code' => 'txcd_10000000']);
        stripe()->products->update($product, ['active' => false]);

        expect(changesOf($price))->toBe(['v1.price.created', 'v1.price.updated', 'v1.price.deactivated', 'v1.price.lookup_key_changed', 'v1.price.updated', 'v1.price.activated', 'v1.price.tax_behavior_changed'])
            ->and(changesOf($product))->toBe(['v1.product.created', 'v1.product.updated', 'v1.product.default_price_changed', 'v1.product.tax_code_changed', 'v1.product.updated', 'v1.product.deactivated']);

        $event = array_values(array_filter(belowV2('get', "/v2/core/events?object_id={$price}")['data'], fn (array $event): bool => $event['type'] === 'v1.price.deactivated'))[0];
        expect($event)->toMatchArray(['changes' => null, 'data' => null, 'reason' => null, 'related_object' => ['id' => $price, 'type' => 'price', 'url' => "/v1/prices/{$price}"]])
            ->and(belowV2('get', "/v2/core/events/{$event['id']}")['type'])->toBe('v1.price.deactivated');
    });

    it('says what changed about a customer and a subscription', function () {
        $customer = customer();
        $card = savedCard($customer);
        [$first, $second] = [monthly(), monthly(2000)];
        stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card], 'tax_exempt' => 'exempt']);
        $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $first]], 'trial_period_days' => 5]);
        [$id, $item] = [$subscription->id, $subscription->items->data[0]->id];
        stripe()->subscriptions->update($id, ['items' => [['id' => $item, 'quantity' => 2]]]);
        stripe()->subscriptions->update($id, ['items' => [['price' => $second]], 'default_payment_method' => $card]);
        stripe()->subscriptions->update($id, ['items' => [['id' => $item, 'deleted' => true]]]);
        stripe()->subscriptions->update($id, ['trial_end' => 'now']);
        stripe()->subscriptions->update($id, ['cancel_at_period_end' => true]);
        stripe()->customers->update($customer, ['tax_exempt' => 'none']);

        $changes = array_values(array_diff(changesOf($id), ['v1.customer.subscription.updated', 'v1.customer.subscription.trial_will_end']));
        expect(array_slice($changes, 0, 3))->toBe(['v1.customer.subscription.created', 'v1.customer.subscription.active', 'v1.customer.subscription.trialing'])
            ->and($changes)->toContain('v1.customer.subscription.item_quantity_changed', 'v1.customer.subscription.item_added', 'v1.customer.subscription.default_payment_method_changed', 'v1.customer.subscription.item_removed', 'v1.customer.subscription.cancel_at_changed')
            ->and(array_count_values($changes)['v1.customer.subscription.active'])->toBe(2)
            ->and(changesOf($customer))->toContain('v1.customer.tax_exempt', 'v1.customer.invoice_settings_changed', 'v1.customer.no_longer_tax_exempt')
            ->and(changesOf($card))->toContain('v1.payment_method.created');
    });

    it('says what changed about an invoice and its items', function () {
        $customer = customer();
        $coupon = stripe()->coupons->create(['percent_off' => 10, 'duration' => 'once'])->id;
        $invoice = stripe()->invoices->create(['customer' => $customer])->id;
        $item = stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 500, 'currency' => 'gbp'])->id;
        stripe()->invoiceItems->update($item, ['amount' => 700]);
        stripe()->invoiceItems->update($item, ['discounts' => [['coupon' => $coupon]]]);
        stripe()->invoiceItems->update($item, ['discounts' => '']);
        stripe()->invoices->update($invoice, ['discounts' => [['coupon' => $coupon]]]);
        $other = stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => 5, 'currency' => 'gbp'])->id;
        stripe()->invoiceItems->delete($other);

        expect(changesOf($item))->toBe(['v1.invoiceitem.created', 'v1.invoiceitem.amount_changed', 'v1.invoiceitem.discount_added', 'v1.invoiceitem.discount_removed'])
            ->and(changesOf($invoice))->toContain('v1.invoice.line_item_added', 'v1.invoice.line_item_pricing_changed', 'v1.invoice.discount_added', 'v1.invoice.line_item_removed');
    });

    it('says how a dispute goes on', function () {
        $payment = stripe()->paymentIntents->create(confirmed('pm_card_createDispute'))->id;
        $dispute = stripe()->disputes->all(['payment_intent' => $payment])->data[0]->id;
        stripe()->disputes->update($dispute, ['evidence' => ['uncategorized_text' => 'losing_evidence'], 'submit' => true]);

        expect(changesOf($dispute))->toContain('v1.charge.dispute.needs_response', 'v1.charge.dispute.under_review');
    });

    it('says what changed about a schedule', function () {
        $schedule = stripe()->subscriptionSchedules->create(['customer' => member(), 'start_date' => 'now', 'phases' => [['items' => [['price' => $price = monthly()]], 'duration' => ['interval' => 'month']]]]);
        $phase = $schedule->phases[0];
        stripe()->subscriptionSchedules->update($schedule->id, ['phases' => [
            ['items' => [['price' => $price]], 'start_date' => $phase->start_date, 'end_date' => $phase->end_date + 86400],
            ['items' => [['price' => $price]], 'duration' => ['interval' => 'month']],
        ]]);

        expect(changesOf($schedule->id))->toContain('v1.subscription_schedule.phase_added', 'v1.subscription_schedule.phase_end_date_changed')->not->toContain('v1.subscription_schedule.phase_started');
    });

    it('says what changed about what sells', function () {
        $rate = stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 5, 'inclusive' => false])->id;
        stripe()->taxRates->update($rate, ['active' => false]);
        $link = stripe()->paymentLinks->create(['line_items' => [['price' => stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Book']])->id, 'quantity' => 1]]])->id;
        stripe()->paymentLinks->update($link, ['active' => false]);
        $portal = stripe()->billingPortal->configurations->create(['features' => ['invoice_history' => ['enabled' => true]]])->id;
        stripe()->billingPortal->configurations->update($portal, ['features' => ['customer_update' => ['enabled' => true, 'allowed_updates' => ['email']]]]);

        expect(changesOf($rate))->toBe(['v1.tax_rate.created', 'v1.tax_rate.updated', 'v1.tax_rate.deactivated'])
            ->and(changesOf($link))->toBe(['v1.payment_link.created', 'v1.payment_link.updated', 'v1.payment_link.deactivated'])
            ->and(changesOf($portal))->toBe(['v1.billing_portal.configuration.created', 'v1.billing_portal.configuration.updated', 'v1.billing_portal.configuration.features_changed']);
    });

    it('gives them to a test as a webhook', function () {
        $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Book']])->id;
        stripe()->prices->update($price, ['lookup_key' => 'new']);

        expect(json_decode($this->fake->lastEvent('v1.price.lookup_key_changed')->payload, true)['related_object']['id'])->toBe($price);
    });
});
