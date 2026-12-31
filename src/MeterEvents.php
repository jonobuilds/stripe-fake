<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SensitiveParameter;

/**
 * The endpoints below /v2 with which an application reports usage. They count for the same meters as those below /v1.
 *
 * Checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/billing/meter-events/object
 */
final class MeterEvents implements Endpoints
{
    private const PATH = 'POST /v2/billing/';

    private const TOKEN_MINUTES = 15;

    private const PER_REQUEST = 100;

    /** @var array<string, array{ends: int, account: string|null}> The tokens of sessions, by how the fake shows them. */
    private array $tokens = [];

    public function __construct(private readonly Meters $meters, private readonly Library $library) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            self::PATH.'meter_events' => fn (RecordedRequest $request, ApiVersion $version): Response => new Response(200, $this->report(
                JsonInput::read($request, $version, self::PATH.'meter_events'), $request->account(), $version,
            )),
            self::PATH.'meter_event_adjustments' => $this->adjust(...),
            self::PATH.'meter_event_session' => $this->begin(...),
            self::PATH.'meter_event_stream' => $this->stream(...),
        ];
    }

    /**
     * @link https://docs.stripe.com/api/v2/billing/meter-events/create
     *
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private function report(array $given, ?string $account, ApiVersion $version): array
    {
        $payload = is_array($given['payload'] ?? null) ? $given['payload'] : [];
        if ($payload === []) {
            throw StripeError::invalidFields(['payload' => 'Field must not be empty']);
        }
        $name = is_string($given['event_name'] ?? null) ? $given['event_name'] : '';
        $meter = $this->meters->named($name, $account) ?? throw StripeError::invalidFields(['event_name' => 'No active meter found for the given event_name.']);

        $customerKey = self::key($meter, 'customer_mapping', 'stripe_customer_id');
        $id = is_string($payload[$customerKey] ?? null) ? $payload[$customerKey] : '';
        $customer = $this->library->find('customer', $id, $account);
        if (! $customer instanceof Customer) {
            throw StripeError::belowV2(400, 'payload_no_customer_defined', "You must submit a customer reference in the payload value of `{$customerKey}` as defined in the meter.");
        }

        $valueKey = self::key($meter, 'value_settings', 'value');
        $value = $payload[$valueKey] ?? '';
        if ($value === '' && ($meter->map('default_aggregation')['formula'] ?? null) === 'count') {
            $value = '1';
        }
        if ($value === '') {
            throw StripeError::belowV2(400, 'payload_no_value_defined', "You must submit a value reference in the payload value of `{$valueKey}` as defined in the meter.");
        }
        if (! is_string($value) || ! is_numeric($value) || trim($value) !== $value) {
            throw StripeError::belowV2(400, 'payload_invalid_value', 'Value specified `'.(is_string($value) ? $value : '').'` is not a positive integer.');
        }

        $now = $customer->now();
        $time = is_string($given['timestamp'] ?? null) ? (int) strtotime($given['timestamp']) : $now;
        $this->ensureInTime($time, $now, $customer->clock !== null);

        $identifier = is_string($given['identifier'] ?? null) && $given['identifier'] !== '' ? $given['identifier'] : self::uuid();
        if ($this->meters->isReported($account, $identifier) || $this->meters->isTakenBack($account, $identifier)) {
            throw StripeError::belowV2(400, 'duplicate_meter_event', "You already submitted a usage event with identifier `{$identifier}`.");
        }
        $this->meters->count($meter, $account, $id, (float) $value, $time, $now, $identifier);

        return Specification::complete('v2.billing.meter_event', [
            'object' => 'v2.billing.meter_event', 'created' => JsonInput::moment(Clock::now()), 'event_name' => $name, 'identifier' => $identifier, 'payload' => $payload, 'timestamp' => $given['timestamp'] ?? JsonInput::moment($time),
        ], $version);
    }

    private function ensureInTime(int $time, int $now, bool $isOnClock): void
    {
        $of = $isOnClock ? " from the attached customer's test clock time of {$now}" : '';
        $earliest = $now - Meters::DAYS_BACK * 86400;
        if ($time < $earliest) {
            throw StripeError::invalidFields(['timestamp' => 'Timestamp must be no more than '.Meters::DAYS_BACK." days in the past{$of}. Earliest allowed is {$earliest}."]);
        }
        $latest = $now + Meters::MINUTES_AHEAD * 60;
        if ($time > $latest) {
            throw StripeError::invalidFields(['timestamp' => 'Timestamp must be no more than '.Meters::MINUTES_AHEAD." minutes in the future{$of}. Latest allowed is {$latest}."]);
        }
    }

    /**
     * Stripe does not look at the event_name, and takes an event back twice without an error.
     *
     * @link https://docs.stripe.com/api/v2/billing/meter-event-adjustments/create
     */
    private function adjust(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, self::PATH.'meter_event_adjustments');
        $cancel = is_array($given['cancel'] ?? null) ? $given['cancel'] : [];
        $identifier = is_string($cancel['identifier'] ?? null) ? $cancel['identifier'] : '';
        if ($this->meters->canTakeBack($request->account(), $identifier)) {
            $this->meters->takeBack($request->account(), $identifier);
        }
        if (! $this->meters->isTakenBack($request->account(), $identifier)) {
            throw StripeError::invalidFields(['identifier' => "Invalid format. Expected format: No event exists for identifier \"{$identifier}\""]);
        }

        return new Response(200, Specification::complete('v2.billing.meter_event_adjustment', [
            ...$given, 'id' => Id::make('bmea_test'), 'object' => 'v2.billing.meter_event_adjustment', 'created' => JsonInput::moment(Clock::now()), 'status' => 'complete',
        ], $version));
    }

    /** @link https://docs.stripe.com/api/v2/billing/meter-event-sessions/create-async */
    private function begin(RecordedRequest $request, ApiVersion $version): Response
    {
        JsonInput::read($request, $version, self::PATH.'meter_event_session');
        $token = Id::make('at_test');
        $ends = Clock::now() + self::TOKEN_MINUTES * 60;
        $this->tokens['Bearer '.ApiKey::from($token)->redacted] = ['ends' => $ends, 'account' => $request->account()];

        return new Response(200, Specification::complete('v2.billing.meter_event_session', [
            'id' => Id::make('mtras_test'), 'object' => 'v2.billing.meter_event_session', 'authentication_token' => $token, 'created' => JsonInput::moment(Clock::now()), 'expires_at' => JsonInput::moment($ends),
        ], $version));
    }

    /** Whether a key is the token of one of its sessions. */
    public function isToken(#[SensitiveParameter] string $key): bool
    {
        return isset($this->tokens['Bearer '.ApiKey::from($key)->redacted]);
    }

    /**
     * Stripe answers before it looks up the meters and customers, and drops an event with a wrong one. The fake fails the test instead.
     * The errors come from Stripe test mode, checked on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/v2/billing/meter-event-sessions/create-async
     */
    private function stream(RecordedRequest $request, ApiVersion $version): Response
    {
        $key = (string) $request->header('Authorization');
        $token = $this->tokens[$key] ?? throw (preg_match('/^Bearer [sr]k_/', $key) === 1
            ? self::refusedToken('access_token_required', 'A meter event stream session token is required to access this endpoint. You need to use https://docs.stripe.com/api/v2/billing/meter-event-stream/create to create a session token and access this endpoint.')
            : self::refusedToken('invalid_access_token', 'You provided a malformed meter event stream session token, ensure you provided the full token in the Authorization header. See https://docs.stripe.com/api/v2/billing/meter-event-stream/create.'));
        if ($token['ends'] <= Clock::now()) {
            throw new StripeFakeException('The authentication_token of a meter event session works for '.self::TOKEN_MINUTES.' minutes, and this one is older. Create a new one with v2->billing->meterEventSession->create().');
        }
        if ($request->account() !== null && $request->account() !== $token['account']) {
            throw new StripeFakeException('The meter event session of this token was made for another account than the one in stripe_account.');
        }
        $given = JsonInput::read($request, $version, self::PATH.'meter_event_stream');
        $events = is_array($given['events'] ?? null) ? $given['events'] : [];
        if (count($events) > self::PER_REQUEST) {
            throw StripeError::invalidFields(['events' => 'Field must have at most '.self::PER_REQUEST.' elements']);
        }
        try {
            foreach ($events as $event) {
                $this->report(is_array($event) ? $event : [], $token['account'], $version);
            }
        } catch (StripeError $error) {
            throw new StripeFakeException("Stripe accepts this stream, but drops an event in it later: {$error->getMessage()}");
        }

        return new Response(200, []);
    }

    private static function refusedToken(string $code, string $message): StripeError
    {
        return StripeError::belowV2(401, $code, $message, ['type' => 'invalid_request_error', 'user_message' => 'An error has occurred.']);
    }

    /** Which part of the payload a meter reads. */
    private static function key(Record $meter, string $setting, string $default): string
    {
        $key = $meter->map($setting)['event_payload_key'] ?? null;

        return is_string($key) ? $key : $default;
    }

    private static function uuid(): string
    {
        return implode('-', array_map(fn (int $bytes): string => bin2hex(random_bytes(max(1, $bytes))), [4, 2, 2, 2, 6]));
    }
}
