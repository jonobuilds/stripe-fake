<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What the next invoice of a subscription would be, now or after a change. Nothing changes.
 *
 * The older API version has another endpoint for it than the newer ones. Both were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/invoices/create_preview
 */
final readonly class Previews implements Endpoints
{
    private const UPCOMING = 'GET /v1/invoices/upcoming';

    private const CREATE = 'POST /v1/invoices/create_preview';

    private const DETAILS = ['billing_cycle_anchor', 'cancel_at', 'cancel_at_period_end', 'cancel_now', 'default_tax_rates', 'items', 'proration_behavior', 'proration_date', 'resume_at', 'start_date', 'trial_end'];

    private const FOR_PREVIEW = ['billing_mode', 'billing_schedules', 'metadata', 'pause', ...self::DETAILS];

    /** Only one of these at a time, and only with what does not change the subscription. Checked in Stripe test mode on 2026-12-31. */
    private const ALONE = ['cancel_now', 'pause', 'resume_at'];

    private const PAUSE = [
        'bill_for' => ['outstanding_usage_through' => ['!' => ['type'], 'type' => 'e:none|now'], 'unused_time_from' => ['!' => ['type'], 'type' => 'e:item_current_period_start|none|now']],
        'invoicing_behavior' => 'e:invoice|pending_invoice_item',
        'type' => 'e:subscription',
    ];

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Billing $billing, private PlanReader $reader, private PlanChanges $changes, private Periods $periods, private Discounts $discounts, private TaxRates $taxRates, private SubscriptionTerms $terms, private Library $library, private SubscriptionSchedules $schedules, private Subscriptions $subscriptions, private Pauses $pauses, private Delays $delays, private InvoiceItems $items, private InvoiceDetails $invoiceDetails, private Accounts $accounts, private BillingSchedules $billAhead, Events $events)
    {
        $billing->onLookingAhead(fn (Subscription $subscription): Invoice => $this->next($subscription, $events->version()));
    }

    /**
     * The next invoice of a subscription as it is, for the event that announces it.
     *
     * @link https://docs.stripe.com/api/events/types#event_types-invoice.upcoming
     */
    private function next(Subscription $subscription, ApiVersion $version): Invoice
    {
        $none = Parameters::ofPage(RecordedRequest::fromStripePhp('POST', '/v1/invoices/create_preview', [], [], 0));
        $customer = $this->vault->customer($subscription->customer, $subscription->account) ?? throw StripeError::missingInvoiceCustomer();

        return $this->ofChange(clone $subscription, $customer, $this->reader->change($subscription, $none, $version), $subscription, $none, '', $version, hasCoupon: false);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/invoices/upcoming' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->upcoming($request, $version),
            'GET /v1/invoices/upcoming/lines' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->lines($request, $version),
            'POST /v1/invoices/create_preview' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/invoices/upcoming?api-version=2023-08-16 */
    public function upcoming(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPCOMING, ['automatic_tax', 'coupon', 'currency', 'customer', 'customer_details', 'discounts', 'invoice_items', 'issuer', 'on_behalf_of', 'preview_mode', 'schedule', 'schedule_details', 'subscription', ...array_map(fn (string $name): string => "subscription_{$name}", self::DETAILS), 'subscription_details', 'subscription_trial_from_plan']);

        if ($params->has('subscription_details')) { // The newer names for the same.
            return $this->answer($request, $params, $params->nested('subscription_details', self::FOR_PREVIEW), '', $version);
        }

        return $this->answer($request, $params, $params, 'subscription_', $version);
    }

    /** @link https://docs.stripe.com/api/invoices/upcoming_invoice_lines?api-version=2023-08-16 */
    private function lines(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = array_diff_key($request->params, array_flip(Page::PARAMETERS));

        return KeptPreview::page(KeptPreview::linesOf($this->upcoming($request->through('GET', '/v1/invoices/upcoming', $params), $version)->body), Parameters::ofPage($request), $request->path);
    }

    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, ['automatic_tax', 'coupon', 'currency', 'customer', 'customer_details', 'discounts', 'invoice_items', 'issuer', 'on_behalf_of', 'preview_mode', 'schedule', 'schedule_details', 'subscription', 'subscription_details']);
        // Older API versions look for what waits, as the older endpoint does. Checked in Stripe test mode on 2026-12-29.
        if (! $version->isBefore(ApiVersion::March2025) && array_filter(['invoice_items', 'schedule', 'schedule_details', 'subscription', 'subscription_details'], $params->has(...)) === []) {
            throw StripeError::billingRule('A preview needs a subscription, a schedule, or the subscription_details[items] of a new one.');
        }

        // Checked in Stripe test mode on 2026-12-29, except for those since 2026, which follow the specification.
        foreach (['billing_mode' => ApiVersion::June2025, 'billing_schedules' => ApiVersion::April2026, 'metadata' => ApiVersion::June2026, 'pause' => ApiVersion::August2026] as $name => $since) {
            if ($version->isBefore($since) && array_key_exists($name, $params->map('subscription_details'))) {
                throw StripeError::unknownParameter("subscription_details[{$name}]");
            }
        }

        return $this->answer($request, $params, $params->nested('subscription_details', self::FOR_PREVIEW), '', $version, isKept: true);
    }

    /** @param  Parameters  $details  The change, whose names begin with the prefix. */
    private function answer(RecordedRequest $request, Parameters $params, Parameters $details, string $prefix, ApiVersion $version, bool $isKept = false): Response
    {
        return $this->delays->lookingAhead(fn (): Response => $this->look($request, $params, $details, $prefix, $version, $isKept));
    }

    private function look(RecordedRequest $request, Parameters $params, Parameters $details, string $prefix, ApiVersion $version, bool $isKept): Response
    {
        $isRecurring = self::isRecurring($params, $details, $prefix);
        $customerId = $params->notEmpty('customer');
        $customer = $customerId === null ? null : $this->vault->customer($customerId, $request->account());
        if ($customerId !== null && ($customer === null || $customer->isDeleted)) {
            throw StripeError::noSuchCustomer($customerId, 404, 'customer');
        }
        if ($params->has('invoice_items') && ($isRecurring || $details->boolean("{$prefix}cancel_now"))) {
            throw $isRecurring ? self::recursOnly() : StripeError::billingRule('A preview of a subscription that ends now takes no invoice_items.');
        }
        if ($customer === null && array_filter(['invoice_items', 'schedule', 'schedule_details', 'subscription', 'subscription_details', "{$prefix}items"], $params->has(...)) === []) {
            throw StripeError::billingRule('A preview needs a customer, a subscription, a schedule, invoice_items or the items of a new subscription.');
        }
        $schedule = $this->schedule($params, $prefix, $request->account());
        if ($schedule !== null && $customer !== null && $schedule->text('customer') !== $customer->id) {
            throw StripeError::billingRule("The schedule {$schedule->id} belongs to another customer.");
        }
        $isOver = $schedule !== null && ! in_array($schedule->text('status'), ['active', 'not_started'], true);
        $id = $schedule === null ? $params->notEmpty('subscription') : ($isOver ? null : $schedule->text('subscription'));
        if ($id !== null && $params->has('currency')) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue('A preview takes a currency or a subscription, not both.', 'currency');
        }
        $subscription = $id === null ? null : $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuchSubscription($id, 'subscription');
        $isWithout = $isOver && $this->billing->running((string) $schedule->text('customer')) === []; // Then only what waits for the customer is left.
        if ($isOver && ! $isWithout) {
            throw StripeError::nothingUpcoming();
        }
        if ($schedule === null && $subscription === null && ($customer !== null || $params->has('invoice_items')) && ! $params->has('schedule_details') && ! $details->has("{$prefix}items")) {
            $subscription = $customer === null ? null : array_values($this->billing->running($customer->id))[0] ?? null;
            $isWithout = $subscription === null;
        }
        if ($subscription !== null && $details->has("{$prefix}billing_mode")) {
            throw StripeError::billingRule('A preview of a subscription that exists uses the billing mode of that subscription.');
        }
        if ($subscription !== null && $details->has("{$prefix}start_date")) { // This and the next one were checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('A subscription that exists has started already.', $details->name("{$prefix}start_date"));
        }
        self::ensureAlone($details, $prefix);
        if ($details->has("{$prefix}resume_at") && $subscription?->status !== 'paused') {
            throw StripeError::billingRule('resume_at is for a subscription that is paused.');
        }
        if ($subscription?->status === 'paused' && $schedule === null && ! $details->has("{$prefix}resume_at") && ! $details->boolean("{$prefix}cancel_now")) {
            throw StripeError::nothingUpcoming();
        }
        if ($isRecurring && $subscription?->schedule !== null) {
            throw self::recursOnly();
        }
        $owner = $subscription->customer ?? $schedule?->text('customer');
        $customer ??= $owner === null ? null : $this->vault->customer($owner, $request->account());
        $customer = $this->described($customer, $params, $request->account()) ?? new Customer($request->account()); // It needs none. Checked in Stripe test mode on 2027-01-01.
        [$planned, $proration] = $params->has('schedule_details') && ! $isOver ? $this->schedules->planned($schedule, $customer, $request, $version) : [null, ''];
        $schedule = $planned ?? $schedule;
        $changes = $planned === null || $subscription === null ? $details : $this->ofPhase($subscription, $this->schedules->changesNow($planned, $subscription, $proration));
        $preview = match (true) {
            $subscription !== null && $details->has("{$prefix}resume_at") => $this->ofResumption($this->reduced($subscription, $params, $details, $prefix, $version), $customer, $details, $prefix, $version),
            $subscription !== null && $prefix === '' && $details->has('pause') => $this->ofPauseNow($this->reduced($subscription, $params, $details, $prefix, $version), $customer, $details),
            $isRecurring && $subscription !== null => $this->ofRecurring($this->reduced($subscription, $params, $details, $prefix, $version), $customer, $this->reader->change($subscription, $details, $version, $prefix), $version),
            $isWithout => $this->ofWaiting($customer, $params, $details, $prefix, $version),
            $schedule !== null && $subscription === null => $this->ofBeginning($schedule, $customer, $version, isPlanned: $planned !== null),
            $subscription === null => $this->ofNew($customer, $params, $details, $prefix, $version, $isRecurring),
            $planned !== null => $this->ofChange($this->reduced($this->reduced($subscription, $changes, $changes, '', $version), $params, $changes, '', $version), $customer, $this->reader->change($subscription, $changes, $version), $subscription, $changes, '', $version, hasCoupon: $params->has('coupon'), planned: $planned),
            default => $this->ofChange($this->reduced($subscription, $params, $details, $prefix, $version), $customer, $this->reader->change($subscription, $details, $version, $prefix), $subscription, $details, $prefix, $version, hasCoupon: $params->has('coupon')),
        };

        if ($params->has('invoice_items')) {
            $isWithout || $preview->addToPreview(...$this->items->forPreview($params, $customer, $preview->currency, $subscription?->now() ?? $preview->created, $version));
        }
        $this->sharedBy($preview, $params);
        $preview->isKept = $isKept;
        $this->billing->previewed = $preview;
        $preview->isLater = $preview->isLater || $planned !== null; // Also when the change is billed at once. Checked in Stripe test mode on 2026-12-30.
        $body = $preview->toArray($version);
        if ($isKept) {
            $this->billing->keepPreview(new KeptPreview($preview->shownId(), $preview->account, $body, $version));
        }

        return new Response(200, $body);
    }

    private static function ensureAlone(Parameters $details, string $prefix): void
    {
        foreach (self::ALONE as $name) {
            if ($name === 'cancel_now' && $prefix === '' && $details->has('items') && $details->has($name)) { // Even cancel_now=false. Checked in Stripe test mode on 2027-01-01.
                throw StripeError::refusedValue('You may only specify one of these parameters: cancel_now, items.', $details->name($name));
            }
            if (! $details->has($prefix.$name) || ($name === 'cancel_now' && ! $details->boolean($prefix.$name))) {
                continue;
            }
            foreach ([...self::ALONE, 'items', 'metadata'] as $other) {
                if ($other !== $name && $details->has($prefix.$other) && ($name !== 'cancel_now' || $other !== 'metadata')) {
                    $names = [$name, $other];
                    sort($names);

                    throw StripeError::refusedValue("You may only specify one of these parameters: {$names[0]}, {$names[1]}.", $details->name($prefix.$names[0]));
                }
            }
        }
    }

    /**
     * What a paused subscription costs when it goes on now. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-subscription_details-resume_at
     */
    private function ofResumption(Subscription $subscription, Customer $customer, Parameters $details, string $prefix, ApiVersion $version): Invoice
    {
        $details->choice("{$prefix}resume_at", ['now']);
        $details->choice("{$prefix}billing_cycle_anchor", ['now']);
        $given = $details->choice("{$prefix}proration_behavior", ['always_invoice', 'create_prorations', 'none']);
        $proration = in_array($given, ['always_invoice', 'none'], true) ? $given : 'create_prorations';
        [$next, $items, $whole] = $this->pauses->ahead($subscription, new PlanChange(items: $subscription->items, proration: $proration, restarts: true), $version);
        $lines = [...PlanChanges::newestFirst([...$this->billing->waitingFor($subscription), ...$items]), ...$whole];
        $now = $subscription->now();
        if ($whole !== [] || ($items !== [] && $proration === 'always_invoice')) {
            return Invoice::preview($next, $customer, 'upcoming', $lines, ['start' => $now, 'end' => $now], isLater: false);
        }
        $period = ['start' => $next->periodStart, 'end' => $next->periodEnd];
        $next->startNextPeriod();

        return Invoice::preview($next, $customer, 'upcoming', [...$lines, ...$this->periods->lines($next, $version)], $period, isLater: true);
    }

    /**
     * What a pause gives back and bills, when that makes an invoice at once. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-subscription_details-pause
     */
    private function ofPauseNow(Subscription $subscription, Customer $customer, Parameters $details): Invoice
    {
        $terms = PauseTerms::of($details->typed('pause', self::PAUSE) ?? []);
        Subscriptions::ensureCanPause($subscription);
        $items = $terms->isInvoiced ? $this->changes->creditsOfPause($subscription, $terms) : [];
        if ($items === []) {
            throw StripeError::nothingUpcoming();
        }

        return Invoice::preview($subscription, $customer, 'upcoming', PlanChanges::newestFirst($items), ['start' => $subscription->periodStart, 'end' => $subscription->now()], isLater: true);
    }

    /** Whoever the request names as its issuer, and as the business that it is for. Checked in Stripe test mode on 2026-12-30. */
    private function sharedBy(Invoice $preview, Parameters $params): void
    {
        if ($params->has('issuer')) {
            $preview->issuer = $this->invoiceDetails->issuer($params);
        }
        if ($params->has('on_behalf_of')) {
            $account = $params->isEmpty('on_behalf_of') ? null : (string) $params->string('on_behalf_of');
            if ($account === null && $params->has('subscription_details') && ! $params->has('subscription')) { // Checked in Stripe test mode on 2027-01-01.
                throw StripeError::refusedValue('You may only specify one of these parameters: on_behalf_of, subscription_details.', 'on_behalf_of');
            }
            $account === null || $this->accounts->ensureExists($account, 'on_behalf_of', 'on_behalf_of');
            $preview->terms = new ConnectTerms($preview->terms->fee, $account, $preview->terms->destination, $preview->terms->amount);
        }
    }

    /**
     * Whether the preview is of what a subscription costs every time. That knows no prorations, trials, ends or schedules.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-preview_mode
     */
    private static function isRecurring(Parameters $params, Parameters $details, string $prefix): bool
    {
        $mode = $params->string('preview_mode');
        if (! in_array($mode, [null, 'next', 'recurring'], true)) {
            throw StripeError::refusedValue('preview_mode takes next or recurring.', 'preview_mode');
        }
        if ($mode !== 'recurring') {
            return false;
        }
        if ($details->has("{$prefix}billing_cycle_anchor")) {
            throw StripeError::refusedValue('A preview of what recurs takes no billing_cycle_anchor.', $details->name("{$prefix}billing_cycle_anchor"));
        }
        $isMore = $params->has('schedule') || $params->has('schedule_details') || ! in_array($details->string("{$prefix}proration_behavior"), [null, 'none'], true);
        foreach (['cancel_at', 'cancel_at_period_end', 'cancel_now', 'proration_date', 'trial_end'] as $name) {
            $isMore = $isMore || $details->has("{$prefix}{$name}");
        }

        return $isMore ? throw self::recursOnly() : true;
    }

    private static function recursOnly(): StripeError
    {
        return StripeError::billingRule('A preview of what recurs has no prorations, trials, cancellations, schedules or invoice items.');
    }

    /** Without what waits, and without discounts for one invoice only. Checked in Stripe test mode on 2026-12-30. */
    private function ofRecurring(Subscription $subscription, Customer $customer, PlanChange $change, ApiVersion $version): Invoice
    {
        if ($subscription->endsWithPeriod() || $subscription->hasEnded() || $subscription->status === 'paused') {
            throw StripeError::nothingUpcoming();
        }
        $isOther = Subscription::shortestOf($change->items)->price->recurring !== Subscription::shortestOf($subscription->items)->price->recurring;
        $from = $change->changes($subscription) ? $subscription->now() : null;
        $subscription->items = $change->items;
        $start = $subscription->periodStart;
        if ($isOther) { // Checked in Stripe test mode on 2026-12-30.
            $changed = $subscription->isTrialPeriod() ? clone $subscription : $subscription; // The trial ends as it would have.
            $changed->isClassic() ? $changed->restart($changed->now()) : $changed->useNewInterval();
            $start = $subscription->isTrialPeriod() ? max($start, $changed->periodStart) : $changed->periodStart;
        }
        $period = ['start' => $start, 'end' => $subscription->periodEnd];
        self::keepLasting($subscription);
        $subscription->startNextPeriod();
        $preview = Invoice::preview($subscription, $customer, 'upcoming', $this->periods->lines($subscription, $version), $period, isLater: true, from: $from);
        $preview->isRecurring = $preview->isUpcoming = true;

        return $preview;
    }

    private static function keepLasting(Subscription $subscription): void
    {
        $subscription->discounts = Discount::lasting($subscription->discounts);
        $subscription->items = array_map(fn (SubscriptionItem $item): SubscriptionItem => $item->withDiscounts(Discount::lasting($item->discounts)), $subscription->items);
    }

    /**
     * The schedule whose next invoice the request asks for. That says enough about the subscription.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-schedule
     */
    private function schedule(Parameters $params, string $prefix, ?string $account): ?Record
    {
        if ($params->has('schedule_details')) { // Checked in Stripe test mode on 2026-12-30.
            foreach (['subscription', 'subscription_details'] as $name) {
                if ($params->has($name)) {
                    throw StripeError::refusedValue("A preview takes schedule_details or {$name}, not both.", 'schedule_details');
                }
            }
        }
        $id = $params->notEmpty('schedule');
        if ($id === null) {
            return null;
        }
        foreach (['subscription', ...($prefix === '' ? ['subscription_details'] : array_map(fn (string $name): string => $prefix.$name, self::DETAILS))] as $name) {
            if ($params->has($name)) {
                throw StripeError::refusedValue("A preview takes schedule or {$name}, not both.", 'schedule');
            }
        }
        if ($params->has('currency')) {
            throw StripeError::refusedValue('A preview takes a currency or a schedule, not both.', 'currency');
        }

        return $this->library->record('subscription_schedule', $id, $account) ?? throw StripeError::noSuch(400, 'subscription schedule', $id, 'schedule');
    }

    /** The first invoice of a schedule that starts later. Checked in Stripe test mode on 2026-12-30. */
    private function ofBeginning(Record $schedule, Customer $customer, ApiVersion $version, bool $isPlanned): Invoice
    {
        [$subscription, , $lines] = $this->schedules->beginning($schedule, $version);
        $start = SubscriptionSchedules::startsAt($schedule);
        if ($isPlanned && $subscription->isClassic()) { // What waits comes first then.
            $waits = fn (InvoiceLine $line): bool => $line->item instanceof InvoiceItem && $line->item->subscription === null;
            $lines = [...array_values(array_filter($lines, $waits)), ...array_values(array_filter($lines, fn (InvoiceLine $line): bool => ! $waits($line)))];
        }

        return $lines === [] ? throw StripeError::nothingUpcoming() : Invoice::preview($subscription, $customer, 'upcoming', $lines, ['start' => $start, 'end' => $start], isLater: true);
    }

    /**
     * The customer with the address that the request gives, or somebody who does not exist yet.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-customer_details
     */
    private function described(?Customer $customer, Parameters $params, ?string $account): ?Customer
    {
        if (! $params->has('customer_details')) {
            return $customer;
        }
        $details = $params->nested('customer_details', ['address', 'shipping', 'tax', 'tax_exempt', 'tax_ids']);
        $described = $customer === null ? new Customer($account) : clone $customer;
        $described->address = $details->has('address') ? Customers::address($details) : $described->address;
        $described->shipping = Customers::shipping($described, $details);
        $described->ipAddress = $details->nested('tax', ['ip_address'])->notEmpty('ip_address') ?? $described->ipAddress;
        $described->taxExempt = $details->isEmpty('tax_exempt') ? $described->taxExempt : $details->oneOf('tax_exempt', ['exempt', 'none', 'reverse']) ?? $described->taxExempt;
        if ($details->has('tax_ids')) {
            if ($details->isEmpty('tax_ids')) {
                throw StripeError::emptyParameter('customer_details[tax_ids]');
            }
            $ids = array_map(fn (Parameters $one): Record => new Record('tax_id', '', $account, ['type' => $one->required('type'), 'value' => $one->required('value')]), $details->each('tax_ids', ['type', 'value']));
            foreach ($ids as $place => $id) {
                TaxIds::ensureValid((string) $id->text('type'), (string) $id->text('value'), "customer_details[tax_ids][{$place}][value]");
            }
            $described->taxIds = fn (): array => $ids; // They take the place of those that the customer has. Checked in Stripe test mode on 2026-12-30.
        }

        return $described;
    }

    /**
     * Invoice items wait for the next invoice of a customer even when there is no subscription.
     *
     * Checked in Stripe test mode on 2026-12-29.
     */
    private function ofWaiting(Customer $customer, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Invoice
    {
        foreach (self::FOR_PREVIEW as $name) {
            if ($details->has("{$prefix}{$name}")) {
                throw StripeError::billingRule('A preview of a change needs a subscription, or the items of a new one.');
            }
        }
        $currency = $params->string('currency') ?? $customer->currency;
        $given = $params->has('invoice_items') ? $params->each('invoice_items')[0] ?? null : null;
        $currency ??= $given?->string('currency') ?? $this->catalogue->price($given?->string('price') ?? '', $customer->account)?->currency;
        $waiting = $currency === null ? [] : $this->billing->waitingOf($customer, null, $currency);
        [$new, $changed] = $currency === null || $given === null ? [[], []] : $this->items->forPreview($params, $customer, $currency, $customer->now(), $version);
        if ($currency === null || ($waiting === [] && $new === [])) {
            throw StripeError::nothingUpcoming();
        }
        $preview = Invoice::previewOfWaiting($customer, $currency, PlanChanges::newestFirst($waiting));
        $preview->addToPreview($new, $changed);
        $preview->discounts = $this->discounts->readFor($params, new Purchase($customer->id, $customer->account, $currency, null, $preview->created, isOfInvoice: true), $version, $preview->discounts);
        $preview->automaticTax = $this->taxRates->automatic($params);
        $preview->automaticTax?->ensureFits([...$waiting, ...$new], []);
        $preview->locate();

        return $preview;
    }

    private function ofNew(Customer $customer, Parameters $params, Parameters $details, string $prefix, ApiVersion $version, bool $isRecurring): Invoice
    {
        $now = max([Clock::now(), ...array_map(fn (Subscription $other): int => $other->now(), array_values($this->billing->running($customer->id)))]); // Their subscriptions share one time.
        if ($details->boolean("{$prefix}cancel_now")) { // This and the next one were checked in Stripe test mode on 2026-12-30.
            throw StripeError::refusedValue('A new subscription does not end now.', $details->name("{$prefix}cancel_now"));
        }
        if ($details->has("{$prefix}proration_date")) {
            throw StripeError::refusedValue('proration_date is for a preview of a subscription that exists.', 'proration_date');
        }
        if ($prefix === '' && $details->has('pause')) {
            throw StripeError::nothingUpcoming();
        }
        $start = $this->reader->count($details, "{$prefix}start_date");
        $created = max($now, $start ?? $now);
        $mode = BillingMode::read($details, $version);
        $items = $this->reader->newItems($details, $customer, $created, $mode, "{$prefix}items", $params->string('currency') ?? $customer->currency, isPreview: true); // Checked in Stripe test mode on 2026-12-29.
        $trialEnd = $details->string("{$prefix}trial_end") === 'now' ? null : $this->reader->count($details, "{$prefix}trial_end");
        $trialEnd ??= Subscriptions::trialFromPlan($details, $items, $created, "{$prefix}trial_from_plan");
        if ($trialEnd !== null && $trialEnd <= $now) {
            throw StripeError::refusedValue('trial_end has to be in the future.', $details->name("{$prefix}trial_end"));
        }
        $subscription = $this->reduced(new Subscription($customer->id, $items[0]->price->currency, $items, $created, $trialEnd, $customer->account, $mode), $params, $details, $prefix, $version);
        $subscription->automaticTax?->ensureFits($items, $subscription->taxRates);
        $anchor = $trialEnd !== null ? null : $this->newAnchor($subscription, $details, "{$prefix}billing_cycle_anchor", $version);
        if ($anchor !== null || ($start !== null && $start < $now)) {
            $subscription->beginOn($start !== null && $start < $now ? $start : null, $anchor);
        }
        $this->terms->endNew($subscription, $details, $version, $prefix);
        $subscription->billingSchedules = $this->billAhead->read($subscription, $details);

        if ($isRecurring) {
            self::keepLasting($subscription);
        }
        $waiting = $isRecurring ? [] : PlanChanges::newestFirst($this->billing->waitingFor($subscription));
        $isProrated = $details->string("{$prefix}proration_behavior") !== 'none';
        if ($start !== null && $start < $now && ! $isProrated && ! $subscription->isClassic()) { // Checked in Stripe test mode on 2026-12-30.
            $period = ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
            $subscription->startNextPeriod();

            return Invoice::preview($subscription, $customer, 'upcoming', [...$waiting, ...$this->periods->lines($subscription, $version)], $period, isLater: true, from: $now);
        }
        if ($anchor > $created && ! $isProrated) { // Nothing is billed before the anchor. Checked in Stripe test mode on 2027-01-01.
            $subscription->startNextPeriod();

            return Invoice::preview($subscription, $customer, 'upcoming', [...$waiting, ...$this->periods->lines($subscription, $version)], ['start' => $created, 'end' => $anchor], isLater: true, from: $now);
        }
        $lines = $this->periods->firstLines($subscription, $isProrated, $version);
        if ($lines === []) {
            throw StripeError::nothingUpcoming();
        }
        $isPart = fn (InvoiceLine $line): bool => $line->item instanceof InvoiceItem; // Of a period that began before.
        $lines = [...array_values(array_filter($lines, $isPart)), ...$waiting, ...array_values(array_filter($lines, fn (InvoiceLine $line): bool => ! $isPart($line)))];
        $preview = Invoice::preview($subscription, $customer, 'subscription_create', $lines, ['start' => $start !== null && $start < $now ? $subscription->periodStart : $created, 'end' => $created], isLater: false, from: $created);
        $preview->isRecurring = $isRecurring;

        return $preview;
    }

    /**
     * The moment that the bills of a new subscription count from. It can be over, unlike that of a real one. Checked in Stripe test mode on 2027-01-01.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-subscription_details-billing_cycle_anchor
     */
    private function newAnchor(Subscription $subscription, Parameters $details, string $name, ApiVersion $version): ?int
    {
        if (! $details->has($name)) {
            return null;
        }
        $param = $details->name($name);
        if ($version->isBefore(ApiVersion::September2026)) {
            $value = $details->isPlain($name) ? (string) $details->string($name) : '{}';
            if (in_array($value, ['now', 'unchanged'], true)) {
                return null;
            }
            $anchor = preg_match('/^\d{1,15}$/', $value) === 1 ? (int) $value : throw StripeError::notAnInteger('billing_cycle_anchor', $value);
        } else {
            if ($details->isPlain($name)) {
                throw $details->isEmpty($name) ? StripeError::emptyParameter($param) : StripeError::refusedValue('Invalid object', $param);
            }
            $given = $details->nested($name, ['type', 'timestamp']);
            $isMoment = $given->choice('type', ['now', 'timestamp', 'unchanged']) === 'timestamp';
            $anchor = $this->reader->count($given, 'timestamp');
            if ($isMoment && $anchor === null) {
                throw StripeError::refusedValue('Must provide `timestamp` if you provide `type=timestamp`', "{$param}[timestamp]");
            }
            if (! $isMoment && $anchor !== null) {
                throw StripeError::refusedValue("The parameter `{$param}[timestamp]` is not compatible with `type={$given->string('type')}`.", "{$param}[timestamp]");
            }
        }
        $last = Subscription::shortestOf($subscription->items)->price->periodEnd($subscription->created);
        if ($anchor !== null && $anchor > $last) {
            throw StripeError::refusedValue("billing_cycle_anchor cannot be later than next natural billing date ({$last}) for plan", 'billing_cycle_anchor');
        }

        return $anchor;
    }

    /** A copy with the discounts and tax rates that the request names, which nobody gets. */
    private function reduced(Subscription $real, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Subscription
    {
        $subscription = clone $real;
        if ($prefix === '') {
            $subscription->metadata = Metadata::merge($real->metadata, $details->metadata()); // Checked in Stripe test mode on 2026-12-31.
        }
        $subscription->discounts = $this->discounts->readFor($params, Purchase::of($real), $version, $real->discounts, isPreview: true);
        $subscription->taxRates = $this->taxRates->read($details, "{$prefix}default_tax_rates", $real->account, $real->taxRates);
        $subscription->automaticTax = $this->taxRates->automatic($params, $real->automaticTax);
        $subscription->ownDiscounts();

        return $subscription;
    }

    private function ofChange(Subscription $subscription, Customer $customer, PlanChange $change, Subscription $real, Parameters $details, string $prefix, ApiVersion $version, bool $hasCoupon, ?Record $planned = null): Invoice
    {
        if ($real->hasEnded()) {
            throw StripeError::nothingUpcoming();
        }
        if ($details->boolean("{$prefix}cancel_now")) {
            return $this->ofEnd($subscription, $customer, $change, $real, $details, $prefix);
        }
        $paused = $this->ofPause($subscription, $customer, $change, $real, $planned, $version);
        if ($paused !== null) {
            return $paused;
        }
        $subscription->automaticTax?->ensureFits($change->items, $subscription->taxRates);
        $oldEnds = $subscription->ends();
        if ($prefix === '' && $details->has('billing_schedules')) {
            $subscription->status !== 'trialing' || throw $details->unsupported('other billing_schedules during a trial');
            $subscription->billingSchedules = $this->billAhead->read($subscription, $details);
        }
        $this->terms->end($subscription, $details, $version, $prefix);
        // The flexible billing mode has nothing to prorate when a subscription ends with its period.
        $isMoved = $real->ending() !== $subscription->ending() && ($subscription->isClassic() || ! $subscription->cancelsAtPeriodEnd);
        $from = $planned === null && ($isMoved || $change->changes($real)) ? $change->from ?? $real->now() : null;
        $waiting = $this->billing->waitingFor($real);
        if ($subscription->status === 'trialing') {
            $subscription->items = $change->items;
            if ($change->trialEnd !== null) {
                $subscription->moveTrialEnd($change->trialEnd);
            }
            [$new, $full] = [[], []];
            if ($change->endsTrial) {
                $subscription->restart($subscription->now());
                $full = $this->catalogue->invoiceLines($subscription);
            }
        } else {
            [$new, $full] = $this->changes->prorate($subscription, $oldEnds, $change, $version);
        }
        if ($full !== [] || ($new !== [] && $change->proration === 'always_invoice')) {
            $lines = [...$this->changes->withWaiting($subscription, $new, $change, startsPeriod: $full !== []), ...$full];

            return Invoice::preview($subscription, $customer, 'upcoming', $lines, ['start' => $subscription->periodStart, 'end' => $subscription->now()], isLater: false, from: $from);
        }
        [$subscription, $new, $waiting, $lines] = $this->throughPhases($subscription, $real, $new, $waiting, $hasCoupon, $version, $planned);
        if ($lines !== null) {
            return Invoice::preview($subscription, $customer, 'upcoming', $lines, ['start' => $subscription->periodStart, 'end' => $subscription->now()], isLater: true, from: $from);
        }
        $period = ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
        if ($subscription->endsWithPeriod()) {
            $next = $this->catalogue->lastUsage($subscription, $subscription->periodEnd);
        } else {
            $subscription->startNextUnbilledPeriod();
            $period = $subscription->billingSchedules === [] ? $period : ['start' => $subscription->previousStart(), 'end' => $subscription->periodStart];
            $next = $this->periods->lines($subscription, $version);
        }
        $lines = Periods::withPartsFirst($planned === null ? $this->changes->together($subscription, $new, $waiting, isRenewal: true) : PlanChanges::newestFirst([...$waiting, ...$new]), $next);
        if ($lines === []) {
            throw StripeError::nothingUpcoming();
        }
        $preview = Invoice::preview($subscription, $customer, 'upcoming', $lines, $period, isLater: true, from: $from);
        $preview->isUpcoming = ! $subscription->isClassic() || (! $subscription->endsWithPeriod() && ! $subscription->isPartial()); // There the last invoice has an ID like any other, and so has one for a part of a period.

        return $preview;
    }

    /**
     * The next invoice of a subscription that its schedule pauses before it renews. It comes when the subscription pauses, goes on or renews
     * after that. One that does not go on has none. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/pause/schedules#preview-a-pause-schedule-update
     */
    private function ofPause(Subscription $changed, Customer $customer, PlanChange $change, Subscription $real, ?Record $planned, ApiVersion $version): ?Invoice
    {
        $schedule = $planned ?? ($real->schedule === null ? null : $this->library->record('subscription_schedule', $real->schedule, $real->account));
        $entry = $schedule === null ? null : PauseSchedules::of($schedule->values);
        $step = $schedule === null ? null : PauseSchedules::next($schedule, $real);
        if ($real->status !== 'paused' && ($entry === null || $step === null || $step[0] !== 'pause' || $step[1] > $real->periodEnd)) {
            return null;
        }
        if ($entry === null || $step === null || $step[0] === 'settle') {
            throw StripeError::nothingUpcoming();
        }
        $subscription = clone $changed;
        $subscription->items = $change->items;
        $new = [];
        if ($step[0] === 'pause') {
            $subscription->moveTo($step[1]);
            $new = $this->changes->creditsOfPause($subscription, $terms = PauseSchedules::termsOf($entry['pause']));
            if ($terms->isInvoiced && $new !== []) {
                return Invoice::preview($subscription, $customer, 'upcoming', PlanChanges::newestFirst($new), ['start' => $subscription->periodStart, 'end' => $step[1]], isLater: true);
            }
            $subscription->stop();
        }
        $resumeAt = $entry['resume'] === null ? 0 : PauseSchedules::timeOf($entry['resume'], 'resume_at');
        if ($entry['resume'] === null || $resumeAt < $subscription->now()) {
            throw StripeError::nothingUpcoming();
        }
        $time = $subscription->now();
        while (($phase = $this->schedules->nextPhase($subscription, $time, $resumeAt, $planned)) !== null) {
            $time = $phase['start'];
            $subscription->items = $this->reader->change($subscription, $this->ofPhase($subscription, array_diff_key($phase['changes'], ['proration_behavior' => 1, 'trial_end' => 1])), $version)->items;
        }
        $subscription->moveTo($resumeAt);
        $how = PauseSchedules::change($subscription, $entry['resume']);
        [$next, $parts, $whole] = $this->pauses->ahead($subscription, $how, $version);
        $waiting = PlanChanges::newestFirst([...$this->billing->waitingFor($real), ...$new, ...$parts]);
        if ($whole !== [] || ($parts !== [] && $how->proration === 'always_invoice')) {
            return Invoice::preview($next, $customer, 'upcoming', [...$waiting, ...$whole], ['start' => $how->restarts ? $resumeAt : $next->periodStart, 'end' => $resumeAt], isLater: true);
        }
        $period = ['start' => $next->periodStart, 'end' => $next->periodEnd];
        $next->startNextPeriod();

        return Invoice::preview($next, $customer, 'upcoming', [...$waiting, ...$this->periods->lines($next, $version)], $period, isLater: true);
    }

    /**
     * What the phases of a schedule change until the next invoice. The discounts of the request count until the first of them. Only a single
     * coupon, as older API versions take it, comes back when the last phase has no discount. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
     *
     * @param  list<InvoiceItem>  $new  What the change of the request costs.
     * @param  list<InvoiceItem>  $waiting
     * @param  Record|null  $planned  The schedule as the request wants it.
     * @return array{Subscription, list<InvoiceItem>, list<InvoiceItem>, list<InvoiceLine>|null} The lines when a phase makes an invoice at its start.
     */
    private function throughPhases(Subscription $subscription, Subscription $real, array $new, array $waiting, bool $hasCoupon, ApiVersion $version, ?Record $planned): array
    {
        $asked = $subscription->discounts;
        $lines = null;
        $time = $subscription->now();
        while ($lines === null && ($phase = $this->schedules->nextPhase($subscription, $time, $subscription->periodEnd, $planned)) !== null) {
            $time = $phase['start'];
            if ($subscription->discounts === $asked) {
                $subscription->discounts = $real->discounts;
            }
            $old = $subscription->items;
            [$subscription, $change, $isPeriod] = $this->enter($subscription, $phase, $version);
            if ($isPeriod) {
                $fees = $this->subscriptions->feesWithPeriod($subscription, $phase['fees'], $old, $change->items, $version);
                $waiting = $subscription->isClassic() ? [...$fees, ...$waiting] : [...$waiting, ...$fees];
                break;
            }
            $change = $change->later($this->subscriptions->feesOf($subscription, $phase['fees'], $version));
            if ($subscription->status === 'trialing') { // Another trial follows.
                $subscription->items = $change->items;
                $subscription->prolongTrial($change->trialEnd ?? $subscription->periodEnd);
                $lines = [...$this->changes->withWaiting($subscription, [...PlanChanges::feesNow($subscription, $change), ...$new], $change, startsPeriod: true), ...$this->catalogue->invoiceLines($subscription)];

                continue;
            }
            $ends = $subscription->ends();
            $this->terms->end($subscription, $this->ofPhase($subscription, $phase['changes']), $version);
            [$prorations, $full] = $this->changes->prorate($subscription, $ends, $change, $version);
            foreach ($subscription->isClassic() ? $prorations : [] as $item) { // There a credit does not name a line that is on no invoice yet.
                $item->credits = array_filter($new, fn (InvoiceItem $other): bool => $item->credits?->isFor($other) === true) === [] ? $item->credits : null;
            }
            $fees = PlanChanges::feesNow($subscription, $change);
            $new = $subscription->isClassic() ? [...$new, ...$prorations, ...$fees] : [...$new, ...$fees, ...$prorations]; // Checked in Stripe test mode on 2026-12-30.
            if ($this->changes->isBilledNow($subscription, $change, $prorations, $full)) {
                $lines = [...$this->changes->withWaiting($subscription, $new, $change, startsPeriod: $full !== []), ...$full];
            }
        }
        if ($hasCoupon && $subscription->discounts === []) {
            $subscription->discounts = $asked;
        }

        return [$subscription, $new, $waiting, $lines];
    }

    /**
     * A copy of the subscription at the start of a phase of its schedule. One that begins together with a period, or during a trial, changes
     * the items without a proration, and a discount of the request does not go on in it. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
     *
     * @param  array{start: int, changes: array<string, mixed>, fees: list<mixed>}  $phase
     * @return array{Subscription, PlanChange, bool} Whether the phase begins together with a period.
     */
    private function enter(Subscription $subscription, array $phase, ApiVersion $version): array
    {
        $params = $this->ofPhase($subscription, $phase['changes']);
        $change = $this->reader->change($subscription, $params, $version);
        $isPeriod = $subscription->periodEnd === $phase['start'] && $change->trialEnd === null && ! $change->restarts && ($subscription->status === 'trialing' || Subscription::shortestOf($change->items)->price->recurring === Subscription::shortestOf($subscription->items)->price->recurring);
        $changed = clone $subscription;
        $changed->moveTo($phase['start']);
        $changed = $this->reduced($changed, $params, $params, '', $version);
        if ($isPeriod) {
            $this->terms->end($changed, $params, $version);
            $changed->items = $change->items;
            $changed->ownDiscounts();
        }

        return [$changed, $change, $isPeriod];
    }

    /** @param  array<string, mixed>  $changes */
    private function ofPhase(Subscription $subscription, array $changes): Parameters
    {
        return Parameters::ofPage(RecordedRequest::fromStripePhp('POST', "/v1/subscriptions/{$subscription->id}", [], $changes, 0));
    }

    /**
     * What Stripe would credit if the subscription ended now, with what waits for its next invoice.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-subscription_details-cancel_now
     */
    private function ofEnd(Subscription $subscription, Customer $customer, PlanChange $change, Subscription $real, Parameters $details, string $prefix): Invoice
    {
        // Which of the two Stripe names was checked in Stripe test mode on 2026-12-30. It ignores a proration_date.
        foreach (['items' => 'cancel_now', 'trial_end' => 'cancel_now', 'billing_cycle_anchor' => 'billing_cycle_anchor', 'cancel_at' => 'cancel_at', 'cancel_at_period_end' => 'cancel_at_period_end'] as $name => $param) {
            if ($details->has("{$prefix}{$name}")) {
                throw StripeError::refusedValue("A subscription that ends now takes no {$name}.", $details->name("{$prefix}{$param}"));
            }
        }
        $credits = $change->proration === 'none' ? [] : $this->changes->creditsAtEnd($subscription);
        $lines = [...$this->changes->together($subscription, $credits, $this->billing->waitingFor($real)), ...$this->catalogue->lastUsage($subscription, $subscription->now())];

        return $lines === [] ? throw StripeError::nothingUpcoming() : Invoice::previewOfEnd($subscription, $customer, $lines);
    }
}
