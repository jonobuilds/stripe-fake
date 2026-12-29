<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\CheckoutPage;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\PromotionCode;

/*
 * What a customer enters on the page of Checkout. What Stripe makes of it is compared in tests/Contract/PageStories.php.
 */

beforeEach(function (): void {
    $this->fake = StripeFake::install();
});

/**
 * @param  array<string, mixed>  $extra
 * @param  array<string, mixed>  $coupon
 */
function promotionCode(array $extra = [], array $coupon = ['percent_off' => 25]): PromotionCode
{
    $id = stripe()->coupons->create($coupon + ['duration' => 'forever'])->id;

    return stripe()->promotionCodes->create($extra + (Version::isBefore('2025-09-30.clover') ? ['coupon' => $id] : ['promotion' => ['type' => 'coupon', 'coupon' => $id]]));
}

/** @param  array<string, mixed>  $extra */
function pageWithCodes(array $extra = []): string
{
    return session($extra + ['allow_promotion_codes' => true])->id;
}

it('takes a promotion code off what the customer pays', function (): void {
    $code = promotionCode(['code' => 'SPRING25']);
    $id = pageWithCodes();

    $this->fake->checkout($id)->entersPromotionCode('spring25');

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['total_details.breakdown']]);
    expect($session->amount_total)->toBe(2250)
        ->and($session->total_details->amount_discount)->toBe(750)
        ->and($session->total_details->breakdown->discounts[0]->discount->promotion_code)->toBe($code->id)
        ->and(stripe()->promotionCodes->retrieve($code->id)->times_redeemed)->toBe(0);

    $this->fake->checkout($id)->completes();

    expect($this->fake)->toHaveCaptured(2250, 'gbp')
        ->and(stripe()->promotionCodes->retrieve($code->id)->times_redeemed)->toBe(1)
        ->and(json_decode($this->fake->lastEvent('checkout.session.completed')->signedWith('whsec_test')->payload)->data->object->amount_total)->toBe(2250);
});

it('takes a promotion code off a subscription for as long as its coupon says', function (string $duration, int $total): void {
    promotionCode(['code' => 'WELCOME'], ['percent_off' => 50, 'duration' => $duration]);
    $id = pageWithCodes(forPlan() + ['customer' => customer()]);
    $this->fake->checkout($id)->entersPromotionCode('WELCOME');
    $this->fake->checkout($id)->completes();
    $this->fake->subscription(stripe()->checkout->sessions->retrieve($id)->subscription)->renews();

    expect($this->fake)->toHaveCaptured($total, 'gbp')->toHaveCapturedTimes(2);
})->with(['the first month' => ['once', 600 + 1200], 'every month' => ['forever', 600 + 600]]);

it('puts a second promotion code in the place of the first', function (): void {
    promotionCode(['code' => 'ONE']);
    $second = promotionCode(['code' => 'TWO'], ['amount_off' => 1000, 'currency' => 'gbp']);
    $page = $this->fake->checkout($id = pageWithCodes());
    $page->entersPromotionCode('ONE');
    $page->entersPromotionCode('TWO');

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['total_details.breakdown']]);
    expect($session->total_details->breakdown->discounts)->toHaveCount(1)
        ->and($session->total_details->breakdown->discounts[0]->discount->promotion_code)->toBe($second->id)
        ->and($session->amount_total)->toBe(2000);
});

