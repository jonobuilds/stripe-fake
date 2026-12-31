<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final class Subscription
{
    public readonly string $id;

    /** @var 'active'|'canceled'|'incomplete'|'incomplete_expired'|'past_due'|'paused'|'trialing'|'unpaid' */
    public string $status = 'incomplete';

    public int $periodStart;

    public int $periodEnd;

    public ?string $defaultPaymentMethod = null;

    public ?string $defaultSource = null;

    /** Whether the card that pays becomes the default of the subscription. */
    public ?string $saveDefaultPaymentMethod = 'off';

    /** @var list<string>|null */
    public ?array $paymentMethodTypes = null;

    /** @var array<string, mixed>|null The bank transfer that pays its invoices. */
    public ?array $bankTransfer = null;

    /** @var array<string, array<string, mixed>> How it wants to be paid with other types. */
    public array $billingOptions = [];

    /** @var array<string, mixed>|null What payment_settings says about the card, such as when to ask for 3D Secure. */
    public ?array $cardOptions = null;

    /** What happens when the trial ends and there is no card. */
    public string $whenTrialEndsWithoutCard = 'create_invoice';

    /** Whether the end of the trial begins a new billing cycle. */
    public string $anchorAfterTrial = 'now';

    public ?string $description = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    /** @var list<Discount> */
    public array $discounts = [];

    /** @var list<Record> For the items without tax rates of their own. */
    public array $taxRates = [];

    /** Null when it is off. */
    public ?AutomaticTax $automaticTax = null;

    /** Why Stripe switched automatic tax off by itself. */
    public ?string $taxStoppedFor = null;

    public ?Invoice $latestInvoice = null;

    public ?SetupIntent $pendingSetup = null;

    public bool $cancelsAtPeriodEnd = false;

    public ?int $canceledAt = null;

    public ?int $endedAt = null;

    public ?string $cancellationReason = null;

    public ?string $cancellationComment = null;

    public ?string $cancellationFeedback = null;

    /** The ID of a reason of your own. */
    public ?string $cancellationOption = null;

    public ?int $pausedAt = null;

    /** Whether the application paused it, and not the end of a trial without a card. */
    public bool $isPausedOnRequest = false;

    /** As it goes on once its latest invoice is paid, with what that bills. */
    public ?self $resumption = null;

    /** Whether it goes on as past due when the payment for that fails, instead of staying paused. */
    public bool $resumesOnAttempt = false;

    /** Until when it went on without a bill, because the application wanted no prorations. That counts as billed once more. */
    public ?int $unbilledUntil = null;

    /** The day on which it ends, whatever its period. */
    public ?int $cancelAt = null;

    /** @var array<string, int> When the period of each item began that a new one, or a trial, has cut short. */
    private array $cutStarts = [];

    /** Since when a trial costs nothing. */
    private ?int $freeFrom = null;

    /** When it would have ended before it was cancelled at once. */
    private ?int $wouldEndAt = null;

    /** Since when the customer has it, which can be before it was made. */
    public int $startDate;

    /** @var 'charge_automatically'|'send_invoice' */
    public string $collectionMethod = 'charge_automatically';

    public ?int $daysUntilDue = null;

    /** How your platform and a connected account share its money. */
    public SharedRevenue $shared;

    /** @var array{behavior: 'keep_as_draft'|'mark_uncollectible'|'void', resumes_at: int|null}|null What happens to its invoices while nothing is collected. */
    public ?array $pausedCollection = null;

    /** @var array{failed_invoice_finalization: array{failed_at: int, invoice: string}, reason: string}|null An invoice of it that could not become final. */
    public ?array $needsAttention = null;

    /** @var array<string, int|null>|null The day of the month on which it is billed, as the request gave it. */
    public ?array $anchorConfig = null;

    /**
     * Whether it begins on the page of Checkout in a newer API version. There the discount of a part of a period is rounded apart, and fees come before that part.
     *
     * Checked in Stripe test mode with 13 API versions on 2026-12-29.
     */
    public bool $isFromPage = false;

    /** @var array{amount_gte: int|null, reset_billing_cycle_anchor: bool}|null What makes an invoice before the period is over. */
    public ?array $billingThresholds = null;

    /** @var list<array{applies_to: list<array{price: string, type: string}>|null, bill_until: array{computed_timestamp: int, duration: array{interval: string, interval_count: int}|null, timestamp: int|null, type: string}, key: string}> Until when it is billed ahead. */
    public array $billingSchedules = [];

    /** @var array{interval: string, interval_count: int}|null How often what waits is billed. */
    public ?array $itemInterval = null;

    /** How many of those times are over. */
    private int $itemTimes = 0;

    /** @var array<string, int> Until when the usage of each item was billed before its period is over. */
    private array $usageBilledUntil = [];

    /** @var array{type: string, account?: string} Whose name is on its invoices. */
    public array $issuer = ['type' => 'self'];

    /** @var array{account_tax_ids: list<string>|null, custom_fields: list<array{name: string, value: string}>|null, description: string|null, footer: string|null} What its invoices say. */
    public array $invoiceSettings = ['account_tax_ids' => null, 'custom_fields' => null, 'description' => null, 'footer' => null];

    /** @var array{anchor: int|null, expires: int, trialEnd: int|null, with: list<string>, items?: list<string>}|null How it goes on once its latest invoice is paid, and what else then changes. */
    public ?array $pendingUpdate = null;

    /** As it will be once the invoice for a change of its plan is paid. */
    public ?self $goal = null;

    /** The schedule that it belongs to, and when the current phase of that is over. */
    public ?string $schedule = null;

    public ?int $phaseEnd = null;

    /** Whether it has been billed for a period, or began without that. */
    public bool $hasBegun = false;

    /** Whether Stripe has said that the trial ends in three days. */
    public bool $isTrialEndTold = false;

    /** @var list<string> The items for which Stripe has said that their trial offer ends in three days. */
    public array $offersTold = [];

    /** When the billing cycle began, which Stripe shows. */
    private int $anchor;

    /** Whether the card of its payment becomes its own, as with Checkout. */
    public bool $keepsCard = false;

    /** From when the periods are counted. A new interval starts counting again, but the flexible billing mode keeps showing the old anchor. */
    private int $countsFrom;

    /** Whether the current period began because a trial offer was over, before those of other items were. */
    public bool $isRestarted = false;

    /** The periods since then, with the current one. */
    private int $periods;

    /** When the period before this one started. */
    private int $previousStart;

    /** When the first period would end if it had its whole length. Null once that is over, and when the length comes from the anchor. */
    private ?int $wholeUntil = null;

    /** The ID of the test clock of its customer. */
    public ?string $clock = null;

    /** How many seconds this subscription is ahead of the clock of the test. */
    private int $ahead = 0;

    /** When its trial began. */
    public ?int $trialStart;

    /** The end of the period whose renewal was announced last. */
    public ?int $announcedEnd = null;

    /** When it got its billing mode. */
    public int $modeSince;

    /** @param  non-empty-list<SubscriptionItem>  $items  In the flexible billing mode their intervals can be multiples of the shortest one. */
    public function __construct(
        public readonly string $customer,
        public readonly string $currency,
        public array $items,
        public readonly int $created,
        public ?int $trialEnd,
        public readonly ?string $account,
        public BillingMode $mode,
    ) {
        $this->shared = new SharedRevenue;
        $this->ahead = max(0, $created - Clock::now());
        $this->id = Id::make('sub');
        $this->modeSince = $created;
        $this->periodStart = $this->previousStart = $this->startDate = $created;
        $this->periodEnd = $trialEnd ?? self::shortestOf(self::regular($items))->price->periodEnd($created);
        $this->anchor = $this->countsFrom = $trialEnd ?? $created;
        $this->periods = $trialEnd === null ? 1 : 0;
        $this->trialStart = $trialEnd === null ? null : $created;
        $this->fitOffers();
    }

    /**
     * It began earlier, or is billed on another day than that. The flexible billing mode counts from the earlier day, and the
     * classic one from now. Checked in Stripe test mode on 2026-12-28.
     *
     * With the classic billing mode, a whole first period has the length of one that begins now, whatever the anchor. After the 27th it ends on
     * the day of the anchor, when that is later in the month. Checked in Stripe test mode on 2026-12-30, with test clocks in 13 months.
     *
     * @link https://docs.stripe.com/billing/subscriptions/backdating
     * @link https://docs.stripe.com/billing/subscriptions/billing-cycle
     */
    public function beginOn(?int $start, ?int $anchor): void
    {
        $this->startDate = $start ?? $this->startDate;
        if ($this->trialEnd !== null) { // A trial begins on the earlier day, and ends before the anchor. Checked in Stripe test mode on 2026-12-30.
            $this->periodStart = $this->previousStart = $this->trialStart = $this->startDate;
            $this->anchor = $this->countsFrom = $anchor ?? $this->trialEnd;

            return;
        }
        if ($anchor !== null) {
            [$this->anchor, $this->countsFrom, $this->periods] = [$anchor, $anchor, 0];
            $whole = $this->items[0]->price->periodEnd($this->created);
            $day = $this->anchorConfig['day_of_month'] ?? 0;
            if ((int) gmdate('j', $this->created) > 27 && $day > (int) gmdate('j', $this->created)) {
                $whole += (min($day, (int) gmdate('t', $whole)) - (int) gmdate('j', $whole)) * 24 * 60 * 60;
            }
            while ($this->boundary($this->periods - 1) > $this->created && (! $this->isClassic() || $this->boundary($this->periods) > $whole)) {
                $this->periods--;
            }
            while ($this->boundary($this->periods) <= $this->created) {
                $this->periods++;
            }
            $this->wholeUntil = $this->isClassic() && $start === null ? $whole : null;
        } elseif ($start !== null && ! $this->isClassic()) {
            $this->anchor = $this->countsFrom = $start;
            while ($this->boundary($this->periods) <= $this->created) {
                $this->periods++;
            }
        }
        if (! $this->isClassic()) {
            $this->periodStart = $this->previousStart = max($this->startDate, $this->boundary($this->periods - 1));
        }
        $this->fitPeriod();
    }

    public function isClassic(): bool
    {
        return $this->mode === BillingMode::Classic;
    }

    /** With the classic billing mode, a subscription that ends before its trial does shows that day. Checked in Stripe test mode on 2026-12-29. */
    public function anchor(): int
    {
        return $this->isClassic() && $this->isTrialPeriod() ? min($this->anchor, $this->cancelAt ?? PHP_INT_MAX) : $this->anchor;
    }

    /** When the periods end, counted from the one that ends on the anchor. Those of the subscription are the ones of its shortest interval. */
    private function boundary(int $number, ?Price $price = null): int
    {
        return ($price ?? self::shortestOf(self::regular($this->items))->price)->periodEnd($this->countsFrom, $number);
    }

    /**
     * The items whose periods count from the anchor. Those of a trial offer count from its start, unless there are no others.
     *
     * @param  non-empty-list<SubscriptionItem>  $items
     * @return non-empty-list<SubscriptionItem>
     */
    public static function regular(array $items): array
    {
        return array_values(array_filter($items, fn (SubscriptionItem $item): bool => $item->trial === null)) ?: $items;
    }

    /** Whether an item has the price of a trial offer. Its periods can then end on other days than those of the others. */
    public function hasOffer(): bool
    {
        return array_filter($this->items, fn (SubscriptionItem $item): bool => $item->trial !== null) !== [];
    }

    /**
     * Stripe calls it a trial while every item has a trial offer that costs nothing. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials/trial-offers
     */
    public function shownStatus(): string
    {
        return $this->status === 'active' && array_filter($this->items, fn (SubscriptionItem $item): bool => $item->trial === null || $item->costs() > 0) === [] ? 'trialing' : $this->status;
    }

    /** A period also ends when that of an item with a trial offer does. */
    public function fitOffers(): void
    {
        if (! $this->hasOffer()) {
            return;
        }
        $this->periodStart = max([$this->periodStart, ...array_map(fn (SubscriptionItem $item): int => $item->trial->start ?? 0, $this->items)]);
        $this->fitPeriod();
    }

    /**
     * The trial offers that are over now give way to the price that follows them. A new period begins for the whole subscription, unless it
     * keeps its billing date. Checked in Stripe test mode on 2026-12-30.
     *
     * @return bool Whether one was.
     */
    private function endOffers(int $time): bool
    {
        $items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->trial !== null && $item->trial->end <= $time ? $item->afterTrial() : $item, $this->items);
        $isOver = $items !== $this->items;
        if ($isOver && $this->anchorAfterTrial !== 'unchanged') {
            $this->anchor = $this->countsFrom = $time;
        }
        $this->items = $items;

        return $isOver;
    }

    /**
     * The item that is billed most often. The first one when several are.
     *
     * @param  non-empty-list<SubscriptionItem>  $items
     */
    public static function shortestOf(array $items): SubscriptionItem
    {
        $shortest = $items[0];
        foreach ($items as $item) {
            $shortest = $item->price->days() < $shortest->price->days() ? $item : $shortest;
        }

        return $shortest;
    }

    /**
     * The current period of one item, which is longer than that of the subscription when its interval is. All are counted from the same anchor.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/mixed-interval#billing-periods-for-mixed-interval-subscriptions
     *
     * @return array{start: int, end: int, length: int} The length is that of a whole one.
     */
    public function periodOf(SubscriptionItem $item): array
    {
        if ($item->trial !== null) {
            $period = $item->trial->periodAt($this->periodStart);

            return ['end' => min($period['end'], $this->cancelAt ?? $this->wouldEndAt ?? PHP_INT_MAX)] + $period;
        }
        if (($this->isBilledAsOften($item) && ! $this->hasOffer()) || $this->isTrialPeriod()) {
            return ['start' => $this->periodStart, 'end' => $this->periodEnd, 'length' => $this->length()];
        }
        $number = $this->numberAt($this->periodStart, $item->price);
        [$start, $end] = [$this->boundary($number, $item->price), $this->boundary($number + 1, $item->price)];

        return [
            'start' => max($start, $this->startDate, $item->since ?? 0),
            'end' => min($end, $this->isPausedOnRequest ? $this->pausedAt ?? PHP_INT_MAX : PHP_INT_MAX, $this->cancelAt ?? $this->wouldEndAt ?? PHP_INT_MAX, $this->cancelsAtPeriodEnd ? $this->periodEnd : PHP_INT_MAX),
            'length' => $end - $start,
        ];
    }

    /**
     * From now on, what waits is billed every so often, counted from when the subscription was made. Checked with a test clock on 2026-12-30.
     *
     * @param  array{interval: string, interval_count: int}|null  $interval
     */
    public function billItemsEvery(?array $interval): void
    {
        if ($interval !== $this->itemInterval) {
            $this->itemInterval = $interval;
            for ($this->itemTimes = 0; $interval !== null && $this->itemTime($this->itemTimes + 1) <= $this->now(); $this->itemTimes++);
        }
    }

    /** When Stripe bills what waits the next time. */
    public function nextItemInvoice(): ?int
    {
        return $this->itemInterval === null || $this->hasEnded() ? null : $this->itemTime($this->itemTimes + 1);
    }

    /** @return int The time before the one that has come. */
    public function passItemInvoice(): int
    {
        return $this->itemTime($this->itemTimes++);
    }

    private function itemTime(int $number): int
    {
        return $number === 0 || $this->itemInterval === null ? $this->created : Price::after($this->created, $this->itemInterval['interval'], $this->itemInterval['interval_count'] * $number);
    }

    /** What was used until now is on an invoice already. */
    public function usageIsBilled(): void
    {
        foreach ($this->items as $item) {
            if ($item->isMetered()) {
                $this->usageBilledUntil[$item->id] = $this->now();
            }
        }
    }

    /** From when the usage of an item is still to be billed, in a time that began then. */
    public function usageFrom(SubscriptionItem $item, int $start): int
    {
        return max($start, $this->usageBilledUntil[$item->id] ?? 0);
    }

    /** When the period of an item before its current one began, which is what its usage is billed for. */
    public function previousStartOf(SubscriptionItem $item): int
    {
        if (isset($this->cutStarts[$item->id])) {
            return $this->cutStarts[$item->id];
        }
        $start = $this->periodOf($item)['start'];
        if (($this->isBilledAsOften($item) && ! $this->hasOffer()) || $start === $this->trialEnd) {
            return $this->previousStart;
        }

        return max($this->startDate, $this->boundary($this->numberAt($start, $item->price) - 1, $item->price));
    }

    private function isBilledAsOften(SubscriptionItem $item): bool
    {
        return $item->price->days() === self::shortestOf($this->items)->price->days();
    }

    /** Which period of a price a time is in, counted from the anchor. */
    private function numberAt(int $time, Price $price): int
    {
        $number = 0;
        while ($this->boundary($number, $price) > $time) {
            $number--;
        }
        while ($this->boundary($number + 1, $price) <= $time) {
            $number++;
        }

        return $number;
    }

    /** @return list<SubscriptionItem> Those whose period begins with the current one of the subscription. */
    public function startingItems(): array
    {
        return array_values(array_filter($this->items, fn (SubscriptionItem $item): bool => $this->periodOf($item)['start'] === $this->periodStart));
    }

    /** @return non-empty-array<string, int> When the current period of each item ends, by its ID. */
    public function periodEnds(): array
    {
        return array_combine(array_column($this->items, 'id'), array_map(fn (SubscriptionItem $item): int => $this->periodOf($item)['end'], $this->items));
    }

    /** @return non-empty-array<string, int> Until when each item is billed by now. That is later than its period with a billing schedule. */
    public function ends(): array
    {
        return array_combine(array_column($this->items, 'id'), array_map($this->billedUntil(...), $this->items));
    }

    /** @link https://docs.stripe.com/api/subscriptions/object#subscription_object-billing_schedules */
    public function billedUntil(SubscriptionItem $item): int
    {
        $end = $this->periodOf($item)['end'];
        foreach ($item->isMetered() ? [] : $this->billingSchedules as $schedule) {
            if ($schedule['applies_to'] === null || in_array($item->price->id, array_column($schedule['applies_to'], 'price'), true)) {
                $end = max($end, min($schedule['bill_until']['computed_timestamp'], $this->cancelAt ?? PHP_INT_MAX, $this->cancelsAtPeriodEnd ? $this->periodEnd : PHP_INT_MAX));
            }
        }

        return $end;
    }

    /** The next period for which something is not billed yet. */
    public function startNextUnbilledPeriod(): void
    {
        do {
            $this->startNextPeriod();
        } while ($this->billingSchedules !== [] && ! $this->endsWithPeriod() && array_filter($this->items, fn (SubscriptionItem $item): bool => $item->isMetered() || $item->billedEnd() < $this->periodOf($item)['end']) === []);
    }

    /** How long the current period is when nothing cuts it short. */
    public function length(): int
    {
        return $this->wholeUntil !== null ? $this->wholeUntil - $this->created : $this->boundary($this->periods) - $this->boundary($this->periods - 1);
    }

    /** Whether the current period is shorter than that. */
    public function isPartial(): bool
    {
        return ! $this->isTrialPeriod() && $this->periodEnd - $this->periodStart < $this->length();
    }

    /**
     * The periods, or parts of them, in a time.
     *
     * @return list<array{start: int, end: int, length: int}>
     */
    public function partsOf(int $start, int $end, Price $price): array
    {
        if ($this->wholeUntil !== null && $start >= $this->created && $end <= $this->boundary($this->periods)) {
            return $start < $end ? [['start' => $start, 'end' => $end, 'length' => $this->length()]] : [];
        }
        if ($this->isClassic() && $start < $this->created) {
            $whole = clone $this; // The classic billing mode counts from the first day.
            $whole->countsFrom = $start;

            return $whole->partsBetween($start, $end, $price);
        }

        return $this->partsBetween($start, $end, $price);
    }

    /** @return list<array{start: int, end: int, length: int}> */
    private function partsBetween(int $start, int $end, Price $price): array
    {
        $parts = [];
        for ($number = $this->numberAt($start, $price); $start < $end; $number++) {
            $next = min($end, $this->boundary($number + 1, $price));
            $parts[] = ['start' => $start, 'end' => $next, 'length' => $this->boundary($number + 1, $price) - $this->boundary($number, $price)];
            $start = $next;
        }

        return $parts;
    }

    /** The current period is over when the subscription is. */
    private function fitPeriod(): void
    {
        $this->periodEnd = min($this->isPausedOnRequest ? $this->pausedAt ?? PHP_INT_MAX : PHP_INT_MAX, $this->cancelAt ?? PHP_INT_MAX, $this->isTrialPeriod() ? $this->trialEnd ?? PHP_INT_MAX : PHP_INT_MAX, $this->nextEnd());
    }

    /** When the next period of an item ends, whichever that is. */
    private function nextEnd(): int
    {
        $ends = array_map(fn (SubscriptionItem $item): int => $item->trial?->periodAt($this->periodStart)['end'] ?? $this->boundary($this->periods), $this->items);

        return $this->hasOffer() ? min($ends) : $this->boundary($this->periods);
    }

    /** @return array{bool, int|null} When it is going to end. */
    public function ending(): array
    {
        return [$this->cancelsAtPeriodEnd, $this->cancelAt];
    }

    public function endsWithPeriod(): bool
    {
        return $this->cancelsAtPeriodEnd || ($this->cancelAt !== null && $this->cancelAt <= $this->periodEnd);
    }

    /** The classic billing mode bills a new subscription that ends in its first period on that day. Checked in Stripe test mode on 2026-12-28. */
    public function endInFirstPeriod(): void
    {
        $this->anchor = $this->periodEnd;
    }

    /**
     * With the classic billing mode, a trial that runs ends on that day too, and stays shorter when the subscription goes on after all. It is
     * then billed for a part of a period, up to the day on which the trial would have ended. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/subscriptions/cancel#cancel-at-specific-date
     * @link https://docs.stripe.com/billing/subscriptions/billing-mode/compare
     */
    public function cancelOn(int $time): void
    {
        if ($this->isClassic() && $this->status === 'trialing') {
            $this->trialEnd = min($this->trialEnd ?? $time, $time);
        }
        $this->cancelsAtPeriodEnd = false;
        $this->cancelAt = $time;
        $this->canceledAt = $this->now();
        $this->cancellationReason = 'cancellation_requested';
        $this->fitPeriod();
    }

    /** The time for this subscription. After a renewal that is later than for the test. */
    public function now(): int
    {
        return $this->clockTime() + $this->ahead;
    }

    /** How many seconds it is ahead of the clock of the test. */
    public function ahead(): int
    {
        return $this->ahead;
    }

    /** One with a test clock stays where that is, also when the time of the fake passes. */
    private function clockTime(): int
    {
        return $this->clock === null ? Clock::now() : time();
    }

    /** A test clock decides which time it is, which can be long ago. */
    public function followClock(Customer $customer): void
    {
        if ($customer->clock !== null) {
            $this->clock = $customer->clock->id;
            $this->ahead = $customer->now() - time();
        }
    }

    /** Time never goes back. */
    public function moveTo(int $time): void
    {
        $this->ahead = max($this->ahead, $time - $this->clockTime());
    }

    /** The next period starts when this one, or the trial, is over. */
    public function startNextPeriod(): void
    {
        $this->cutStarts = [];
        $isCutShort = $this->isTrialPeriod() && $this->periodEnd < $this->countsFrom;
        $over = array_filter(array_map($this->periodOf(...), $this->hasOffer() ? $this->items : []), fn (array $period): bool => $period['end'] === $this->periodEnd);
        $this->previousStart = $over === [] ? $this->periodStart : min(array_column($over, 'start'));
        $this->periodStart = $this->periodEnd;
        $hadOffer = $this->hasOffer();
        $this->isRestarted = $this->endOffers($this->periodStart) && $this->anchorAfterTrial !== 'unchanged';
        $this->periods = $hadOffer ? $this->numberAt($this->periodStart, self::shortestOf(self::regular($this->items))->price) + 1 : $this->periods + ($isCutShort ? 0 : 1);
        $this->wholeUntil = null;
        $this->fitPeriod();
        if ($this->status === 'trialing') {
            $this->status = 'active';
        }
    }

    public function hasEnded(): bool
    {
        return in_array($this->status, ['canceled', 'incomplete_expired'], true);
    }

    public function has(string $price): bool
    {
        return array_filter($this->items, fn (SubscriptionItem $item): bool => $item->price->id === $price) !== [];
    }

    /** Asking again renews the time. Checked in Stripe test mode on 2026-12-28. */
    public function cancelAtPeriodEnd(): void
    {
        $this->cancelsAtPeriodEnd = true;
        $this->cancelAt = null;
        $this->canceledAt = $this->now();
        $this->cancellationReason = 'cancellation_requested';
        $this->fitPeriod();
    }

    /** It forgets why it was going to end. Checked in Stripe test mode on 2026-12-28. */
    public function keep(): void
    {
        $this->cancelsAtPeriodEnd = false;
        $this->canceledAt = $this->cancelAt = null;
        $this->cancellationReason = $this->cancellationComment = $this->cancellationFeedback = $this->cancellationOption = null;
        $this->fitPeriod();
    }

    /**
     * One that was already going to end keeps the time at which that was asked for, but not the day. One that was never paid also still says
     * when it was going to end. Checked in Stripe test mode on 2026-12-29.
     */
    public function cancelNow(): void
    {
        $wasPaid = $this->status !== 'incomplete';
        $this->wouldEndAt = $this->cancelsAtPeriodEnd ? $this->periodEnd : $this->cancelAt;
        $this->status = $wasPaid ? 'canceled' : 'incomplete_expired';
        $this->cancelsAtPeriodEnd = $this->cancelsAtPeriodEnd && ! $wasPaid;
        $this->cancelAt = $wasPaid ? null : $this->cancelAt;
        $this->endedAt = $this->now();
        $this->canceledAt ??= $this->endedAt;
        $this->cancellationReason = 'cancellation_requested';
    }

    /** The period that was its last one is over. */
    public function reachPeriodEnd(): void
    {
        $end = $this->status === 'paused' ? $this->cancelAt ?? $this->periodEnd : $this->periodEnd; // A pause does not move that day. Checked in Stripe test mode on 2026-12-30.
        $this->status = 'canceled';
        $this->endedAt = $end;
        $this->canceledAt ??= $end;
        $this->cancellationReason = 'cancellation_requested';
        $this->moveTo($end);
    }

    /** The first payment was not made in time. One that was set to end still says so. Checked in Stripe test mode on 2026-12-29. */
    public function expire(): void
    {
        $this->status = 'incomplete_expired';
        $this->endedAt = $this->now();
        $this->canceledAt ??= $this->endedAt;
    }

    /** Stripe has given up on an invoice. */
    public function endUnpaid(): void
    {
        $this->status = 'canceled';
        $this->endedAt = $this->now();
        $this->canceledAt ??= $this->endedAt;
        $this->cancellationReason = 'payment_failed';
    }

    /** The trial is over and there is no card. */
    public function pause(): void
    {
        $this->moveTo($this->periodEnd);
        $this->status = 'paused';
        $this->pausedAt = $this->periodEnd;
    }

    /**
     * The application paused it. The period ends there, and the subscription still knows how long it was.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause
     */
    public function stop(): void
    {
        $this->status = 'paused';
        $this->pausedAt = $this->now();
        $this->isPausedOnRequest = true;
        $this->fitPeriod();
    }

    public function previousStart(): int
    {
        return $this->previousStart;
    }

    /** Whether the current period is the trial. */
    public function isTrialPeriod(): bool
    {
        return $this->periods === 0 && $this->trialEnd !== null && $this->periodStart < $this->trialEnd;
    }

    /** A full period starts now, and the ones after it count from here. */
    public function restart(int $now): void
    {
        $this->cutPeriods();
        $this->anchor = $this->countsFrom = $this->periodStart = $this->previousStart = $now;
        $this->periods = 1;
        $this->wholeUntil = null;
        $this->fitPeriod();
        if ($this->status === 'trialing') {
            $this->status = 'active';
            $this->trialEnd = $now;
        }
    }

    /** What was used in them is billed at once. Checked in Stripe test mode on 2026-12-30. */
    private function cutPeriods(): void
    {
        $this->cutStarts = [];
        foreach ($this->status === 'paused' ? [] : $this->items as $item) {
            $this->cutStarts[$item->id] = $this->periodOf($item)['start'];
        }
    }

    /** Whether what was used in a time costs nothing, because it was in a trial. */
    public function isFree(int $from, int $to): bool
    {
        return $this->trialEnd !== null && $to <= $this->trialEnd && $from >= ($this->freeFrom ?? 0);
    }

    /** The current period becomes the one of the new interval that the time lies in, counted from the anchor. Checked in Stripe test mode on 2026-12-30. */
    public function useNewInterval(): void
    {
        $this->countsFrom = $this->anchor;
        for ($this->periods = 1; $this->boundary($this->periods) <= $this->now(); $this->periods++);
        for (; $this->boundary($this->periods - 1) > $this->now(); $this->periods--);
        $this->periodStart = $this->boundary($this->periods - 1);
        $this->wholeUntil = null;
        $this->fitPeriod();
    }

    /**
     * A trial starts now, in a period that was billed already. The classic billing mode goes on showing when the first trial began.
     *
     * @link https://docs.stripe.com/billing/subscriptions/billing-mode/compare
     */
    public function beginTrial(int $end): void
    {
        $this->cutPeriods();
        $now = $this->freeFrom = $this->now();
        $this->trialStart = $this->isClassic() ? $this->trialStart ?? $now : $now;
        $this->periodStart = $this->previousStart = $now;
        $this->periods = 0;
        $this->status = 'trialing';
        $this->isTrialEndTold = false;
        $this->moveTrialEnd($end);
    }

    /** Another trial follows the one that is over, without a new start. Checked in Stripe test mode on 2026-12-30. */
    public function prolongTrial(int $end): void
    {
        $this->periodStart = $this->previousStart = $this->now();
        $this->periods = 0;
        $this->isTrialEndTold = false;
        $this->moveTrialEnd($end);
    }

    /** The trial ends at another time. */
    public function moveTrialEnd(int $end): void
    {
        $this->trialEnd = $this->anchor = $this->countsFrom = $end;
        $this->wholeUntil = null;
        $this->fitPeriod();
    }

    /** It goes on after a pause: from now, or with the days that it had. */
    public function resume(?int $anchor): void
    {
        $wasStopped = $this->isPausedOnRequest;
        $this->isPausedOnRequest = false;
        if ($anchor !== null) {
            $this->restart($anchor);
        } elseif ($wasStopped) { // In the period that it was in, or in the one that has come since then. Checked in Stripe test mode on 2026-12-30.
            while ($this->boundary($this->periods) <= $this->now()) {
                $this->previousStart = $this->periodStart;
                $this->periodStart = $this->boundary($this->periods);
                $this->periods++;
            }
            $this->fitPeriod();
        } else {
            do {
                $this->previousStart = $this->periodStart;
                $this->periodStart = $this->periodEnd;
                $this->periods++;
                $this->fitPeriod();
            } while ($this->periodEnd <= $this->now() && $this->periodEnd !== $this->cancelAt);
        }
        $this->status = 'active';
        $this->pausedAt = $this->pendingUpdate = null;
        foreach ($this->resumption->items ?? [] as $billed) {
            $this->items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->id === $billed->id ? $item->billedAs($billed) : $item, $this->items);
        }
        $this->resumption = null;
    }

    /** What was billed after a time, or after the current period of each item, is given back already. */
    public function cutDebits(?int $end = null): void
    {
        $ends = $this->ends();
        $this->items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->billedUntil($end ?? $ends[$item->id]), $this->items);
    }

    /** Notes what an invoice bills for each item, because a later change gives part of that back. */
    public function wasBilledWith(Invoice $invoice): void
    {
        $sums = $invoice->sums();
        $billed = [];
        foreach ($invoice->lines() as $line) {
            if ($line->item instanceof SubscriptionItem) {
                $billed[$line->item->id][] = $line;
            }
        }
        foreach ($billed as $item => $all) {
            $isMore = false;
            foreach (self::byPeriod($all) as $lines) {
                $period = $lines[0]->period();
                if ($this->billingSchedules !== [] && $period['start'] < ($this->trialEnd ?? 0)) {
                    continue; // The trial before what is billed ahead cost nothing.
                }
                $length = $this->isClassic() || $period['end'] <= $period['start'] ? $period['end'] - $period['start'] : $this->partsOf($period['start'], $period['end'], $lines[0]->item->price)[0]['length'];
                $this->remember($item, new Debit($lines[0]->item->price, $lines[0]->item->quantity, $lines[0]->product, $period, $length, $lines, $invoice->id, $sums->discountsOf($lines), $invoice->taxRates), $isMore);
                $isMore = true;
            }
        }
    }

    /**
     * @param  non-empty-list<InvoiceLine>  $lines  Of one item.
     * @return list<non-empty-list<InvoiceLine>>
     */
    private static function byPeriod(array $lines): array
    {
        $groups = [];
        foreach ($lines as $line) {
            $groups[$line->period()['start']][] = $line;
        }

        return array_values($groups);
    }

    public function remember(string $item, Debit $debit, bool $isMore = false): void
    {
        $this->items = array_map(fn (SubscriptionItem $own): SubscriptionItem => $own->id === $item ? $own->billedWith($debit, $isMore) : $own, $this->items);
    }

    /** Says of what its discounts are. */
    public function ownDiscounts(): void
    {
        foreach ($this->discounts as $discount) {
            $discount->subscription = $this->id;
        }
        foreach ($this->items as $item) {
            foreach ($item->discounts as $discount) {
                [$discount->subscription, $discount->subscriptionItem] = [$this->id, $item->id];
            }
        }
    }

    /** @return list<Discount> With those of its items. */
    public function allDiscounts(): array
    {
        return [...$this->discounts, ...$this->itemDiscounts()];
    }

    /** @return list<Discount> */
    public function itemDiscounts(): array
    {
        return array_merge(...array_column($this->items, 'discounts'));
    }

    /**
     * The change of its plan is paid. What else changed in the meantime stays. A trial can neither wait for that nor start before it.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pending-updates
     */
    public function reachGoal(): void
    {
        if ($this->goal !== null) {
            $names = ['items', 'anchor', 'countsFrom', 'periodStart', 'previousStart', 'periodEnd', 'periods', 'status', 'trialEnd', 'wholeUntil', 'cutStarts', 'freeFrom'];
            foreach ($this->pendingUpdate['with'] ?? [] as $name) {
                $names = [...$names, ...match ($name) {
                    'cancel_at_period_end' => ['cancelsAtPeriodEnd', 'cancelAt', 'canceledAt', 'cancellationReason'],
                    default => [$name],
                }];
            }
            foreach ($names as $name) {
                $this->{$name} = $this->goal->{$name};
            }
        }
        $this->goal = $this->pendingUpdate = null;
    }

    /**
     * The items that the update names, and at the end those that it takes away. Checked in Stripe test mode on 2026-12-31.
     *
     * @return list<array<string, mixed>>|null
     */
    private function waitingItems(self $goal, ApiVersion $version): ?array
    {
        $named = $this->pendingUpdate['items'] ?? [];
        $own = array_column($this->items, null, 'id');
        $changed = array_filter($goal->items, fn (SubscriptionItem $item): bool => in_array($item->id, $named, true) || ! isset($own[$item->id])
            || $own[$item->id]->price !== $item->price || $own[$item->id]->quantity !== $item->quantity);
        $gone = array_diff(array_keys($own), array_column($goal->items, 'id'));
        $all = [
            ...array_map(fn (SubscriptionItem $item): array => ['created' => $goal->now()] + $item->toArray($goal, $version), array_values($changed)),
            ...array_map(fn (string $id): array => ['id' => $id, 'object' => 'subscription_item', 'deleted' => true], array_values($gone)),
        ];

        return $all === [] ? null : $all;
    }

    /** What it will be when the customer has paid, when the update that waits for that names this. */
    private function waiting(string $name): ?self
    {
        return in_array($name, $this->pendingUpdate['with'] ?? [], true) ? $this->goal : null;
    }

    /** Puts everything back as it was before a change that failed. */
    public function restore(self $before): void
    {
        foreach (get_object_vars($before) as $name => $value) {
            if (! in_array($name, ['id', 'customer', 'currency', 'created', 'account'], true)) {
                $this->{$name} = $value;
            }
        }
    }

    /**
     * @link https://docs.stripe.com/api/subscriptions/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        $only = count($this->items) === 1 ? $this->items[0] : null;

        return Specification::only('subscription', [
            'id' => $this->id,
            'object' => 'subscription',
            'application' => $this->account === null ? null : Accounts::APPLICATION,
            'application_fee_percent' => $this->shared->feePercent,
            'automatic_tax' => AutomaticTax::show($this->automaticTax, $this->taxStoppedFor),
            'billing_cycle_anchor' => $this->anchor(),
            'billing_thresholds' => $this->billingThresholds,
            'cancel_at' => $this->cancelsAtPeriodEnd ? $this->periodEnd : $this->cancelAt,
            'cancel_at_period_end' => $this->cancelsAtPeriodEnd,
            'canceled_at' => $this->canceledAt,
            'cancellation_details' => [
                'comment' => $this->cancellationComment,
                'feedback' => $this->cancellationFeedback,
                'reason' => $this->cancellationReason,
                'feedback_option' => $this->cancellationOption,
            ],
            'collection_method' => $this->collectionMethod,
            'created' => $this->created,
            'currency' => $this->currency,
            'customer' => $this->customer,
            'days_until_due' => $this->daysUntilDue,
            'default_payment_method' => $this->defaultPaymentMethod,
            'default_source' => $this->defaultSource,
            'default_tax_rates' => TaxRates::show($this->taxRates, $version),
            'description' => $this->description,
            'ended_at' => $this->endedAt,
            'items' => [
                'object' => 'list',
                'data' => array_map(fn (SubscriptionItem $item): array => $item->toArray($this, $version), $this->items),
                'has_more' => false,
                'total_count' => count($this->items), // Its specification does not have it. Checked in Stripe test mode on 2026-12-31.
                'url' => "/v1/subscription_items?subscription={$this->id}",
            ],
            'latest_invoice' => $this->latestInvoice?->id,
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'next_pending_invoice_item_invoice' => $this->nextItemInvoice(),
            'on_behalf_of' => $this->shared->onBehalfOf,
            'pause_collection' => $this->pausedCollection,
            'payment_settings' => [
                'payment_method_options' => BillingOptions::show($this->billingOptions, PaymentTypes::optionsOfInvoice($this->bankTransfer, $this->cardOptions, isSubscription: true)),
                'payment_method_types' => $this->paymentMethodTypes,
                'save_default_payment_method' => $this->saveDefaultPaymentMethod,
            ],
            'pending_invoice_item_interval' => $this->itemInterval,
            'pending_setup_intent' => $this->pendingSetup?->id,
            'pending_update' => $this->pendingUpdate === null ? null : [
                'billing_cycle_anchor' => $this->pendingUpdate['anchor'] === $this->anchor ? null : $this->pendingUpdate['anchor'],
                'expires_at' => $this->pendingUpdate['expires'],
                'subscription_items' => $this->goal === null ? null : $this->waitingItems($this->goal, $version),
                'trial_end' => $this->pendingUpdate['trialEnd'],
                'trial_from_plan' => null,
                'cancel_at_period_end' => $this->waiting('cancel_at_period_end')?->cancelsAtPeriodEnd,
                'discount' => null,
                'discounts' => $this->waiting('discounts') === null ? null : array_column($this->waiting('discounts')->discounts, 'id'),
                'metadata' => $this->waiting('metadata') === null ? null : (object) $this->waiting('metadata')->metadata,
            ],
            'schedule' => $this->schedule,
            'start_date' => $this->startDate,
            'status' => $this->shownStatus(),
            'test_clock' => $this->clock,
            'transfer_data' => $this->shared->transferData(),
            'trial_end' => $this->trialEnd,
            'trial_settings' => ['end_behavior' => [
                'missing_payment_method' => $this->whenTrialEndsWithoutCard,
                'billing_cycle_anchor' => $this->anchorAfterTrial,
            ]],
            'trial_start' => $this->trialStart,
            'current_period_end' => $this->periodEnd,
            'current_period_start' => $this->periodStart,
            'discount' => count($this->discounts) === 1 ? $this->discounts[0]->toArray($version) : null, // Null with several. Checked in Stripe test mode on 2026-12-29.
            'billing_cycle_anchor_config' => $this->anchorConfig,
            'billing_mode' => $this->mode->toArray($this->modeSince),
            'billing_schedules' => $this->billingSchedules,
            'collection_details' => $this->needsAttention === null ? null : ['requires_attention' => $this->needsAttention],
            'customer_account' => null,
            'discounts' => array_column($this->discounts, 'id'),
            'invoice_settings' => [...$this->invoiceSettings, 'issuer' => $this->issuer],
            'managed_payments' => ['enabled' => false],
            ...($this->status === 'paused' ? ['status_details' => ['paused' => [
                'subscription' => ['type' => $this->isPausedOnRequest ? 'pause_requested' : 'trial_end_without_payment_method'],
                'transitioned_at' => $this->pausedAt,
                'type' => 'subscription',
            ]]] : []),
        ], $version) + [
            // Stripe shows these although its specification does not have them, and Laravel Cashier reads the quantity. Checked in Stripe test mode on 2026-12-30.
            'plan' => $only === null ? null : Plans::of($only->price)->toArray($version),
            'quantity' => $only !== null && $only->isMetered() ? 1 : $only?->quantity,
        ];
    }
}
