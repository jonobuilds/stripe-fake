<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Specification;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Util\ApiVersion as StripeVersion;

/*
 * A request can say only a part of a setting. Stripe fills in the rest, or keeps what it was.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  array<string, mixed>|null  $recurring */
function priceForParts(?array $recurring = null): string
{
    return stripe()->prices->create(['currency' => 'usd', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']] + ($recurring === null ? [] : ['recurring' => $recurring]))->id;
}

/** Any value that the specification allows. */
function valueForPart(mixed $type, string $name): mixed
{
    if (is_array($type)) {
        if (isset($type['*'])) {
            return [$name === 'currency_options' ? 'eur' : 0 => valueForPart($type['*'], $name)];
        }
        $needed = $type['!'] ?? [];
        $parts = array_diff_key($type, ['!' => 1, '?' => 1]);
        $some = $needed === [] ? array_slice($parts, 0, 1) : array_intersect_key($parts, array_flip($needed));

        return array_combine(array_keys($some), array_map(valueForPart(...), $some, array_map(strval(...), array_keys($some))));
    }

    return match ($type[0]) {
        'b' => true,
        'd', 'i' => 2,
        'e' => explode('|', explode(':', $type, 2)[1])[0],
        'm', 'x' => ['a' => 'b'],
        default => match (true) {
            str_contains($name, 'color') => '#112233',
            str_contains($name, 'url') => 'https://example.com',
            $name === 'country' => 'US',
            $name === 'currency' => 'usd',
            default => 'test',
        },
    };
}

/**
 * Every object in a parameter, each time with one of its parts besides those that it needs.
 *
 * @return iterable<string, mixed>
 */
function partlyFilled(mixed $type, string $name): iterable
{
    if (! is_array($type)) {
        return;
    }
    if (isset($type['*'])) {
        foreach (partlyFilled($type['*'], $name) as $part => $value) {
            yield $part => [$name === 'currency_options' ? 'eur' : 0 => $value];
        }

        return;
    }
    $needed = isset($type['!']) ? valueForPart($type, $name) : [];
    if ($needed !== []) {
        yield $name => $needed;
    }
    foreach (array_diff_key($type, ['!' => 1, '?' => 1]) as $inner => $of) {
        $inner = (string) $inner;
        if (is_array($of)) {
            foreach (partlyFilled($of, $inner) as $part => $value) {
                yield "{$name}.{$part}" => [$inner => $value] + $needed;
            }
        } else {
            yield "{$name}.{$inner}" => [$inner => valueForPart($of, $inner)] + $needed;
        }
    }
}

it('answers a request that fills in a part of a setting', function (string $endpoint, Closure $make) {
    [$path, $given] = $make();
    $sent = 0;
    foreach (Specification::parameters("POST {$endpoint}", ApiVersion::from(StripeVersion::CURRENT)) ?? [] as $name => $type) {
        foreach (in_array($name, ['>', '!', '?'], true) ? [] : partlyFilled($type, $name) as $value) {
            try {
                stripe()->request('post', $path, [$name => $value] + $given, []);
            } catch (ApiErrorException|StripeFakeException) { // A refusal is an answer. Anything else would be a mistake of the fake.
            }
            $sent++;
        }
    }

    StripeFake::finish(); // It also holds what the fake does not support, which is no mistake here.
    expect($sent)->toBeGreaterThan(0);
})->with([
    'account' => ['/v1/accounts/{id}', fn () => ['/v1/accounts/'.stripe()->accounts->create(['type' => 'custom', 'country' => 'US', 'capabilities' => ['transfers' => ['requested' => true]]])->id, []]],
    'checkout session' => ['/v1/checkout/sessions', fn () => ['/v1/checkout/sessions', ['mode' => 'payment', 'line_items' => [['price' => priceForParts(), 'quantity' => 1]], 'success_url' => 'https://example.com']]],
    'coupon' => ['/v1/coupons', fn () => ['/v1/coupons', ['amount_off' => 5, 'currency' => 'usd']]],
    'customer portal' => ['/v1/billing_portal/configurations', fn () => ['/v1/billing_portal/configurations', ['features' => ['invoice_history' => ['enabled' => true]]]]],
    'payment link' => ['/v1/payment_links', fn () => ['/v1/payment_links', ['line_items' => [['price' => priceForParts(), 'quantity' => 1]]]]],
    'payment link for a plan' => ['/v1/payment_links', fn () => ['/v1/payment_links', ['line_items' => [['price' => priceForParts(['interval' => 'month']), 'quantity' => 1]]]]],
    'payment link that changes' => ['/v1/payment_links/{id}', fn () => ['/v1/payment_links/'.stripe()->paymentLinks->create(['line_items' => [['price' => priceForParts(['interval' => 'month']), 'quantity' => 1]]])->id, []]],
    'quote' => ['/v1/quotes', fn () => ['/v1/quotes', ['customer' => stripe()->customers->create()->id, 'line_items' => [['price' => priceForParts(['interval' => 'month']), 'quantity' => 1]]]]],
    'schedule' => ['/v1/subscription_schedules', fn () => ['/v1/subscription_schedules', ['customer' => stripe()->customers->create()->id, 'start_date' => time() + 86400, 'phases' => [['items' => [['price' => priceForParts(['interval' => 'month'])]]]]]]],
    'schedule that changes' => ['/v1/subscription_schedules/{id}', fn () => ['/v1/subscription_schedules/'.stripe()->subscriptionSchedules->create(['customer' => stripe()->customers->create()->id, 'start_date' => time() + 86400, 'phases' => [['items' => [['price' => priceForParts(['interval' => 'month'])]]]]])->id, []]],
    'shipping rate' => ['/v1/shipping_rates', fn () => ['/v1/shipping_rates', ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 500, 'currency' => 'usd']]]],
    'terminal configuration' => ['/v1/terminal/configurations', fn () => ['/v1/terminal/configurations', ['name' => 'Shop']]],
]);

