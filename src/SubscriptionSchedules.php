<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Subscription schedules: a list of phases that a subscription goes through.
 *
 * Phases, invoices, events and errors come from test clocks in Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
 *
 * @phpstan-type Phase array<string, mixed>
 */
final class SubscriptionSchedules implements Endpoints
{
    private const PATH = '/v1/subscription_schedules';

    private const HOUR = 60 * 60;

    /** Stripe announces the end of the last phase this long before. See https://docs.stripe.com/api/events/types#event_types-subscription_schedule.expiring */
    private const WEEK = 7 * 24 * self::HOUR;

    private const HANDLED = ['billing_mode', 'customer', 'default_settings', 'end_behavior', 'expand', 'from_subscription', 'metadata', 'pause_schedules', 'phases', 'proration_behavior', 'start_date'];

    private const SETTINGS = ['automatic_tax', 'billing_cycle_anchor', 'collection_method', 'default_payment_method', 'description', 'invoice_settings', ...PhaseShares::NAMES];

    private const IN_PHASE = [
        'add_invoice_items', 'automatic_tax', 'billing_cycle_anchor', 'collection_method', 'coupon', 'currency', 'default_payment_method', 'default_tax_rates', 'description', 'discounts', 'duration',
        'end_date', 'invoice_settings', 'items', 'iterations', 'metadata', 'proration_behavior', 'start_date', 'trial', 'trial_end', ...PhaseShares::NAMES,
    ];

    /** Whether the schedule itself changes its subscription, so that there is nothing to follow. */
    private bool $isBusy = false;

