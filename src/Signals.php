<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * What Stripe thinks of an account or a customer: whether it is a fraud, or shared by several people. A test says what Stripe finds out.
 *
 * It follows the documentation. The error for an unknown ID was checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/signals/account-evaluations
 * @link https://docs.stripe.com/api/v2/signals/account-signals
 * @link https://docs.stripe.com/api/v2/signals/account-activities
 */
final readonly class Signals implements Endpoints
{
    private const ACTIVITY = 'v2.signals.account_activity';

    private const EVALUATION = 'v2.signals.account_evaluation';

    private const SIGNAL = 'v2.signals.account_signal';

    private const PATH = '/v2/signals';

    public const RISKS = ['low', 'normal', 'elevated', 'highest', 'unknown'];

    /** What the likelihood of each signal is called. A website has none. */
    private const NUMBERS = ['fraudulent_merchant' => 'probability', 'fraudulent_website' => null, 'user_account_sharing' => 'score', 'user_multi_accounting' => 'score'];

    /** Stripe sends an event for these: https://docs.stripe.com/api/v2/signals/account-signals/event-types */
    private const TOLD = ['fraudulent_merchant', 'fraudulent_website'];

    private const ACTIVITIES = ['login_attempt', 'login_decision', 'registration_attempt', 'registration_decision'];

    public function __construct(private Library $library, private ThinEvents $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $find = fn (string $kind, string $path): Closure => function (RecordedRequest $request, ApiVersion $version, string $id) use ($kind, $path): Response {
            JsonInput::read($request, $version, 'GET '.self::PATH."/{$path}/{id}");

            return new Response(200, $this->find($kind, $id, $request)->toArray($version));
        };

        return [
            'POST '.self::PATH.'/account_activities' => function (RecordedRequest $request, ApiVersion $version): Response {
                $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/account_activities');
                $about = Tree::map($given, 'account_details');
                if (array_key_exists('account_details', $given)) {
                    $this->ensureOne($about, ['account', 'customer', 'data'], $request);
                }
                if (isset($given['account_evaluation'])) {
                    $this->find(self::EVALUATION, is_string($given['account_evaluation']) ? $given['account_evaluation'] : '', $request);
                }

                return new Response(200, $this->report($given, $request)->toArray($version));
            },
            'GET '.self::PATH.'/account_activities/{id}' => $find(self::ACTIVITY, 'account_activities'),
            'DELETE '.self::PATH.'/account_activities/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'DELETE '.self::PATH.'/account_activities/{id}');
                $this->library->forget($this->find(self::ACTIVITY, $id, $request));

                return new Response(200, ['id' => $id, 'object' => self::ACTIVITY, 'deleted' => true]);
            },
            'POST '.self::PATH.'/account_evaluations' => $this->evaluate(...),
            'GET '.self::PATH.'/account_evaluations/{id}' => $find(self::EVALUATION, 'account_evaluations'),
            'GET '.self::PATH.'/account_signals' => $this->list(...),
            'GET '.self::PATH.'/account_signals/{id}' => $find(self::SIGNAL, 'account_signals'),
        ];
    }

    private function find(string $kind, string $id, RecordedRequest $request): Record
    {
        return $this->library->record($kind, $id, $request->account()) ?? throw StripeError::unknownIdBelowV2();
    }

    /**
     * The examples in the documentation leave out what is not there.
     *
     * @param  array<string, mixed>  $values
     */
    private function add(string $kind, string $prefix, ?string $account, array $values): Record
    {
        return $this->library->add(new Record($kind, Id::make($prefix), $account, ['created' => JsonInput::moment(Clock::now())] + array_filter($values, fn (mixed $value): bool => $value !== null)));
    }

    /**
     * Exactly one way to say who it is about, and one that exists.
     *
     * @param  array<array-key, mixed>  $about
     * @param  list<string>  $ways
     */
    private function ensureOne(array $about, array $ways, RecordedRequest $request): void
    {
        if (count(array_intersect_key($about, array_flip($ways))) !== 1) {
            throw StripeError::documentedBelowV2('invalid_account_details', 'Error returned when account_details does not specify exactly one selector accepted by the endpoint.');
        }
        $account = $about['account'] ?? null;
        if (is_string($account) && $this->library->onAnyAccount(CoreAccounts::KIND, $account) === null) {
            throw StripeError::belowV2(403, 'account_inaccessible', 'Error returned when the caller does not have access to the requested account.');
        }
        $customer = $about['customer'] ?? null;
        if (is_string($customer) && $this->library->find('customer', $customer, $request->account()) === null) {
            throw StripeError::belowV2(403, 'account_inaccessible', 'Error returned when the caller does not have access to the requested account.');
        }
    }

    /**
     * @link https://docs.stripe.com/api/v2/signals/account-activities/create
     *
     * @param  array<array-key, mixed>  $given
     */
    private function report(array $given, RecordedRequest $request): Record
    {
        $type = is_string($given['type'] ?? null) ? $given['type'] : '';
        // "Provide only when type is login_attempt.", and so on
        if (array_keys(array_intersect_key($given, array_flip(self::ACTIVITIES))) !== [$type]) {
            throw UnsupportedRequest::detail($request->method, $request->path, "an activity of the type {$type} without {$type}, or with that of another type");
        }

        return $this->add(self::ACTIVITY, 'acctact', $request->account(), [
            'account_details' => $given['account_details'] ?? null, 'account_evaluation' => $given['account_evaluation'] ?? null,
            'occurred_at' => $given['occurred_at'] ?? JsonInput::moment(Clock::now()), 'type' => $type, $type => $given[$type],
        ]);
    }

    /** @link https://docs.stripe.com/api/v2/signals/account-evaluations/create */
    private function evaluate(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH.'/account_evaluations');
        $about = Tree::map($given, 'account_details');
        $this->ensureOne($about, ['account', 'customer', 'data'], $request);
        $wanted = array_values(array_unique(Tree::words($given, 'requested_signals')));
        if ($wanted === []) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an evaluation without requested_signals');
        }
        $activity = Tree::map($given, 'account_activity_details');
        if (count($activity) > 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'account_activity_details with both account_activity and data');
        }
        $known = isset($activity['account_activity']) ? $this->find(self::ACTIVITY, is_string($activity['account_activity']) ? $activity['account_activity'] : '', $request) : null;
        $evaluation = $this->add(self::EVALUATION, 'acctevl', $request->account(), [
            'account_details' => $about, 'account_activity_details' => null, 'requested_signals' => $wanted, 'pending_signals' => $wanted, 'evaluated_signals' => null,
        ]);
        $data = Tree::map($activity, 'data');
        $known ??= $data === [] ? null : $this->report(['account_details' => $about, 'account_evaluation' => $evaluation->id] + $data, $request);
        if ($known !== null) {
            $evaluation->values = ['account_activity_details' => ['account_activity' => $known->id]] + $evaluation->values;
            $known->values = ['account_evaluation' => $evaluation->id] + $known->values;
        }

        return new Response(200, $evaluation->toArray($version));
    }

    /**
     * "By default, returns only the latest matching AccountSignal for each requested signal type."
     *
     * @link https://docs.stripe.com/api/v2/signals/account-signals/list
     */
    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'GET '.self::PATH.'/account_signals');
        $about = Tree::map($given, 'account_details');
        $this->ensureOne($about, ['account', 'customer'], $request);
        $types = Tree::words($given, 'type');
        $created = array_map(fn (mixed $moment): int => is_string($moment) ? (int) strtotime($moment) : 0, Tree::map($given, 'created'));
        $found = [];
        foreach (array_reverse($this->library->records(self::SIGNAL, $request->account())) as $signal) {
            $type = (string) $signal->text('type');
            if ($signal->map('account_details') !== $about || ! in_array($type, $types, true) || ! Lists::isWithin($created, $signal->created)) {
                continue;
            }
            if (($given['latest_per_type'] ?? true) === true) {
                $types = array_values(array_diff($types, [$type]));
            }
            $found[$signal->id] = $signal->toArray($version);
        }

        return TokenPage::of($found, $request, $given);
    }

    /** The evaluation that a test names. */
    public function named(string $id): Record
    {
        return $this->library->onAnyAccount(self::EVALUATION, $id) ?? throw new StripeFakeException("There is no account evaluation {$id}.");
    }

    /**
     * Stripe has found something out about an account or a customer.
     *
     * @param  array<array-key, mixed>  $about
     */
    public function signal(array $about, ?string $owner, string $type, string $risk, ?float $likelihood, ?string $evaluation = null): Record
    {
        if (! array_key_exists($type, self::NUMBERS) || ! in_array($risk, self::RISKS, true)) {
            throw new StripeFakeException("Stripe has no signal {$type} with the risk {$risk}. The signals are ".implode(', ', array_keys(self::NUMBERS)).', and the risks are '.implode(', ', self::RISKS).'.');
        }
        $name = self::NUMBERS[$type];
        if ($likelihood !== null && ($name === null || $risk === 'unknown' || $likelihood < 0 || $likelihood > 100)) {
            throw new StripeFakeException("The likelihood of a signal is between 0 and 100, and there is none for {$type} with the risk {$risk}.");
        }
        $account = $about['account'] ?? null;
        if (is_string($account) && $this->library->onAnyAccount(CoreAccounts::KIND, $account) === null) {
            throw new StripeFakeException("There is no account {$account} below /v2.");
        }
        $signal = $this->add(self::SIGNAL, 'acctsig', $owner, [
            'account_details' => array_intersect_key($about, ['account' => 1, 'customer' => 1]) ?: null, 'account_evaluation' => $evaluation, 'type' => $type,
            $type => ['risk_level' => $risk] + ($name === null || $likelihood === null ? [] : [$name => number_format($likelihood, 2, '.', '')]),
        ]);
        if (in_array($type, self::TOLD, true)) {
            $this->tell($signal, "{$type}_ready", 'account_signals');
        }

        return $signal;
    }

    /** Stripe has finished one of the signals of an evaluation. */
    public function answer(Record $evaluation, string $type, string $risk, ?float $likelihood): void
    {
        $pending = Tree::words($evaluation->values, 'pending_signals');
        if (! in_array($type, $pending, true)) {
            throw new StripeFakeException("The account evaluation {$evaluation->id} does not wait for {$type}. It waits for ".(implode(', ', $pending) ?: 'nothing').'.');
        }
        $signal = $this->signal($evaluation->map('account_details'), $evaluation->account, $type, $risk, $likelihood, $evaluation->id);
        $left = array_values(array_diff($pending, [$type]));
        $evaluation->values = [
            'pending_signals' => $left, 'evaluated_signals' => [$type => ['evaluated_at' => JsonInput::moment(Clock::now()), 'signal' => $signal->id] + $signal->map($type)] + $evaluation->map('evaluated_signals'),
        ] + $evaluation->values;
        if ($left === []) {
            $this->tell($evaluation, 'complete', 'account_evaluations');
        }
    }

    private function tell(Record $about, string $what, string $path): void
    {
        $this->events->record("{$about->kind}.{$what}", ['id' => $about->id, 'type' => $about->kind, 'url' => self::PATH."/{$path}/{$about->id}"], $about->account, isAsked: false);
    }
}
