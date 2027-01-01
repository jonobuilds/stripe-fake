<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * When the schedule of a subscription pauses it, and when it goes on.
 *
 * The defaults, the times and the errors come from Stripe test mode, checked on 2026-12-30. Stripe names neither a code nor a param for
 * most of the errors.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/pause/schedules
 *
 * @phpstan-type Entry array{key: string, pause: array<string, mixed>, resume: array<string, mixed>|null}
 */
final class PauseSchedules
{
    private const LONGEST = '+20 years';

    private const WAITS = ['pending', 'requires_action'];

    /**
     * What a request makes of the one entry that a schedule can have. The key of the entry that is there keeps what the request leaves out.
     *
     * @param  int  $now  For a schedule that starts later, when it does.
     * @param  Subscription|null  $subscription  Null for a schedule that has not begun.
     * @param  bool  $isNew  Whether the request makes the schedule from its subscription.
     * @return list<array<string, mixed>>
     */
    public static function read(mixed $given, ?Record $schedule, int $now, ?Subscription $subscription, bool $isNew = false): array
    {
        $given = is_array($given) ? array_values($given) : [];
        if (count($given) > 1) {
            throw StripeError::billingRule('A schedule has one entry in pause_schedules at most.', 'pause_schedules');
        }
        $entry = $given[0] ?? null;
        if (! is_array($entry)) {
            return [];
        }
        $old = $schedule === null ? null : self::of($schedule->values);
        $old = $old !== null && ($entry['key'] ?? null) === $old['key'] ? $old : null;
        $isPaused = $subscription?->status === 'paused';
        $pause = match (true) {
            $old !== null => self::changedPause($old, $entry, $now),
            $isPaused => self::pauseOfPaused($subscription, $entry, $isNew),
            default => self::newPause($entry, $now),
        };
        $key = $old['key'] ?? (is_string($entry['key'] ?? null) && $entry['key'] !== '' ? $entry['key'] : 'pause_schedule_'.substr(bin2hex(random_bytes(4)), 0, 8));

        return [['key' => $key, 'pause' => $pause, 'resume' => self::resume($old['resume'] ?? null, $entry, self::timeOf($pause, 'pause_at'), $now)]];
    }

