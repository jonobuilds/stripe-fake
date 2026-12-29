<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;

/*
 * Amounts in several currencies, and prices that the customer chooses. tests/Contract/CurrencyStories.php compares them with Stripe.
 */

beforeEach(function (): void {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>  $extra */
function priceInTwoCurrencies(array $extra = []): string
{
    return stripe()->prices->create($extra + ['currency' => 'gbp', 'unit_amount' => 1000, 'currency_options' => ['eur' => ['unit_amount' => 1200]], 'product_data' => ['name' => 'Mug']])->id;
}

/** @param  array<string, mixed>  $custom */
function chosenPrice(array $custom = ['minimum' => 500, 'maximum' => 5000, 'preset' => 1000]): string
{
    return stripe()->prices->create(['currency' => 'gbp', 'custom_unit_amount' => ['enabled' => true] + $custom, 'product_data' => ['name' => 'Gift']])->id;
}

/** @return array<string, mixed> */
function oneOf(string $price, int $quantity = 1): array
{
    return ['line_items' => [['price' => $price, 'quantity' => $quantity]]];
}

it('keeps what a price costs in other currencies', function (): void {
    $id = priceInTwoCurrencies();
    $price = stripe()->prices->update($id, ['currency_options' => ['usd' => ['unit_amount' => 1500, 'tax_behavior' => 'exclusive']], 'expand' => ['currency_options']]);

    expect(array_keys($price->currency_options->toArray()))->toBe(['eur', 'gbp', 'usd'])
        ->and($price->currency_options->eur->unit_amount)->toBe(1200)
        ->and($price->currency_options->usd->tax_behavior)->toBe('exclusive')
        ->and($price->currency)->toBe('gbp')
        ->and(stripe()->prices->retrieve($id)->toArray())->not->toHaveKey('currency_options')
        ->and(stripe()->prices->all(['currency' => 'eur'])->data)->toHaveCount(1)
        ->and(stripe()->prices->all(['currency' => 'jpy'])->data)->toBe([]);
});

it('refuses currency options as Stripe does', function (Closure $call, ?string $param): void {
    expect(thrownBy($call))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy($call)->getStripeParam())->toBe($param);
})->with([
    'another amount' => [fn () => stripe()->prices->update(priceInTwoCurrencies(), ['currency_options' => ['eur' => ['unit_amount' => 1]]]), 'currency_options[eur].unit_amount'],
    'its own currency' => [fn () => priceInTwoCurrencies(['currency_options' => ['gbp' => ['unit_amount' => 1]]]), 'currency_options[gbp]'],
    'none any more' => [fn () => stripe()->prices->update(priceInTwoCurrencies(), ['currency_options' => '']), 'currency_options'],
    'another kind of amount' => [fn () => priceInTwoCurrencies(['currency_options' => ['eur' => ['custom_unit_amount' => ['enabled' => true]]]]), 'custom_unit_amount'],
    'checkout in a currency without one' => [fn () => session(oneOf(priceInTwoCurrencies()) + ['currency' => 'jpy']), 'line_items[0][price]'],
    'a subscription in a currency without one' => [fn () => stripe()->subscriptions->create(['customer' => customer(), 'currency' => 'jpy', 'items' => [['price' => priceInTwoCurrencies(['recurring' => ['interval' => 'month']])]]]), 'items[0][price]'],
    'a percentage' => [fn () => stripe()->coupons->create(['percent_off' => 5, 'currency_options' => ['eur' => ['amount_off' => 5]]]), 'currency_options'],
]);

it('expands no tiers of one currency, which it does not model', function (): void {
    expect(fn () => stripe()->prices->retrieve(priceInTwoCurrencies(), ['expand' => ['currency_options.eur.tiers']]))->toThrow(UnsupportedRequest::class, 'currency_options.eur.tiers');
    StripeFake::finish();
});

it('sells in the currency of the Checkout Session', function (): void {
    $coupon = stripe()->coupons->create(['amount_off' => 300, 'currency' => 'gbp', 'currency_options' => ['eur' => ['amount_off' => 350]]])->id;
    $post = ['shipping_rate' => stripe()->shippingRates->create(['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp', 'currency_options' => ['eur' => ['amount' => 400]]]])->id];
    $session = session(oneOf(priceInTwoCurrencies(), 2) + ['currency' => 'eur', 'discounts' => [['coupon' => $coupon]], 'shipping_options' => [$post]]);

    expect($session->currency)->toBe('eur')
        ->and($session->amount_subtotal)->toBe(2400)
        ->and($session->total_details->amount_discount)->toBe(350)
        ->and($session->amount_total)->toBe(2450);

    $this->fake->checkout($session->id)->completes();

    expect($this->fake)->toHaveCaptured(2450, 'eur');
});