it('says why a customer cannot use a promotion code', function (Closure $do, string $why): void {
    [$id, $code] = $do();

    expect(fn () => $this->fake->checkout($id)->entersPromotionCode($code))->toThrow(StripeFakeException::class, $why)
        ->and(stripe()->checkout->sessions->retrieve($id)->amount_total)->toBe(3000);
})->with([
    'no such code' => [fn () => [pageWithCodes(), 'NOPE'], "There is no promotion code 'NOPE'"],
    'an ID' => [fn () => [pageWithCodes(), promotionCode()->id], 'It takes the code itself'],
    'not active' => [function () {
        $code = promotionCode();
        stripe()->promotionCodes->update($code->id, ['active' => false]);

        return [pageWithCodes(), $code->code];
    }, 'is no longer active'],
    'a coupon that is used up' => [function () {
        $code = promotionCode(coupon: ['percent_off' => 25, 'max_redemptions' => 1]);
        test()->fake->checkout($first = pageWithCodes())->entersPromotionCode($code->code);
        test()->fake->checkout($first)->completes();

        return [pageWithCodes(), $code->code];
    }, 'can no longer be used'],
    'a small order' => [fn () => [pageWithCodes(), promotionCode(['restrictions' => ['minimum_amount' => 3001, 'minimum_amount_currency' => 'gbp']])->code], 'needs a larger amount'],
    'another customer' => [fn () => [pageWithCodes(['customer' => customer()]), promotionCode(['customer' => customer()])->code], 'is for another customer'],
    'no customer' => [fn () => [pageWithCodes(), promotionCode(['customer' => customer()])->code], 'is for another customer'],
    'a second payment' => [function () {
        stripe()->paymentIntents->create(confirmed(savedCard($customer = customer()), ['customer' => $customer]));

        return [pageWithCodes(['customer' => $customer]), promotionCode(['restrictions' => ['first_time_transaction' => true]])->code];
    }, 'is for the first payment'],
    'a first invoice of nothing' => [function () {
        stripe()->subscriptions->create(['customer' => $customer = customer(), 'items' => [['price' => monthly()]], 'trial_period_days' => 7]);

        return [pageWithCodes(['customer' => $customer]), promotionCode(['restrictions' => ['first_time_transaction' => true]])->code];
    }, 'is for the first payment'],
    'no field for codes' => [fn () => [session()->id, promotionCode()->code], 'has no field for a promotion code'],
    'another currency' => [fn () => [pageWithCodes(), promotionCode(coupon: ['amount_off' => 100, 'currency' => 'usd'])->code], 'is in usd'],
    'another product' => [fn () => [pageWithCodes(), promotionCode(coupon: ['percent_off' => 10, 'applies_to' => ['products' => [stripe()->products->create(['name' => 'Cup'])->id]]])->code], 'for other products'],
    'too little left' => [fn () => [pageWithCodes(), promotionCode(coupon: ['amount_off' => 2990, 'currency' => 'gbp'])->code], 'too small to charge'],
]);

it('lets a code be used no more often than it may be', function (): void {
    $code = promotionCode(['max_redemptions' => 1])->code;
    foreach ([$first = pageWithCodes(), $second = pageWithCodes()] as $id) {
        $this->fake->checkout($id)->entersPromotionCode($code);
    }
    $this->fake->checkout($first)->completes();

    expect(fn () => $this->fake->checkout($second)->completes())->toThrow(StripeFakeException::class, 'the discount is gone')
        ->and(stripe()->checkout->sessions->retrieve($second)->amount_total)->toBe(3000);

    $this->fake->checkout($second)->completes();

    expect($this->fake)->toHaveCaptured(2250 + 3000, 'gbp');
});

it('counts the shipping for the minimum amount of a promotion code', function (): void {
    $post = ['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp']]];
    $code = promotionCode(['restrictions' => ['minimum_amount' => 3350, 'minimum_amount_currency' => 'gbp']])->code;
    $id = pageWithCodes(['shipping_options' => [$post]]);
    $this->fake->checkout($id)->entersPromotionCode($code);

    expect(stripe()->checkout->sessions->retrieve($id)->amount_total)->toBe(2600);
});

it('puts what the shipping costs on the invoice', function (): void {
    $post = ['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp']]];
    $id = session(shipped() + ['customer' => customer(), 'invoice_creation' => ['enabled' => true], 'shipping_options' => [$post]])->id;
    $this->fake->checkout($id)->completes(details: ['shipping' => alexAtHome()]);

    $invoice = stripe()->checkout->sessions->retrieve($id, ['expand' => ['invoice']])->invoice;
    expect($invoice->total)->toBe(3350)
        ->and($invoice->amount_shipping)->toBe(350)
        ->and($invoice->shipping_details->name)->toBe('Alex')
        ->and($this->fake)->toHaveCaptured(3350, 'gbp');
});

it('changes the shipping details of a payment', function (): void {
    $id = stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'shipping' => alexAtHome() + ['phone' => '123']])->id;

    expect(stripe()->paymentIntents->update($id, ['shipping' => ['name' => 'Kim', 'address' => ['country' => 'IE']]])->shipping->toArray())
        ->toMatchArray(['name' => 'Kim', 'phone' => null])
        ->and(stripe()->paymentIntents->update($id, ['shipping' => ''])->shipping)->toBeNull()
        ->and(fn () => stripe()->paymentIntents->update($id, ['shipping' => ['name' => 'Kim']]))->toThrow(InvalidRequestException::class, 'address')
        ->and(stripe()->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa', 'return_url' => 'https://shop.test', 'shipping' => alexAtHome(), 'expand' => ['latest_charge']])->latest_charge->shipping->name)->toBe('Alex');
});