    /**
     * @param  array<array-key, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function newPause(array $entry, int $now): array
    {
        $pause = self::map($entry, 'pause');
        if (! isset($pause['pause_at'])) {
            throw StripeError::missingParameter('pause_schedules[0][pause][pause_at]');
        }

        return ['pause_at' => self::time($pause, 'pause_at', $now), 'settings' => self::terms([], self::map($pause, 'settings')), 'status' => ['type' => 'scheduled']];
    }

    /**
     * A subscription that is paused already only needs to know when it goes on.
     *
     * @param  array<array-key, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function pauseOfPaused(Subscription $subscription, array $entry, bool $isNew): array
    {
        $pause = self::map($entry, 'pause');
        if (isset($pause['settings'])) {
            throw StripeError::billingRule('The subscription is paused already, so its pause takes no settings.');
        }
        if ($isNew && ! isset(self::map($entry, 'resume')['resume_at'])) {
            throw StripeError::billingRule('A schedule for a paused subscription needs a resume_at.');
        }
        $given = self::map($pause, 'pause_at');
        if ($given !== [] && ($given['timestamp'] ?? null) !== $subscription->pausedAt) {
            throw StripeError::billingRule("The subscription paused at {$subscription->pausedAt}. A pause_at has to be the same.");
        }

        return ['pause_at' => $subscription->pausedAt, 'settings' => null, 'status' => ['type' => 'succeeded']];
    }

    /**
     * @param  Entry  $old
     * @param  array<array-key, mixed>  $entry
     * @return array<string, mixed>
     */
    private static function changedPause(array $old, array $entry, int $now): array
    {
        $pause = self::map($entry, 'pause');
        if ($pause === []) {
            return $old['pause'];
        }
        if (self::status($old['pause']) !== 'scheduled') {
            throw StripeError::billingRule('A pause that has begun cannot change.');
        }

        return [
            'pause_at' => isset($pause['pause_at']) ? self::time($pause, 'pause_at', $now) : $old['pause']['pause_at'] ?? null,
            'settings' => self::terms(self::map($old['pause'], 'settings'), self::map($pause, 'settings')),
        ] + $old['pause'];
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<array-key, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private static function resume(?array $old, array $entry, int $pauseAt, int $now): ?array
    {
        if (! array_key_exists('resume', $entry)) {
            return $old;
        }
        if ($entry['resume'] === null) {
            return null;
        }
        $resume = self::map($entry, 'resume');
        if ($old !== null && in_array(self::status($old), ['succeeded', ...self::WAITS], true)) {
            throw StripeError::billingRule('A resume that has succeeded or waits for its payment cannot change.');
        }
        $isSet = isset($resume['resume_at']);
        if (! $isSet && $old === null) {
            throw StripeError::missingParameter('pause_schedules[0][resume][resume_at]');
        }
        if (! $isSet && self::status($old) === 'error') {
            throw StripeError::billingRule('This resume has failed. Give it another resume_at.');
        }

        return [
            'resume_at' => $isSet ? self::time($resume, 'resume_at', $now, $pauseAt) : $old['resume_at'] ?? null,
            'settings' => array_intersect_key(self::map($resume, 'settings'), ['billing_cycle_anchor' => 1, 'payment_behavior' => 1, 'proration_behavior' => 1])
                + ($old === null ? [] : self::map($old, 'settings')) + ['billing_cycle_anchor' => 'resume_at', 'payment_behavior' => 'resume_on_payment_success', 'proration_behavior' => 'create_prorations'],
            'status' => ['type' => 'scheduled'],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $new
     * @return array<string, mixed>
     */
    private static function terms(array $old, array $new): array
    {
        $bill = self::map($new, 'bill_for') + self::map($old, 'bill_for') + ['outstanding_usage_through' => ['type' => 'pause_at'], 'unused_time_from' => ['type' => 'pause_at']];

        return ['bill_for' => $bill, 'invoicing_behavior' => $new['invoicing_behavior'] ?? $old['invoicing_behavior'] ?? 'pending_invoice_item', 'type' => 'subscription'];
    }

    /**
     * A duration counts from the pause, and becomes a day at once: another pause_at later does not move it.
     *
     * @param  array<array-key, mixed>  $given
     */
    private static function time(array $given, string $name, int $now, ?int $from = null): int
    {
        $when = self::map($given, $name);
        $type = $when['type'] ?? null;
        if ($type === 'now') {
            return $now;
        }
        if ($type === 'duration' && $from !== null) {
            $duration = self::map($when, 'duration');
            if (! is_string($duration['interval'] ?? null)) {
                throw StripeError::billingRule("A {$name} with the type duration needs a duration.");
            }
            $count = $duration['interval_count'] ?? 1;
            if (! is_int($count) || $count < 1) {
                throw StripeError::notAnInteger("pause_schedules[0][resume][{$name}][duration][interval_count]");
            }

            return Price::after($from, $duration['interval'], $count);
        }
        $time = $when['timestamp'] ?? null;
        if (! is_int($time)) {
            throw StripeError::billingRule("A {$name} with the type timestamp needs a timestamp.");
        }

        return $time > $now ? $time : throw StripeError::billingRule("The {$name} has to be in the future.");
    }

    /**
     * @param  array<string, mixed>  $values  Of the schedule.
     * @param  int  $now  Now, or when the schedule starts.
     * @param  bool  $startsPaused  A new schedule can ask to pause at once, by name. Checked in Stripe test mode on 2027-01-01.
     */
    public static function ensureFits(array $values, int $now, ?Subscription $subscription, bool $startsPaused = false): void
    {
        $entry = self::of($values);
        if ($entry === null || ($subscription === null ? ($values['billing_mode'] ?? null) !== null && BillingMode::shown($values) === BillingMode::Classic : $subscription->isClassic())) {
            if ($entry !== null) {
                throw StripeError::billingRule('Only a subscription with the flexible billing mode can be paused. Migrate it first.');
            }

            return;
        }
        $pauseAt = self::timeOf($entry['pause'], 'pause_at');
        $resumeAt = $entry['resume'] === null ? null : self::timeOf($entry['resume'], 'resume_at');
        $isAhead = self::status($entry['pause']) === 'scheduled';
        $isResumeAhead = $entry['resume'] !== null && self::status($entry['resume']) === 'scheduled';
        if ($resumeAt !== null && $isResumeAhead && $resumeAt <= $pauseAt) {
            throw StripeError::billingRule('The resume_at has to be after the pause_at.');
        }
        if (max($pauseAt, $resumeAt ?? 0) > strtotime(self::LONGEST, $now)) {
            throw StripeError::billingRule('A pause_at or resume_at is at most 20 years ahead.');
        }
        if ($isAhead && $subscription === null && $pauseAt <= $now && ! $startsPaused) {
            throw StripeError::billingRule('The pause_at has to be after the schedule starts.');
        }
        if ($isAhead && $subscription?->status === 'trialing' && $pauseAt <= $subscription->trialEnd) {
            throw StripeError::billingRule('The pause_at has to be after the trial of the subscription.');
        }
        $phases = array_values(array_filter(is_array($values['phases'] ?? null) ? $values['phases'] : [], is_array(...)));
        $settings = self::map($values, 'default_settings');
        foreach ($phases as $phase) {
            $trial = $phase['trial_end'] ?? null;
            if ($isAhead && is_int($trial) && $trial > $pauseAt && ($resumeAt === null || $phase['start_date'] < $resumeAt)) {
                throw StripeError::billingRule('The trial of a phase has to end before the pause.');
            }
            if (($phase['collection_method'] ?? $settings['collection_method'] ?? null) === 'send_invoice') {
                throw StripeError::billingRule('A subscription with collection_method=send_invoice cannot be paused.');
            }
        }
        $end = $phases === [] ? null : $phases[count($phases) - 1]['end_date'] ?? null;
        if (! is_int($end)) {
            return;
        }
        if (($isAhead && $pauseAt > $end) || ($isResumeAhead && $resumeAt > $end)) {
            throw StripeError::billingRule('A pause_at or resume_at has to be within the phases of the schedule.');
        }
        if ($isResumeAhead && ($values['end_behavior'] ?? null) === 'cancel' && $resumeAt === $end) {
            throw StripeError::billingRule('The resume_at has to be before the subscription ends.');
        }
    }

    /**
     * What comes next, and when. A resume that waits for its payment is settled once the subscription waits no more.
     *
     * @return array{'pause'|'resume'|'settle', int}|null
     */
    public static function next(Record $schedule, Subscription $subscription): ?array
    {
        $entry = $schedule->text('status') === 'active' ? self::of($schedule->values) : null;
        if ($entry === null) {
            return null;
        }
        if (self::status($entry['pause']) === 'scheduled') {
            return ['pause', self::timeOf($entry['pause'], 'pause_at')];
        }
        $status = $entry['resume'] === null ? null : self::status($entry['resume']);
        if ($entry['resume'] !== null && $status === 'scheduled' && $subscription->status === 'paused') {
            return ['resume', self::timeOf($entry['resume'], 'resume_at')];
        }

        return in_array($status, self::WAITS, true) && $subscription->pendingUpdate === null ? ['settle', $subscription->now()] : null;
    }

    /** Whether a pause or a resume is still to come. */
    public static function isAhead(Record $schedule): bool
    {
        $entry = self::of($schedule->values);

        return $entry !== null && (self::status($entry['pause']) === 'scheduled' || ($entry['resume'] !== null && self::status($entry['resume']) === 'scheduled'));
    }

    /**
     * @param  array<string, mixed>  $values  Of the schedule.
     * @return Entry|null
     */
    public static function of(array $values): ?array
    {
        $entry = is_array($values['pause_schedules'] ?? null) ? $values['pause_schedules'][0] ?? null : null;

        return is_array($entry) && is_string($entry['key'] ?? null) && is_array($entry['pause'] ?? null)
            ? ['key' => $entry['key'], 'pause' => Library::named($entry['pause']), 'resume' => is_array($entry['resume'] ?? null) ? Library::named($entry['resume']) : null]
            : null;
    }

    /** @param  'pause'|'resume'  $part */
    public static function mark(Record $schedule, string $part, string $status, ?string $code = null, ?string $message = null): void
    {
        $entry = self::of($schedule->values);
        $marked = $entry[$part] ?? null;
        if ($entry !== null && $marked !== null) {
            $entry[$part] = ['status' => ['type' => $status] + ($message === null ? [] : ['error' => ['message' => $message] + ($code === null ? [] : ['code' => $code])])] + $marked;
            $schedule->values['pause_schedules'] = [$entry];
        }
    }

    /**
     * How the subscription goes on.
     *
     * @param  array<string, mixed>  $resume
     */
    public static function change(Subscription $subscription, array $resume): PlanChange
    {
        $settings = self::map($resume, 'settings');
        $proration = $settings['proration_behavior'] ?? null;

        return new PlanChange(
            items: $subscription->items,
            proration: in_array($proration, ['always_invoice', 'none'], true) ? $proration : 'create_prorations',
            restarts: ($settings['billing_cycle_anchor'] ?? null) !== 'unchanged',
        );
    }

    /** @param  array<string, mixed>  $resume */
    public static function isOnPayment(array $resume): bool
    {
        return (self::map($resume, 'settings')['payment_behavior'] ?? null) !== 'resume_on_payment_attempt';
    }

    /** @param  array<string, mixed>  $pause */
    public static function termsOf(array $pause): PauseTerms
    {
        return PauseTerms::of(self::map($pause, 'settings'));
    }

    /** @param  array<array-key, mixed>  $part */
    public static function timeOf(array $part, string $name): int
    {
        return is_int($part[$name] ?? null) ? $part[$name] : 0;
    }

    /** @param  array<array-key, mixed>  $part */
    private static function status(array $part): string
    {
        $type = self::map($part, 'status')['type'] ?? null;

        return is_string($type) ? $type : '';
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<string, mixed>
     */
    private static function map(array $given, string $name): array
    {
        return is_array($given[$name] ?? null) ? Library::named($given[$name]) : [];
    }
}
