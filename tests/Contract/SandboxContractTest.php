<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\CountryStories;
use JonoBuilds\StripeFake\Tests\Contract\SandboxStories;
use JonoBuilds\StripeFake\Tests\Contract\Story;
use Stripe\StripeClient;

/*
 * Compares the fake with sandboxes of accounts in the United States and other countries. The stories of the first change its settings, so
 * nothing else should use it.
 * Run them one at a time, with: composer test:contract
 */

/** JSON objects have no order, so the comparison must not depend on it. */
function sortedByName(array $value): array
{
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(fn (mixed $item): mixed => is_array($item) ? sortedByName($item) : $item, $value);
}

function tellsTheSame(string $name, string $variable, string $country): void
{
    $key = (string) getenv($variable);
    if ($key === '') {
        test()->markTestSkipped("Set {$variable} to the test key of a Stripe sandbox in {$country} to run these stories.");
    }
    if (preg_match('/^(sk|rk)_test_[A-Za-z0-9]+$/', $key) !== 1) {
        throw new RuntimeException("{$variable} must be a test key, starting with sk_test_ or rk_test_. Nothing was sent to Stripe.");
    }
    $real = Story::of($name, new StripeClient($key), null);
    $fake = Story::of($name, new StripeClient('sk_test_fake'), StripeFake::install());

    expect(sortedByName($fake))->toBe(sortedByName($real), "The fake (actual) differs from Stripe (expected) for '{$name}'.");
}

it('tells the same story as a sandbox', function (string $name) {
    tellsTheSame($name, 'STRIPE_SANDBOX_TEST_KEY', 'the United States');
})->with(fn () => array_keys(SandboxStories::all()));

it('tells the same story as a sandbox in another country', function (string $name, string $country) {
    tellsTheSame($name, "STRIPE_SANDBOX_{$country}_TEST_KEY", $country);
})->with(function () {
    foreach (CountryStories::byCountry() as $country => $stories) {
        foreach (array_keys($stories) as $name) {
            yield $name => [$name, $country];
        }
    }
});