    public function __construct(
        private readonly Library $library,
        private readonly Vault $vault,
        private readonly Catalogue $catalogue,
        private readonly Billing $billing,
        private readonly Subscriptions $subscriptions,
        private readonly Renewals $renewals,
        private readonly TaxRates $taxRates,
        private readonly Events $events,
        private readonly Pauses $pauses,
        private readonly PhaseShares $shares,
    ) {
        $billing->onScheduled($this->follow(...));
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, $id),
            'POST '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $version, $id),
            'POST '.self::PATH.'/{id}/cancel' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->cancel($request, $version, $id),
            'POST '.self::PATH.'/{id}/release' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->release($request, $version, $id),
        ];
    }

    /** @link https://docs.stripe.com/api/subscription_schedules/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH);
        if (is_string($given['from_subscription'] ?? null)) {
            return $this->createFrom($given['from_subscription'], $given, $request, $version);
        }
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : throw StripeError::billingRule('A schedule needs a customer or a from_subscription.');
        $owner = $this->vault->customer($customer, $request->account());
        if ($owner === null || $owner->isDeleted) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        $phases = self::entries($given['phases'] ?? null);
        if ($phases === []) {
            throw StripeError::billingRule('A schedule needs phases.');
        }
        $now = $owner->now();
        $start = self::time($given['start_date'] ?? throw StripeError::billingRule('A schedule needs a start_date.'), $now);
        $schedule = $this->make($request->account(), $customer, $given, BillingMode::read(Parameters::ofPage($request), $version));
        $schedule->values['phases'] = $this->phases($phases, $start, $schedule, $request, $version);
        PhaseShares::ensureFit($schedule->values, $schedule->account);
        $schedule->values['pause_schedules'] = PauseSchedules::read($given['pause_schedules'] ?? null, null, $start, null);
        PauseSchedules::ensureFits($schedule->values, $start, null, startsPaused: Tree::get($given, 'pause_schedules.0.pause.pause_at.type') === 'now');
        $this->ensureTaxFits($schedule->values, $owner, $start);
        $this->library->add($schedule);
        if ($start > $now) {
            $this->billing->useCurrency($owner, $this->currencyOf($schedule)); // Checked in Stripe test mode on 2026-12-30.
            $this->events->record('subscription_schedule.created', $schedule);
        } else {
            $this->begin($schedule, $now, $version);
            $this->events->record('subscription_schedule.created', $schedule);
        }

        return new Response(200, $schedule->toArray($version));
    }

    private function now(Record $schedule): int
    {
        return $this->vault->customer((string) $schedule->text('customer'), $schedule->account)?->now() ?? Clock::now();
    }

    /** @param  array<string, mixed>  $given */
    private function make(?string $account, string $customer, array $given, BillingMode $mode, ?int $now = null): Record
    {
        $owner = $this->vault->customer($customer, $account);
        $now ??= $owner?->now() ?? Clock::now();

        return new Record('subscription_schedule', Id::make('sub_sched'), $account, [
            'billing_mode' => $mode->toArray($now),
            'customer' => $customer,
            'default_settings' => Input::mergeInside([
                'automatic_tax' => self::tax(null),
                'billing_cycle_anchor' => 'automatic',
                'collection_method' => 'charge_automatically',
                'invoice_settings' => ['issuer' => ['type' => 'self']],
            ], self::withIssuer(self::named($given['default_settings'] ?? null))),
            'end_behavior' => $given['end_behavior'] ?? 'release',
            'metadata' => Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []),
            'pause_schedules' => [],
            'phases' => [],
            'status' => 'not_started',
            'test_clock' => $owner?->clock?->id,
        ], $now);
    }

    /**
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules/use-cases#existing-subscription
     *
     * @param  array<string, mixed>  $given
     */
    private function createFrom(string $id, array $given, RecordedRequest $request, ApiVersion $version): Response
    {
        $subscription = $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuch(400, 'subscription', $id, 'from_subscription');
        // "If you set billing_mode when using from_subscription, Stripe returns an error." https://docs.stripe.com/billing/subscriptions/billing-mode
        if (array_diff(array_keys($given), ['from_subscription', 'metadata', 'pause_schedules', 'expand']) !== []) {
            throw StripeError::billingRule('With from_subscription, a new schedule takes no phases, settings or billing mode. Update it afterwards.');
        }
        if ($subscription->schedule !== null || $subscription->hasEnded()) {
            throw StripeError::billingRule($subscription->schedule !== null ? "The subscription {$id} already has a schedule." : "The subscription {$id} has ended.");
        }
        $schedule = $this->make($request->account(), $subscription->customer, $given, $subscription->mode, $subscription->now());
        if ($subscription->collectionMethod === 'send_invoice') {
            $schedule->values['default_settings'] = Input::merge(Library::named($schedule->map('default_settings')), ['collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => $subscription->daysUntilDue]]);
        }
        $schedule->values['default_settings'] = ['automatic_tax' => self::tax($subscription->automaticTax, $subscription->taxStoppedFor), ...self::sharesOf($subscription, $schedule)] + $schedule->map('default_settings');
        $phases = [$this->phaseOf($subscription, $subscription->periodStart, $subscription->periodEnd)];
        if ($subscription->isTrialPeriod() && ! $subscription->endsWithPeriod()) { // A period follows the trial. Checked in Stripe test mode on 2026-12-29.
            $phases[] = $this->phaseOf($subscription, $subscription->periodEnd, $subscription->items[0]->price->periodEnd($subscription->periodEnd));
        }
        $pauses = PauseSchedules::read($given['pause_schedules'] ?? null, null, $subscription->now(), $subscription, isNew: true);
        $entry = PauseSchedules::of(['pause_schedules' => $pauses]);
        if ($entry !== null) { // The last phase goes on until then. Checked in Stripe test mode on 2026-12-30.
            $last = count($phases) - 1;
            $phases[$last]['end_date'] = max(self::endOf($phases[$last]), PauseSchedules::timeOf($entry['pause'], 'pause_at'), PauseSchedules::timeOf($entry['resume'] ?? [], 'resume_at'));
        }
        $schedule->values = [
            'pause_schedules' => $pauses,
            'phases' => $phases,
            'current_phase' => ['end_date' => $phases[0]['end_date'], 'start_date' => $subscription->periodStart],
            'status' => 'active',
            'subscription' => $id,
        ] + $schedule->values;
        PauseSchedules::ensureFits($schedule->values, $subscription->now(), $subscription);
        $pausesNow = $entry !== null && $subscription->status !== 'paused' && PauseSchedules::timeOf($entry['pause'], 'pause_at') <= $subscription->now();
        if ($pausesNow) {
            Subscriptions::ensureCanPause($subscription);
        }
        $this->library->add($schedule);
        $before = clone $subscription;
        $subscription->schedule = $schedule->id;
        $subscription->phaseEnd = self::endOf($phases[0]);
        if ($pausesNow) {
            $this->pauses->pause($subscription, PauseSchedules::termsOf($entry['pause']), isLater: true, before: $before, tell: function () use ($schedule): void {
                PauseSchedules::mark($schedule, 'pause', 'succeeded');
                $this->events->record('subscription_schedule.created', $schedule);
            });
        } else {
            $this->events->changed('customer.subscription.updated', $before, $subscription);
            $this->events->record('subscription_schedule.created', $schedule);
        }
        $this->pauseNow($schedule, $subscription, clone $schedule);

        return new Response(200, $schedule->toArray($version));
    }

    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $times = ['canceled_at', 'completed_at', 'released_at'];

        return (new Lists($this->library))->list(
            $request, $version, 'GET '.self::PATH, 'subscription_schedule', ['customer' => 'customer', 'scheduled' => ''] + array_fill_keys($times, ''),
            function (array $schedule, array $given) use ($times): bool {
                foreach ($times as $name) {
                    if (isset($given[$name]) && (! is_int($schedule[$name] ?? null) || ! Lists::isWithin($given[$name], $schedule[$name]))) {
                        return false;
                    }
                }

                return ($given['scheduled'] ?? false) !== true || $schedule['status'] === 'not_started';
            },
        );
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscription_schedules/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH.'/{id}');
        $schedule = $this->find($id, $request);
        $this->ensureGoesOn($schedule, 'change');
        $before = clone $schedule;
        $now = $this->subscription($schedule)?->now() ?? $this->now($schedule);
        if ($this->subscription($schedule)?->resumption !== null) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('The subscription of this schedule waits for its payment to go on. Pay or void that invoice first.');
        }
        $values = Input::merge($schedule->values, array_intersect_key($given, ['metadata' => 1]));
        $settings = self::named($given['default_settings'] ?? null);
        $values['default_settings'] = Input::mergeInside($schedule->map('default_settings'), $settings === [] ? [] : self::withIssuer($settings));
        $values['end_behavior'] = $given['end_behavior'] ?? $values['end_behavior'];
        if (isset($given['phases'])) {
            $values['phases'] = $this->newPhases($schedule, self::entries($given['phases']), $now, $request, $version);
        }
        if (! isset($given['phases'])) { // What is over is gone after any update. Checked with a test clock on 2026-12-30.
            $values['phases'] = array_values(array_filter(self::phasesOf($schedule), fn (array $phase): bool => self::endOf($phase) > $now));
        }
        PhaseShares::ensureFit($values, $schedule->account);
        $owner = $this->vault->customer((string) $schedule->text('customer'), $schedule->account);
        if ($owner !== null && (isset($given['phases']) || isset(self::named($given['default_settings'] ?? null)['automatic_tax']))) {
            $this->ensureTaxFits($values, $owner, $now);
        }
        $starts = self::startOf(Library::named(self::entries($values['phases'])[0]));
        if (array_key_exists('pause_schedules', $given)) {
            $values['pause_schedules'] = PauseSchedules::read($given['pause_schedules'], $schedule, $this->subscription($schedule) === null ? max($now, $starts) : $now, $this->subscription($schedule));
        }
        PauseSchedules::ensureFits($values, $this->subscription($schedule) === null ? max($now, $starts) : $now, $this->subscription($schedule));
        $schedule->values = $values;
        $first = self::phasesOf($schedule)[0];
        if ($schedule->text('subscription') === null) {
            if (self::startOf($first) <= $now) {
                $this->begin($schedule, $now, $version);
            }
        } else {
            $this->applyNow($schedule, $now, is_string($given['proration_behavior'] ?? null) ? $given['proration_behavior'] : 'create_prorations', $version);
        }
        $subscription = $this->subscription($schedule);
        if ($subscription === null || ! $this->pauseNow($schedule, $subscription, $before)) { // That tells of the whole update.
            $this->events->changed('subscription_schedule.updated', $before, $schedule);
        }

        return new Response(200, $schedule->toArray($version));
    }

    /**
     * Another trial for the phase that runs begins, moves or ends the trial of the subscription at once. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules#updating
     *
     * @param  Phase  $phase
     * @return array{trial_end?: string}
     */
    private static function newTrial(Subscription $subscription, array $phase, int $now): array
    {
        $current = $subscription->status === 'trialing' ? $subscription->trialEnd : null;
        $wanted = is_int($phase['trial_end'] ?? null) && $phase['trial_end'] > $now ? $phase['trial_end'] : null;

        return $wanted === $current ? [] : ['trial_end' => $wanted === null ? 'now' : (string) $wanted];
    }

    /**
     * What an update makes of the phases. A phase that it ends at once is gone.
     *
     * @param  list<array<array-key, mixed>>  $given
     * @return list<Phase>
     */
    private function newPhases(Record $schedule, array $given, int $now, RecordedRequest $request, ApiVersion $version): array
    {
        if ($given === []) {
            throw StripeError::billingRule('A schedule needs phases.');
        }
        $start = self::time($given[0]['start_date'] ?? throw StripeError::billingRule('The first phase needs a start_date.'), $now);
        $current = $schedule->map('current_phase');
        if ($current !== [] && ! in_array($start, array_column(self::phasesOf($schedule), 'start_date'), true)) {
            throw StripeError::billingRule('The start_date of a phase that has begun cannot change.');
        }
        if ($current !== [] && is_int($current['start_date']) && $start > $current['start_date']) {
            throw StripeError::billingRule('The phases have to include the one that runs now.');
        }
        foreach ($current === [] ? [] : self::phasesOf($schedule) as $phase) {
            if (self::startOf($phase) === $start && self::endOf($phase) < $now) { // Checked with a test clock on 2026-12-30.
                throw StripeError::billingRule('A phase that is over cannot change. Leave it out, and begin with the one that runs now.');
            }
        }
        $phases = array_values(array_filter(
            $this->phases($given, $start, $schedule, $request, $version, $now),
            fn (array $phase): bool => self::endOf($phase) > $now || self::endOf($phase) < $now,
        ));

        return $phases === [] ? throw StripeError::billingRule('The last phase has to end in the future.') : $phases;
    }

    /** @link https://docs.stripe.com/api/subscription_schedules/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/cancel');
        $schedule = $this->find($id, $request);
        $this->ensureGoesOn($schedule, 'cancel');
        $subscription = $this->subscription($schedule);
        if ($subscription === null) {
            $this->endAsCanceled($schedule, $this->now($schedule));
        } else {
            $this->subscriptions->endInSchedule($subscription, ($given['prorate'] ?? true) === true, ($given['invoice_now'] ?? true) === true, $version);
        }

        return new Response(200, $schedule->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscription_schedules/release */
    private function release(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/release');
        $schedule = $this->find($id, $request);
        $this->ensureGoesOn($schedule, 'release');
        $subscription = $this->subscription($schedule);
        if ($subscription !== null) {
            $before = clone $subscription;
            $this->letGo($subscription);
            if (($given['preserve_cancel_date'] ?? true) === false) {
                $subscription->keep();
            } elseif ($subscription->canceledAt !== null) {
                $subscription->canceledAt = $subscription->now(); // From now on it ends by itself. Checked in Stripe test mode on 2026-12-29.
            }
            $this->events->changed('customer.subscription.updated', $before, $subscription);
        }
        $this->endAsReleased($schedule, clone $schedule, $subscription?->now() ?? $this->now($schedule));

        return new Response(200, $schedule->toArray($version));
    }

    /**
     * The day on which a schedule begins has come.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
     */
    public function start(string $id): void
    {
        $schedule = $this->onAnyAccount($id);
        if ($schedule->text('status') !== 'not_started') {
            throw new StripeFakeException("The schedule {$id} is {$schedule->text('status')}, so it does not start any more.");
        }
        $before = clone $schedule;
        $start = self::startOf(self::phasesOf($schedule)[0]);
        $subscription = $this->begin($schedule, $start, $this->events->version());
        $this->events->inTimeOf($subscription, function () use ($before, $schedule, $subscription, $start): void {
            foreach ($subscription->isClassic() ? $subscription->latestInvoice?->allDiscounts() ?? [] : [] as $discount) { // Told twice there. Checked in Stripe test mode on 2026-12-30.
                $this->events->record('customer.discount.created', $discount);
            }
            $this->events->changed('subscription_schedule.updated', $before, $schedule);
            if (! $this->renewals->waiting->isOn) {
                $this->renewals->pass($subscription, max($start, $subscription->now()) + self::HOUR);
            }
        });
    }

    /** When one that waits begins. */
    public static function startsAt(Record $schedule): int
    {
        return self::startOf(self::phasesOf($schedule)[0]);
    }

    /**
     * The current phase is over, with every period in it.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
     */
    public function endPhase(string $id): void
    {
        $schedule = $this->onAnyAccount($id);
        $subscription = $this->subscription($schedule);
        if ($schedule->text('status') !== 'active' || $subscription === null) {
            throw new StripeFakeException("The schedule {$id} is {$schedule->text('status')}, so no phase of it can end.".($schedule->text('status') === 'not_started' ? ' Use starts() first.' : ''));
        }
        $this->isBusy = true;
        try {
            $this->events->inTimeOf($subscription, fn () => $this->passPhase($schedule, $subscription));
        } finally {
            $this->isBusy = false;
        }
    }

    /**
     * When the schedule of a subscription pauses it, or lets it go on.
     *
     * @return int|null Null when it does neither.
     */
    public function nextPause(Subscription $subscription): ?int
    {
        $schedule = $subscription->schedule === null ? null : $this->library->record('subscription_schedule', $subscription->schedule, $subscription->account);
        $next = $schedule === null ? null : PauseSchedules::next($schedule, $subscription);

        return $next === null ? null : max($next[1], $subscription->now());
    }

    /** Whether it pauses before it renews, and nothing says when it goes on. Then no invoice is announced. Checked in Stripe test mode on 2026-12-30. */
    public function stopsBeforeRenewal(Subscription $subscription): bool
    {
        $schedule = $subscription->schedule === null ? null : $this->library->record('subscription_schedule', $subscription->schedule, $subscription->account);
        $entry = $schedule === null ? null : PauseSchedules::of($schedule->values);
        $next = $schedule === null ? null : PauseSchedules::next($schedule, $subscription);

        return $next !== null && $next[0] === 'pause' && $next[1] <= $subscription->periodEnd && ($entry['resume'] ?? null) === null;
    }

    /** Whether a phase begins at a time. Stripe then changes the subscription before it goes on. Checked in Stripe test mode on 2026-12-30. */
    public function hasPhaseAt(Subscription $subscription, int $time): bool
    {
        return $this->nextPhase($subscription, $time - 1, $time) !== null;
    }

    /**
     * The next step of pause_schedules happens at its time.
     *
     * @param  string|null  $only  Refuses another one: pause or resume.
     */
    public function passPause(string $id, ?string $only = null): void
    {
        $schedule = $this->onAnyAccount($id);
        $subscription = $this->subscription($schedule);
        $next = $subscription === null ? null : PauseSchedules::next($schedule, $subscription);
        if ($subscription === null || $next === null || ($only !== null && $next[0] !== $only)) {
            throw new StripeFakeException("The schedule {$id} has no ".($only ?? 'pause')." that comes next. Its status is {$schedule->text('status')}.");
        }
        if ($only !== null) { // Whatever comes before it happens too.
            $this->passUntil($schedule, $subscription, $next[1]);
            $next = PauseSchedules::next($schedule, $subscription);
        }
        if ($next !== null) {
            $this->takeStep($schedule, $subscription, clone $schedule, max($next[1], $subscription->now()));
        }
        if ($only !== null) {
            $this->renewals->pass($subscription, $subscription->now() + self::HOUR); // An invoice for the pause waits that long.
        }
    }

    /** The periods and phases until a time. Those that begin at it come after a pause, and a phase comes before a subscription goes on. */
    private function passUntil(Record $schedule, Subscription $subscription, int $time): void
    {
        while ($subscription->phaseEnd !== null && ($subscription->phaseEnd < $time || ($subscription->phaseEnd === $time && $subscription->status === 'paused' && $this->hasPhaseAt($subscription, $time)))) {
            $this->endPhase($schedule->id);
        }
        while ($subscription->status !== 'paused' && ! $subscription->hasEnded() && $subscription->periodEnd < $time) {
            $subscription->status === 'trialing' ? $this->renewals->endTrial($subscription) : $this->renewals->renew($subscription);
        }
        $this->renewals->pass($subscription, $time);
    }

    /** What an update wants to happen at once. */
    private function pauseNow(Record $schedule, Subscription $subscription, Record $before): bool
    {
        $next = PauseSchedules::next($schedule, $subscription);
        if ($next === null || $next[0] === 'settle' || $next[1] > $subscription->now()) {
            return false;
        }
        if ($next[0] === 'pause') {
            Subscriptions::ensureCanPause($subscription);
        }
        $this->takeStep($schedule, $subscription, $before, $subscription->now());

        return true;
    }

    /**
     * Pauses the subscription, or lets it go on.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause/schedules
     *
     * @param  Record  $before  The schedule as it was, to tell what changed.
     * @param  Subscription|null  $previous  The subscription as it was, when a phase began at the same time.
     */
    private function takeStep(Record $schedule, Subscription $subscription, Record $before, int $time, ?Subscription $previous = null): void
    {
        $entry = PauseSchedules::of($schedule->values);
        $step = PauseSchedules::next($schedule, $subscription)[0] ?? null;
        if ($entry === null || $step === null) {
            return;
        }
        $subscription->moveTo($time);
        $wasBusy = $this->isBusy;
        $this->isBusy = true;
        try {
            match ($step) {
                'pause' => $this->pause($schedule, $subscription, $before, PauseSchedules::termsOf($entry['pause']), $entry['resume'] === null),
                'resume' => $this->resume($schedule, $subscription, $before, $entry['resume'] ?? [], $previous ?? clone $subscription),
                'settle' => $this->settlePause($schedule, $subscription, $before),
            };
        } finally {
            $this->isBusy = $wasBusy;
        }
    }

    private function pause(Record $schedule, Subscription $subscription, Record $before, PauseTerms $terms, bool $isLast): void
    {
        $previous = clone $subscription;
        try {
            Subscriptions::ensureCanPause($subscription);
        } catch (StripeError $error) {
            PauseSchedules::mark($schedule, 'pause', 'error', message: $error->getMessage());
            $this->events->changed('subscription_schedule.updated', $before, $schedule);

            return;
        }
        $isOver = $isLast && self::isOver($schedule, $subscription);
        if ($isOver) {
            $this->announceEnd($schedule, $subscription);
        }
        if ($isLast) {
            $this->planEnd($schedule, $subscription);
        }
        $this->pauses->pause($subscription, $terms, isLater: true, before: $previous, tell: function () use ($schedule, $subscription, $before, $isOver): void {
            PauseSchedules::mark($schedule, 'pause', 'succeeded');
            $this->tellOfStep($schedule, $subscription, $before, $isOver);
        });
        if ($isOver) {
            $this->events->record('subscription_schedule.released', $schedule);
        }
    }

    /** @param  array<string, mixed>  $resume */
    private function resume(Record $schedule, Subscription $subscription, Record $before, array $resume, Subscription $previous): void
    {
        $isOver = self::isOver($schedule, $subscription);
        $this->planEnd($schedule, $subscription);
        $tell = function (string $status, ?string $code = null, ?string $message = null) use ($schedule, $subscription, $before, $isOver): void {
            PauseSchedules::mark($schedule, 'resume', $status, $code, $message);
            $this->tellOfStep($schedule, $subscription, $before, $isOver);
        };
        try {
            $this->pauses->goOn($subscription, PauseSchedules::change($subscription, $resume), PauseSchedules::isOnPayment($resume), null, $this->events->version(), $tell, $previous);
        } catch (StripeError $error) {
            $tell('error', 'missing_customer_source', $error->getMessage());
            $this->events->changed('customer.subscription.updated', $previous, $subscription);
        }
        if ($isOver) {
            $this->events->record('subscription_schedule.released', $schedule);
        }
    }

    /** A week before the end of the last phase. Not when it ends within a period, checked with a test clock. */
    private function announceEnd(Record $schedule, Subscription $subscription): void
    {
        $phases = self::phasesOf($schedule);
        $last = $phases[count($phases) - 1];
        if (($subscription->periodEnd === self::endOf($last) || $subscription->status === 'paused') && self::endOf($last) - self::WEEK >= self::startOf($last)) {
            $this->events->record('subscription_schedule.expiring', $schedule);
        }
    }

    /** Whether the last phase ends now too, which lets the subscription go. */
    private static function isOver(Record $schedule, Subscription $subscription): bool
    {
        $phases = self::phasesOf($schedule);

        return self::endOf($phases[count($phases) - 1]) <= $subscription->now() && $schedule->text('end_behavior') !== 'cancel';
    }

    /** A single event tells of the pause or resume and of the end of the schedule. Checked in Stripe test mode on 2026-12-30. */
    private function tellOfStep(Record $schedule, Subscription $subscription, Record $before, bool $isOver): void
    {
        if ($isOver) {
            $before->values['current_phase'] = null; // Without an event of its own.
            $this->letGo($subscription);
            $schedule->values = self::released($schedule, $subscription->now());
        }
        $this->events->changed('subscription_schedule.updated', $before, $schedule);
    }

    /** The last pause or resume is there, and the subscription ends with the schedule. */
    private function planEnd(Record $schedule, Subscription $subscription): void
    {
        $phases = self::phasesOf($schedule);
        if ($schedule->text('end_behavior') === 'cancel' && $this->current($schedule) === count($phases) - 1) {
            $subscription->cancelOn(self::endOf($phases[count($phases) - 1]));
        }
    }

    /** The subscription went on or its invoice was voided, which Stripe writes on the schedule only once time goes on. Checked in Stripe test mode on 2026-12-30. */
    private function settlePause(Record $schedule, Subscription $subscription, Record $before): void
    {
        $subscription->status === 'paused'
            ? PauseSchedules::mark($schedule, 'resume', 'error', 'subscription_pause_invoice_voided', 'The invoice with which the subscription was to go on is void.')
            : PauseSchedules::mark($schedule, 'resume', 'succeeded');
        $this->events->changed('subscription_schedule.updated', $before, $schedule);
    }

    /**
     * The first phase of a subscription that begins after a time, and not after another. A preview goes through it without changing anything.
     *
     * @param  Record|null  $planned  The schedule as it would be. Null when it is as it is.
     * @return array{start: int, changes: array<string, mixed>, fees: list<mixed>}|null What an update of the subscription would have, and what it bills once.
     */
    public function nextPhase(Subscription $subscription, int $after, int $until, ?Record $planned = null): ?array
    {
        $schedule = $planned ?? ($subscription->schedule === null ? null : $this->library->record('subscription_schedule', $subscription->schedule, $subscription->account));
        if ($schedule === null || $schedule->text('status') !== 'active') {
            return null;
        }
        foreach (self::phasesOf($schedule) as $place => $phase) {
            $start = self::startOf($phase);
            if ($start > $after && $start <= $until) {
                $trial = is_int($phase['trial_end'] ?? null) ? ['trial_end' => (string) $phase['trial_end']] : [];

                return ['start' => $start, 'changes' => $this->changes($schedule, $phase, $subscription, $place) + ['proration_behavior' => $phase['proration_behavior']] + $trial + $this->restart($schedule, $phase, $this->events->version()), 'fees' => $this->fees($phase)];
            }
        }

        return null;
    }

    /**
     * What a schedule that waits begins with. Nothing changes.
     *
     * @return array{Subscription, Customer, list<InvoiceLine>}
     */
    public function beginning(Record $schedule, ApiVersion $version): array
    {
        return $this->subscriptions->planInSchedule($this->opening($schedule, $version), BillingMode::shown($schedule->values) ?? BillingMode::usual($version), self::startsAt($schedule), $schedule->account, $version);
    }

    /**
     * What a schedule would be with the details that a preview gives, or a new one. Nothing changes.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-schedule_details
     *
     * @return array{Record, string} With how the change is prorated.
     */
    public function planned(?Record $schedule, Customer $customer, RecordedRequest $request, ApiVersion $version): array
    {
        $details = $request->params['schedule_details'] ?? null;
        $details = is_array($details) ? $details : [];
        try {
            $given = $this->read($request->through('POST', self::PATH.'/{id}', array_diff_key($details, ['billing_mode' => 1])), $version, 'POST '.self::PATH.'/{id}');
            $now = $schedule === null ? $customer->now() : $this->subscription($schedule)?->now() ?? $this->now($schedule);
            if ($schedule === null) {
                $phases = self::entries($given['phases'] ?? null);
                $mode = BillingMode::read(Parameters::ofPage($request->through('POST', self::PATH, $details)), $version);
                $schedule = $this->make($request->account(), $customer->id, $given, $mode, $now);
                $start = self::time($phases[0]['start_date'] ?? throw StripeError::billingRule('The first phase of a new schedule needs a start_date.'), $now);
                $schedule->values['phases'] = $this->phases($phases, $start, $schedule, $request, $version, $now);
                $schedule->values['pause_schedules'] = PauseSchedules::read($given['pause_schedules'] ?? null, null, max($now, $start), null);
                PauseSchedules::ensureFits($schedule->values, max($now, $start), null);
            } else {
                $schedule = clone $schedule;
                $schedule->values['end_behavior'] = $given['end_behavior'] ?? $schedule->values['end_behavior'];
                $schedule->values['phases'] = isset($given['phases']) ? $this->newPhases($schedule, self::entries($given['phases']), $now, $request, $version) : $schedule->values['phases'];
                if (array_key_exists('pause_schedules', $given)) {
                    $schedule->values['pause_schedules'] = PauseSchedules::read($given['pause_schedules'], $schedule, $now, $this->subscription($schedule));
                }
                PauseSchedules::ensureFits($schedule->values, $now, $this->subscription($schedule));
            }
            PhaseShares::ensureFit($schedule->values, $schedule->account);
        } catch (StripeError $error) {
            throw $error->inside('schedule_details');
        }

        return [$schedule, is_string($given['proration_behavior'] ?? null) ? $given['proration_behavior'] : 'create_prorations'];
    }

    /**
     * What the phase that runs changes about its subscription after an update of the schedule. A preview does the same without changing anything.
     *
     * @return array<string, mixed>
     */
    public function changesNow(Record $schedule, Subscription $subscription, string $proration): array
    {
        [$place, $phase] = self::running($schedule, $subscription->now());
        $changes = $this->changes($schedule, $phase, $subscription, $place);

        return $subscription->status === 'paused' ? $changes : $changes + ['proration_behavior' => $proration] + self::newTrial($subscription, $phase, $subscription->now());
    }

    /** @return array{int, Phase} The phase in which a time is, with its place. */
    private static function running(Record $schedule, int $now): array
    {
        $phases = self::phasesOf($schedule);
        $place = 0;
        while (isset($phases[$place + 1]) && self::endOf($phases[$place]) <= $now) {
            $place++;
        }

        return [$place, $phases[$place]];
    }

    private function passPhase(Record $schedule, Subscription $subscription): void
    {
        $phases = self::phasesOf($schedule);
        $place = $this->current($schedule);
        $end = self::endOf($phases[$place]);
        $next = $phases[$place + 1] ?? null;
        while (! $subscription->hasEnded()) {
            $step = PauseSchedules::next($schedule, $subscription);
            $renewal = $subscription->status === 'paused' ? PHP_INT_MAX : $subscription->periodEnd;
            if ($step !== null && $step[1] <= min($renewal, $end) && ($step[1] < $end || $step[0] !== 'resume' || $next === null)) {
                $this->takeStep($schedule, $subscription, clone $schedule, max($step[1], $subscription->now()));
            } elseif ($renewal < $end) {
                $this->renewals->renew($subscription);
            } else {
                break;
            }
        }
        if ($subscription->hasEnded() || $schedule->text('status') !== 'active') {
            return;
        }
        if ($next !== null) {
            $isOver = self::endOf($next) === self::startOf($next); // As the customer portal makes it, compared with Stripe on 2026-12-30.
            if ($isOver) {
                $this->events->record('subscription_schedule.expiring', $schedule);
            }
            $this->enter($schedule, $subscription, $next, $place + 1);
            if ($isOver) {
                $this->leaves($schedule, $subscription, $end);
            }

            return;
        }
        $this->announceEnd($schedule, $subscription);
        if ($schedule->text('end_behavior') === 'cancel' && $subscription->status === 'paused') { // Checked in Stripe test mode on 2026-12-30.
            $this->renewals->end($subscription);
            $schedule->values['current_phase'] = null; // Without an event of its own.
            $this->endAsCanceled($schedule, $end);

            return;
        }
        if ($schedule->text('end_behavior') === 'cancel') {
            $this->renewals->end($subscription);
            $this->endAsCompleted($schedule, $end);

            return;
        }
        if ($subscription->periodEnd === $end && $subscription->status !== 'paused') {
            $this->renewals->renew($subscription, atItsStart: fn () => $this->letGo($subscription));
        } else {
            $this->renewals->pass($subscription, $end);
            $this->leaves($schedule, $subscription, $end);

            return;
        }
        $schedule->values['current_phase'] = null; // Without an event of its own.
        $this->endAsReleased($schedule, clone $schedule, $end);
    }

    /** The subscription goes on by itself. */
    private function leaves(Record $schedule, Subscription $subscription, int $at): void
    {
        $before = clone $subscription;
        $this->letGo($subscription);
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $schedule->values['current_phase'] = null; // Without an event of its own.
        $this->endAsReleased($schedule, clone $schedule, $at);
    }

    /** @param  Phase  $phase */
    private function enter(Record $schedule, Subscription $subscription, array $phase, int $place): void
    {
        $version = $this->events->version();
        $start = self::startOf($phase);
        $trial = is_int($phase['trial_end'] ?? null) ? ['trial_end' => (string) $phase['trial_end']] : [];
        $restart = $this->restart($schedule, $phase, $version);
        $params = $this->changes($schedule, $phase, $subscription, $place) + ['proration_behavior' => $phase['proration_behavior']] + $trial + $restart;
        $schedule->values['current_phase'] = ['end_date' => $phase['end_date'], 'start_date' => $start];
        $subscription->phaseEnd = self::endOf($phase);
        $price = $this->catalogue->price($this->priceOf($phase), $schedule->account);
        if ($subscription->status === 'paused') { // What it changes counts once the subscription goes on. Checked in Stripe test mode on 2026-12-30.
            $this->renewals->pass($subscription, $start);
            $step = PauseSchedules::next($schedule, $subscription);
            $previous = clone $subscription;
            $change = fn () => $this->subscriptions->changeInSchedule($subscription, $this->changes($schedule, $phase, $subscription, $place), $version, $this->fees($phase));
            if ($step === null || $step[0] !== 'resume' || $step[1] > $start) {
                $change();

                return;
            }
            $this->events->without('customer.subscription.updated', $change); // A single event tells of the phase and the resume.
            $this->takeStep($schedule, $subscription, clone $schedule, $start, $previous);

            return;
        }
        if ($trial === [] && $restart === [] && $subscription->periodEnd === $start && $price?->recurring === $subscription->items[0]->price->recurring) {
            $this->renewals->renew($subscription, atItsStart: fn () => $this->subscriptions->changeWithPeriod($subscription, $params, $this->fees($phase), $version));
        } else {
            $this->renewals->pass($subscription, $start);
            $this->subscriptions->changeInSchedule($subscription, $params, $version, $this->fees($phase));
            $this->renewals->pass($subscription, max($start, $subscription->now()) + self::HOUR);
        }
    }

    /**
     * What a phase that starts a new billing period says about it, as an update of a subscription takes it.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules/use-cases#resetting-the-billing-cycle-anchor
     *
     * @param  Phase  $phase
     * @return array<string, mixed>
     */
    private function restart(Record $schedule, array $phase, ApiVersion $version): array
    {
        if (($phase['billing_cycle_anchor'] ?? $schedule->map('default_settings')['billing_cycle_anchor'] ?? null) !== 'phase_start') {
            return [];
        }

        return ['billing_cycle_anchor' => $version->isBefore(ApiVersion::September2026) ? 'now' : ['type' => 'now']];
    }

    /** What an update of the schedule means for the subscription at this moment. */
    private function applyNow(Record $schedule, int $now, string $proration, ApiVersion $version): void
    {
        $subscription = $this->subscription($schedule);
        assert($subscription !== null);
        [, $phase] = self::running($schedule, $now);
        $schedule->values['current_phase'] = ['end_date' => $phase['end_date'], 'start_date' => $phase['start_date']];
        $subscription->phaseEnd = self::endOf($phase);
        $this->isBusy = true;
        try {
            $this->subscriptions->changeInSchedule($subscription, $this->changesNow($schedule, $subscription, $proration), $version);
        } finally {
            $this->isBusy = false;
        }
    }

    private function begin(Record $schedule, int $now, ApiVersion $version): Subscription
    {
        $phase = self::phasesOf($schedule)[0];
        $subscription = $this->subscriptions->startInSchedule($this->opening($schedule, $version), $schedule->id, BillingMode::shown($schedule->values) ?? BillingMode::usual($version), $now, $schedule->account, $version);
        $subscription->phaseEnd = self::endOf($phase);
        $schedule->values = [
            'status' => 'active',
            'subscription' => $subscription->id,
            'current_phase' => ['end_date' => $phase['end_date'], 'start_date' => $phase['start_date']],
        ] + $schedule->values;

        return $subscription;
    }

    /** @return array<string, mixed> What the request for a new subscription would have. */
    private function opening(Record $schedule, ApiVersion $version): array
    {
        $phase = self::phasesOf($schedule)[0];

        return array_filter([
            'customer' => $schedule->text('customer'),
            'items' => self::itemsOf($phase),
            'add_invoice_items' => $this->fees($phase),
            'trial_end' => $phase['trial_end'] ?? null,
            'cancel_at' => $this->endsWith($schedule, 0) ? $phase['end_date'] : null,
            ...$this->terms($schedule, $phase, $version),
        ], fn (mixed $value): bool => $value !== null && $value !== [] && $value !== '');
    }

    /**
     * What a phase says about its subscription, as an endpoint for subscriptions takes it.
     *
     * @param  Phase  $phase
     * @return array<string, mixed>
     */
    private function terms(Record $schedule, array $phase, ApiVersion $version): array
    {
        $settings = $schedule->map('default_settings');
        $method = $phase['collection_method'] ?? $settings['collection_method'] ?? 'charge_automatically';
        $days = self::named($phase['invoice_settings'] ?? null)['days_until_due'] ?? self::named($settings['invoice_settings'] ?? null)['days_until_due'] ?? null;

        return [
            'automatic_tax' => self::taxTerms($phase, $settings),
            'collection_method' => $method,
            'days_until_due' => $method === 'send_invoice' ? $days : null,
            'default_payment_method' => $phase['default_payment_method'] ?? $settings['default_payment_method'] ?? null,
            'default_tax_rates' => array_map(fn (mixed $rate): string => $rate instanceof Record ? $rate->id : '', is_array($phase['default_tax_rates'] ?? null) ? $phase['default_tax_rates'] : []),
            'description' => $phase['description'] ?? $settings['description'] ?? '',
            'metadata' => $phase['metadata'] ?? [],
            ...PhaseShares::terms($phase, $settings),
            ...($this->hasOneCoupon($phase, $version) ? ['coupon' => $phase['coupon'] ?? null] : ['discounts' => self::sent($phase['discounts'] ?? [])]),
        ];
    }

    /**
     * Whether the discount of a phase is one coupon by itself, which it can be before 2025-03-31.basil.
     *
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/deprecate-singular-coupon-promotion-code
     *
     * @param  Phase  $phase
     */
    private function hasOneCoupon(array $phase, ApiVersion $version): bool
    {
        return $version->isBefore(ApiVersion::October2023) || ($version->isBefore(ApiVersion::March2025) && $phase['coupon'] !== null && count((array) $phase['discounts']) < 2);
    }

    /**
     * The difference between a phase and the subscription as it is.
     *
     * @param  Phase  $phase
     * @return array<string, mixed>
     */
    private function changes(Record $schedule, array $phase, Subscription $subscription, int $place): array
    {
        $version = $this->events->version();
        $left = self::itemsOf($phase);
        $items = $kept = [];
        foreach ($subscription->items as $item) {
            $same = array_filter($left, fn (array $one): bool => $one['price'] === $item->price->id);
            $match = array_key_first($same);
            if ($match === null) {
                $items[] = ['id' => $item->id, 'deleted' => 'true'] + ($item->isMetered() && $subscription->isClassic() ? ['clear_usage' => 'true'] : []);
            } else {
                $threshold = $left[$match]['billing_thresholds'] ?? null;
                $kept[] = ['id' => $item->id] + ($item->isMetered() ? [] : ['quantity' => $left[$match]['quantity'] ?? 1])
                    + ($threshold === null && $item->usageThreshold === null ? [] : ['billing_thresholds' => $threshold ?? ''])
                    // The next phase takes discounts and tax rates away that it does not have, but leaves the metadata. Checked in Stripe test mode on 2026-12-31.
                    + ($item->discounts === [] && ! isset($left[$match]['discounts']) ? [] : ['discounts' => $left[$match]['discounts'] ?? ''])
                    + ($item->taxRates === [] && ! isset($left[$match]['tax_rates']) ? [] : ['tax_rates' => $left[$match]['tax_rates'] ?? ''])
                    + (isset($left[$match]['metadata']) ? ['metadata' => $left[$match]['metadata']] : []);
                unset($left[$match]);
            }
        }
        $terms = $this->terms($schedule, $phase, $version);
        $terms = [...array_diff_key($terms, array_flip(PhaseShares::NAMES)), ...PhaseShares::changes($terms, $subscription)];
        $terms['default_tax_rates'] = $terms['default_tax_rates'] === [] ? '' : $terms['default_tax_rates'];
        $wanted = array_key_exists('coupon', $terms) ? array_filter([$terms['coupon']]) : array_column(is_array($terms['discounts']) ? $terms['discounts'] : [], 'coupon');
        if ($wanted === array_map(fn (Discount $discount): string => $discount->coupon->id, $subscription->discounts)) {
            unset($terms['discounts'], $terms['coupon']);
        } elseif (($terms['discounts'] ?? null) === []) {
            $terms['discounts'] = '';
        } elseif (array_key_exists('coupon', $terms)) {
            $terms['coupon'] ??= '';
        }
        $end = $this->endsWith($schedule, $place) ? $phase['end_date'] : null;
        $cancels = $end === $subscription->cancelAt ? [] : ['cancel_at' => $end ?? ''];

        return array_filter(['items' => [...$items, ...$kept, ...array_values($left)], ...$terms, ...$cancels], fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * What a phase bills again and again, as the items of a subscription take it.
     *
     * @param  Phase  $phase
     * @return list<array<array-key, mixed>>
     */
    private static function itemsOf(array $phase): array
    {
        return array_map(
            fn (array $item): array => array_filter(['tax_rates' => self::ids($item['tax_rates'] ?? null), 'discounts' => self::sent($item['discounts'] ?? null)] + $item, fn (mixed $value): bool => $value !== null && $value !== []),
            self::entries($phase['items'] ?? null),
        );
    }

    /**
     * What a phase bills once, as add_invoice_items takes it.
     *
     * @param  Phase  $phase
     * @return list<mixed>
     */
    private function fees(array $phase): array
    {
        return array_map(
            fn (mixed $fee): mixed => is_array($fee) ? array_filter(array_intersect_key(['tax_rates' => self::ids($fee['tax_rates'] ?? null), 'discounts' => self::sent($fee['discounts'] ?? null)] + $fee, ['price' => 1, 'discounts' => 1, 'quantity' => 1, 'tax_rates' => 1, 'metadata' => 1]), fn (mixed $value): bool => $value !== null && $value !== []) : $fee,
            array_values(is_array($phase['add_invoice_items'] ?? null) ? $phase['add_invoice_items'] : []),
        );
    }

    /** Stripe writes the end on the subscription once no pause and no resume is ahead. Checked in Stripe test mode on 2026-12-30. */
    private function endsWith(Record $schedule, int $place): bool
    {
        return $schedule->text('end_behavior') === 'cancel' && ! isset(self::phasesOf($schedule)[$place + 1]) && ! PauseSchedules::isAhead($schedule);
    }

    /**
     * The application changed or ended the subscription by itself, and the schedule follows. Other items or another trial split the phase that
     * runs, and the phases before it are gone. So does any change once the trial of the phase is over. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules#updating-a-subscription-with-a-schedule
     */
    private function follow(Subscription $subscription): void
    {
        $schedule = $this->library->record('subscription_schedule', (string) $subscription->schedule, $subscription->account);
        if ($schedule === null || $schedule->text('status') !== 'active') {
            return;
        }
        if ($this->isBusy && $subscription->taxStoppedFor === null) {
            return;
        }
        if ($subscription->hasEnded()) {
            $this->endAsCanceled($schedule, $subscription->now());

            return;
        }
        $this->followMode($subscription, $schedule);
        $phases = self::phasesOf($schedule);
        $place = $this->current($schedule);
        $now = $subscription->now();
        $new = $this->phaseOf($subscription, $now, self::endOf($phases[$place]), isChanged: true);
        $trial = is_int($phases[$place]['trial_end'] ?? null) ? $phases[$place]['trial_end'] : null;
        // The settings of the schedule follow, and a phase with settings of its own is split. Checked in Stripe test mode on 2026-12-30.
        $isTaxedOtherwise = self::isTaxedOtherwise($subscription, $schedule, $phases[$place]);
        $isSplit = ! $this->isBusy && (self::itemsIn($new) !== self::itemsIn($phases[$place]) || $new['trial_end'] !== $trial || ($isTaxedOtherwise && isset($phases[$place]['automatic_tax'])) || self::isSharedOtherwise($subscription, $schedule, $phases[$place]));
        $shares = $this->isBusy ? [] : self::sharesOf($subscription, $schedule);
        $isOther = array_diff_key($shares, array_filter($shares, fn (mixed $value, string $name): bool => $value === ($schedule->map('default_settings')[$name] ?? null), ARRAY_FILTER_USE_BOTH)) !== [];
        if (! $isSplit && ! $isTaxedOtherwise && ! $isOther) {
            return;
        }
        $before = clone $schedule;
        if ($isTaxedOtherwise) {
            $schedule->values['default_settings'] = ['automatic_tax' => self::tax($subscription->automaticTax, $subscription->taxStoppedFor)] + $schedule->map('default_settings');
        }
        $schedule->values['default_settings'] = $shares + $schedule->map('default_settings');
        if ($isSplit) {
            $old = self::startOf($phases[$place]) < $now ? [self::cutTo($phases[$place], $now)] : [];
            array_splice($phases, 0, $place + 1, [...$old, $new]);
            $schedule->values['phases'] = $phases;
            $schedule->values['current_phase'] = ['end_date' => $new['end_date'], 'start_date' => $now];
        }
        $this->events->changed('subscription_schedule.updated', $before, $schedule);
    }

    /**
     * What the settings of a schedule say about fees, transfers and thresholds when they follow the subscription.
     *
     * @return array<string, mixed>
     */
    private static function sharesOf(Subscription $subscription, Record $schedule): array
    {
        $settings = self::named($schedule->map('default_settings')['invoice_settings'] ?? null);
        $isOfAccount = $subscription->shared->onBehalfOf !== null || (self::named($settings['issuer'] ?? null)['type'] ?? null) === 'account';

        return [...PhaseShares::of($subscription), ...($isOfAccount ? ['invoice_settings' => ['issuer' => $subscription->issuer] + $settings] : [])];
    }

    /**
     * Whether the fee or the transfer of the subscription was changed and not in the schedule. A phase of its own begins then, and not for a threshold or on_behalf_of. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  Phase  $phase  That runs.
     */
    private static function isSharedOtherwise(Subscription $subscription, Record $schedule, array $phase): bool
    {
        return array_diff_key(PhaseShares::changes(PhaseShares::terms($phase, $schedule->map('default_settings')), $subscription), ['billing_thresholds' => 1, 'on_behalf_of' => 1]) !== [];
    }

    /**
     * Invoices for a connected account come from that account, unless the request says otherwise.
     *
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function withIssuer(array $settings): array
    {
        $given = self::named($settings['invoice_settings'] ?? null);
        if (! array_key_exists('on_behalf_of', $settings) || isset($given['issuer'])) {
            return $settings;
        }
        $account = is_string($settings['on_behalf_of']) ? $settings['on_behalf_of'] : null;

        return ['invoice_settings' => ['issuer' => (new SharedRevenue($account))->issuer()] + $given] + $settings;
    }

    /**
     * The part of a phase that is over.
     *
     * @param  Phase  $phase
     * @return Phase
     */
    private static function cutTo(array $phase, int $now): array
    {
        $trial = is_int($phase['trial_end'] ?? null) ? min($phase['trial_end'], $now) : null;

        return ['end_date' => $now, 'trial_end' => $trial, ...($trial === $now ? ['trial' => true] : [])] + $phase;
    }

    /** @link https://docs.stripe.com/billing/subscriptions/billing-mode "Stripe also updates the subscription schedule's billing_mode automatically." */
    private function followMode(Subscription $subscription, Record $schedule): void
    {
        if (BillingMode::shown($schedule->values) !== $subscription->mode) {
            $before = clone $schedule;
            $schedule->values['billing_mode'] = $subscription->mode->toArray($subscription->modeSince);
            $this->events->changed('subscription_schedule.updated', $before, $schedule);
        }
    }

    /**
     * Whether automatic tax was switched on or off for the subscription and not in the schedule.
     *
     * @param  Phase  $phase  That runs.
     */
    private static function isTaxedOtherwise(Subscription $subscription, Record $schedule, array $phase): bool
    {
        $tax = self::tax($subscription->automaticTax, $subscription->taxStoppedFor);
        $shown = self::named($phase['automatic_tax'] ?? $schedule->map('default_settings')['automatic_tax'] ?? null);

        return ($shown['enabled'] ?? false) !== $tax['enabled'] || ($shown['liability'] ?? null) !== $tax['liability'] || ($tax['disabled_reason'] !== null && $tax['disabled_reason'] !== ($shown['disabled_reason'] ?? null));
    }

    /** @return array{disabled_reason: string|null, enabled: bool, liability: array{type: string, account?: string}|null} */
    private static function tax(?AutomaticTax $tax, ?string $stoppedFor = null): array
    {
        $shown = AutomaticTax::show($tax, $stoppedFor);

        return ['disabled_reason' => $shown['disabled_reason'], 'enabled' => $shown['enabled'], 'liability' => $shown['liability']];
    }

    /**
     * A phase that does not say takes it from the settings of the schedule.
     *
     * @param  Phase  $phase
     * @param  array<array-key, mixed>  $settings
     */
    private static function isTaxed(array $phase, array $settings): bool
    {
        return (self::named($phase['automatic_tax'] ?? $settings['automatic_tax'] ?? null)['enabled'] ?? false) === true;
    }

    /**
     * @param  Phase  $phase
     * @param  array<array-key, mixed>  $settings
     * @return array<string, mixed>
     */
    private static function taxTerms(array $phase, array $settings): array
    {
        if (! self::isTaxed($phase, $settings)) {
            return ['enabled' => 'false'];
        }
        $liability = self::named($phase['automatic_tax'] ?? $settings['automatic_tax'] ?? null)['liability'] ?? null;

        return ['enabled' => 'true'] + (is_array($liability) ? ['liability' => $liability] : []);
    }

    /**
     * Stripe looks at every phase at once, also at those that come much later. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/tax/subscriptions
     *
     * @param  array<string, mixed>  $values  Of the schedule.
     */
    private function ensureTaxFits(array $values, Customer $owner, int $now): void
    {
        $settings = self::named($values['default_settings'] ?? null);
        $taxed = array_filter(self::entries($values['phases'] ?? null), fn (array $phase): bool => self::isTaxed(Library::named($phase), $settings) && self::endOf(Library::named($phase)) > $now);
        if ($taxed === []) {
            return;
        }
        $tax = $this->taxRates->switchedOn();
        foreach ($taxed as $phase) {
            foreach ([...self::entries($phase['items'] ?? null), ...self::entries($phase['add_invoice_items'] ?? null)] as $item) {
                $price = $this->catalogue->price(is_string($item['price'] ?? null) ? $item['price'] : '', $owner->account);
                if ($price !== null) {
                    $tax->ensureFitsPrice($price, [...self::ids($phase['default_tax_rates'] ?? null), ...self::ids($item['tax_rates'] ?? null)] !== []);
                }
            }
        }
        foreach ($taxed as $phase) {
            $card = $phase['default_payment_method'] ?? $settings['default_payment_method'] ?? null;
            $tax->at($owner, is_string($card) ? $card : null)->ensureLocated();
        }
    }

    private function letGo(Subscription $subscription): void
    {
        $subscription->schedule = $subscription->phaseEnd = null;
    }

    private function endAsCanceled(Record $schedule, int $now): void
    {
        $before = clone $schedule;
        $schedule->values = ['status' => 'canceled', 'canceled_at' => $now, 'current_phase' => null] + $schedule->values;
        $this->events->changed('subscription_schedule.canceled', $before, $schedule);
    }

    private function endAsCompleted(Record $schedule, int $now): void
    {
        $schedule->values['current_phase'] = null; // Without an event of its own.
        $before = clone $schedule;
        $schedule->values = ['status' => 'completed', 'completed_at' => $now] + $schedule->values;
        $this->events->changed('subscription_schedule.updated', $before, $schedule);
        $this->events->record('subscription_schedule.completed', $schedule);
        $before = clone $schedule;
        $schedule->values['canceled_at'] = $now;
        $this->events->changed('subscription_schedule.canceled', $before, $schedule);
    }

    private function endAsReleased(Record $schedule, Record $before, int $now): void
    {
        $schedule->values = self::released($schedule, $now);
        $this->events->changed('subscription_schedule.updated', $before, $schedule);
        $this->events->record('subscription_schedule.released', $schedule);
    }

    /** @return array<string, mixed> */
    private static function released(Record $schedule, int $now): array
    {
        return [
            'status' => 'released',
            'released_at' => $now,
            'released_subscription' => $schedule->text('subscription'),
            'subscription' => null,
            'current_phase' => null,
        ] + $schedule->values;
    }

    /**
     * The phases as Stripe shows them, one after the other.
     *
     * @param  list<array<array-key, mixed>>  $given
     * @return list<Phase>
     */
    private function phases(array $given, int $start, Record $schedule, RecordedRequest $request, ApiVersion $version, ?int $now = null): array
    {
        $phases = [];
        $anchor = $this->subscription($schedule)?->anchor() ?? $start;
        foreach ($given as $place => $phase) {
            $refuse = fn (string $what): UnsupportedRequest => UnsupportedRequest::detail($request->method, $request->path, "phases[{$place}][{$what}]");
            foreach (array_keys($phase) as $name) {
                if (! in_array($name, self::IN_PHASE, true)) {
                    throw $refuse((string) $name);
                }
            }
            $items = [];
            foreach (self::entries($phase['items'] ?? null) as $number => $item) {
                $items[] = $this->item($item, "phases[{$place}][items][{$number}]", $schedule->account, $request, isRecurring: true);
            }
            if ($items === []) {
                throw StripeError::missingParameter("phases[{$place}][items]");
            }
            $price = $this->catalogue->price($items[0]['price'], $schedule->account);
            assert($price !== null);
            $isLast = ! isset($given[$place + 1]);
            $end = $this->end($phase, $start, $anchor, $price, $isLast, $now ?? $this->now($schedule));
            if ($end <= $start && ($phase['end_date'] ?? null) !== 'now') {
                throw StripeError::billingRule('A phase has to end after it starts.');
            }
            $trial = ($phase['trial'] ?? false) === true ? $end : (isset($phase['trial_end']) ? self::time($phase['trial_end'], $now ?? $this->now($schedule)) : null); // An update also takes now, so it comes as text.
            if ($trial !== null && ($trial <= $start || $trial > $end)) {
                throw StripeError::billingRule('The trial_end of a phase has to be within that phase.'); // Checked in Stripe test mode on 2026-12-29.
            }
            if ($trial !== null && ($phase['billing_cycle_anchor'] ?? $schedule->map('default_settings')['billing_cycle_anchor'] ?? null) === 'phase_start') { // Checked in Stripe test mode on 2026-12-30.
                throw StripeError::billingRule('A phase with a trial takes no billing_cycle_anchor=phase_start.');
            }
            $fees = [];
            foreach (self::entries($phase['add_invoice_items'] ?? null) as $number => $fee) {
                $fees[] = $this->item($fee, "phases[{$place}][add_invoice_items][{$number}]", $schedule->account, $request, isRecurring: false)
                    + ['discountable' => true, 'period' => ['end' => ['type' => 'min_item_period_end'], 'start' => ['type' => 'max_item_period_start']]];
            }
            if (isset($phase['coupon'], $phase['discounts'])) {
                throw StripeError::refusedValue('A phase takes a coupon or discounts, not both.', "phases[{$place}][coupon]"); // Checked in Stripe test mode on 2026-12-30.
            }
            // Stripe shows a coupon in both ways. Checked in Stripe test mode with 2023-10-16 on 2026-12-28.
            $discounts = isset($phase['coupon']) ? [['coupon' => $phase['coupon']]] : $phase['discounts'] ?? null;
            $settings = $phase['invoice_settings'] ?? null;
            $phases[] = [
                'add_invoice_items' => $fees,
                ...array_fill_keys(PhaseShares::NAMES, null),
                ...$this->shares->read($phase, "phases[{$place}]"),
                ...(isset($phase['automatic_tax']) ? ['automatic_tax' => self::tax($this->taxRates->automaticIn($phase, $request))] : []),
                'billing_cycle_anchor' => $phase['billing_cycle_anchor'] ?? null,
                'collection_method' => $phase['collection_method'] ?? null,
                'coupon' => $phase['coupon'] ?? null,
                'currency' => $price->currency,
                'default_payment_method' => $phase['default_payment_method'] ?? null,
                'default_tax_rates' => $this->taxRates->named(is_array($phase['default_tax_rates'] ?? null) ? $phase['default_tax_rates'] : [], $schedule->account, "phases[{$place}][default_tax_rates]"),
                'description' => $phase['description'] ?? null,
                'discounts' => self::discounts($discounts),
                'end_date' => $end,
                'invoice_settings' => is_array($settings) ? $settings + ['issuer' => null] : null,
                'items' => $items,
                'metadata' => $phase['metadata'] ?? [],
                'proration_behavior' => $phase['proration_behavior'] ?? 'create_prorations',
                'start_date' => $start,
                ...(($phase['trial'] ?? null) === true ? ['trial' => true] : []),
                'trial_end' => $trial,
            ];
            $start = $end;
        }

        return $phases;
    }

    /**
     * @param  array<array-key, mixed>  $phase
     * @param  int  $anchor  A phase from 28 February ends on 31 March when the first one began on a 31st. Checked with a test clock on 2027-01-31.
     */
    private function end(array $phase, int $start, int $anchor, Price $price, bool $isLast, int $now): int
    {
        if (isset($phase['end_date'])) {
            return self::time($phase['end_date'], $now);
        }
        $duration = $phase['duration'] ?? null;
        if (is_array($duration) && is_string($duration['interval'] ?? null)) {
            return Price::after($start, $duration['interval'], is_int($duration['interval_count'] ?? null) ? $duration['interval_count'] : 1, $anchor);
        }
        $periods = $phase['iterations'] ?? ($isLast ? 1 : throw StripeError::billingRule('Every phase but the last needs an end_date or a duration.'));

        return $price->periodEnd($start, is_int($periods) ? $periods : 1, $anchor);
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array{price: string, quantity?: int, metadata: mixed, tax_rates: list<Record>, discounts: list<array<string, mixed>>}
     */
    private function item(array $given, string $param, ?string $account, RecordedRequest $request, bool $isRecurring): array
    {
        if (isset($given['price_data'])) {
            $price = $this->catalogue->priceFromData(Parameters::inside($request, "{$param}[price_data]"), $account);
            $price->isOfSchedule = true;
        } else {
            $id = is_string($given['price'] ?? null) ? $given['price'] : throw ($isRecurring ? StripeError::refusedValue('All phase `items` must pass one of plan, price, or price_data.') : StripeError::missingParameter("{$param}[price]"));
            $price = $this->catalogue->price($id, $account) ?? throw StripeError::noSuchPrice($id, "{$param}[price]");
        }
        if (($price->recurring !== null) !== $isRecurring) {
            throw StripeError::refusedValue($isRecurring ? "The price {$price->id} is for one payment. A phase takes recurring prices." : "The price {$price->id} is recurring. add_invoice_items takes prices for one payment.", "{$param}[price]");
        }

        if ($price->isMetered() && isset($given['quantity'])) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::billingRule("The price {$price->id} is billed by usage, so it takes no quantity.");
        }

        return [
            'price' => $price->id,
            ...($price->isMetered() ? [] : ['quantity' => is_int($given['quantity'] ?? null) ? $given['quantity'] : 1]),
            ...(isset($given['billing_thresholds']) ? ['billing_thresholds' => PhaseShares::ofItem($given['billing_thresholds'], "{$param}[billing_thresholds]")] : []),
            'metadata' => $given['metadata'] ?? [],
            'tax_rates' => $this->taxRates->named(is_array($given['tax_rates'] ?? null) ? $given['tax_rates'] : [], $account, "{$param}[tax_rates]"),
            'discounts' => self::discounts($given['discounts'] ?? null),
        ];
    }

    /**
     * The phase that a subscription is in.
     *
     * @param  bool  $isChanged  Whether the application has changed the subscription.
     * @return Phase
     */
    private function phaseOf(Subscription $subscription, int $start, int $end, bool $isChanged = false): array
    {
        $trial = $subscription->isTrialPeriod() && $subscription->trialEnd > $start ? $subscription->trialEnd : null;

        return [
            'add_invoice_items' => [],
            ...PhaseShares::of($subscription),
            ...($isChanged ? [] : ['billing_thresholds' => null, 'transfer_data' => null]), // Stripe leaves these to the settings. Checked in Stripe test mode on 2026-12-30.
            'automatic_tax' => self::tax($subscription->automaticTax, $subscription->taxStoppedFor),
            'collection_method' => $isChanged ? $subscription->collectionMethod : null,
            'coupon' => count($subscription->discounts) === 1 ? $subscription->discounts[0]->coupon->id : null,
            'currency' => $subscription->currency,
            'default_payment_method' => $subscription->defaultPaymentMethod,
            'default_tax_rates' => $subscription->taxRates,
            'discounts' => array_map(fn (Discount $discount): array => ['coupon' => $discount->coupon->id, 'discount' => null, 'promotion_code' => null], $subscription->discounts),
            'end_date' => $end,
            'invoice_settings' => $isChanged || $subscription->shared->onBehalfOf !== null ? ['days_until_due' => $subscription->daysUntilDue, 'issuer' => $subscription->issuer] : null,
            'items' => array_map(fn (SubscriptionItem $item): array => [
                'price' => $item->price->id, ...($item->usageThreshold === null ? [] : ['billing_thresholds' => ['usage_gte' => $item->usageThreshold]]), ...($item->isMetered() ? [] : ['quantity' => $item->quantity]), 'metadata' => $item->metadata, 'tax_rates' => $item->taxRates,
                'discounts' => array_map(fn (Discount $discount): array => ['coupon' => $discount->coupon->id, 'discount' => null, 'promotion_code' => null], $item->discounts),
            ], $subscription->items),
            'metadata' => [],
            'proration_behavior' => 'create_prorations',
            'start_date' => $start,
            ...($trial === $end ? ['trial' => true] : []),
            'trial_end' => $trial,
        ];
    }

    /** @return array<string, mixed> */
    private function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $given = Input::read($request, $version, $endpoint);
        $refuse = fn (string $what): UnsupportedRequest => UnsupportedRequest::detail($request->method, $request->path, $what);
        foreach (array_keys($given) as $name) {
            if (! in_array($name, self::HANDLED, true)) {
                throw $refuse("the {$name} parameter");
            }
        }
        foreach (self::named($given['default_settings'] ?? null) as $name => $value) {
            if (! in_array($name, self::SETTINGS, true)) {
                throw $refuse("default_settings[{$name}]");
            }
        }
        if (is_array($given['default_settings'] ?? null) && isset($given['default_settings']['automatic_tax'])) {
            $given['default_settings']['automatic_tax'] = self::tax($this->taxRates->automaticIn($given['default_settings'], $request));
        }
        if (is_array($given['default_settings'] ?? null)) {
            $given['default_settings'] = $this->shares->read($given['default_settings'], 'default_settings') + $given['default_settings'];
        }
        // The specification lists these too, but Stripe takes neither. Checked in Stripe test mode with 2023-08-16 and 2026-12-16.endive on 2026-12-29.
        if (in_array($given['end_behavior'] ?? null, ['none', 'renew'], true)) {
            throw StripeError::billingRule('end_behavior has to be release or cancel.');
        }

        return $given;
    }

    private function subscription(Record $schedule): ?Subscription
    {
        $id = $schedule->text('subscription');

        return $id === null ? null : $this->billing->subscription($id, $schedule->account);
    }

    private function current(Record $schedule): int
    {
        $start = $schedule->map('current_phase')['start_date'] ?? null;

        return (int) array_search($start, array_column(self::phasesOf($schedule), 'start_date'), true);
    }

    private function ensureGoesOn(Record $schedule, string $what): void
    {
        if (! in_array($schedule->text('status'), ['active', 'not_started'], true)) {
            throw StripeError::billingRule("The schedule {$schedule->id} is {$schedule->text('status')}, so you cannot {$what} it.");
        }
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('subscription_schedule', $id, $request->account()) ?? throw StripeError::noSuch(404, 'subscription schedule', $id, 'id');
    }

    private function onAnyAccount(string $id): Record
    {
        return $this->library->onAnyAccount('subscription_schedule', $id)
            ?? throw new StripeFakeException("There is no subscription schedule '{$id}' in this test. Create it through stripe-php first.");
    }

    /**
     * What a quote starts on a later day.
     *
     * @link https://docs.stripe.com/quotes/create#start-date
     */
    public function startLater(Record $quote, Basket $basket, int $start, RecordedRequest $request, ApiVersion $version): Record
    {
        $data = $quote->map('subscription_data');
        $method = $quote->text('collection_method');
        $schedule = $this->make($quote->account, (string) $quote->text('customer'), [
            'default_settings' => array_filter([
                'automatic_tax' => self::tax($basket->automaticTax),
                'collection_method' => $method,
                'invoice_settings' => $method === 'send_invoice' ? array_intersect_key($quote->map('invoice_settings'), ['days_until_due' => 1]) : null,
                'description' => $data['description'] ?? null,
            ]),
        ], BillingMode::shown($data) ?? BillingMode::usual($version));
        $items = $fees = [];
        foreach ($basket->items() as $item) {
            $line = ['price' => $item->price->id, ...($item->price->isMetered() ? [] : ['quantity' => $item->quantity]), 'tax_rates' => array_column($item->taxRates, 'id'), 'discounts' => array_map(fn (Discount $discount): array => ['coupon' => $discount->coupon->id], $item->discounts)];
            if ($item->price->recurring === null) {
                $fees[] = $line;
            } else {
                $items[] = $line;
            }
        }
        $coupons = array_map(fn (Discount $discount): string => $discount->coupon->id, $basket->discounts);
        $schedule->values['phases'] = $this->phases([array_filter([
            'automatic_tax' => ['enabled' => $basket->automaticTax !== null],
            'billing_cycle_anchor' => 'automatic',
            'collection_method' => $method,
            'invoice_settings' => ['issuer' => ['type' => 'self']] + array_intersect_key($quote->map('invoice_settings'), ['days_until_due' => 1]),
            'items' => $items,
            'add_invoice_items' => $fees,
            'default_tax_rates' => array_column($basket->rates, 'id'),
            ...(count($coupons) === 1 ? ['coupon' => $coupons[0]] : ['discounts' => array_map(fn (string $coupon): array => ['coupon' => $coupon], $coupons)]),
        ])], $start, $schedule, $request, $version);
        $owner = $this->vault->customer((string) $quote->text('customer'), $quote->account);
        if ($owner !== null) {
            $this->ensureTaxFits($schedule->values, $owner, $start);
        }
        $this->library->add($schedule);
        $this->events->record('subscription_schedule.created', $schedule);

        return $schedule;
    }

    /** @param  Phase  $phase */
    private function priceOf(array $phase): string
    {
        $first = is_array($phase['items'] ?? null) ? $phase['items'][0] ?? null : null;

        return is_array($first) && is_string($first['price'] ?? null) ? $first['price'] : '';
    }

    private function currencyOf(Record $schedule): string
    {
        return $this->catalogue->price($this->priceOf(self::phasesOf($schedule)[0]), $schedule->account)->currency ?? '';
    }

    /** @return list<Phase> */
    private static function phasesOf(Record $schedule): array
    {
        return array_map(Library::named(...), self::entries($schedule->values['phases'] ?? null));
    }

    /** @param  Phase  $phase */
    private static function startOf(array $phase): int
    {
        return is_int($phase['start_date'] ?? null) ? $phase['start_date'] : 0;
    }

    /** @param  Phase  $phase */
    private static function endOf(array $phase): int
    {
        return is_int($phase['end_date'] ?? null) ? $phase['end_date'] : 0;
    }

    /**
     * @param  Phase  $phase
     * @return list<list<mixed>>
     */
    private static function itemsIn(array $phase): array
    {
        return array_map(fn (array $item): array => [$item['price'] ?? null, $item['quantity'] ?? null], self::entries($phase['items'] ?? null));
    }

    /** @return list<array<array-key, mixed>> */
    private static function entries(mixed $given): array
    {
        return array_values(array_filter(is_array($given) ? $given : [], is_array(...)));
    }

    /** @return array<string, mixed> */
    private static function named(mixed $given): array
    {
        return is_array($given) ? Library::named($given) : [];
    }

    /** @return list<array<string, mixed>> */
    private static function discounts(mixed $given): array
    {
        return array_map(fn (array $one): array => Library::named($one) + ['coupon' => null, 'discount' => null, 'promotion_code' => null], self::entries($given));
    }

    /** @return list<string> */
    private static function ids(mixed $records): array
    {
        return array_values(array_map(fn (Record $record): string => $record->id, array_filter(is_array($records) ? $records : [], fn (mixed $one): bool => $one instanceof Record)));
    }

    /** @return list<array<array-key, mixed>> Without what is null, which no request can send. */
    private static function sent(mixed $given): array
    {
        return array_map(fn (array $one): array => array_filter($one, fn (mixed $value): bool => $value !== null), self::entries($given));
    }

    /** A Unix time, or now. */
    private static function time(mixed $given, int $now): int
    {
        return match (true) {
            $given === 'now' => $now,
            is_numeric($given) => (int) $given,
            default => throw StripeError::refusedValue('A date is a Unix timestamp or now.'),
        };
    }
}
