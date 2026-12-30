<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

/*
 * What one object passes on to the next: tax rates, coupons, metadata and dates that go from a quote, a page or a plan to
 * the invoice or subscription that it makes, and what a change of one object does to another.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** The ID of a tax of 20 per cent. */
function vat(): string
{
    return stripe()->taxRates->create(['display_name' => 'VAT', 'percentage' => 20, 'inclusive' => false])->id;
}

// https://docs.stripe.com/api/plans/create
it('keeps the trial days and metadata of a plan', function () {
    $plan = stripe()->plans->create(['currency' => 'gbp', 'interval' => 'month', 'amount' => 900, 'product' => ['name' => 'Pro'], 'trial_period_days' => 7, 'metadata' => ['tier' => 'pro', 'old' => 'yes']]);
    expect([$plan->trial_period_days, $plan->metadata->toArray()])->toBe([7, ['tier' => 'pro', 'old' => 'yes']]);

    stripe()->plans->update($plan->id, ['trial_period_days' => 14, 'metadata' => ['old' => '', 'new' => 'yes']]);
    $changed = stripe()->plans->retrieve($plan->id);
    expect([$changed->trial_period_days, $changed->metadata->toArray()])->toBe([14, ['tier' => 'pro', 'new' => 'yes']]);
});

// https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data
it('makes a product of its own for a line in Checkout', function () {
    $id = stripe()->checkout->sessions->create([
        'mode' => 'payment', 'success_url' => 'https://shop.test/thanks', 'expand' => ['line_items'],
        'line_items' => [['price_data' => ['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'Mug', 'description' => 'Blue', 'metadata' => ['sku' => 'M1']]], 'quantity' => 1]],
    ]);
    $product = stripe()->products->retrieve($id->line_items->data[0]->price->product);

    expect([$product->name, $product->description, $product->metadata->toArray(), $product->active])->toBe(['Mug', 'Blue', ['sku' => 'M1'], false]);
});

// https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-invoice_creation
it('gives the invoice of a page the taxes and the coupon of the page', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50])->id;
    $id = stripe()->checkout->sessions->create([
        'mode' => 'payment', 'success_url' => 'https://shop.test/thanks', 'invoice_creation' => ['enabled' => true], 'customer_creation' => 'always', 'discounts' => [['coupon' => $coupon]],
        'line_items' => [['price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']], 'quantity' => 1, 'tax_rates' => [vat()]]],
    ])->id;
    $this->fake->checkout($id)->completes();
    $invoice = stripe()->invoices->retrieve(stripe()->checkout->sessions->retrieve($id)->invoice);

    expect([$invoice->subtotal, $invoice->total_discount_amounts[0]->amount, $invoice->total, $invoice->amount_paid])->toBe([1000, 500, 600, 600])
        ->and($this->fake)->toHaveCaptured(600, 'gbp');
});

// https://docs.stripe.com/api/quotes/create
it('gives an invoice or a subscription the taxes and metadata of its quote', function () {
    $once = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Setup']])->id;
    $accept = function (string $price, array $extra = []) {
        $id = stripe()->quotes->create($extra + ['customer' => member(), 'line_items' => [['price' => $price, 'tax_rates' => [vat()]]]])->id;
        stripe()->quotes->finalizeQuote($id);

        return stripe()->quotes->accept($id);
    };
    $invoice = $accept($once)->invoice;
    $subscription = $accept(monthly(), Version::isBefore('2023-10-16') ? [] : ['subscription_data' => ['metadata' => ['deal' => '7']]])->subscription;

    expect(stripe()->invoices->retrieve($invoice)->total)->toBe(1200)
        ->and(stripe()->subscriptions->retrieve($subscription)->metadata->toArray())->toBe(Version::isBefore('2023-10-16') ? [] : ['deal' => '7'])
        ->and(invoiceOf(stripe()->subscriptions->retrieve($subscription))->total)->toBe(1200);
});

// https://docs.stripe.com/api/invoiceitems
it('makes a hidden product for an amount, and can keep it out of a discount', function () {
    $item = stripe()->invoiceItems->create(['customer' => customer(), 'currency' => 'gbp', 'amount' => 700, 'description' => 'Repair']);
    $product = stripe()->products->retrieve(Version::isBefore('2025-03-31.basil') ? $item->price->product : $item->pricing->price_details->product);

    expect([$product->name, $product->active, $item->discountable])->toBe(['Repair', false, true])
        ->and(stripe()->invoiceItems->update($item->id, ['discountable' => false])->discountable)->toBeFalse();
});

// https://docs.stripe.com/api/invoices/update
it('changes the card of a draft invoice, or nothing at all when that card is refused', function () {
    $customer = customer();
    $card = savedCard($customer);
    $invoice = stripe()->invoices->create(['customer' => $customer])->id;

    expect(thrownBy(fn () => stripe()->invoices->update($invoice, ['description' => 'New', 'default_payment_method' => savedCard(customer())])))->toBeInstanceOf(InvalidRequestException::class)
        ->and(stripe()->invoices->retrieve($invoice)->description)->toBeNull()
        ->and(stripe()->invoices->update($invoice, ['default_payment_method' => $card])->default_payment_method)->toBe($card);
});

