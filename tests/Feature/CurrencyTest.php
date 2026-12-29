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