it('refuses shipping without an amount in the currency of the Checkout Session', function (array $options): void {
    $post = ['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 350, 'currency' => 'gbp'] + $options]];

    expect(fn () => session(oneOf(priceInTwoCurrencies()) + ['currency' => 'eur', 'shipping_options' => [$post]]))->toThrow(InvalidRequestException::class, 'no amount in eur');
})->with(['none' => [[]], 'one that Stripe does not look at' => [['currency_options' => ['eur' => ['amount' => 400]]]]]);

it('sells a payment link in its currency', function (): void {
    $link = stripe()->paymentLinks->create(oneOf(priceInTwoCurrencies()) + ['currency' => 'eur']);
    $this->fake->openPaymentLink($link->id)->completes();

    expect($link->currency)->toBe('eur')->and($this->fake)->toHaveCaptured(1200, 'eur');
});

it('bills a subscription in the currency that it began with', function (Closure $start): void {
    $id = $start($this->fake, priceInTwoCurrencies(['recurring' => ['interval' => 'month']]));
    $this->fake->subscription($id)->renews();

    expect($this->fake)->toHaveCaptured(2400, 'eur')->toHaveCapturedTimes(2)
        ->and(stripe()->subscriptions->retrieve($id)->currency)->toBe('eur');
})->with([
    'itself' => [function (StripeFake $fake, string $price) {
        savedCard($customer = customer());

        return stripe()->subscriptions->create(['customer' => $customer, 'currency' => 'eur', 'items' => [['price' => $price]], 'default_payment_method' => stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $customer])->id])->id;
    }],
    'in Checkout' => [function (StripeFake $fake, string $price) {
        $id = session(['mode' => 'subscription', 'currency' => 'eur'] + oneOf($price))->id;
        $fake->checkout($id)->completes();

        return stripe()->checkout->sessions->retrieve($id)->subscription;
    }],
]);

it('previews a subscription in another currency', function (): void {
    $price = priceInTwoCurrencies(['recurring' => ['interval' => 'month']]);
    $preview = Version::isBefore('2025-03-31.basil')
        ? stripe()->invoices->upcoming(['customer' => customer(), 'currency' => 'eur', 'subscription_items' => [['price' => $price]]])
        : stripe()->invoices->createPreview(['customer' => customer(), 'currency' => 'eur', 'subscription_details' => ['items' => [['price' => $price]]]]);

    expect($preview->currency)->toBe('eur')->and($preview->total)->toBe(1200);
});

it('bills an item in another currency', function (): void {
    $item = stripe()->invoiceItems->create(['customer' => customer(), 'currency' => 'eur'] + (Version::isBefore('2025-03-31.basil') ? ['price' => priceInTwoCurrencies()] : ['pricing' => ['price' => priceInTwoCurrencies()]]));

    expect($item->currency)->toBe('eur')->and($item->amount)->toBe(1200);
});

/** @return array<string, mixed> What an invoice item needs to have a price. */
function itemPriced(string $price): array
{
    return Version::isBefore('2025-03-31.basil') ? ['price' => $price] : ['pricing' => ['price' => $price]];
}

/** A customer whose currency is the euro. */
function customerInEuro(): string
{
    stripe()->invoiceItems->create(['customer' => $id = customer(), 'amount' => 500, 'currency' => 'eur']);

    return $id;
}

