<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\SandboxStories;
use JonoBuilds\StripeFake\Tests\Contract\Story;
use Stripe\StripeClient;

/*
 * Compares the fake with a sandbox of an account in the United States. These stories change its settings, so nothing else should use it.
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

it('tells the same story as a sandbox', function (string $name) {
    $key = (string) getenv('STRIPE_SANDBOX_TEST_KEY');
    if ($key === '') {
        $this->markTestSkipped('Set STRIPE_SANDBOX_TEST_KEY to the test key of a Stripe sandbox in the United States to run these stories.');
    }
    if (preg_match('/^(sk|rk)_test_[A-Za-z0-9]+$/', $key) !== 1) {
        throw new RuntimeException('STRIPE_SANDBOX_TEST_KEY must be a test key, starting with sk_test_ or rk_test_. Nothing was sent to Stripe.');
    }
    $real = Story::of($name, new StripeClient($key), null);
    $fake = Story::of($name, new StripeClient('sk_test_fake'), StripeFake::install());

    expect(sortedByName($fake))->toBe(sortedByName($real), "The fake (actual) differs from Stripe (expected) for '{$name}'.");
})->with(fn () => array_keys(SandboxStories::all()));