// https://docs.stripe.com/billing/subscriptions/coupons
it('uses up a coupon for one invoice with an invoice of your own', function () {
    $customer = customer();
    stripe()->customers->update($customer, Version::isBefore('2025-03-31.basil') ? ['coupon' => stripe()->coupons->create(['percent_off' => 50, 'duration' => 'once'])->id] : ['metadata' => ['a' => 'b']]);
    $totals = [];
    foreach ([1, 2] as $number) {
        $invoice = stripe()->invoices->create(['customer' => $customer])->id;
        stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'currency' => 'gbp', 'amount' => 1000]);
        $totals[] = stripe()->invoices->finalizeInvoice($invoice)->total;
    }

    expect($totals)->toBe([500, 1000])
        ->and(eventTypes())->toContain('customer.discount.created')->toContain('customer.discount.deleted');
})->skip(! Version::isBefore('2025-03-31.basil'), 'Newer API versions give a customer no coupon.');

it('ends a coupon of an item after its months', function () {
    $coupon = stripe()->coupons->create(['percent_off' => 50, 'duration' => 'repeating', 'duration_in_months' => 1])->id;
    $subscription = subscribe(extra: ['items' => [['price' => monthly(), 'discounts' => [['coupon' => $coupon]]]]]);
    expect($subscription->items->data[0]->discounts)->toHaveCount(1);

    $events = listenTo(fn () => $this->fake->subscription($subscription->id)->renews());

    expect(again($subscription)->items->data[0]->discounts)->toBe([])
        ->and($events)->toContain('customer.discount.deleted');
})->skip(Version::isBefore('2023-10-16'), 'Older API versions have no discounts of items.');

// https://docs.stripe.com/api/subscriptions/update#update_subscription-payment_settings
it('lets every payment method pay for a subscription again', function () {
    $subscription = subscribe(extra: ['payment_settings' => ['payment_method_types' => ['card']]]);
    expect($subscription->payment_settings->payment_method_types)->toBe(['card'])
        ->and(stripe()->subscriptions->update($subscription->id, ['payment_settings' => ['payment_method_types' => '']])->payment_settings->payment_method_types)->toBeNull();
});

// https://docs.stripe.com/api/payment_intents/update#update_payment_intent-setup_future_usage
it('saves the card of a payment when an update asks for it', function () {
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => customer(), 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
    expect(stripe()->paymentIntents->update($payment, ['setup_future_usage' => 'off_session'])->setup_future_usage)->toBe('off_session');

    $paid = stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa']);
    expect(stripe()->paymentMethods->retrieve($paid->payment_method)->customer)->toBe($paid->customer);
});

// https://docs.stripe.com/api/disputes/object#dispute_object-amount
it('disputes only what was not refunded', function () {
    $payment = paid();
    stripe()->refunds->create(['payment_intent' => $payment, 'amount' => 4000]);

    $this->fake->disputePayment($payment);

    expect(stripe()->disputes->all(['payment_intent' => $payment])->data[0]->amount)->toBe(6000);
});

// https://docs.stripe.com/api/cash_balance_transactions/list
it('finds the cash of the right customer only', function () {
    $customer = customer();
    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => 5000, 'currency' => 'gbp']);
    $movement = stripe()->customers->allCashBalanceTransactions($customer)->data[0]->id;

    expect(stripe()->customers->retrieveCashBalanceTransaction($customer, $movement)->net_amount)->toBe(5000)
        ->and(thrownBy(fn () => stripe()->customers->retrieveCashBalanceTransaction(customer(), $movement))->getHttpStatus())->toBe(404)
        ->and(thrownBy(fn () => stripe()->customers->allCashBalanceTransactions('cus_nobody'))->getHttpStatus())->toBe(404);
});

// https://docs.stripe.com/api/billing/meter-event_summary/list
it('sums what was used in the whole time asked for', function () {
    $meter = stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']]);
    $customer = customer();
    stripe()->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => '5']]);
    $start = intdiv(time(), 60) * 60 - 600;
    $all = stripe()->billing->meters->allEventSummaries($meter->id, ['customer' => $customer, 'start_time' => $start, 'end_time' => $start + 1200])->data;

    expect(array_map(fn ($one) => [$one->start_time, $one->end_time, (int) $one->aggregated_value], $all))->toBe([[$start, $start + 1200, 5]]);
})->skip(! Version::has('Billing\Meter'), 'Older versions of stripe-php have no meters.');

// https://docs.stripe.com/tax/custom
it('takes the address of a customer for the tax', function () {
    $this->fake->chargesTax(20);
    $customer = stripe()->customers->create(['address' => ['country' => 'GB', 'postal_code' => 'SW1A 1AA']])->id;
    $calculate = fn (string $id) => stripe()->tax->calculations->create(['currency' => 'gbp', 'customer' => $id, 'line_items' => [['amount' => 1000, 'reference' => 'mug']]]);

    expect($calculate($customer)->customer_details->address->country)->toBe('GB')
        ->and(thrownBy(fn () => $calculate('cus_nobody'))->getStripeParam())->toBe('customer');
});