it('takes the currency of an invoice item from its invoice or its customer when the price has it', function (Closure $item, string $currency, int $amount): void {
    $item = $item();

    expect($item->currency)->toBe($currency)->and($item->amount)->toBe($amount);
})->with([
    'its customer' => [fn () => stripe()->invoiceItems->create(['customer' => customerInEuro()] + itemPriced(priceInTwoCurrencies())), 'eur', 1200],
    'its customer, without the option' => [fn () => stripe()->invoiceItems->create(['customer' => customerInEuro()] + itemPriced(stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 900, 'product_data' => ['name' => 'Cup']])->id)), 'gbp', 900],
    'the request before its customer' => [fn () => stripe()->invoiceItems->create(['customer' => customerInEuro(), 'currency' => 'gbp'] + itemPriced(priceInTwoCurrencies())), 'gbp', 1000],
    'its invoice' => [function () {
        $invoice = stripe()->invoices->create(['customer' => $customer = customer(), 'currency' => 'eur'])->id;

        return stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice] + itemPriced(priceInTwoCurrencies()));
    }, 'eur', 1200],
    'its invoice before its customer' => [function () {
        $invoice = stripe()->invoices->create(['customer' => $customer = customerInEuro(), 'currency' => 'gbp', 'pending_invoice_items_behavior' => 'exclude'])->id;

        return stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice] + itemPriced(priceInTwoCurrencies()));
    }, 'gbp', 1000],
    'itself, before an update' => [function () {
        $id = stripe()->invoiceItems->create(['customer' => customer(), 'currency' => 'eur'] + itemPriced(priceInTwoCurrencies()))->id;

        return stripe()->invoiceItems->update($id, itemPriced(priceInTwoCurrencies(['currency_options' => ['eur' => ['unit_amount' => 1300]]])));
    }, 'eur', 1300],
    'itself before its customer' => [function () {
        $id = stripe()->invoiceItems->create(['customer' => customerInEuro(), 'currency' => 'gbp'] + itemPriced(priceInTwoCurrencies()))->id;

        return stripe()->invoiceItems->update($id, itemPriced(priceInTwoCurrencies(['unit_amount' => 1100])));
    }, 'gbp', 1100],
]);

it('refuses an invoice item whose price lacks the currency or is archived', function (Closure $call, ?string $param): void {
    expect($error = thrownBy($call))->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeParam())->toBe($param);
})->with([
    'the currency of the request' => [fn () => stripe()->invoiceItems->create(['customer' => customer(), 'currency' => 'jpy'] + itemPriced(priceInTwoCurrencies())), 'price'],
    'the currency of its invoice' => [fn () => stripe()->invoiceItems->create(['customer' => $customer = customer(), 'invoice' => stripe()->invoices->create(['customer' => $customer, 'currency' => 'jpy'])->id] + itemPriced(priceInTwoCurrencies())), 'price'],
    'its own currency' => [fn () => stripe()->invoiceItems->update(stripe()->invoiceItems->create(['customer' => customer(), 'amount' => 500, 'currency' => 'jpy'])->id, itemPriced(priceInTwoCurrencies())), 'price'],
    'another currency than its invoice' => [fn () => stripe()->invoiceItems->create(['customer' => $customer = customer(), 'currency' => 'gbp', 'invoice' => stripe()->invoices->create(['customer' => $customer, 'currency' => 'eur'])->id] + itemPriced(priceInTwoCurrencies())), null],
    'archived, in another currency' => [function () {
        $id = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'currency_options' => ['eur' => ['unit_amount' => 1200]], 'product' => stripe()->products->create(['name' => 'Mug'])->id])->id;
        stripe()->prices->update($id, ['active' => false]);
        stripe()->invoiceItems->create(['customer' => customer(), 'currency' => 'eur'] + itemPriced($id));
    }, 'price'],
]);

it('sells a subscription in Checkout in the currency of the customer', function (): void {
    $price = priceInTwoCurrencies(['recurring' => ['interval' => 'month']]);
    $session = session(['mode' => 'subscription', 'customer' => customerInEuro()] + oneOf($price));
    $this->fake->checkout($session->id)->completes();

    expect($session->currency)->toBe('eur')
        ->and($this->fake)->toHaveCaptured(1200, 'eur')
        ->and(session(['customer' => customerInEuro()] + oneOf(priceInTwoCurrencies()))->currency)->toBe('gbp')
        ->and(session(['mode' => 'subscription', 'customer' => customer()] + oneOf($price))->currency)->toBe('gbp');
});

it('refuses a subscription in Checkout in another currency than that of the customer', function (Closure $extra): void {
    $error = thrownBy(fn () => session(['mode' => 'subscription', 'customer' => customerInEuro()] + $extra()));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getMessage())->toContain('eur')
        ->and($error->getStripeParam())->toBeNull();
})->with([
    'a price without it' => [fn () => forPlan()],
    'one price of two without it' => [fn () => ['line_items' => [...oneOf(priceInTwoCurrencies(['recurring' => ['interval' => 'month']]))['line_items'], ...forPlan()['line_items']]]],
    'a price without it, and its currency' => [fn () => forPlan() + ['currency' => 'eur']],
    'another currency' => [fn () => oneOf(priceInTwoCurrencies(['recurring' => ['interval' => 'month']])) + ['currency' => 'gbp']],
]);

