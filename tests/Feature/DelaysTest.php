<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Calendar;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Time;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @return list<string> */
function searched(string $email): array
{
    return array_column(stripe()->customers->search(['query' => "email:'{$email}'"])->data, 'id');
}

// https://docs.stripe.com/search#data-freshness "data is searchable in under 1 minute" How long it takes was not checked in Stripe test mode.
describe('a search that is behind', function () {
    it('finds a new object only later', function () {
        $old = stripe()->customers->create(['email' => 'sam@shop.test'])->id;
        $this->fake->hasDelays();
        $new = stripe()->customers->create(['email' => 'sam@shop.test'])->id;
        $before = searched('sam@shop.test');
        $this->fake->timePasses('30 seconds');
        $meanwhile = searched('sam@shop.test');
        $this->fake->timePasses('30 seconds');

        expect($before)->toBe([$old])
            ->and($meanwhile)->toBe([$old])
            ->and(searched('sam@shop.test'))->toBe([$new, $old]);
    });

    // https://docs.stripe.com/search#data-mismatches "filters using a cached version [...] but returns data based on the latest version"
    it('finds an object by what it was, and shows what it is', function () {
        $id = stripe()->customers->create(['email' => 'sam@shop.test'])->id;
        $this->fake->hasDelays('10 minutes');
        stripe()->customers->update($id, ['email' => 'alex@shop.test']);
        $this->fake->timePasses('5 minutes');
        $found = stripe()->customers->search(['query' => "email:'sam@shop.test'"])->data[0];

        expect($found->email)->toBe('alex@shop.test')->and(searched('alex@shop.test'))->toBe([]);

        $this->fake->timePasses('5 minutes');

        expect(searched('sam@shop.test'))->toBe([])->and(searched('alex@shop.test'))->toBe([$id]);
    });

    it('lets the whole time pass, also when the real clock ticks meanwhile', function () {
        [Time::$frozenAt, Time::$isTicking] = [time(), true];
        $calendar = new Calendar(new Clock);
        $passed = null;
        $calendar->beforeEachStep(function (int $now, int $next) use (&$passed): void {
            $passed = $next - $now;
        });
        $calendar->pass('5 minutes');

        expect($passed)->toBe(300);
    })->after(function () {
        [Time::$frozenAt, Time::$isTicking] = [null, false];
    });

    it('needs a length of time', function () {
        expect(fn () => $this->fake->hasDelays('soon'))->toThrow(StripeFakeException::class, 'not a length of time');
    });
});

// https://docs.stripe.com/billing/subscriptions/usage-based/recording-usage-api "might not immediately reflect recently received meter events"
it('counts usage later', function () {
    onlySince('2024-11-20.acacia');
    $meter = meter();
    [$id] = metered(['meter' => $meter->id]);
    $customer = stripe()->subscriptions->retrieve($id)->customer;
    $this->fake->hasDelays();
    used($customer, 5);
    $counted = fn (): array => array_column(stripe()->billing->meters->allEventSummaries($meter->id, ['customer' => $customer, 'start_time' => time() - 3600, 'end_time' => time() + 3600])->data, 'aggregated_value');
    $ahead = fn (): int => stripe()->invoices->createPreview(['subscription' => $id])->total;
    $before = [$counted(), $ahead()];
    $this->fake->timePasses('1 minute');

    expect($before)->toBe([[], 0])->and([$counted(), $ahead()])->toEqual([[5], 50]);
});

// https://docs.stripe.com/payments/payment-intents/asynchronous-capture
describe('a payment with automatic_async', function () {
    it('gets its balance transaction when time passes', function () {
        $id = stripe()->paymentIntents->create(confirmed('pm_card_visa', ['capture_method' => 'automatic_async']))->latest_charge;
        $before = stripe()->charges->retrieve($id)->balance_transaction;
        $this->fake->timePasses('1 minute');

        expect($before)->toBeNull()
            ->and(stripe()->charges->retrieve($id)->balance_transaction)->toStartWith('txn_');

        $this->fake->timePasses('2 days');

        expect(count(array_filter(eventTypes(), fn (string $type): bool => $type === 'charge.updated')))->toBe(1);
    });

    it('gets its transfer and its fee then too, when Stripe is behind', function () {
        $this->fake->hasDelays();
        $seller = $this->fake->connectAccount()->id;
        $id = stripe()->paymentIntents->create(confirmed('pm_card_visa', ['capture_method' => 'automatic_async', 'application_fee_amount' => 100, 'transfer_data' => ['destination' => $seller]]))->latest_charge;
        $before = stripe()->charges->retrieve($id);
        $this->fake->timePasses('1 minute');
        $after = stripe()->charges->retrieve($id);
        $previous = stripe()->events->all(['type' => 'charge.updated'])->data[0]->data->previous_attributes->toArray();

        expect([$before->balance_transaction, $before->application_fee, $before->transfer])->toBe([null, null, null])
            ->and($after->application_fee)->toStartWith('fee_')
            ->and($after->transfer)->toStartWith('tr_')
            ->and($previous)->toEqual(['balance_transaction' => null, 'application_fee' => null, 'transfer' => null]);
    });
});