// https://docs.stripe.com/api/customer_portal/configurations/update
it('keeps the other reasons of a portal when one setting changes', function () {
    $portal = stripe()->billingPortal->configurations->create(['business_profile' => ['headline' => 'Mugs'], 'features' => ['subscription_cancel' => ['enabled' => true, 'cancellation_reason' => ['enabled' => true, 'options' => ['too_expensive', 'unused']]]]]);
    $changed = stripe()->billingPortal->configurations->update($portal->id, ['features' => ['subscription_cancel' => ['cancellation_reason' => ['enabled' => false]]]]);

    expect($changed->features->subscription_cancel->enabled)->toBeTrue()
        ->and($changed->features->subscription_cancel->cancellation_reason->enabled)->toBeFalse()
        ->and($changed->features->subscription_cancel->cancellation_reason->options)->toContain('too_expensive', 'unused');
});

describe('Connect', function () {
    it('sends what is left of a charge', function () {
        $seller = $this->fake->connectAccount()->id;
        $charge = stripe()->paymentIntents->create(confirmed('pm_card_bypassPending'))->latest_charge;
        stripe()->transfers->create(['amount' => 4000, 'currency' => 'gbp', 'destination' => $seller, 'source_transaction' => $charge]);

        expect(stripe()->transfers->create(['currency' => 'gbp', 'destination' => $seller, 'source_transaction' => $charge])->amount)->toBe(6000);
    });

    it('finds the fee of the right charge, and shows it to the seller', function () {
        $seller = $this->fake->connectAccount()->id;
        $pay = fn (int $fee) => stripe()->paymentIntents->create(confirmed('pm_card_bypassPending', ['application_fee_amount' => $fee, 'transfer_data' => ['destination' => $seller]]));
        [$first, $second] = [$pay(100), $pay(200)];
        $received = stripe()->transfers->all()->data[0]->destination_payment;
        stripe()->refunds->create(['payment_intent' => $second->id, 'refund_application_fee' => true, 'reverse_transfer' => true]);

        expect(array_map(fn ($fee) => [$fee->amount, $fee->amount_refunded], stripe()->applicationFees->all()->data))->toBe([[200, 200], [100, 0]])
            ->and(stripe()->charges->retrieve($received, [], ['stripe_account' => $seller])->application_fee_amount)->toBe(200)
            ->and($first->latest_charge)->not->toBe($second->latest_charge);
    });

    it('tells about a changed account, and says which numbers it has', function () {
        $id = $this->fake->connectAccount()->id;
        $account = null;
        $events = listenTo(function () use ($id, &$account) {
            $account = stripe()->accounts->update($id, ['business_type' => 'company', 'company' => ['name' => 'Mugs', 'tax_id' => '000000000']]);
        });

        expect($account->company->tax_id_provided)->toBeTrue()
            ->and($account->company->toArray())->not->toHaveKey('tax_id')
            ->and($events)->toContain('account.updated');
    });

    it('knows what a new account needs, until a bank and a person are there', function () {
        $id = stripe()->accounts->create(['country' => 'US', 'type' => 'custom', 'business_type' => 'individual', 'capabilities' => ['transfers' => ['requested' => true]], 'individual' => ['first_name' => 'Jane']])->id;
        $needed = fn (): array => stripe()->accounts->retrieve($id)->requirements->currently_due;
        expect($needed())->toContain('external_account');

        $bank = stripe()->accounts->createExternalAccount($id, ['external_account' => 'btok_us_verified'])->id;
        expect($needed())->not->toContain('external_account')
            ->and(stripe()->accounts->allPersons($id)->data)->toHaveCount(1);

        stripe()->accounts->update($id, ['individual' => ['last_name' => 'Diaz']]);
        $persons = stripe()->accounts->allPersons($id)->data;
        expect($persons)->toHaveCount(1)
            ->and([$persons[0]->first_name, $persons[0]->last_name])->toBe(['Jane', 'Diaz'])
            ->and($bank)->toStartWith('ba_');
    });
});

// https://docs.stripe.com/api/customer_portal/configurations/object#portal_configuration_object-features-subscription_update-products
it('shows the products of the portal only when they are expanded', function () {
    $portal = stripe()->billingPortal->configurations;
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']]);
    $id = $portal->create(['business_profile' => ['headline' => 'Tea'], 'features' => ['invoice_history' => ['enabled' => true], 'payment_method_update' => ['enabled' => true], 'subscription_update' => ['enabled' => true, 'default_allowed_updates' => ['price'], 'products' => [['product' => $price->product, 'prices' => [$price->id]]]]]])->id;

    expect(isset($portal->retrieve($id)->features->subscription_update->products))->toBeFalse()
        ->and($portal->retrieve($id, ['expand' => ['features.subscription_update.products']])->features->subscription_update->products[0]->prices)->toBe([$price->id]);
});