it('takes the balance settings only with a whole start of the day', function () {
    $change = fn (array|string $start) => stripe()->balanceSettings->update(['payments' => ['settlement_timing' => ['start_of_day' => $start]]])->payments->settlement_timing->start_of_day->toArray();

    expect(fn () => $change(['hour' => 3]))->toThrow(InvalidRequestException::class, 'needs a timezone')
        ->and(fn () => $change(['hour' => 3, 'minutes' => 15, 'timezone' => 'Asia/Tokyo']))->toThrow(InvalidRequestException::class, '0 or 30')
        ->and($change(['hour' => 5, 'minutes' => 0, 'timezone' => 'Asia/Tokyo']))->toBe(['hour' => 5, 'minutes' => 0, 'timezone' => 'Asia/Tokyo'])
        ->and($change(''))->toBe(['hour' => 0, 'minutes' => 0, 'timezone' => 'Etc/UTC']);
})->skip(fn () => Version::isBefore('2026-06-24.dahlia'), 'This API version has no start_of_day.');

it('refuses a currency in currency_options that is a number', function () {
    expect(fn () => stripe()->coupons->create(['amount_off' => 5, 'currency' => 'usd', 'currency_options' => [['amount_off' => 4]]]))->toThrow(InvalidRequestException::class);
});

it('switches a payment link off after its last payment', function () {
    $link = stripe()->paymentLinks->create(['line_items' => [['price' => priceForParts(), 'quantity' => 1]], 'restrictions' => ['completed_sessions' => ['limit' => 2]]]);
    expect($link->restrictions->completed_sessions->count)->toBe(0);

    $this->fake->openPaymentLink($link->id)->completes();
    expect(stripe()->paymentLinks->retrieve($link->id))->active->toBeTrue()->restrictions->completed_sessions->count->toBe(1);

    $this->fake->openPaymentLink($link->id)->completes();
    expect(stripe()->paymentLinks->retrieve($link->id))->active->toBeFalse()->restrictions->completed_sessions->count->toBe(2)
        ->and($this->fake->lastEvent('payment_link.updated')->decoded()->data->previous_attributes)->toEqual((object) ['active' => true])
        ->and(fn () => $this->fake->openPaymentLink($link->id))->toThrow(StripeFakeException::class, 'not active');
})->skip(fn () => Version::isBefore('2023-10-16'), 'This API version has no restrictions.');

it('asks for the name that a payment link asks for', function () {
    $link = stripe()->paymentLinks->create(['line_items' => [['price' => priceForParts(), 'quantity' => 1]], 'name_collection' => ['business' => ['enabled' => true]]]);
    $session = $this->fake->openPaymentLink($link->id);

    expect(stripe()->checkout->sessions->retrieve($session->id)->name_collection->toArray())->toBe(['business' => ['enabled' => true, 'optional' => false]]);
})->skip(fn () => Version::isBefore('2025-10-29.clover'), 'This API version has no name_collection.');

it('says that an event was not sent, when it is one that the fake builds', function () {
    $built = '';
    foreach (glob(dirname(__DIR__, 2).'/src/*.php') ?: [] as $file) {
        $built .= in_array(basename($file), ['Events.php', 'ThinChanges.php', 'event-types.php'], true) || preg_match('/^(object|record|endpoint|sigma)-/', basename($file)) === 1 ? '' : file_get_contents($file);
    }
    $types = array_filter((new ReflectionClass(Event::class))->getConstants(), fn (mixed $type): bool => is_string($type) && str_contains($type, '.') && str_contains($built, "'{$type}'"));
    expect($types)->not->toBeEmpty();

    foreach ($types as $type) {
        expect(fn () => $this->fake->lastEvent($type))->toThrow(StripeFakeException::class, "Stripe has sent no {$type} event");
    }
});
