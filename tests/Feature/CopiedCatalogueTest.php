<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Server\CatalogueCopy;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

/* tests/Fixtures/stripe-catalogue.json is what copy-catalogue got from Stripe test mode on 2026-12-31, with shorter IDs. */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function copiedCatalogue(): string
{
    return dirname(__DIR__).'/Fixtures/stripe-catalogue.json';
}

/** @return array<string, list<array<string, mixed>>> */
function copied(): array
{
    return json_decode((string) file_get_contents(copiedCatalogue()), true);
}

/** @return array<string, list<array<string, mixed>>> The catalogue after a change to one of its objects. Null takes a field away. */
function copiedWith(string $kind, int $number, array $change): array
{
    $catalogue = copied();
    $catalogue[$kind][$number] = array_filter($change + $catalogue[$kind][$number], fn (mixed $value): bool => $value !== null);

    return $catalogue;
}

it('answers with the products, prices and meters as Stripe does', function () {
    $this->fake->hasCatalogue(copiedCatalogue());
    // The fake leaves these out of every product and price.
    $known = fn (array $object): array => array_diff_key(['recurring' => isset($object['recurring']) ? array_diff_key($object['recurring'], ['trial_period_days' => 1]) : null] + $object, ['attributes' => 1] + ($object['object'] === 'product' ? ['type' => 1, 'recurring' => 1] : []));
    $newest = ['stripe_version' => '2026-12-16.endive'];

    foreach (copied()['products'] as $product) {
        expect(stripe()->products->retrieve($product['id'], null, $newest)->toArray())->toEqual($known($product));
    }
    foreach (copied()['prices'] as $price) {
        expect(stripe()->prices->retrieve($price['id'], ['expand' => ['currency_options.eur.tiers', 'tiers']], $newest)->toArray())->toEqual($known($price));
    }
    expect(stripe()->billing->meters->retrieve('mtr_test_Calls', null, $newest)->toArray())->toEqual(copied()['meters'][0])
        ->and(array_column(stripe()->prices->all()->data, 'id'))->toBe(['price_Packs', 'price_Tip', 'price_Calls', 'price_Pro']);
})->skip(fn (): bool => Version::isBefore('2026-12-16'), 'Stripe showed them in this version.');

it('sells a subscription with the real price ID, without any events before', function () {
    $this->fake->hasCatalogue(copiedCatalogue());
    expect($this->fake->events())->toBe([]);
    $customer = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);

    stripe()->subscriptions->create(['customer' => $customer->id, 'currency' => 'eur', 'items' => [['price' => 'price_Pro']]]);

    expect($this->fake->captured('eur'))->toBe(1400);
});

it('can still begin on another day', function () {
    $this->fake->hasCatalogue(copiedCatalogue());
    $this->fake->timeStartsAt('2027-01-31 09:00');

    expect(stripe()->products->create(['name' => 'Later'])->created)->toBe(strtotime('2027-01-31 09:00'));
});

it('takes a catalogue that somebody wrote', function () {
    $this->fake->hasCatalogue(['products' => [['id' => 'prod_tea', 'name' => 'Tea']], 'prices' => [['id' => 'price_tea', 'product' => 'prod_tea', 'currency' => 'gbp', 'unit_amount' => 450]]]);

    expect(stripe()->prices->retrieve('price_tea')->unit_amount)->toBe(450)
        ->and(stripe()->prices->retrieve('price_tea')->active)->toBeTrue()
        ->and(stripe()->products->retrieve('prod_tea')->name)->toBe('Tea');
});

it('belongs to one account', function () {
    $this->fake->accountWithKey('sk_test_second')->hasCatalogue(copiedCatalogue());

    expect(thrownBy(fn () => stripe()->prices->retrieve('price_Pro'))->getStripeCode())->toBe('resource_missing');
});

it('says what is wrong, and adds nothing', function (Closure $catalogue, string $problem) {
    expect(fn () => $this->fake->hasCatalogue($catalogue()))->toThrow(StripeFakeException::class, $problem)
        ->and(stripe()->products->all()->data)->toBe([]);
})->with([
    'no file' => [fn () => '/nowhere/stripe-catalogue.json', 'no catalogue to read at /nowhere/stripe-catalogue.json'],
    'no JSON' => [fn () => __FILE__, 'is not JSON'],
    'another list' => [fn () => ['products' => [], 'coupons' => []], "no 'coupons'"],
    'no products' => [fn () => ['prices' => []], 'needs products'],
    'a price without its product' => [fn () => ['products' => []] + copiedWith('prices', 0, []), 'not its product prod_Copied1'],
    'a product without its default price' => [fn () => copiedWith('products', 1, ['default_price' => 'price_gone']), 'not its default_price price_gone'],
    'a price without its meter' => [fn () => ['meters' => []] + copied(), 'not its meter mtr_test_Calls'],
    'a price twice' => [fn () => copiedWith('prices', 1, ['id' => 'price_Pro']), 'price_Pro twice'],
    'tiers that were not expanded' => [fn () => copiedWith('prices', 1, ['tiers' => null]), 'unless a request expands them'],
    'tiers of another currency that were not expanded' => [fn () => copiedWith('prices', 1, ['currency_options' => ['eur' => ['unit_amount' => null]]]), 'price_Calls in eur needs one of'],
    'one amount changed and the other not' => [fn () => copiedWith('prices', 0, ['unit_amount' => 1600]), 'Change both, or remove one'],
    'an interval that does not exist' => [fn () => copiedWith('prices', 0, ['recurring' => ['interval' => 'fortnight']]), 'day, week, month or year'],
]);

it('refuses what the fake has already', function () {
    $this->fake->hasCatalogue(copiedCatalogue());

    expect(fn () => $this->fake->hasCatalogue(copiedCatalogue()))->toThrow(StripeFakeException::class, 'has mtr_test_Calls already');
});

it('copies with the key of a sandbox only', function () {
    expect(fn () => new CatalogueCopy('sk_live_1234567890abcdef'))->toThrow(LiveKeyRefused::class)
        ->and(fn () => new CatalogueCopy('pk_test_one'))->toThrow(StripeFakeException::class, 'no secret key of a sandbox')
        ->and(fn () => new CatalogueCopy("sk_test_one\r\nHost: shop.test"))->toThrow(StripeFakeException::class, 'no secret key of a sandbox');
});