it('takes a promotion code on the page of a payment link', function (): void {
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'Mug']])->id;
    $link = stripe()->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]], 'allow_promotion_codes' => true])->id;
    $page = $this->fake->openPaymentLink($link);
    $page->entersPromotionCode(promotionCode(coupon: ['amount_off' => 500, 'currency' => 'gbp'])->code);
    $page->completes();

    expect($this->fake)->toHaveCaptured(1000, 'gbp');
});

/** @return array<string, mixed> */
function shipped(): array
{
    return ['shipping_address_collection' => ['allowed_countries' => ['GB', 'IE']]];
}

/** @return array{name: string, address: array<string, string>} */
function alexAtHome(string $country = 'GB'): array
{
    return ['name' => 'Alex', 'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => $country]];
}

it('passes the shipping address on to the payment and its charge', function (): void {
    $id = session(shipped() + ['customer_creation' => 'always'])->id;
    $this->fake->checkout($id)->completes(details: ['name' => 'Sam', 'shipping' => alexAtHome()]);

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent.latest_charge', 'customer']]);
    $payment = $session->payment_intent;
    expect($payment->shipping->name)->toBe('Alex')
        ->and($payment->shipping->address->line1)->toBe('1 High Street')
        ->and($payment->shipping->address->state)->toBeNull()
        ->and($payment->latest_charge->shipping->toArray())->toBe($payment->shipping->toArray())
        ->and($session->customer->shipping->address->city)->toBe('Leeds')
        ->and($session->customer_details->name)->toBe('Sam')
        ->and((Version::isBefore('2025-03-31.basil') ? $session->shipping_details : $session->collected_information->shipping_details)->address->postal_code)->toBe('LS1 1AA')
        ->and($this->fake->lastEvent('payment_intent.created')->signedWith('whsec_test')->payload)->toContain('1 High Street');
});

it('passes the shipping address on after a decline too', function (): void {
    $id = session(shipped())->id;
    $this->fake->checkout($id)->declines();
    $this->fake->checkout($id)->completes(details: ['shipping' => alexAtHome()]);

    expect(stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent']])->payment_intent->shipping->name)->toBe('Alex');
});

it('keeps the shipping address that the application gave', function (): void {
    $id = session(['payment_intent_data' => ['shipping' => alexAtHome()]])->id;
    $this->fake->checkout($id)->completes();

    expect(stripe()->checkout->sessions->retrieve($id, ['expand' => ['payment_intent']])->payment_intent->shipping->name)->toBe('Alex')
        ->and(fn () => session(shipped() + ['payment_intent_data' => ['shipping' => alexAtHome()]]))->toThrow(InvalidRequestException::class);
});

it('charges the shipping option that the customer chose', function (string $chosen): void {
    $option = fn (string $name, int $amount): array => ['shipping_rate_data' => ['display_name' => $name, 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => $amount, 'currency' => 'gbp']]];
    $session = session(['shipping_options' => [$option('Post', 350), $option('Courier', 900)]]);
    $rate = $session->shipping_options[1]->shipping_rate;
    $this->fake->checkout($session->id)->choosesShipping($chosen === 'name' ? 'Courier' : $rate);

    $chosen = stripe()->checkout->sessions->retrieve($session->id);
    expect($session->amount_total)->toBe(3350)
        ->and($chosen->amount_total)->toBe(3900)
        ->and($chosen->shipping_cost->shipping_rate)->toBe($rate)
        ->and($chosen->total_details->amount_shipping)->toBe(900);

    $this->fake->checkout($session->id)->completes();

    expect($this->fake)->toHaveCaptured(3900, 'gbp');
})->with(['by name' => ['name'], 'by ID' => ['id']]);

it('says what is wrong with the shipping', function (Closure $do, string $why): void {
    expect(fn () => $do($this->fake))->toThrow(StripeFakeException::class, $why);
})->with([
    'a page that does not ask' => [fn (StripeFake $fake) => $fake->checkout(session()->id)->completes(details: ['shipping' => alexAtHome()]), 'does not ask for a shipping address'],
    'another country' => [fn (StripeFake $fake) => $fake->checkout(session(shipped())->id)->completes(details: ['shipping' => alexAtHome('FR')]), 'cannot have it sent to FR'],
    'no country' => [fn (StripeFake $fake) => $fake->checkout(session(shipped())->id)->completes(details: ['shipping' => ['name' => 'Alex', 'address' => ['city' => 'Leeds']]]), 'an address with a country'],
    'an unknown detail' => [fn (StripeFake $fake) => $fake->checkout(session(shipped())->id)->completes(details: ['shipping' => alexAtHome() + ['phone' => '123']]), 'and not phone'],
    'an unknown option' => [fn (StripeFake $fake) => $fake->checkout(session()->id)->choosesShipping('Courier'), "has no shipping option 'Courier'"],
]);

it('charges what is left when a promotion code comes after a decline', function (?Closure $customer): void {
    $code = promotionCode()->code;
    $page = $this->fake->checkout($id = pageWithCodes(forPlan() + ($customer === null ? [] : ['customer' => $customer()])));
    $page->declines();
    if (Version::isBefore('2025-03-31.basil')) { // The invoice of the subscription is final by then.
        expect(fn () => $page->entersPromotionCode($code))->toThrow(StripeFakeException::class, 'after the first payment was declined');
        $page->completes();
        expect($this->fake)->toHaveCaptured(1200, 'gbp');

        return;
    }
    $page->entersPromotionCode($code);
    $page->completes();

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['subscription']]);
    expect($session->amount_total)->toBe(900)
        ->and(invoiceOf($session->subscription)->amount_paid)->toBe(900)
        ->and(paymentOf($session->subscription)->amount)->toBe(900)
        ->and(stripe()->paymentIntents->all()->data)->toHaveCount(1)
        ->and($this->fake)->toHaveCaptured(900, 'gbp');
})->with(['with a customer' => [fn () => customer()], 'without a customer' => [null]]);

