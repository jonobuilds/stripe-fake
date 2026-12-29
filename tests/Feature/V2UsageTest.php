<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Exception\ApiErrorException;
use Stripe\Service\V2\V2ServiceFactory;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Util\Util;

const V2_MOMENT = '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/';

beforeEach(function () {
    if (! class_exists(V2ServiceFactory::class)) {
        $this->markTestSkipped('This stripe-php has no v2 services.');
    }
    $this->fake = StripeFake::install();
});

/** The first releases with v2 services have no class for this answer. */
function usedBelowV2(string $customer, string $value = '5', array $more = [], array $options = []): StripeObject
{
    return stripe()->v2->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => $value], ...$more], $options);
}

function takenBackBelowV2(string $identifier, array $more = []): mixed
{
    return stripe()->v2->billing->meterEventAdjustments->create(['event_name' => 'calls', 'type' => 'cancel', 'cancel' => ['identifier' => $identifier], ...$more]);
}

function countedFor(string $meter, string $customer): float
{
    $minute = intdiv(time(), 60) * 60;
    $found = stripe()->billing->meters->allEventSummaries($meter, ['customer' => $customer, 'start_time' => $minute - 60, 'end_time' => $minute + 120])->data;

    return $found === [] ? 0.0 : (float) $found[0]->aggregated_value;
}

