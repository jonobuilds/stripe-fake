<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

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

    private const NO_ACTIVITY = ['login_attempt' => null, 'login_decision' => null, 'registration_attempt' => null, 'registration_decision' => null];

    private const NO_ACCESS = 'API Key does not have permission to access the requested account.';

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
                $type = is_string($given['type'] ?? null) ? $given['type'] : '';
                if (! isset($given[$type])) {
                    throw StripeError::invalidFields([$type => "{$type} must be provided when type is {$type}."]);
                }
                $this->ensureOne($about, ['account', 'customer', 'data'], $request);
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

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private static function about(array $given): array
    {
        $about = Tree::map($given, 'account_details');

        return ['account' => $about['account'] ?? null, 'customer' => $about['customer'] ?? null, 'data' => isset($about['data']) && is_array($about['data']) ? $about['data'] + ['contact_email' => null, 'defaults' => null, 'identity' => null] : null];
    }

    private function find(string $kind, string $id, RecordedRequest $request): Record
    {
        return $this->library->record($kind, $id, $request->account()) ?? throw StripeError::unknownIdBelowV2();
    }

    /**
     * Stripe shows null for what is not there, checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>  $values
     */
    private function add(string $kind, string $prefix, ?string $account, array $values): Record
    {
        return $this->library->add(new Record($kind, Id::make($prefix), $account, ['created' => JsonInput::moment(Clock::now())] + $values + ($kind === self::ACTIVITY ? self::NO_ACTIVITY : [])));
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
            $names = implode(', ', array_slice($ways, 0, -1)).' or '.$ways[count($ways) - 1];
            throw StripeError::belowV2(400, 'invalid_account_details', "Exactly one of {$names} must be provided within account_details.");
        }
        $account = $about['account'] ?? null;
        if (is_string($account) && $this->library->onAnyAccount(CoreAccounts::KIND, $account) === null) {
            throw StripeError::belowV2(403, 'account_inaccessible', self::NO_ACCESS);
        }
        $customer = $about['customer'] ?? null;
        if (is_string($customer) && $this->library->find('customer', $customer, $request->account()) === null) {
            throw StripeError::belowV2(403, 'account_inaccessible', self::NO_ACCESS);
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

        return $this->add(self::ACTIVITY, 'acctact', $request->account(), [
            'account_details' => self::about($given), 'account_evaluation' => $given['account_evaluation'] ?? null,
            'occurred_at' => $given['occurred_at'] ?? JsonInput::moment(Clock::now()), 'type' => $type, $type => $given[$type], // Stripe leaves out what belongs to another type.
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
            throw StripeError::invalidFields(['requested_signals' => 'Field must not be empty']);
        }
        $activity = Tree::map($given, 'account_activity_details');
        // Stripe ignores the ID of an activity that it does not know, and prefers one that it knows to the data of another.
        $known = is_string($activity['account_activity'] ?? null) ? $this->library->record(self::ACTIVITY, $activity['account_activity'], $request->account()) : null;
        $this->ensureEnough($about, $wanted, $known ?? Tree::map($activity, 'data'));
        $data = Tree::map($activity, 'data');
        $type = is_string($data['type'] ?? null) ? $data['type'] : '';
        if ($known === null && $data !== [] && ! isset($data[$type])) { // Checked in Stripe test mode on 2027-01-01.
            $field = "account_activity_details.data.{$type}";
            throw StripeError::invalidFields([$field => "{$field} must be provided when type is {$field}."]);
        }
        $evaluation = $this->add(self::EVALUATION, 'acctevl', $request->account(), [
            'account_details' => self::about($given), 'account_activity_details' => null, 'requested_signals' => $wanted, 'pending_signals' => $wanted, 'evaluated_signals' => null,
        ]);
        $known ??= $data === [] ? null : $this->report(['account_details' => $about, 'account_evaluation' => $evaluation->id] + $data, $request);
        if ($known !== null) {
            $evaluation->values = ['account_activity_details' => ['account_activity' => $known->id]] + $evaluation->values;
            $known->values = ['account_evaluation' => $evaluation->id] + $known->values;
        }

        return new Response(200, $evaluation->toArray($version));
    }

    /**
     * What Stripe has to know for each signal. The errors come from Stripe test mode, checked on 2026-12-30.
     *
     * @param  array<array-key, mixed>  $about
     * @param  list<string>  $wanted
     * @param  Record|array<array-key, mixed>  $activity
     */
    private function ensureEnough(array $about, array $wanted, Record|array $activity): void
    {
        $id = $about['account'] ?? null;
        if (in_array('fraudulent_website', $wanted, true)) {
            if (is_string($id) && Tree::get($this->library->onAnyAccount(CoreAccounts::KIND, $id)->values ?? [], 'defaults.profile.business_url') === null) {
                throw StripeError::invalidFields(['account_details.account' => "Account {$id} has no business URL. Set business_profile.url (v1) or defaults.profile.business_url (v2) on the account."]);
            }
            if ($id === null && Tree::get($about, 'data.defaults.profile.business_url') === null) {
                throw self::missingData('account_details.data.defaults.profile.business_url', ['fraudulent_website']);
            }
        }
        $users = array_values(array_filter($wanted, fn (string $signal): bool => str_starts_with($signal, 'user_')));
        if ($users !== [] && $id !== null) {
            throw self::missingData('account_details.account', $users);
        }
        if (in_array('user_multi_accounting', $wanted, true) && $activity === []) {
            $name = 'account_activity_details.data.registration_attempt.client_details';
            throw StripeError::invalidFields([$name => "{$name} is required."]);
        }
    }

    /** @param  list<string>  $signals */
    private static function missingData(string $path, array $signals): StripeError
    {
        return StripeError::belowV2(400, 'missing_data_for_evaluation', 'The account or account data does not have the required fields to perform requested evaluations.', ['missing_data' => [['path' => $path, 'signals' => $signals]]]);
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
            if (array_filter($signal->map('account_details')) !== $about || ! in_array($type, $types, true) || ! Lists::isWithin($created, $signal->created)) {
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
            'account_details' => ['account' => $about['account'] ?? null, 'customer' => $about['customer'] ?? null], 'account_evaluation' => $evaluation, 'type' => $type,
            ...array_fill_keys(array_keys(self::NUMBERS), null), $type => ['risk_level' => $risk] + ($name === null || $likelihood === null ? [] : [$name => number_format($likelihood, 2, '.', '')]),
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
            'pending_signals' => $left, 'evaluated_signals' => [$type => ['evaluated_at' => JsonInput::moment(Clock::now()), 'signal' => $signal->id] + $signal->map($type)] + $evaluation->map('evaluated_signals') + ['fraudulent_website' => null, 'user_account_sharing' => null, 'user_multi_accounting' => null],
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
