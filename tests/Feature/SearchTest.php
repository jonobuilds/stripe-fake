<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Collection;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return list<string> */
function idsIn(Collection $list): array
{
    return array_column($list->toArray()['data'], 'id');
}

// https://docs.stripe.com/api/pagination
it('lists objects, newest first', function (Closure $make, Closure $list) {
    [$first, $second, $third] = [$make(), $make(), $make()];

    expect(idsIn($list([])))->toBe([$third, $second, $first])
        ->and(idsIn($page = $list(['limit' => 2])))->toBe([$third, $second])
        ->and($page->has_more)->toBeTrue()
        ->and(idsIn($list(['starting_after' => $second])))->toBe([$first])
        ->and(idsIn($list(['ending_before' => $second])))->toBe([$third])
        ->and(idsIn($list(['created' => ['gt' => time() + 60]])))->toBe([])
        ->and(thrownBy(fn () => $list(['starting_after' => 'nope']))->getStripeCode())->toBe('resource_missing');
})->with([
    'customers' => [fn () => customer(), fn (array $with) => stripe()->customers->all($with)],
    'payments' => [fn () => paid(), fn (array $with) => stripe()->paymentIntents->all($with)],
    'setups' => [fn () => stripe()->setupIntents->create()->id, fn (array $with) => stripe()->setupIntents->all($with)],
    'refunds' => [fn () => stripe()->refunds->create(['payment_intent' => paid()])->id, fn (array $with) => stripe()->refunds->all($with)],
]);

it('filters lists', function () {
    $customer = customer();
    $payment = stripe()->paymentIntents->create(['amount' => 100, 'currency' => 'gbp', 'customer' => $customer])->id;
    $refund = stripe()->refunds->create(['payment_intent' => $refunded = paid()])->id;
    stripe()->customers->create(['email' => 'kit@shop.test']);

    expect(idsIn(stripe()->paymentIntents->all(['customer' => $customer])))->toBe([$payment])
        ->and(idsIn(stripe()->refunds->all(['payment_intent' => $refunded])))->toBe([$refund])
        ->and(idsIn(stripe()->refunds->all(['payment_intent' => $payment])))->toBe([])
        ->and(idsIn(stripe()->customers->all(['email' => 'sam@shop.test'])))->toBe([$customer]);
});

it('leaves deleted customers out', function () {
    stripe()->customers->delete(customer());

    expect(stripe()->customers->all()->data)->toBe([]);
});

// https://docs.stripe.com/search#search-query-language
it('searches', function (string $query, array $found) {
    foreach (['Sam Smith' => 'sam@shop.test', 'Kit Jones' => 'kit@home.test'] as $name => $email) {
        stripe()->customers->create(['name' => $name, 'email' => $email, 'metadata' => ['plan' => $name === 'Sam Smith' ? 'gold' : 'tin']]);
    }

    expect(array_column(stripe()->customers->search(['query' => $query])->toArray()['data'], 'name'))->toEqualCanonicalizing($found);
})->with([
    'a word' => ["name:'smith'", ['Sam Smith']],
    'part of a word' => ["name~'mit'", ['Sam Smith']],
    'part of a word that must be whole' => ["name:'mit'", []],
    'metadata' => ["metadata['plan']:'gold'", ['Sam Smith']],
    'not' => ["-metadata['plan']:'gold'", ['Kit Jones']],
    'either' => ["name:'smith' OR name:'jones'", ['Sam Smith', 'Kit Jones']],
    'both' => ["name:'smith' AND email:'kit@home.test'", []],
    'part of two characters' => ["name~'sm'", []],
    'without a word between them' => ["name:'smith' email:'sam@shop.test'", ['Sam Smith']],
    'without metadata' => ["metadata['size']:NULL", ['Sam Smith', 'Kit Jones']],
    'a number without quotes' => ["metadata['plan']:5", []],
    'by date' => ['created>1000000000', ['Sam Smith', 'Kit Jones']],
]);

it('refuses a search that Stripe refuses', function (string $query) {
    expect(thrownBy(fn () => stripe()->customers->search(['query' => $query]))->getHttpStatus())->toBe(400);
})->with([
    'unknown field' => ["shoe:'x'"],
    'and mixed with or' => ["name:'a' AND name:'b' OR name:'c'"],
    'an open end' => ["name:'a' AND "],
    'a word without quotes' => ['name:sam'],
    'no value' => ['name'],
]);

it('gives the results of a search in pages', function () {
    foreach (range(1, 3) as $number) {
        stripe()->products->create(['name' => "Mug {$number}"]);
    }
    $first = stripe()->products->search(['query' => "name:'mug'", 'limit' => 2]);
    $rest = stripe()->products->search(['query' => "name:'mug'", 'limit' => 2, 'page' => $first->next_page]);

    expect([count($first->data), $first->has_more, count($rest->data), $rest->has_more])->toBe([2, true, 1, false]);
});