it('leaves a declined payment behind when a promotion code pays for the subscription', function (array $coupon, int $total): void {
    $page = $this->fake->checkout($id = pageWithCodes(forPlan()));
    $page->declines();
    $page->entersPromotionCode(promotionCode(coupon: $coupon)->code);
    $page->completes();

    $session = stripe()->checkout->sessions->retrieve($id, ['expand' => ['invoice.payments']]);
    expect($session->amount_total)->toBe($total)
        ->and($session->invoice->payments->data)->toBe([])
        ->and(stripe()->paymentIntents->all()->data[0]->status)->toBe('requires_payment_method')
        ->and($this->fake)->toHaveCapturedTimes(0);
})->with(['all of it' => [['percent_off' => 100], 0], 'all but a little' => [['amount_off' => 1190, 'currency' => 'gbp'], 10]])
    ->skip(fn () => Version::isBefore('2025-03-31.basil'), 'The invoice is final by then.');

it('charges a customer with credit only the rest after a decline', function (int $credit, int $captured, int $payments): void {
    $customer = customer();
    stripe()->customers->createBalanceTransaction($customer, ['amount' => -$credit, 'currency' => 'gbp']);
    $page = $this->fake->checkout($id = pageWithCodes(forPlan() + ['customer' => $customer]));
    $page->declines();
    $page->entersPromotionCode(promotionCode()->code);
    $page->completes();

    expect($this->fake)->toHaveCapturedTimes($payments)
        ->and(array_sum(array_column(stripe()->paymentIntents->all()->data, 'amount_received')))->toBe($captured)
        ->and(stripe()->checkout->sessions->retrieve($id, ['expand' => ['invoice.payments']])->invoice->payments->data)->toHaveCount($payments);
})->with(['some credit' => [200, 700, 1], 'enough credit' => [1000, 0, 0]])
    ->skip(fn () => Version::isBefore('2025-03-31.basil'), 'The invoice is final by then.');

it('has no payment when a promotion code after a decline is for all of it', function (): void {
    $page = $this->fake->checkout($id = pageWithCodes());
    $page->declines();
    $declined = stripe()->checkout->sessions->retrieve($id)->payment_intent;
    $page->entersPromotionCode(promotionCode(coupon: ['percent_off' => 100])->code);

    expect(stripe()->checkout->sessions->retrieve($id)->payment_intent)->toBe($declined);

    $page->completes(null);

    $session = stripe()->checkout->sessions->retrieve($id);
    $payment = stripe()->paymentIntents->retrieve($declined);
    expect($session->payment_status)->toBe('paid')
        ->and($session->payment_intent)->toBeNull()
        ->and($payment->status)->toBe('canceled')
        ->and($payment->cancellation_reason)->toBe('automatic');
});

/** @return array<string, mixed> */
function deliveredBy(string $name, int $amount): array
{
    return ['shipping_rate_data' => ['display_name' => $name, 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => $amount, 'currency' => 'gbp']]];
}

