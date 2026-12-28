<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\Scenarios;
use JonoBuilds\StripeFake\WebhookEvent;
use Stripe\Event;
use Stripe\StripeClient;

/*
 * Compares the fake with Stripe test mode. These are the only tests that use the network.
 *
 * They are not part of the normal suite. Run them with: composer test:contract
 * They read a test key from STRIPE_CONTRACT_TEST_KEY, and create test payments in that account.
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
 * fake has no charges, and so are those without a request, which Stripe sends when it adds details later.
 *
 * @param  iterable<Event>  $events
 * @param  list<string>  $ids
 */
function eventsOf(iterable $events, array $ids): array
{
    $found = [];
    foreach ($events as $event) {
        if (in_array($event->data->object->id, $ids, true) && $event->request->id !== null && ! str_starts_with($event->type, 'charge.')) {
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

it('sends the events that Stripe sends', function (string $name) {
    $scenario = Scenarios::events()[$name];

    $start = time() - 60;
    $ids = $scenario($this->stripe);
    // Events can take a moment, so read them until two readings agree.
    $real = [];
    for ($reading = 0; $reading < 10; $reading++) {
        sleep(2);
        $before = $real;
        $real = eventsOf($this->stripe->events->all(['created' => ['gte' => $start], 'limit' => 100])->data, $ids);
        if ($real !== [] && $real === $before) {
            break;
        }
    }

    $stripe = StripeFake::install();
    $ids = $scenario(new StripeClient('sk_test_fake'));
    $fake = eventsOf(array_map(fn (WebhookEvent $event): Event => Event::constructFrom(json_decode($event->payload, true)), $stripe->events()), $ids);

    expect($fake)->toBe($real, "The events of the fake (actual) differ from those of Stripe (expected) for '{$name}'.");
})->with(fn () => array_keys(Scenarios::events()));

it('asks Stripe', function (string $question) {
    $answer = array_filter(Scenarios::questions()[$question]($this->stripe), fn (mixed $value): bool => $value !== null);

    // Printed as well, because Pest shortens the reason of an incomplete test.
    fwrite(STDERR, "\nQUESTION: {$question}\nSTRIPE: ".json_encode($answer, JSON_THROW_ON_ERROR)."\n");
    $this->markTestIncomplete('The fake does not answer this. Stripe did.');
})->with(fn () => array_keys(Scenarios::questions()));
