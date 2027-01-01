<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use Throwable;

/**
 * The Subscription endpoints and the rules that Stripe has for them.
 *
 * The errors come from Stripe test mode, checked on 2026-12-28. Most of them have no code.
 *
 * @internal
 */
final readonly class Subscriptions implements Endpoints
{
    private const CREATE = 'POST /v1/subscriptions';

    private const UPDATE = 'POST /v1/subscriptions/{subscription_exposed_id}';

    private const CANCEL = 'DELETE /v1/subscriptions/{subscription_exposed_id}';

    private const RESUME = 'POST /v1/subscriptions/{id}/resume';

    /** @link https://docs.stripe.com/api/subscriptions/pause */
    public const PAUSE = 'POST /v1/subscriptions/{id}/pause';

    private const MIGRATE = 'POST /v1/subscriptions/{id}/migrate';

    private const LIST = 'GET /v1/subscriptions';

    private const FEEDBACK = ['customer_service', 'low_quality', 'missing_features', 'other', 'switched_service', 'too_complex', 'too_expensive', 'unused'];

    /** @link https://docs.stripe.com/api/subscriptions/list#list_subscriptions-status */
    private const STATUSES = ['active', 'all', 'canceled', 'ended', 'incomplete', 'incomplete_expired', 'past_due', 'paused', 'trialing', 'unpaid'];

    /** "The maximum value is 730 days", which is two years. */
    private const LONGEST_TRIAL = 730;

    private const DAY = 24 * 60 * 60;

    private const LONGEST_DESCRIPTION = 500;

    private const FOR_NEW = [
        'add_invoice_items', 'application_fee_percent', 'automatic_tax', 'backdate_start_date', 'billing_mode', 'billing_cycle_anchor', 'billing_cycle_anchor_config', 'billing_schedules', 'billing_thresholds', 'cancel_at', 'cancel_at_period_end', 'collection_method',
        'coupon', 'currency', 'customer', 'days_until_due', 'default_payment_method', 'default_source', 'default_tax_rates', 'description', 'discounts',
        'invoice_settings', 'items', 'metadata', 'off_session', 'on_behalf_of', 'payment_behavior', 'payment_settings', 'pending_invoice_item_interval', 'promotion_code', 'proration_behavior', 'transfer_data', 'trial_end', 'trial_from_plan', 'trial_period_days',
        'trial_settings',
    ];

    private const FOR_CHANGE = [
        'add_invoice_items', 'application_fee_percent', 'automatic_tax', 'billing_cycle_anchor', 'billing_schedules', 'billing_thresholds', 'cancel_at', 'cancel_at_period_end', 'cancellation_details', 'collection_method', 'coupon', 'days_until_due', 'default_payment_method', 'default_source',
        'default_tax_rates', 'description', 'discounts', 'invoice_settings', 'items', 'metadata', 'off_session', 'on_behalf_of', 'pause_collection', 'payment_behavior', 'payment_settings', 'pending_invoice_item_interval', 'promotion_code',
        'proration_behavior', 'proration_date', 'transfer_data', 'trial_end', 'trial_from_plan', 'trial_settings',
    ];

    /** @link https://docs.stripe.com/billing/subscriptions/pending-updates-reference */
    private const CAN_WAIT = [
        'add_invoice_items', 'billing_cycle_anchor', 'cancel_at_period_end', 'discounts', 'expand', 'items', 'metadata', 'payment_behavior', 'proration_behavior', 'proration_date', 'trial_end', 'trial_from_plan',
    ];

    public function __construct(
        private Vault $vault,
        private Catalogue $catalogue,
        private Billing $billing,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Events $events,
        private PlanReader $reader,
        private PlanChanges $changes,
        private Periods $periods,
        private SubscriptionTerms $terms,
        private Pauses $pauses,
        private Discounts $discounts,
        private TaxRates $taxRates,
        private InvoiceDetails $details,
        private Library $library,
        private BillingSchedules $billAhead,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/subscriptions' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'POST /v1/subscriptions' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/subscriptions/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/subscriptions/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'POST /v1/subscriptions/{id}/pause' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->pause($request, $id, $version),
            'POST /v1/subscriptions/{id}/resume' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->resume($request, $id, $version),
            self::MIGRATE => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->migrate($request, $id, $version),
            'DELETE /v1/subscriptions/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->cancel($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/subscriptions/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, self::FOR_NEW);
        [$subscription, $customer, $invoice, $fees] = $this->draw($params, $request->account(), $version, $this->vault->timeOf($params->string('customer'), $request->account()));
        $behaviour = $this->paymentBehaviour($params);
        if ($invoice !== null && $subscription->collectionMethod === 'send_invoice') {
            $this->startWithDraft($subscription, $customer, $invoice);

            return new Response(200, $subscription->toArray($version));
        }
        if ($invoice !== null && $invoice->total() > 0 && ! $invoice->isTooSmall()) {
            return $this->orLeaveWaiting($invoice, fn (): Response => $this->startWithPayment($subscription, $customer, $invoice, $behaviour, $params->boolean('off_session'), $params, $version));
        }

        $response = $this->orLeaveWaiting($invoice, fn (): Response => $this->startWithoutPayment($subscription, $customer, $invoice, $behaviour, $params, $version));
        array_map($this->billing->addItem(...), $fees);

        return $response;
    }

    /**
     * When the subscription does not start, what was to be on its first invoice waits for another one.
     *
     * @param  Closure(): Response  $start
     */
    private function orLeaveWaiting(?Invoice $invoice, Closure $start): Response
    {
        try {
            return $start();
        } catch (Throwable $error) {
            foreach ($invoice?->lines() ?? [] as $line) {
                if ($line->item instanceof InvoiceItem) {
                    $line->item->invoice = null;
                }
            }

            throw $error;
        }
    }

    /** @return array{Subscription, Customer, Invoice|null, list<InvoiceItem>} What a request describes, before anything is charged, and the fees that wait for a later invoice. */
    private function draw(Parameters $params, ?string $account, ApiVersion $version, int $now, ?BillingMode $mode = null): array
    {
        $customer = $this->customer($params, $account);
        $this->paymentBehaviour($params);
        $isProrated = $params->oneOf('proration_behavior', ['always_invoice', 'create_prorations', 'none']) !== 'none';
        $trialEnd = $this->trialEnd($params, $now, $this->reader->count($params, 'backdate_start_date') ?? $now);
        $mode ??= BillingMode::read($params, $version);
        $items = $this->reader->newItems($params, $customer, $now, $mode);
        $trialEnd = self::trialFromPlan($params, $items, $now) ?? $trialEnd;
        $currency = $items[0]->price->currency;
        foreach ($this->billing->running($customer->id) as $other) {
            if ($other->currency !== $currency) {
                throw StripeError::billingRule("This customer has a subscription in {$other->currency}, so another one cannot be in {$currency}.");
            }
        }

        $subscription = new Subscription($customer->id, $currency, $items, $now, $trialEnd, $account, $mode);
        $subscription->followClock($customer);
        $subscription->description = $this->description($params, $params->notEmpty('description'));
        $subscription->metadata = $params->isEmpty('metadata') ? [] : Metadata::merge([], $params->map('metadata')); // Unlike others, it takes an empty one. Checked in Stripe test mode on 2027-01-01.
        $subscription->defaultPaymentMethod = $this->card($params, $params->notEmpty('default_payment_method'), $customer, $currency)?->id;
        $subscription->defaultSource = $this->source($params, $customer);
        $this->terms->collection($subscription, $params);
        $this->readSettings($subscription, $params);
        $this->terms->early($subscription, $params);
        $this->terms->begin($subscription, $params);
        $this->terms->share($subscription, $params);
        $this->details->changeSettings($subscription, $params);
        $this->terms->endNew($subscription, $params, $version);
        $subscription->billingSchedules = $this->billAhead->read($subscription, $params);

        $subscription->taxRates = $this->taxRates->read($params, 'default_tax_rates', $account);
        $subscription->automaticTax = $this->taxRates->automatic($params);
        ConnectTerms::ensureOwesTax($subscription->issuer, $subscription->automaticTax);
        $subscription->discounts = $this->discounts->readFor($params, Purchase::of($subscription), $version);
        $subscription->ownDiscounts();

        $fees = $this->reader->fees($params, $subscription);
        $this->ensureTaxable($subscription, $customer, [...$items, ...$fees]);
        if (! $isProrated && $fees !== [] && $this->periods->firstLines($subscription, false, $version) === []) {
            foreach ($fees as $fee) { // They wait for the first bill, and keep the time until then. Checked in Stripe test mode on 2026-12-30.
                $fee->subscription = $subscription;
                $fee->covers($subscription->periodStart, $subscription->periodEnd, $subscription->now());
            }

            return [$subscription, $customer, null, $fees];
        }
        $invoice = $this->firstInvoice($subscription, $customer, $fees, $isProrated, $version, $this->billing->waitingFor($subscription));

        return [$subscription, $customer, $invoice, []];
    }

    /**
     * Automatic tax needs a place and prices that say whether tax is in them. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/tax/subscriptions
     *
     * @param  list<InvoiceItem|SubscriptionItem>  $items
     */
    private function ensureTaxable(Subscription $subscription, Customer $customer, array $items): void
    {
        $subscription->automaticTax?->ensureFits($items, $subscription->taxRates);
        $subscription->automaticTax?->at($customer, $subscription->defaultPaymentMethod)->ensureLocated();
    }

    /**
     * What a customer has bought in Checkout. They were there to authenticate.
     *
     * @param  list<InvoiceItem>  $fees  What is only on the first invoice.
     * @param  bool  $isUnpaid  Whether the customer pays only after this.
     * @param  PaymentIntent|null  $earlier  The payment of an attempt that failed.
     * @param  bool  $isProrated  Whether the time until a chosen billing date is paid.
     */
    public function startInCheckout(Subscription $subscription, Customer $customer, array $fees, bool $isUnpaid, ?PaymentIntent $earlier, ApiVersion $version, bool $isProrated = true): void
    {
        $subscription->ownDiscounts();
        $invoice = $this->firstInvoice($subscription, $customer, $fees, $isProrated, $version);
        if ($invoice !== null) { // The flexible billing mode makes none for usage alone.
            $invoice->isPaidInCheckout = ! $isUnpaid;
            $invoice->isWaitingInCheckout = $isUnpaid;
        }
        $params = Parameters::ofPage(RecordedRequest::fromStripePhp('POST', '/v1/checkout/sessions', [], [], 0));
        $isCharged = $invoice !== null && $invoice->total() > 0 && ! $invoice->isTooSmall();
        if ($isCharged) { // Otherwise the failed payment stays behind on its own. Checked in Stripe test mode on 2026-12-29.
            $invoice->payment = $earlier;
        }
        $start = fn (): Response => $isCharged
            ? $this->startWithPayment($subscription, $customer, $invoice, $isUnpaid ? 'default_incomplete' : 'allow_incomplete', false, $params, $version)
            : $this->startWithoutPayment($subscription, $customer, $invoice, 'allow_incomplete', $params, $version, isCardNeeded: false);
        $succeeds = new PlannedOutcome(Outcome::Succeeds);
        $this->payments->confirmations->instead($succeeds, fn (): Response => $this->setups->outcomes->instead($succeeds, $start));
    }

    /**
     * What an accepted quote starts. Its first invoice waits for an hour before Stripe collects it.
     *
     * @link https://docs.stripe.com/quotes/accept
     *
     * @param  list<InvoiceItem>  $fees  What is only on the first invoice.
     */
    public function startByQuote(Subscription $subscription, Customer $customer, array $fees, ApiVersion $version): void
    {
        $subscription->ownDiscounts();
        if ($subscription->isClassic()) { // They stay with the quote. Checked in Stripe test mode on 2026-12-28.
            array_map(fn (Discount $discount): null => $discount->subscription = null, $subscription->discounts);
        }
        $subscription->saveDefaultPaymentMethod = null;
        $this->startWithDraft($subscription, $customer, $this->firstInvoice($subscription, $customer, $fees, true, $version));
    }

    /**
     * What the first phase of a schedule starts, which also waits for an hour.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules
     *
     * @param  array<string, mixed>  $given  What a request for a new subscription would have.
     */
    public function startInSchedule(array $given, string $schedule, BillingMode $mode, int $now, ?string $account, ApiVersion $version): Subscription
    {
        $request = self::request('/v1/subscriptions', $given, $account);
        [$subscription, $customer, $invoice] = $this->draw(Parameters::read($request, $version, self::CREATE, self::FOR_NEW), $account, $version, $now, $mode);
        $subscription->schedule = $schedule;
        $subscription->saveDefaultPaymentMethod = null;
        $this->startWithDraft($subscription, $customer, $invoice);

        return $subscription;
    }

    /**
     * What a schedule would begin, for a preview.
     *
     * @param  array<string, mixed>  $given
     * @return array{Subscription, Customer, list<InvoiceLine>}
     */
    public function planInSchedule(array $given, BillingMode $mode, int $now, ?string $account, ApiVersion $version): array
    {
        [$subscription, $customer, $invoice] = $this->draw(Parameters::read(self::request('/v1/subscriptions', $given, $account), $version, self::CREATE, self::FOR_NEW), $account, $version, $now, $mode);
        $lines = $invoice?->lines() ?? [];
        foreach ($lines as $line) {
            if ($line->item instanceof InvoiceItem) {
                $line->item->invoice = null; // It stays free for the real one.
            }
        }

        return [$subscription, $customer, $lines];
    }

    /**
     * What a phase bills once when it begins together with a period.
     *
     * @param  list<mixed>  $fees  Its add_invoice_items.
     * @param  list<SubscriptionItem>  $old  Those before the phase.
     * @param  non-empty-list<SubscriptionItem>  $items  Those of the phase.
     * @return list<InvoiceItem>
     */
    public function feesWithPeriod(Subscription $subscription, array $fees, array $old, array $items, ApiVersion $version): array
    {
        $read = $this->feesOf($subscription, $fees, $version);
        foreach ($read as $fee) {
            $fee->subscription = $subscription;
            // The classic billing mode gives them the period that is over, and so does the flexible one when the phase has the same items with the same tax rates. Checked in Stripe test mode on 2026-12-31.
            $fee->period = $subscription->isClassic() || (! $subscription->isTrialPeriod() && self::bill($old) === self::bill($items))
                ? ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd]
                : ['start' => $subscription->periodEnd, 'end' => Subscription::shortestOf($items)->price->periodEnd($subscription->periodEnd)];
        }

        return $read;
    }

    /**
     * @param  list<SubscriptionItem>  $items
     * @return list<array{string, int, list<string>}>
     */
    private static function bill(array $items): array
    {
        return array_map(fn (SubscriptionItem $item): array => [$item->price->id, $item->quantity, array_column($item->taxRates, 'id')], $items);
    }

    /**
     * @param  list<mixed>  $fees  As add_invoice_items has them.
     * @return list<InvoiceItem>
     */
    public function feesOf(Subscription $subscription, array $fees, ApiVersion $version): array
    {
        return $this->reader->fees(Parameters::read(self::request('/v1/subscriptions', ['add_invoice_items' => $fees], $subscription->account), $version, self::CREATE, self::FOR_NEW), $subscription);
    }

    /** @param  array<string, mixed>  $given */
    private static function request(string $path, array $given, ?string $account): RecordedRequest
    {
        return RecordedRequest::fromStripePhp('POST', $path, $account === null ? [] : ["Stripe-Account: {$account}"], $given, 0);
    }

    private function startWithDraft(Subscription $subscription, Customer $customer, ?Invoice $invoice): void
    {
        $invoice?->collectLater();
        $subscription->status = $subscription->trialEnd === null ? 'active' : 'trialing';
        $this->announceStart($subscription, $invoice, $customer);
    }

    /**
     * Checked in Stripe test mode on 2026-12-29, with 2023-10-16 and 2026-04-22.dahlia.
     *
     * @param  list<InvoiceItem>  $fees
     * @param  list<InvoiceItem>  $waiting  What the customer still owed. Checkout and quotes leave that for the next invoice.
     */
    private function firstInvoice(Subscription $subscription, Customer $customer, array $fees, bool $isProrated, ApiVersion $version, array $waiting = []): ?Invoice
    {
        if (IndianMandate::isNeededFor($this->vault->card(Payer::of($customer, $subscription)->id))) {
            IndianMandate::complete($subscription, $this->catalogue->nameOf($subscription->items[0]->price));
        }
        $lines = $this->periods->firstLines($subscription, $isProrated, $version);
        $first = [];
        foreach ($fees as $fee) {
            $fee->subscription = $subscription;
            $fee->covers($subscription->periodStart, $subscription->periodEnd, $subscription->now());
            array_unshift($first, InvoiceLine::ofItem($fee));
        }
        if ($lines !== []) { // Without anything to bill, it all goes on waiting.
            $first = [...$first, ...PlanChanges::newestFirst($waiting)];
        }
        // A part of a period is an invoice item too, and the newest one.
        $parts = $subscription->isFromPage ? [] : array_values(array_filter($lines, fn (InvoiceLine $line): bool => $line->item instanceof InvoiceItem));
        $rest = array_values(array_filter($lines, fn (InvoiceLine $line): bool => ! in_array($line, $parts, true)));
        $lines = [...$parts, ...$first, ...$rest];

        return $lines === [] ? null : Invoice::ofPeriod($subscription, $customer, $lines);
    }

    /** @link https://docs.stripe.com/api/subscriptions/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscriptions/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $subscription = $this->find($id, $request);
        $this->refuseToWaitFor($request);
        $request = $this->withoutQuantity($request, $subscription, Parameters::read($request, $version, self::UPDATE, [...self::FOR_CHANGE, 'quantity'], ['quantity']));
        $params = Parameters::read($request, $version, self::UPDATE, self::FOR_CHANGE);
        if ($subscription->hasEnded() && array_diff(array_keys($request->params), ['cancellation_details', 'metadata']) !== []) {
            throw StripeError::subscriptionHasEnded();
        }
        if ($subscription->schedule !== null && ($params->has('cancel_at') || $params->has('cancel_at_period_end'))) {
            throw StripeError::billingRule("The subscription {$id} belongs to the schedule {$subscription->schedule}, which says when it ends. Change or release the schedule.");
        }

        $this->ensureTrialFits($subscription, $params);

        return $this->makeChange($subscription, $params, $version);
    }

    /**
     * A trial cannot go on after the phase of the schedule that runs.
     *
     * Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/billing/subscriptions/subscription-schedules#updating-a-subscription-with-a-schedule
     */
    private function ensureTrialFits(Subscription $subscription, Parameters $params): void
    {
        $end = $params->string('trial_end') === 'now' ? null : $this->reader->count($params, 'trial_end');
        if ($subscription->schedule !== null && $end !== null && $subscription->phaseEnd !== null && $end > $subscription->phaseEnd) {
            throw StripeError::billingRule("The subscription {$subscription->id} belongs to the schedule {$subscription->schedule}, whose current phase ends before this trial_end. Change the schedule instead.", 'subscription');
        }
    }

    /** @link https://docs.stripe.com/billing/subscriptions/pending-updates-reference#supported-attributes */
    private function refuseToWaitFor(RecordedRequest $request): void
    {
        if (($request->params['payment_behavior'] ?? null) === 'pending_if_incomplete' && array_diff(array_keys($request->params), self::CAN_WAIT) !== []) {
            throw StripeError::refusedValue('With payment_behavior=pending_if_incomplete, an update can only change '.implode(', ', self::CAN_WAIT).'.', 'payment_behavior');
        }
    }

    /**
     * The quantity of a subscription is that of its only item. Stripe no longer documents it, but Laravel Cashier sends it.
     *
     * Checked in Stripe test mode with five API versions on 2026-12-29. Only the classic billing mode takes it.
     */
    private function withoutQuantity(RecordedRequest $request, Subscription $subscription, Parameters $params): RecordedRequest
    {
        if (! $params->has('quantity')) {
            return $request;
        }
        if ($params->has('items')) {
            throw StripeError::billingRule('An update takes items or quantity, not both.');
        }
        $quantity = $this->reader->count($params, 'quantity');
        if (! $subscription->isClassic()) {
            throw StripeError::billingRule('With the flexible billing mode, a subscription takes no quantity of its own. Use items.');
        }
        if (count($subscription->items) > 1) {
            throw StripeError::billingRule('This subscription has several items, so quantity does not say which one. Use items.');
        }

        return $request->through($request->method, $request->path, ['items' => [['id' => $subscription->items[0]->id, 'quantity' => (string) $quantity]]] + array_diff_key($request->params, ['quantity' => 1]));
    }

    /**
     * What a phase of a schedule changes. An invoice for it waits for an hour.
     *
     * @param  array<string, mixed>  $given  What an update of the subscription would have.
     * @param  list<mixed>  $fees  Its add_invoice_items.
     */
    public function changeInSchedule(Subscription $subscription, array $given, ApiVersion $version, array $fees = []): void
    {
        $request = self::request("/v1/subscriptions/{$subscription->id}", $given, $subscription->account);
        $this->makeChange($subscription, Parameters::read($request, $version, self::UPDATE, self::FOR_CHANGE), $version, isLater: true, fees: $this->feesOf($subscription, $fees, $version));
    }

    /**
     * What a phase changes that begins together with a period, which bills it.
     *
     * @param  array<string, mixed>  $given  What an update of the subscription would have.
     * @param  list<mixed>  $fees  Its add_invoice_items.
     */
    public function changeWithPeriod(Subscription $subscription, array $given, array $fees, ApiVersion $version): void
    {
        $params = Parameters::read(self::request("/v1/subscriptions/{$subscription->id}", $given, $subscription->account), $version, self::UPDATE, self::FOR_CHANGE);
        $plan = $this->reader->change($subscription, $params, $version);
        $before = clone $subscription;
        $this->change($subscription, $params, $version);
        if ($params->has('default_payment_method')) {
            $subscription->defaultPaymentMethod = $params->string('default_payment_method');
        }
        $subscription->items = $plan->items;
        $subscription->ownDiscounts();
        $this->discounts->replace($subscription->isClassic() ? $before->discounts : [], $subscription->discounts, $subscription->now(), isSwapped: isset($given['coupon']));
        $added = $this->feesWithPeriod($subscription, $fees, $before->items, $plan->items, $version);
        $this->discounts->replaceInPhase($before->itemDiscounts(), $subscription->itemDiscounts(), array_merge(...array_column($added, 'discounts')), $subscription->isClassic(), $subscription->now());
        foreach ($added as $fee) {
            $this->billing->addItem($fee);
        }
    }

    /** @param  list<InvoiceItem>  $fees */
    private function makeChange(Subscription $subscription, Parameters $params, ApiVersion $version, bool $isLater = false, array $fees = []): Response
    {
        // A copy goes first, so that a refused update leaves the subscription as it was.
        $changed = clone $subscription;
        $this->change($changed, $params, $version);
        if ($subscription->status === 'trialing' && $changed->billingSchedules !== $subscription->billingSchedules) {
            throw $params->unsupported('other billing_schedules during a trial');
        }
        $plan = $this->reader->change($subscription, $params, $version);
        $changed->automaticTax?->ensureFits($plan->items, $changed->taxRates);
        $payer = $this->vault->customer($subscription->customer, $subscription->account);
        if ($subscription->automaticTax === null && $payer !== null) { // One that has it already can go on without a place until it is billed.
            $changed->automaticTax?->at($payer, $params->notEmpty('default_payment_method') ?? $subscription->defaultPaymentMethod)->ensureLocated();
        }
        $this->changes->ensurePossible($changed, $subscription->ends(), $plan, $params, $version);
        $newCard = null;
        if ($params->has('default_payment_method')) {
            $given = $params->string('default_payment_method');
            $owner = $this->vault->customer($subscription->customer, $subscription->account);
            $newCard = $given === '' || $owner === null ? null : $this->card($params, $given, $owner, $subscription->currency)?->id;
        }
        $newSource = match (true) {
            ! $params->has('default_source') => $subscription->defaultSource,
            $params->isEmpty('default_source') || $payer === null => null,
            default => $this->source($params, $payer),
        };

        $before = clone $subscription;
        $this->change($subscription, $params, $version);
        $after = clone $subscription;
        $after->items = $plan->items;
        $after->ownDiscounts();
        if ($subscription->isClassic() && $subscription->cancelsAtPeriodEnd) {
            $subscription->cancelAtPeriodEnd(); // There every update renews the time of the cancellation. Checked in Stripe test mode on 2026-12-28.
        }
        $newCard = $params->has('default_payment_method') ? $newCard : $subscription->defaultPaymentMethod;
        $isLost = ($newCard !== $subscription->defaultPaymentMethod || $newSource !== $subscription->defaultSource) && $this->useCard($subscription, $newCard, $newSource, $params);
        // With the flexible billing mode, Stripe says nothing about a discount that a list leaves out. Only a single coupon or code takes the place of another one.
        // Checked in Stripe test mode on 2026-12-28.
        $began = $isLater ? $after->discounts : $after->allDiscounts();
        $this->discounts->replace(match (true) {
            ! $subscription->isClassic() => [],
            $isLater => $before->discounts,
            default => $before->allDiscounts(),
        }, $began, $subscription->now(), isSwapped: $params->has('coupon') || $params->has('promotion_code'));
        if ($isLater) {
            $this->discounts->replaceInPhase($before->itemDiscounts(), $after->itemDiscounts(), array_merge(...array_column($fees, 'discounts')), $subscription->isClassic(), $subscription->now());
        }
        $isLost = $this->changes->apply($subscription, $before, $isLater ? $plan->later($fees) : $plan->with($this->reader->fees($params, $subscription)), $params, $version) || $isLost;

        return new Response(200, $subscription->toArray($version), isLost: $isLost);
    }

    /** @link https://docs.stripe.com/api/subscriptions/cancel */
    public function cancel(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CANCEL, ['cancellation_details', 'invoice_now', 'prorate']);
        $subscription = $this->find($id, $request);
        if ($subscription->hasEnded()) {
            throw StripeError::noSuchSubscription($id);
        }
        $this->readCancellationDetails($subscription, $params, isEnding: true);
        $isProrated = $params->boolean('prorate');
        $isBilled = $params->boolean('invoice_now');
        $this->billing->cancel($subscription, fn () => $this->changes->end($subscription, $isProrated, $isBilled, $version));

        return new Response(200, $subscription->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscription_schedules/cancel */
    public function endInSchedule(Subscription $subscription, bool $isProrated, bool $isBilled, ApiVersion $version): void
    {
        $this->billing->cancel($subscription, fn () => $this->changes->end($subscription, $isProrated, $isBilled, $version));
    }

    /** @link https://docs.stripe.com/api/subscriptions/resume */
    public function resume(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::RESUME);
        $params = Parameters::ofPage($request);
        $subscription = $this->find($id, $request);
        if ($subscription->hasEnded()) {
            throw StripeError::noSuchSubscription($id);
        }
        if ($subscription->schedule !== null) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule("The subscription {$id} belongs to the schedule {$subscription->schedule}. Resume it with the pause_schedules of that.");
        }
        $this->pauses->resume($subscription, $this->reader->resumption($subscription, $params, $version), ($given['payment_behavior'] ?? null) === 'resume_on_payment_success', $params, $version);

        return new Response(200, $subscription->toArray($version));
    }

    /**
     * It pauses at once. The errors come from Stripe test mode, checked on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/pause
     */
    private function pause(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::PAUSE);
        $subscription = $this->find($id, $request);
        if ($subscription->hasEnded()) {
            throw StripeError::noSuchSubscription($id);
        }
        if ($subscription->schedule !== null) {
            throw StripeError::billingRule("The subscription {$id} belongs to the schedule {$subscription->schedule}. Pause it with the pause_schedules of that.");
        }
        self::ensureCanPause($subscription);
        $this->pauses->pause($subscription, PauseTerms::of($given));

        return new Response(200, $subscription->toArray($version));
    }

    /** What a pause asks of a subscription, also when a schedule makes it. Checked in Stripe test mode on 2026-12-30. */
    public static function ensureCanPause(Subscription $subscription): void
    {
        if ($subscription->isClassic()) {
            throw StripeError::billingRule('Only a subscription with the flexible billing mode can be paused. Migrate it first.');
        }
        if ($subscription->collectionMethod === 'send_invoice') {
            throw StripeError::billingRule('A subscription with collection_method=send_invoice cannot be paused.');
        }
        if (! in_array($subscription->status, ['active', 'past_due'], true)) {
            throw StripeError::billingRule("Only a subscription that is active or past due can be paused. This one is {$subscription->status}.");
        }
    }

    /**
     * From now on the flexible billing mode decides, also for what was billed before. There is no way back. Items that wait itemize their discounts too.
     *
     * @link https://docs.stripe.com/api/subscriptions/migrate
     */
    private function migrate(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Input::read($request, $version, self::MIGRATE);
        $mode = BillingMode::named(Parameters::ofPage($request));
        $subscription = $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuch(404, 'subscription', $id, 'subscription');
        if ($subscription->mode === BillingMode::Itemized && Parameters::ofPage($request)->nested('billing_mode', null)->nested('flexible', ['proration_discounts'])->string('proration_discounts') === 'included') {
            throw StripeError::refusedValue('A subscription that itemizes the discounts of prorations goes on doing so.');
        }
        if ($subscription->mode === $mode || $subscription->mode === BillingMode::Itemized) {
            return new Response(200, $subscription->toArray($version)); // Without an event, and with the time of the first migration.
        }
        $before = clone $subscription;
        [$subscription->mode, $subscription->modeSince] = [$mode, $subscription->isClassic() ? $subscription->now() : $subscription->modeSince];
        foreach ($mode === BillingMode::Itemized ? $this->billing->waitingFor($subscription) : [] as $item) {
            $item->itemize();
        }
        $this->events->changed('customer.subscription.updated', $before, $subscription);
        $this->billing->tellSchedule($subscription);

        return new Response(200, $subscription->toArray($version));
    }

    /** @link https://docs.stripe.com/api/subscriptions/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'automatic_tax', 'collection_method', 'created', 'current_period_end', 'current_period_start', 'customer', 'price', 'status', 'test_clock']);
        $customer = $params->notEmpty('customer');
        if ($customer !== null && $this->vault->customer($customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        $price = $params->notEmpty('price');
        if ($price !== null && $this->catalogue->price($price, $request->account()) === null) {
            throw StripeError::noSuchPrice($price, 'price');
        }
        $status = $params->string('status');
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw StripeError::refusedValue('A list of subscriptions takes one of these for status: '.implode(', ', self::STATUSES).'.', 'status');
        }
        $method = $params->string('collection_method');
        if (! in_array($method, [null, 'charge_automatically', 'send_invoice'], true)) {
            throw StripeError::refusedValue('collection_method is charge_automatically or send_invoice.', 'collection_method');
        }
        $tax = $params->nested('automatic_tax', ['enabled']);
        $isTaxed = $tax->has('enabled') ? $tax->boolean('enabled') : null;
        $clock = TestClocks::named($params->notEmpty('test_clock'), $this->library, $params, $request->account());
        [$created, $starts, $ends] = [Lists::range($params, 'created'), Lists::range($params, 'current_period_start'), Lists::range($params, 'current_period_end')];
        $hasStatus = fn (Subscription $subscription): bool => match ($status) {
            null => ! $subscription->hasEnded(), // "If no value is supplied, all subscriptions that have not been canceled are returned."
            'all' => true,
            'ended' => $subscription->hasEnded(),
            default => $subscription->shownStatus() === $status,
        };

        return Page::of(
            array_filter($this->billing->subscriptions($request->account()), $hasStatus),
            fn (Subscription $subscription): bool => ($customer === null || $subscription->customer === $customer) && ($price === null || $subscription->has($price))
                // Those of a test clock are only listed for that or for their customer. Checked in Stripe test mode on 2026-12-30.
                && ($clock === null ? $customer !== null || $subscription->clock === null : $subscription->clock === $clock->id)
                && ($method === null || $subscription->collectionMethod === $method)
                && ($isTaxed === null || ($subscription->automaticTax !== null) === $isTaxed)
                && Lists::isWithin($created, $subscription->created)
                && Lists::isWithin($starts, $subscription->periodStart)
                && Lists::isWithin($ends, $subscription->periodEnd),
            $params,
            $request->path,
            StripeError::noSuchSubscription(...),
            $version,
        );
    }

    /** Everything but the card, which takes a setup of its own. */
    private function change(Subscription $subscription, Parameters $params, ApiVersion $version): void
    {
        $subscription->taxRates = $this->taxRates->read($params, 'default_tax_rates', $subscription->account, $subscription->taxRates);
        $subscription->automaticTax = $this->taxRates->automatic($params, $subscription->automaticTax);
        if ($params->has('on_behalf_of') || $params->has('automatic_tax')) {
            ConnectTerms::ensureOwesTax($subscription->issuer, $subscription->automaticTax);
        }
        $subscription->taxStoppedFor = $params->has('automatic_tax') ? null : $subscription->taxStoppedFor;
        $subscription->discounts = $this->discounts->readFor($params, Purchase::of($subscription), $version, $subscription->discounts);
        $subscription->metadata = Metadata::merge($subscription->metadata, $params->metadata());
        if ($params->has('description')) {
            $subscription->description = $params->isEmpty('description') ? null : $this->description($params, $params->string('description'));
        }
        $this->terms->collection($subscription, $params);
        $this->readSettings($subscription, $params);
        $this->terms->early($subscription, $params);
        $this->terms->share($subscription, $params);
        $this->details->changeSettings($subscription, $params);
        $this->terms->pause($subscription, $params);
        $subscription->billingSchedules = $this->billAhead->read($subscription, $params);
        $this->terms->end($subscription, $params, $version);
        $subscription->billingSchedules = BillingSchedules::until($subscription);
        $this->readCancellationDetails($subscription, $params);
    }

    /**
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-payment_behavior
     */
    private function startWithPayment(Subscription $subscription, Customer $customer, Invoice $invoice, string $behaviour, bool $isOffSession, Parameters $params, ApiVersion $version): Response
    {
        $payer = Payer::of($customer, $subscription);
        $card = $this->vault->card($payer->id);
        if ($card === null && $behaviour !== 'default_incomplete') {
            throw StripeError::noCardToCharge();
        }
        $isTaken = $card === null || PaymentTypes::isTaken($card->type(), $invoice->currency); // Checked in Stripe test mode on 2026-12-30.
        if (! $isTaken && $payer->isSource) {
            throw StripeError::billingRule("The bank account of this customer does not take {$invoice->currency}."); // Checked in Stripe test mode on 2026-12-30.
        }
        $isUnverified = $payer->isSource && $card?->isUnverified() === true;
        $card = $isTaken || $behaviour !== 'default_incomplete' ? $card : null;
        $isOffSession = $isOffSession || ($card?->source?->isBankAccount() === true && ! $isUnverified); // Checked in Stripe test mode on 2026-12-30.
        ChargeLimits::ensureInvoice($invoice->amountDue(), $invoice->currency, ! $subscription->isClassic());
        $invoice->finalize();
        if ($invoice->amountDue() === 0) {
            return $this->startWithBalance($subscription, $customer, $invoice, $version);
        }
        if ($invoice->payment !== null) { // A promotion code can have changed it since the attempt in Checkout.
            $invoice->payment->amount = $invoice->amountDue();
        }
        if ($card !== null && ! $isTaken) {
            $payment = $this->payments->forInvoice($invoice, null, $isOffSession);
            $payment->invoice = null;
            $payment->cancel('failed_invoice');
            $this->events->payment($payment);
            PaymentIntents::ensureCurrency($card, $invoice->currency);
        }
        // Stripe takes debits in Canada by itself after your application has confirmed one for a subscription. Checked in Stripe test mode on 2026-12-30.
        if ($isUnverified || ($card?->type() === PaymentTypes::ACSS && ! $card->paysBills)) {
            $isTried = $behaviour !== 'default_incomplete';
            $payment = $this->payments->forInvoice($invoice, null, $isOffSession || ($isTried && ! ($isUnverified && $behaviour === 'error_if_incomplete')));
            $payment->types = $isUnverified ? $payment->types->withLegacyDebit() : $payment->types->including(PaymentTypes::ACSS);
            if ($behaviour === 'error_if_incomplete') {
                $payment->invoice = null;
                $payment->description = $isUnverified ? null : $payment->description;
                $payment->cancel('failed_invoice');
                $this->events->payment($payment);

                throw $isUnverified ? StripeError::billingRule('The bank account of this customer is not verified, so it cannot pay.') : StripeError::notConfirmedForBilling(); // Checked in Stripe test mode on 2026-12-30.
            }
            $invoice->isAttempted = $invoice->isCollecting = $isTried;
            $this->announceStart($subscription, $invoice, $customer);

            return new Response(200, $subscription->toArray($version));
        }
        $payment = $this->payments->forInvoice($invoice, $card, $isOffSession);
        if ($behaviour === 'default_incomplete' || $card === null) {
            $this->announceStart($subscription, $invoice, $customer);

            return new Response(200, $subscription->toArray($version));
        }

        $isLost = $this->payments->charge($payment, $isOffSession, null, $params, isByStripe: true);
        $this->events->payment($payment);
        if ($payment->status === 'succeeded') {
            $invoice->pay();
            $subscription->status = $subscription->trialEnd === null ? 'active' : 'trialing';
            $this->billing->keepCard($subscription, $payment);
            $this->announceStart($subscription, $invoice, $customer);

            return new Response(200, $subscription->toArray($version), isLost: $isLost);
        }
        if ($payment->status === 'processing') { // It begins before the money is there. Checked in Stripe test mode on 2026-12-29.
            $invoice->isCollecting = ! $invoice->isPaidInCheckout; // Checkout leaves the rest to you.
            $invoice->await();
            $subscription->status = $subscription->trialEnd === null ? 'active' : 'trialing';
            $this->billing->keepCard($subscription, $payment);
            $this->announceStart($subscription, $invoice, $customer);

            return new Response(200, $subscription->toArray($version));
        }
        if ($behaviour === 'error_if_incomplete') {
            $error = StripeError::firstPaymentFailed($payment, $card, $version);
            $payment->invoice = null;
            $payment->description = null; // Checked in Stripe test mode on 2026-12-30.
            $payment->cancel('failed_invoice');
            $this->events->payment($payment);

            throw $error;
        }
        $invoice->isCollecting = true;
        if (in_array($payment->status, ['requires_action', 'requires_confirmation'], true) && $payment->latestCharge === null) {
            $invoice->isAttempted = true; // Without a charge the attempt does not count.
        } else {
            $invoice->fail();
        }
        $this->announceStart($subscription, $invoice, $customer);

        return new Response(200, $subscription->toArray($version));
    }

    /** The credit of the customer pays all of it. */
    private function startWithBalance(Subscription $subscription, Customer $customer, Invoice $invoice, ApiVersion $version): Response
    {
        $invoice->payment = null;
        $invoice->pay();
        $subscription->status = $subscription->trialEnd === null ? 'active' : 'trialing';
        $this->announceStart($subscription, $invoice, $customer);

        return new Response(200, $subscription->toArray($version));
    }

    /**
     * A trial, or prices that add up to nothing or to too little to charge. The card is set up for the payments to come.
     *
     * @link https://docs.stripe.com/billing/subscriptions/trials
     *
     * @param  bool  $isCardNeeded  Checkout can leave it out.
     */
    private function startWithoutPayment(Subscription $subscription, Customer $customer, ?Invoice $invoice, string $behaviour, Parameters $params, ApiVersion $version, bool $isCardNeeded = true): Response
    {
        $card = $this->cardToSetUp($subscription, $customer);
        $isLost = false;
        if ($isCardNeeded || $card !== null) {
            [$setup, $isLost] = $this->setups->forSubscription($subscription, $card, $behaviour !== 'default_incomplete', $params);
            $subscription->pendingSetup = $setup?->status === 'succeeded' ? null : $setup;
        }
        $subscription->status = $subscription->trialEnd === null ? 'active' : 'trialing';
        $invoice?->finalize();
        $invoice?->pay();
        $this->announceStart($subscription, $invoice, $customer);

        return new Response(200, $subscription->toArray($version), isLost: $isLost);
    }

    /** @param  Invoice|null  $invoice  None when it is billed on another day, and not for the time until then. */
    private function announceStart(Subscription $subscription, ?Invoice $invoice, Customer $customer): void
    {
        $subscription->hasBegun = true;
        $subscription->latestInvoice = $invoice;
        $this->discounts->replace([], $subscription->allDiscounts(), $subscription->now());
        $this->billing->add($subscription, $invoice);
        if ($invoice === null) {
            $this->useCurrency($customer, $subscription);
            $this->events->record('customer.subscription.created', $subscription);

            return;
        }
        $this->discounts->use($invoice);
        $this->discounts->useAtStart($invoice, $subscription);
        if ($invoice->isCollecting && ! $invoice->isDraft() && ! $invoice->isAwaited) {
            $this->events->record('invoice.payment_failed', $invoice);
        }
        if ($invoice->isCollecting && $invoice->payment?->status === 'requires_action') {
            $this->events->record('invoice.payment_action_required', $invoice);
        }
        $this->useCurrency($customer, $subscription);
        $this->billing->applyBalance($invoice);
        foreach ($invoice->lines() as $line) {
            if ($line->item instanceof InvoiceItem && $this->billing->item($line->item->id, $subscription->account) === null) {
                $this->discounts->replace([], $line->item->discounts, $subscription->now());
                $this->billing->addItem($line->item);
            }
        }
        $this->events->record('invoice.created', $invoice);
        if (! $invoice->isDraft()) {
            $this->events->record('invoice.finalized', $invoice);
        }
        if ($invoice->status === 'paid') {
            $this->events->record('invoice.paid', $invoice);
            $this->events->record('invoice.payment_succeeded', $invoice);
        }
        $this->events->record('customer.subscription.created', $subscription);
    }

    private function useCurrency(Customer $customer, Subscription $subscription): void
    {
        $before = clone $customer;
        $customer->currency = $subscription->currency;
        $this->events->changed('customer.updated', $before, $customer);
    }

    /**
     * Stripe sets the new card up at once, or the customer's default card when the subscription loses its own.
     * Checked in Stripe test mode on 2026-12-28.
     *
     * @return bool Whether the response is lost.
     */
    private function useCard(Subscription $subscription, ?string $newCard, ?string $newSource, Parameters $params): bool
    {
        $previous = $subscription->pendingSetup;
        if ($previous !== null && ! in_array($previous->status, ['succeeded', 'canceled'], true)) {
            $this->setups->giveUp($previous);
        }
        $subscription->defaultPaymentMethod = $newCard;
        $subscription->defaultSource = $newSource;
        $card = $this->cardToSetUp($subscription, $this->vault->customer($subscription->customer, $subscription->account));
        [$setup, $isLost] = $this->setups->forSubscription($subscription, $card, true, $params);
        if ($setup !== null && $setup->status !== 'succeeded') {
            $subscription->pendingSetup = $setup;
        }

        return $isLost;
    }

    /** Stripe asks for another payment method when a bank account that is a source would have to pay. Checked in Stripe test mode on 2026-12-30. */
    private function cardToSetUp(Subscription $subscription, ?Customer $customer): ?PaymentMethod
    {
        $payer = Payer::of($customer, $subscription);
        $card = $this->vault->card($payer->id);

        return $payer->isSource && $card?->source?->isBankAccount() === true ? null : $card;
    }

    /** @link https://docs.stripe.com/api/subscriptions/create#create_subscription-default_source */
    private function source(Parameters $params, Customer $customer): ?string
    {
        $id = $params->notEmpty('default_source');
        $method = $id === null ? null : $this->vault->source($id, $customer) ?? throw StripeError::noSuch(400, 'source', $id, 'default_source');

        return $method?->isUnverified() === true ? throw StripeError::sourceNotReady() : $id;
    }

    private function customer(Parameters $params, ?string $account): Customer
    {
        $id = $params->notEmpty('customer') ?? throw StripeError::missingSubscriber();
        $customer = $this->vault->customer($id, $account);

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 404, 'customer') : $customer;
    }

    private function paymentBehaviour(Parameters $params): string
    {
        $behaviour = $params->string('payment_behavior') ?? 'allow_incomplete';

        return in_array($behaviour, ['allow_incomplete', 'default_incomplete', 'error_if_incomplete'], true)
            ? $behaviour
            : throw StripeError::refusedValue('A new subscription takes allow_incomplete, default_incomplete or error_if_incomplete for payment_behavior.', 'payment_behavior');
    }

    /** When the trial ends, or null without one. */
    private function trialEnd(Parameters $params, int $now, int $start): ?int
    {
        $days = $this->reader->count($params, 'trial_period_days');
        $end = $params->string('trial_end');
        if ($days !== null && $end !== null) {
            throw StripeError::refusedValue('A subscription takes trial_end or trial_period_days, not both.');
        }
        if ($days !== null) {
            return match (true) {
                $days === 0 => null,
                $days > self::LONGEST_TRIAL => throw StripeError::refusedValue('A trial can have at most '.self::LONGEST_TRIAL.' days.', 'trial_period_days'),
                $start + $days * self::DAY <= $now => throw StripeError::refusedValue('The trial would be over already.', 'trial_period_days'),
                default => $start + $days * self::DAY,
            };
        }

        return match (true) {
            $end === null, $end === 'now' => null,
            preg_match('/^[0-9]{1,18}$/', $end) !== 1 => throw StripeError::refusedValue('trial_end takes a Unix timestamp or now.', 'trial_end'),
            (int) $end <= $now => throw StripeError::refusedValue('trial_end has to be in the future.', 'trial_end'),
            (int) $end > $now + self::LONGEST_TRIAL * self::DAY => throw StripeError::refusedValue('A trial can have at most '.self::LONGEST_TRIAL.' days.', 'trial_end'),
            default => (int) $end,
        };
    }

    /**
     * The trial of its plans, when the request asks for it. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/subscriptions/create#create_subscription-trial_from_plan
     *
     * @param  non-empty-list<SubscriptionItem>  $items
     */
    public static function trialFromPlan(Parameters $params, array $items, int $now, string $name = 'trial_from_plan'): ?int
    {
        if (! $params->boolean($name)) {
            return null;
        }
        if ($params->has('trial_end') || $params->has('trial_period_days')) {
            throw StripeError::billingRule('trial_from_plan=true does not go together with trial_end or trial_period_days.');
        }
        $days = $items[0]->price->trialDays ?? 0;
        foreach ($items as $item) {
            if (($item->price->trialDays ?? 0) !== $days) {
                throw StripeError::refusedValue('The plans have trials of different lengths, so trial_from_plan does not say which one.', $name);
            }
        }

        return $days === 0 ? null : $now + $days * self::DAY;
    }

    private function description(Parameters $params, ?string $description): ?string
    {
        return $description !== null && mb_strlen($description) > self::LONGEST_DESCRIPTION
            ? throw StripeError::refusedValue('A description has at most '.self::LONGEST_DESCRIPTION.' characters.', $params->name('description'))
            : $description;
    }

    /** The card has to be attached to the customer already. */
    private function card(Parameters $params, ?string $id, Customer $customer, string $currency): ?PaymentMethod
    {
        if ($id === null) {
            return null;
        }
        $card = $this->vault->card($id);
        if ($card === null || $card->account !== $customer->account) {
            throw StripeError::noSuchPaymentMethod($id, param: 'default_payment_method');
        }

        if ($card->customer !== $customer->id) {
            throw StripeError::defaultCardNotAttached($id);
        }

        PaymentIntents::ensurePaysInvoices($card, $params);
        try {
            PaymentTypes::ensureTakes($card->type(), $currency, 'automatic');
        } catch (StripeError $error) {
            throw StripeError::refusedValue($error->getMessage(), 'default_payment_method'); // Checked in Stripe test mode on 2026-12-29.
        }

        return $card;
    }

    private function readSettings(Subscription $subscription, Parameters $params): void
    {
        if (isset($params->map('payment_settings')['default_mandate'])) {
            throw StripeError::unknownParameter('payment_settings[default_mandate]'); // An invoice takes it. Checked in Stripe test mode on 2026-12-31.
        }
        $settings = $params->nested('payment_settings', ['payment_method_options', 'payment_method_types', 'save_default_payment_method']);
        $save = $settings->string('save_default_payment_method');
        if ($save !== null && ! in_array($save, ['off', 'on_subscription'], true)) {
            throw StripeError::refusedValue('save_default_payment_method takes off or on_subscription.', $settings->name('save_default_payment_method'));
        }
        $subscription->saveDefaultPaymentMethod = $save ?? $subscription->saveDefaultPaymentMethod;
        if ($settings->isEmpty('payment_method_types')) {
            $subscription->paymentMethodTypes = null;
        } elseif ($settings->has('payment_method_types')) {
            $types = $settings->strings('payment_method_types');
            foreach (array_filter($types, PaymentTypes::isSwitchedOff(...)) as $type) { // An invoice takes them. Checked in Stripe test mode on 2026-12-30.
                throw StripeError::typeNotBilled($type, $settings->name('payment_method_types'));
            }
            self::ensureTypes($types, $subscription->collectionMethod === 'send_invoice', $settings, $params);
            $subscription->paymentMethodTypes = $types;
        }
        $subscription->bankTransfer = PaymentTypes::transferOfInvoice($settings, $subscription->bankTransfer);
        $subscription->billingOptions = BillingOptions::read($settings, $subscription->billingOptions, $subscription->currency, $subscription->collectionMethod === 'send_invoice', isSubscription: true);
        $subscription->cardOptions = PaymentTypes::cardOfInvoice($settings, $subscription->cardOptions, isSubscription: true);
        $card = $this->vault->card($subscription->defaultPaymentMethod);
        $type = $card?->type();
        if ($settings->has('payment_method_options') && $type === PaymentTypes::CARD) {
            $network = $subscription->cardOptions['network'] ?? null;
            TestCards::ensureHasNetwork($card->testCard, is_string($network) ? $network : null);
        }
        if ($type !== null && $subscription->paymentMethodTypes !== null && ! in_array($type, $subscription->paymentMethodTypes, true)) {
            throw StripeError::refusedValue("The default payment method is of type {$type}, which payment_settings[payment_method_types] does not have.", 'default_payment_method'); // Checked in Stripe test mode on 2026-12-29.
        }

        $end = $params->nested('trial_settings', ['end_behavior'])->nested('end_behavior', ['billing_cycle_anchor', 'missing_payment_method']);
        $missing = $end->string('missing_payment_method');
        if ($missing !== null && ! in_array($missing, ['cancel', 'create_invoice', 'pause'], true)) {
            throw StripeError::refusedValue('missing_payment_method takes cancel, create_invoice or pause.', $end->name('missing_payment_method'));
        }
        $subscription->whenTrialEndsWithoutCard = $missing ?? $subscription->whenTrialEndsWithoutCard;
        $subscription->anchorAfterTrial = $end->choice('billing_cycle_anchor', ['now', 'unchanged']) ?? $subscription->anchorAfterTrial;
        $isTrial = $params->has('trial_period_days') || $params->boolean('trial_from_plan') || ! in_array($params->string('trial_end'), [null, 'now'], true);
        if ($isTrial && $subscription->anchorAfterTrial === 'unchanged') { // Only a trial offer ends like that. Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('trial_settings[end_behavior][billing_cycle_anchor]=unchanged is for trial offers, not for a trial of the subscription.');
        }
    }

    /**
     * What a subscription can be paid with. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  list<string>  $types
     */
    public static function ensureTypes(array $types, bool $isSent, Parameters $settings, Parameters $params): void
    {
        if ($types === [PaymentTypes::CUSTOM]) {
            throw StripeError::refusedValue('An invoice that takes a custom payment method needs at least one other payment method type.', $settings->name('payment_method_types'), 'invoice_no_payment_method_types'); // Checked in Stripe test mode on 2026-12-31.
        }
        foreach ($types as $place => $type) {
            if ($type === PaymentTypes::CUSTOM || $type === PaymentTypes::LEGACY_DEBIT || $type === PaymentTypes::CARD || RedirectMethods::paysSubscriptions($type) || PaymentTypes::isDebit($type) || ($isSent && ($type === PaymentTypes::CASH || RedirectMethods::paysOnlySent($type)))) {
                continue;
            }
            $name = $settings->name('payment_method_types');

            throw match (true) {
                in_array($type, ['ach_credit_transfer', 'jp_credit_transfer', 'sepa_credit_transfer'], true) => StripeError::refusedValue("The payment method type {$type} is deprecated.", "{$name}[{$place}]"), // Checked in Stripe test mode on 2026-12-31.
                $type === PaymentTypes::CASH, RedirectMethods::paysOnlySent($type) => StripeError::refusedValue("What is charged automatically cannot be paid by {$type}. Use collection_method=send_invoice.", $name),
                ! RedirectMethods::isKnown($type) => $params->unsupported("payment_settings[payment_method_types][]={$type}"),
                default => StripeError::refusedValue("The payment method type {$type} does not pay invoices.", "{$name}[{$place}]"),
            };
        }
    }

    /** @link https://docs.stripe.com/api/subscriptions/update#update_subscription-cancellation_details */
    private function readCancellationDetails(Subscription $subscription, Parameters $params, bool $isEnding = false): void
    {
        if ($params->isEmpty('cancellation_details')) {
            throw StripeError::emptyParameter('cancellation_details');
        }
        $details = $params->nested('cancellation_details', ['comment', 'feedback', 'feedback_option']);
        $comment = $details->string('comment');
        $feedback = $details->string('feedback');
        if ($feedback !== null && $feedback !== '' && ! in_array($feedback, self::FEEDBACK, true)) {
            throw StripeError::refusedValue('The feedback is one of '.implode(', ', self::FEEDBACK).'.', $details->name('feedback'));
        }
        $option = $details->string('feedback_option');
        if ($option !== null && $option !== '' && $this->library->record(FeedbackOptions::KIND, $option, $subscription->account) === null) {
            throw StripeError::noSuch(400, 'feedback option', $option, $details->name('feedback_option'));
        }
        if ((string) $comment.$feedback.$option !== '' && ! $isEnding && $subscription->canceledAt === null) {
            throw StripeError::billingRule('Only a subscription that has ended, or is set to end, takes cancellation_details.');
        }
        $subscription->cancellationComment = $comment === '' ? null : $comment ?? $subscription->cancellationComment;
        $subscription->cancellationOption = $option === null || $option === '' ? $subscription->cancellationOption : $option; // An empty one changes nothing. Checked in Stripe test mode on 2026-12-30.
        $subscription->cancellationFeedback = $feedback === '' ? null : $feedback ?? $subscription->cancellationFeedback;
    }

    private function find(string $id, RecordedRequest $request): Subscription
    {
        return $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuchSubscription($id);
    }
}