// https://docs.stripe.com/api/v2/billing/meter-events/object Checked in Stripe test mode on 2026-12-29.
describe('meter events below v2', function () {
    it('answers as Stripe does', function () {
        meter();
        $customer = customer();
        $event = usedBelowV2($customer, '5', ['identifier' => 'v2_1', 'timestamp' => gmdate('Y-m-d\TH:i:s', time() - 60).'+00:00']);

        expect($event->object)->toBe('v2.billing.meter_event')
            ->and($event->event_name)->toBe('calls')
            ->and($event->identifier)->toBe('v2_1')
            ->and($event->livemode)->toBeFalse()
            ->and($event->payload->toArray())->toBe(['stripe_customer_id' => $customer, 'value' => '5'])
            ->and($event->created)->toMatch(V2_MOMENT)
            ->and($event->timestamp)->toMatch(V2_MOMENT)
            ->and(strtotime($event->created) - strtotime($event->timestamp))->toBeGreaterThanOrEqual(60)
            ->and(usedBelowV2($customer)->identifier)->toMatch('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/');
    });

    it('reads a time in another time zone', function () {
        meter();
        $time = time() - 7200;
        $event = usedBelowV2(customer(), '5', ['timestamp' => gmdate('Y-m-d\TH:i:s', $time + 3600).'+01:00']);

        expect($event->timestamp)->toBe(gmdate('Y-m-d\TH:i:s.000\Z', $time));
    });

    it('rolls a time over that does not exist, and keeps its fraction', function () {
        meter();
        $customer = customer();
        $day = time() - 3 * DAY;

        expect(usedBelowV2($customer, '5', ['timestamp' => gmdate('Y-m-d', $day).'T25:00:00.750Z'])->timestamp)->toBe(gmdate('Y-m-d', $day + DAY).'T01:00:00.750Z')
            ->and(usedBelowV2($customer, '5', ['timestamp' => gmdate('Y-m-d', $day).'T10:00:60.123456Z'])->timestamp)->toBe(gmdate('Y-m-d', $day).'T10:01:00.123456Z')
            ->and(refusedBelowV2(fn () => usedBelowV2($customer, '5', ['timestamp' => gmdate('Y-m-d', $day)."T10:00:00Z\n"]))[1])->toContain('Invalid timestamp string');
    });

    // stripe-php sends an empty text instead of null before it knew null below /v2.
    it('takes null for what may be left out, and for nothing else', function () {
        meter();
        $customer = customer();

        expect(usedBelowV2($customer, '5', ['identifier' => null, 'timestamp' => null])->identifier)->not->toBeEmpty()
            ->and(refusedBelowV2(fn () => usedBelowV2($customer, '5', ['event_name' => null]))[1])->toContain('event_name: Required request field set to null')
            ->and(refusedBelowV2(fn () => usedBelowV2($customer, '5', ['zzz' => null]))[1])->toContain('zzz: Unknown field.')
            ->and(refusedBelowV2(fn () => usedBelowV2($customer, '5', ['payload' => ['stripe_customer_id' => $customer, 'value' => '5', 'x' => null]]))[1])->toContain('payload.x: Expected a string value.');
    })->skip(fn (): bool => (new ReflectionMethod(Util::class, 'objectsToIds'))->getNumberOfParameters() === 1, 'This stripe-php does not send null.');

    it('keeps the identifiers of each account apart', function () {
        $account = $this->fake->connectAccount()->id;
        $there = ['stripe_account' => $account];
        meter();
        stripe()->billing->meters->create(['display_name' => 'Calls', 'event_name' => 'calls', 'default_aggregation' => ['formula' => 'sum']], $there);
        $customer = stripe()->customers->create([], $there)->id;
        usedBelowV2(customer(), '5', ['identifier' => 'same']);

        expect(usedBelowV2($customer, '5', ['identifier' => 'same'], $there)->identifier)->toBe('same');

        $token = stripe()->v2->billing->meterEventSession->create([], $there)->authentication_token;
        (new StripeClient($token))->v2->billing->meterEventStream->create(['events' => [['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => '5']]]]);
    });

    it('bills what was reported, together with what came below v1', function () {
        [$id] = metered(['meter' => meter()->id]);
        $customer = stripe()->subscriptions->retrieve($id)->customer;
        usedBelowV2($customer, '25');
        used($customer, 7);
        $this->fake->subscription($id)->renews();

        expect(stripe()->invoices->all(['subscription' => $id])->data[0]->total)->toBe(320);
    });

    it('counts each request, also with an idempotency key that was used before', function () {
        $meter = meter()->id;
        $customer = customer();
        usedBelowV2($customer, '5', [], ['idempotency_key' => 'once']);
        usedBelowV2($customer, '5', [], ['idempotency_key' => 'once']);

        expect(countedFor($meter, $customer))->toBe(10.0);
    });

    it('follows the test clock of the customer', function () {
        meter();
        $now = time() + 10 * DAY;
        $clock = stripe()->testHelpers->testClocks->create(['frozen_time' => $now]);
        $customer = stripe()->customers->create(['test_clock' => $clock->id])->id;
        $latest = $now + 300;

        expect(usedBelowV2($customer)->timestamp)->toBe(gmdate('Y-m-d\TH:i:s.000\Z', $now))
            ->and(refusedBelowV2(fn () => usedBelowV2($customer, '1', ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', $now + HOUR)]))[1])
            ->toBe("Some fields in the request were invalid: 'timestamp: Timestamp must be no more than 5 minutes in the future from the attached customer's test clock time of {$now}. Latest allowed is {$latest}.'");
    });

    it('needs no value for a meter that counts', function () {
        $meter = meter('count')->id;
        $customer = customer();
        stripe()->v2->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer]]);

        expect(countedFor($meter, $customer))->toBe(1.0);
    });

    it('takes a customer that was deleted', function () {
        meter();
        $customer = customer();
        stripe()->customers->delete($customer);

        expect(usedBelowV2($customer)->identifier)->not->toBeEmpty();
    });

    it('names every field that is wrong', function (array $params, array $problems) {
        meter();
        $error = thrownBy(fn () => stripe()->v2->billing->meterEvents->create($params));

        expect($error)->toBeInstanceOf(ApiErrorException::class)
            ->and($error->getHttpStatus())->toBe(400)
            ->and($error->getJsonBody()['error']['code'])->toBe('invalid_fields')
            ->and($error->getJsonBody()['error']['invalid_fields'])->toBe(array_map(fn ($field, $why) => ['field' => $field, 'message' => $why], array_keys($problems), $problems));
    })->with([
        'unknown and missing' => [['a' => '1', 'payload' => ['value' => '1']], ['a' => 'Unknown field.', 'event_name' => 'Required request field missing']],
        'a number as value' => [['event_name' => 'calls', 'payload' => ['value' => 5]], ['payload.value' => 'Expected a string value.']],
        'no payload' => [['event_name' => 'calls'], ['payload' => 'Field must not be empty']],
        'a unix time' => [['event_name' => 'calls', 'payload' => ['value' => '5'], 'timestamp' => 1798547996], ['timestamp' => 'Invalid timestamp string. Must be an RFC 3339 date & time value, for example: 1972-01-01T10:00:20.021-05:00']],
        'expand' => [['event_name' => 'calls', 'payload' => ['value' => '5'], 'expand' => ['x']], ['expand' => 'Unknown field.']],
        'a payload that is a list' => [['event_name' => 'calls', 'payload' => ['a', 'b']], ['payload' => 'Field must not be empty']],
        'text that is not UTF-8' => [['event_name' => 'calls', 'payload' => ['value' => '5'], 'identifier' => "\xff"], ['event_name' => 'Required request field missing']],
        'an unknown meter' => [['event_name' => 'nope', 'payload' => ['value' => '5']], ['event_name' => 'No active meter found for the given event_name.']],
    ]);

    it('puts what is wrong in the message', function () {
        meter();

        expect(refusedBelowV2(fn () => usedBelowV2(customer(), '5', ['event_name' => 'nope'])))
            ->toBe(['invalid_fields', "Some fields in the request were invalid: 'event_name: No active meter found for the given event_name.'"]);
    });

    it('refuses a payload that the meter cannot read', function (Closure $payload, string $code, string $message) {
        meter();

        expect(refusedBelowV2(fn () => stripe()->v2->billing->meterEvents->create(['event_name' => 'calls', 'payload' => $payload()])))->toBe([$code, $message]);
    })->with([
        'no customer' => [fn () => ['value' => '1'], 'payload_no_customer_defined', 'You must submit a customer reference in the payload value of `stripe_customer_id` as defined in the meter.'],
        'an unknown customer' => [fn () => ['stripe_customer_id' => 'cus_none', 'value' => '1'], 'payload_no_customer_defined', 'You must submit a customer reference in the payload value of `stripe_customer_id` as defined in the meter.'],
        'no amount' => [fn () => ['stripe_customer_id' => customer()], 'payload_no_value_defined', 'You must submit a value reference in the payload value of `value` as defined in the meter.'],
        'a word' => [fn () => ['stripe_customer_id' => customer(), 'value' => 'five'], 'payload_invalid_value', 'Value specified `five` is not a positive integer.'],
    ]);

    it('refuses an identifier that was used before, below v1 as well', function () {
        meter();
        $customer = customer();
        used($customer, 1, ['identifier' => 'v1_1']);
        usedBelowV2($customer, '1', ['identifier' => 'v2_1']);
        takenBackBelowV2('v2_1');

        foreach (['v1_1', 'v2_1'] as $identifier) {
            expect(refusedBelowV2(fn () => usedBelowV2($customer, '1', ['identifier' => $identifier])))
                ->toBe(['duplicate_meter_event', "You already submitted a usage event with identifier `{$identifier}`."]);
        }
    });

    it('refuses below v1 an identifier that was taken back', function () {
        meter();
        $customer = customer();
        usedBelowV2($customer, '1', ['identifier' => 'v2_1']);
        takenBackBelowV2('v2_1');

        expect(thrownBy(fn () => used($customer, 1, ['identifier' => 'v2_1']))->getJsonBody()['error']['message'])->toBe('An event already exists with identifier v2_1.');
    });

    it('refuses a time that is too far away', function (int $away, string $message) {
        meter();
        $refused = refusedBelowV2(fn () => usedBelowV2(customer(), '1', ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', time() + $away)]));

        expect($refused[0])->toBe('invalid_fields')->and($refused[1])->toContain($message);
    })->with([
        'too old' => [-36 * DAY, "'timestamp: Timestamp must be no more than 35 days in the past. Earliest allowed is "],
        'too late' => [HOUR, "'timestamp: Timestamp must be no more than 5 minutes in the future. Latest allowed is "],
    ]);
});

// https://docs.stripe.com/api/v2/billing/meter-event-adjustments/create Checked in Stripe test mode on 2026-12-29.
describe('meter event adjustments below v2', function () {
    it('takes an event back, once or twice', function () {
        $meter = meter()->id;
        $customer = customer();
        usedBelowV2($customer, '5');
        usedBelowV2($customer, '7', ['identifier' => 'v2_1']);
        $adjustment = takenBackBelowV2('v2_1');

        expect($adjustment->object)->toBe('v2.billing.meter_event_adjustment')
            ->and($adjustment->id)->toStartWith('bmea_test_')
            ->and($adjustment->status)->toBe('complete')
            ->and($adjustment->type)->toBe('cancel')
            ->and($adjustment->cancel->identifier)->toBe('v2_1')
            ->and($adjustment->created)->toMatch(V2_MOMENT)
            ->and(takenBackBelowV2('v2_1')->status)->toBe('complete')
            ->and(countedFor($meter, $customer))->toBe(5.0);
    });

    it('refuses what Stripe refuses', function (array $more, string $message) {
        expect(refusedBelowV2(fn () => takenBackBelowV2('none', $more)))->toBe(['invalid_fields', "Some fields in the request were invalid: {$message}"]);
    })->with([
        'an unknown event' => [[], "'identifier: Invalid format. Expected format: No event exists for identifier \"none\"'"],
        'another type' => [['type' => 'undo'], "'type: Unrecognized enum value 'undo', valid values are: cancel.'"],
        'no object' => [['cancel' => 'x'], "'cancel: Expected a JSON object value.'"],
        'no identifier' => [['cancel' => ['a' => '1']], "'cancel.a: Unknown field.'; 'cancel.identifier: Required request field missing'"],
    ]);
});

// https://docs.stripe.com/api/v2/billing/meter-event-sessions/create-async The session was checked in Stripe test mode on 2026-12-29. The stream follows the documentation.
describe('the meter event stream', function () {
    it('takes events with the token of a session', function () {
        $meter = meter()->id;
        $customer = customer();
        $session = stripe()->v2->billing->meterEventSession->create();
        (new StripeClient($session->authentication_token))->v2->billing->meterEventStream->create(['events' => [
            ['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => '5']],
            ['event_name' => 'calls', 'payload' => ['stripe_customer_id' => $customer, 'value' => '6']],
        ]]);

        expect($session->object)->toBe('v2.billing.meter_event_session')
            ->and($session->id)->toStartWith('mtras_test_')
            ->and(strtotime($session->expires_at) - strtotime($session->created))->toBe(900)
            ->and(countedFor($meter, $customer))->toBe(11.0);
    });

    it('fails the test for an event that Stripe would drop', function () {
        meter();
        $key = stripe()->v2->billing->meterEventSession->create()->authentication_token;

        expect(fn () => (new StripeClient($key))->v2->billing->meterEventStream->create(['events' => [['event_name' => 'nope', 'payload' => ['value' => '1']]]]))->toThrow(StripeFakeException::class, 'drops an event in it later');
        StripeFake::finish();
    });

    it('refuses a stream as Stripe does', function (Closure $events, string $message) {
        meter();
        $key = stripe()->v2->billing->meterEventSession->create()->authentication_token;

        expect(refusedBelowV2(fn () => (new StripeClient($key))->v2->billing->meterEventStream->create(['events' => $events()])))->toBe(['invalid_fields', "Some fields in the request were invalid: '{$message}'"]);
    })->with([
        'too many' => [fn () => array_fill(0, 101, ['event_name' => 'calls', 'payload' => ['value' => '1']]), 'events: Field must have at most 100 elements'],
        'an event of the wrong shape' => [fn () => [['event_name' => 'calls', 'payload' => ['value' => 5]]], 'events[0].payload.value: Expected a string value.'],
        'an unknown field' => [fn () => [['a' => '1', 'event_name' => 'calls', 'payload' => ['value' => '5']]], 'events[0].a: Unknown field.'],
    ]);

    it('takes no other key than the token of a session', function (string $key, string $code) {
        $error = thrownBy(fn () => (new StripeClient($key))->v2->billing->meterEventStream->create(['events' => []]));

        expect($error->getHttpStatus())->toBe(401)->and($error->getJsonBody()['error']['code'])->toBe($code);
    })->with([['sk_test_fake', 'access_token_required'], ['at_test_junk', 'invalid_access_token']]);
});

it('shows a request below v2 with the types of its JSON', function () {
    meter();
    thrownBy(fn () => stripe()->v2->billing->meterEvents->create(['event_name' => 'calls', 'payload' => ['value' => 5, 'on' => true]]));
    $requests = $this->fake->requests();

    expect(end($requests)->path)->toBe('/v2/billing/meter_events')
        ->and(end($requests)->params['payload'])->toBe(['value' => 5, 'on' => true]);
});