it('says that cheaper shipping leaves too little to charge', function (Closure $do): void {
    $page = $this->fake->checkout($id = pageWithCodes(['shipping_options' => [deliveredBy('Post', 350), deliveredBy('Free', 0)]]));
    $page->entersPromotionCode(promotionCode(coupon: ['amount_off' => 2990, 'currency' => 'gbp'])->code);
    $page->choosesShipping('Free');

    expect(fn () => $do($page))->toThrow(StripeFakeException::class, 'at least £0.30 GBP')
        ->and(stripe()->checkout->sessions->retrieve($id)->status)->toBe('open');

    $page->choosesShipping('Post');
    $page->completes();

    expect($this->fake)->toHaveCaptured(360, 'gbp');
})->with(['completes' => [fn (CheckoutPage $page) => $page->completes()], 'declines' => [fn (CheckoutPage $page) => $page->declines()]]);

it('takes shipping_options only for a payment', function (): void {
    expect(fn () => session(forPlan() + ['shipping_options' => [deliveredBy('Post', 350)]]))->toThrow(InvalidRequestException::class, 'shipping_options belong to mode=payment');
});

it('shows the shipping that the customer chose after a decline', function (): void {
    $page = $this->fake->checkout($id = session(['shipping_options' => [deliveredBy('Post', 350), deliveredBy('Courier', 900)]])->id);
    $page->declines();
    $page->choosesShipping('Courier');
    $page->completes();

    $payment = json_decode($this->fake->lastEvent('payment_intent.succeeded')->payload)->data->object;
    expect($payment->amount)->toBe(3900)
        ->and($payment->amount_details->shipping->amount)->toBe(900);
});

it('names the page in the discount that it gave', function (): void {
    $page = $this->fake->checkout($id = pageWithCodes());
    $page->entersPromotionCode(promotionCode()->code);
    $page->completes();

    expect(stripe()->checkout->sessions->retrieve($id, ['expand' => ['total_details.breakdown']])->total_details->breakdown->discounts[0]->discount->checkout_session)->toBe($id);
});

it('takes the active one of two promotion codes with the same text', function (bool $isActiveFirst): void {
    if ($isActiveFirst) { // The second can only be made while the first is out of use.
        $active = promotionCode(['code' => 'TWICE']);
        stripe()->promotionCodes->update($active->id, ['active' => false]);
        stripe()->promotionCodes->update(promotionCode(['code' => 'TWICE'])->id, ['active' => false]);
        stripe()->promotionCodes->update($active->id, ['active' => true]);
    } else {
        stripe()->promotionCodes->update(promotionCode(['code' => 'TWICE'])->id, ['active' => false]);
        $active = promotionCode(['code' => 'TWICE']);
    }
    $this->fake->checkout($id = pageWithCodes())->entersPromotionCode('TWICE');

    expect(stripe()->checkout->sessions->retrieve($id, ['expand' => ['total_details.breakdown']])->total_details->breakdown->discounts[0]->discount->promotion_code)->toBe($active->id);
})->with(['the first' => [true], 'the second' => [false]]);

it('counts no void invoice as a first payment', function (): void {
    stripe()->invoiceItems->create(['customer' => $customer = customer(), 'amount' => 500, 'currency' => 'gbp']);
    $invoice = stripe()->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->id;
    $code = promotionCode(['restrictions' => ['first_time_transaction' => true]])->code;
    $page = $this->fake->checkout($id = pageWithCodes(['customer' => $customer]));

    expect(fn () => $page->entersPromotionCode($code))->toThrow(StripeFakeException::class, 'is for the first payment');

    stripe()->invoices->finalizeInvoice($invoice);
    stripe()->invoices->voidInvoice($invoice);
    $page->entersPromotionCode($code);

    expect(stripe()->checkout->sessions->retrieve($id)->amount_total)->toBe(2250);
});

it('completes without the shipping address that the page asks for, unless the test requires one', function (): void {
    $this->fake->checkout(session(shipped())->id)->completes();

    $this->fake->requiresShippingAddress();
    $id = session(shipped())->id;
    expect(fn () => $this->fake->checkout($id)->completes())->toThrow(StripeFakeException::class, 'asks for a shipping address')
        ->and(stripe()->checkout->sessions->retrieve($id)->status)->toBe('open');

    $this->fake->checkout($id)->completes(details: ['shipping' => alexAtHome()]);
    $this->fake->checkout($other = session()->id)->completes(); // This page asks for none.
    expect(stripe()->checkout->sessions->retrieve($id)->status)->toBe('complete')
        ->and(stripe()->checkout->sessions->retrieve($other)->status)->toBe('complete');
});