it('accepts a currency that a price has already, with the same amount', function (array $price, array $same): void {
    $id = stripe()->prices->create($price + ['currency' => 'gbp', 'product_data' => ['name' => 'Mug'], 'currency_options' => ['eur' => $same]])->id;
    $change = fn (array $extra = []): string => stripe()->prices->update($id, ['currency_options' => ['eur' => $extra + $same], 'expand' => ['currency_options']])->currency_options->eur->tax_behavior;

    expect($change())->toBe('unspecified')
        ->and($change(['tax_behavior' => 'exclusive']))->toBe('exclusive')
        ->and($change(['tax_behavior' => 'exclusive']))->toBe('exclusive')
        ->and(thrownBy(fn () => $change(['tax_behavior' => 'inclusive']))->getStripeParam())->toBe('currency_options[eur].tax_behavior')
        ->and($change())->toBe('unspecified');
})->with([
    'unit_amount' => [['unit_amount' => 1000], ['unit_amount' => 1200]],
    'unit_amount_decimal' => [['unit_amount' => 1000], ['unit_amount_decimal' => '1200']],
    'tiers' => [
        ['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'recurring' => ['interval' => 'month'], 'tiers' => [['up_to' => 5, 'unit_amount' => 100], ['up_to' => 'inf', 'unit_amount' => 50]]],
        ['tiers' => [['up_to' => 5, 'unit_amount' => 120], ['up_to' => 'inf', 'unit_amount' => 50]]],
    ],
    'custom_unit_amount' => [['custom_unit_amount' => ['enabled' => true]], ['custom_unit_amount' => ['enabled' => true, 'preset' => 1200]]],
]);

it('names what cannot change in a currency that a price has already', function (array $option, string $param): void {
    $id = priceInTwoCurrencies(['recurring' => ['interval' => 'month']]);

    expect(thrownBy(fn () => stripe()->prices->update($id, ['currency_options' => ['usd' => ['unit_amount' => 5], 'eur' => $option]]))->getStripeParam())->toBe($param)
        ->and(array_keys(stripe()->prices->retrieve($id, ['expand' => ['currency_options']])->currency_options->toArray()))->toBe(['eur', 'gbp']);
})->with([
    'unit_amount' => [['unit_amount' => 1300, 'tax_behavior' => 'exclusive'], 'currency_options[eur].unit_amount'],
    'unit_amount_decimal' => [['unit_amount_decimal' => '1200.5'], 'currency_options[eur].unit_amount_decimal'],
    'no amount' => [['tax_behavior' => 'exclusive'], 'currency_options[eur][unit_amount]'],
]);

it('leaves an amount that the customer has not chosen yet out of the smallest charge', function (): void {
    $post = ['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 10, 'currency' => 'gbp']]];
    $session = session(oneOf(chosenPrice([])) + ['shipping_options' => [$post]]);

    expect($session->amount_total)->toBe(10);

    $this->fake->checkout($session->id)->choosesAmount(500);
    $this->fake->checkout($session->id)->completes();

    expect($this->fake)->toHaveCaptured(510, 'gbp');
});

it('previews no subscription in a currency of its own', function (): void {
    $id = subscribe()->id;
    $error = thrownBy(fn () => Version::isBefore('2025-03-31.basil')
        ? stripe()->invoices->upcoming(['subscription' => $id, 'currency' => 'gbp'])
        : stripe()->invoices->createPreview(['subscription' => $id, 'currency' => 'gbp']));

    expect($error)->toBeInstanceOf(InvalidRequestException::class)->and($error->getStripeParam())->toBe('currency');
});

it('adds no price to a first invoice whose amount the customer chooses', function (): void {
    expect(fn () => subscribe(extra: ['add_invoice_items' => [['price' => chosenPrice()]]]))->toThrow(UnsupportedRequest::class, 'whose amount the customer chooses');
    StripeFake::finish();
});

it('refuses other currencies of a promotion code without a minimum amount', function (): void {
    expect(fn () => promotionCodeIn(['currency_options' => ['eur' => ['minimum_amount' => 2500]]]))->toThrow(UnsupportedRequest::class, 'restrictions[currency_options] without a minimum_amount');
    StripeFake::finish();
});

/** @param  array<string, mixed>  $restrictions */
function promotionCodeIn(array $restrictions): string
{
    $coupon = stripe()->coupons->create(['percent_off' => 25])->id;

    return stripe()->promotionCodes->create(['restrictions' => $restrictions] + (Version::isBefore('2025-09-30.clover') ? ['coupon' => $coupon] : ['promotion' => ['type' => 'coupon', 'coupon' => $coupon]]))->id;
}

it('adds a currency to a promotion code', function (): void {
    $id = promotionCodeIn(['minimum_amount' => 2100, 'minimum_amount_currency' => 'gbp', 'currency_options' => ['eur' => ['minimum_amount' => 2500]]]);
    $change = fn (string $currency, int $amount) => stripe()->promotionCodes->update($id, ['restrictions' => ['currency_options' => [$currency => ['minimum_amount' => $amount]]], 'expand' => ['restrictions.currency_options']]);

    expect(array_map(fn (array $option): int => $option['minimum_amount'], $change('usd', 2700)->restrictions->currency_options->toArray()))->toBe(['eur' => 2500, 'gbp' => 2100, 'usd' => 2700])
        ->and(thrownBy(fn () => $change('eur', 2600))->getStripeParam())->toBe('restrictions[currency_options][eur]')
        ->and(thrownBy(fn () => $change('gbp', 2100))->getStripeParam())->toBe('restrictions[currency_options][gbp]');
});

it('lets the customer choose what to pay', function (): void {
    $id = session(oneOf(chosenPrice()))->id;

    expect(stripe()->checkout->sessions->retrieve($id)->amount_total)->toBe(1000);

    $this->fake->checkout($id)->choosesAmount(2500);

    expect(stripe()->checkout->sessions->retrieve($id)->amount_total)->toBe(2500);

    $this->fake->checkout($id)->completes();

    expect($this->fake)->toHaveCaptured(2500, 'gbp');
});

it('takes the preset amount when the customer chooses no other', function (): void {
    $this->fake->checkout(session(oneOf(chosenPrice()))->id)->completes();

    expect($this->fake)->toHaveCaptured(1000, 'gbp');
});

it('lets the customer choose an amount on the page of a payment link', function (): void {
    $page = $this->fake->openPaymentLink(stripe()->paymentLinks->create(oneOf(chosenPrice()))->id);
    $page->choosesAmount(700);
    $page->declines();
    $page->choosesAmount(800);
    $page->completes();

    expect($this->fake)->toHaveCaptured(800, 'gbp');
});

it('says what a customer cannot choose', function (Closure $do, string $why): void {
    expect(fn () => $do($this->fake))->toThrow(StripeFakeException::class, $why);
})->with([
    'too little' => [fn (StripeFake $fake) => $fake->checkout(session(oneOf(chosenPrice()))->id)->choosesAmount(499), 'the price takes 500 to 5000'],
    'too much' => [fn (StripeFake $fake) => $fake->checkout(session(oneOf(chosenPrice()))->id)->choosesAmount(5001), 'the price takes 500 to 5000'],
    'less than Stripe charges' => [fn (StripeFake $fake) => $fake->checkout(session(oneOf(chosenPrice([])))->id)->choosesAmount(29), 'cannot choose to pay 29'],
    'a set price' => [fn (StripeFake $fake) => $fake->checkout(session()->id)->choosesAmount(2500), 'takes a price with custom_unit_amount'],
    'nothing' => [fn (StripeFake $fake) => $fake->checkout(session(oneOf(chosenPrice([])))->id)->completes(), 'Call choosesAmount() first'],
]);

it('refuses a chosen amount where Stripe does', function (Closure $call, ?string $param): void {
    expect(thrownBy($call))->toBeInstanceOf(InvalidRequestException::class)
        ->and(thrownBy($call)->getStripeParam())->toBe($param);
})->with([
    'two of them' => [fn () => session(oneOf(chosenPrice(), 2)), 'line_items[0].quantity'],
    'beside something else' => [fn () => session(['line_items' => [...oneOf(chosenPrice())['line_items'], ...oneOf(priceInTwoCurrencies())['line_items']]]), 'line_items'],
    'with promotion codes' => [fn () => session(oneOf(chosenPrice()) + ['allow_promotion_codes' => true]), 'allow_promotion_codes'],
    'with a discount' => [fn () => session(oneOf(chosenPrice()) + ['discounts' => [['coupon' => stripe()->coupons->create(['percent_off' => 5])->id]]]), 'discounts'],
    'on an invoice' => [fn () => stripe()->invoiceItems->create(['customer' => customer()] + (Version::isBefore('2025-03-31.basil') ? ['price' => chosenPrice()] : ['pricing' => ['price' => chosenPrice()]])), null],
    'every month' => [fn () => stripe()->prices->create(['currency' => 'gbp', 'custom_unit_amount' => ['enabled' => true], 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Gift']]), 'custom_unit_amount'],
    'a preset below the minimum' => [fn () => chosenPrice(['minimum' => 500, 'preset' => 100]), 'custom_unit_amount'],
]);
