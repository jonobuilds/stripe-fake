<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\AutomaticTaxStories;
use JonoBuilds\StripeFake\Tests\Contract\CountryStories;
use JonoBuilds\StripeFake\Tests\Contract\RenewalScenarios;
use JonoBuilds\StripeFake\Tests\Contract\SandboxStories;
use JonoBuilds\StripeFake\Tests\Contract\Scenarios;
use JonoBuilds\StripeFake\Tests\Contract\Story;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\Event;
use Stripe\StripeClient;

/*
 * Compares the fake with Stripe test mode. These are the only tests that use the network.
 *
 * They are not part of the normal suite. Run them with: composer test:contract
 * They read a test key from STRIPE_CONTRACT_TEST_KEY, and create test payments, customers and products in that account.
 */

/** JSON objects have no order, so the comparison must not depend on it. */
function inKeyOrder(array $value): array
{
    if (! array_is_list($value)) {
        ksort($value);
    }

    return array_map(fn (mixed $item): mixed => is_array($item) ? inKeyOrder($item) : $item, $value);
}

/**
 * What a list of events says about some objects, whatever the order. Events of a charge are left out, because the
 * fake does not send them, and so are those without a request, which Stripe sends when it adds details later. A subscription
 * whose card was saved or detached also changes later, but that counts.
 *
 * @param  iterable<Event>  $events
 * @param  list<string>  $ids
 */
function eventsOf(iterable $events, array $ids): array
{
    $found = [];
    foreach ($events as $event) {
        if (in_array($event->data->object->id, $ids, true) && ($event->request->id !== null || str_starts_with($event->type, 'customer.subscription.')) && ! str_starts_with($event->type, 'charge.')) {
            $found[] = Scenarios::event($event);
        }
    }
    sort($found);

    return $found;
}

beforeEach(function () {
    $key = (string) getenv('STRIPE_CONTRACT_TEST_KEY');
    if ($key === '') {
        $this->markTestSkipped('Set STRIPE_CONTRACT_TEST_KEY to a Stripe test key to run the contract tests.');
    }
    if (preg_match('/^(sk|rk)_test_[A-Za-z0-9]+$/', $key) !== 1) {
        throw new RuntimeException('STRIPE_CONTRACT_TEST_KEY must be a test key, starting with sk_test_ or rk_test_. Nothing was sent to Stripe.');
    }
    $this->stripe = new StripeClient($key);
});

it('behaves like Stripe', function (string $name) {
    $scenario = Scenarios::all()[$name];

    $real = $scenario($this->stripe);
    StripeFake::install();
    $fake = $scenario(new StripeClient('sk_test_fake'));

    expect(inKeyOrder($fake))->toBe(inKeyOrder($real), "The fake (actual) differs from Stripe (expected) for '{$name}'.");
})->with(fn () => array_keys(Scenarios::all()));

it('passes time like Stripe', function (string $name) {
    $scenario = RenewalScenarios::all()[$name];

    $real = $scenario($this->stripe, null);
    $stripe = StripeFake::install();
    $fake = $scenario(new StripeClient('sk_test_fake'), $stripe);

    expect(inKeyOrder($fake))->toBe(inKeyOrder($real), "The fake (actual) differs from Stripe (expected) for '{$name}'.");
})->with(fn () => array_keys(RenewalScenarios::all()));

it('tells the same story as Stripe', function (string $name) {
    if (isset(AutomaticTaxStories::all()[$name]) && ! AutomaticTaxStories::canBeTold($this->stripe)) {
        $this->markTestSkipped('This needs an account with Stripe Tax and a registration in the United Kingdom only.');
    }
    $real = Story::of($name, $this->stripe, null);
    $stripe = StripeFake::install();
    $fake = Story::of($name, new StripeClient('sk_test_fake'), $stripe);

    expect(inKeyOrder($fake))->toBe(inKeyOrder($real), "The fake (actual) differs from Stripe (expected) for '{$name}'.");
})->with(fn () => array_keys(array_diff_key(Story::all(), SandboxStories::all(), CountryStories::all())));

it('sends the events that Stripe sends', function (string $name) {
    $scenario = Scenarios::events()[$name];

    $start = time() - 60;
    $ids = $scenario($this->stripe);
    // Events can take a moment, so read them until two readings agree.
    $real = [];
    try {
        for ($reading = 0; $reading < 10; $reading++) {
            sleep(2);
            $before = $real;
            $real = eventsOf($this->stripe->events->all(['created' => ['gte' => $start], 'limit' => 100])->autoPagingIterator(), $ids);
            if ($real !== [] && $real === $before) {
                break;
            }
        }
    } finally {
        // A subscription would go on being billed. Deleting its customer ends it, and is not part of the comparison.
        foreach (array_filter($ids, fn (string $id): bool => str_starts_with($id, 'cus_')) as $customer) {
            Scenarios::observe(fn () => [$this->stripe->customers->delete($customer)]);
        }
    }

    $stripe = StripeFake::install();
    $ids = $scenario(new StripeClient('sk_test_fake'));
    $fake = eventsOf(array_map(fn (WebhookEvent $event): Event => Event::constructFrom(json_decode($event->payload, true)), $stripe->events()), $ids);

    expect($fake)->toBe($real, "The events of the fake (actual) differ from those of Stripe (expected) for '{$name}'.");
})->with(fn () => array_keys(Scenarios::events()));
