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

    private const DETAILS = ['billing_cycle_anchor', 'cancel_at', 'cancel_at_period_end', 'cancel_now', 'default_tax_rates', 'items', 'proration_behavior', 'proration_date', 'trial_end'];

    private const FOR_PREVIEW = ['billing_mode', ...self::DETAILS];

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Billing $billing, private PlanReader $reader, private PlanChanges $changes, private Periods $periods, private Discounts $discounts, private TaxRates $taxRates, private SubscriptionTerms $terms) {}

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
        $params = Parameters::read($request, $version, self::UPCOMING, ['automatic_tax', 'coupon', 'currency', 'customer', 'customer_details', 'discounts', 'subscription', ...array_map(fn (string $name): string => "subscription_{$name}", self::DETAILS)]);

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
        $params = Parameters::read($request, $version, self::CREATE, ['automatic_tax', 'coupon', 'currency', 'customer', 'customer_details', 'discounts', 'subscription', 'subscription_details']);
        // Older API versions look for what waits, as the older endpoint does. Checked in Stripe test mode on 2026-12-29.
        if (! $version->isBefore(ApiVersion::March2025) && ! $params->has('subscription') && ! $params->has('subscription_details')) {
            throw StripeError::billingRule('A preview needs a subscription, or the subscription_details[items] of a new one.');
        }

        if ($version->isBefore(ApiVersion::June2025) && array_key_exists('billing_mode', $params->map('subscription_details'))) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::unknownParameter('subscription_details[billing_mode]');
        }

        return $this->answer($request, $params, $params->nested('subscription_details', self::FOR_PREVIEW), '', $version, isKept: true);
    }

    /** @param  Parameters  $details  The change, whose names begin with the prefix. */
    private function answer(RecordedRequest $request, Parameters $params, Parameters $details, string $prefix, ApiVersion $version, bool $isKept = false): Response
    {
        $customerId = $params->notEmpty('customer');
        $customer = $customerId === null ? null : $this->vault->customer($customerId, $request->account());
        if ($customerId !== null && ($customer === null || $customer->isDeleted)) {
            throw StripeError::noSuchCustomer($customerId, 404, 'customer');
        }
        $id = $params->notEmpty('subscription');
        if ($id !== null && $params->has('currency')) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue('A preview takes a currency or a subscription, not both.', 'currency');
        }
        $subscription = $id === null ? null : $this->billing->subscription($id, $request->account()) ?? throw StripeError::noSuchSubscription($id, 'subscription');
        $isWithout = false;
        if ($subscription === null && $customer !== null && ! $details->has("{$prefix}items")) {
            $subscription = array_values($this->billing->running($customer->id))[0] ?? null;
            $isWithout = $subscription === null;
        }
        if ($subscription !== null && $details->has("{$prefix}billing_mode")) {
            throw StripeError::billingRule('A preview of a subscription that exists uses the billing mode of that subscription.');
        }
        $customer ??= $subscription === null ? null : $this->vault->customer($subscription->customer, $request->account());
        $customer = $this->described($customer, $params, $request->account()) ?? throw StripeError::missingInvoiceCustomer();
        $preview = match (true) {
            $isWithout => $this->ofWaiting($customer, $params, $details, $prefix, $version),
            $subscription === null => $this->ofNew($customer, $params, $details, $prefix, $version),
            default => $this->ofChange($this->reduced($subscription, $params, $details, $prefix, $version), $customer, $this->reader->change($subscription, $details, $version, $prefix), $subscription, $details, $prefix, $version),
        };

        $preview->isKept = $isKept;
        $body = $preview->toArray($version);
        if ($isKept) {
            $this->billing->keepPreview(new KeptPreview($preview->shownId(), $preview->account, $body, $version));
        }

        return new Response(200, $body);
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
        $details = $params->nested('customer_details', ['address', 'shipping', 'tax', 'tax_exempt']);
        $described = $customer === null ? new Customer($account) : clone $customer;
        $described->address = $details->has('address') ? Customers::address($details) : $described->address;
        $described->shipping = Customers::shipping($described, $details);
        $described->ipAddress = $details->nested('tax', ['ip_address'])->notEmpty('ip_address') ?? $described->ipAddress;
        $described->taxExempt = $details->oneOf('tax_exempt', ['exempt', 'none', 'reverse']) ?? $described->taxExempt;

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
        $waiting = $currency === null ? [] : $this->billing->waitingOf($customer, null, $currency);
        if ($currency === null || $waiting === []) {
            throw StripeError::nothingUpcoming();
        }
        $preview = Invoice::previewOfWaiting($customer, $currency, PlanChanges::newestFirst($waiting));
        $preview->discounts = $this->discounts->readFor($params, new Purchase($customer->id, $customer->account, $currency, null, $preview->created), $version, $preview->discounts);
        $preview->automaticTax = $this->taxRates->automatic($params);
        $preview->automaticTax?->ensureFits($waiting, []);
        $preview->locate();

        return $preview;
    }

    private function ofNew(Customer $customer, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Invoice
    {
        $now = max([Clock::now(), ...array_map(fn (Subscription $other): int => $other->now(), array_values($this->billing->running($customer->id)))]); // Their subscriptions share one time.
        if ($details->boolean("{$prefix}cancel_now") || $details->boolean("{$prefix}cancel_at_period_end") || $details->notEmpty("{$prefix}cancel_at") !== null) {
            throw $details->unsupported('the end of a new subscription in a preview');
        }
        $mode = BillingMode::read($details, $version);
        $items = $this->reader->newItems($details, $customer, $now, $mode, "{$prefix}items", $params->string('currency') ?? $customer->currency); // Checked in Stripe test mode on 2026-12-29.
        $trialEnd = $details->string("{$prefix}trial_end") === 'now' ? null : $this->reader->count($details, "{$prefix}trial_end");
        if ($trialEnd !== null && $trialEnd <= $now) {
            throw StripeError::refusedValue('trial_end has to be in the future.', $details->name("{$prefix}trial_end"));
        }
        $subscription = $this->reduced(new Subscription($customer->id, $items[0]->price->currency, $items, $now, $trialEnd, $customer->account, $mode), $params, $details, $prefix, $version);
        $subscription->automaticTax?->ensureFits($items, $subscription->taxRates);

        return Invoice::preview($subscription, $customer, 'subscription_create', [...PlanChanges::newestFirst($this->billing->waitingFor($subscription)), ...$this->catalogue->invoiceLines($subscription)], ['start' => $now, 'end' => $now], isLater: false, from: $now);
    }

    /** A copy with the discounts and tax rates that the request names, which nobody gets. */
    private function reduced(Subscription $real, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Subscription
    {
        $subscription = clone $real;
        $subscription->discounts = $this->discounts->readFor($params, Purchase::of($real), $version, $real->discounts);
        $subscription->taxRates = $this->taxRates->read($details, "{$prefix}default_tax_rates", $real->account, $real->taxRates);
        $subscription->automaticTax = $this->taxRates->automatic($params, $real->automaticTax);
        $subscription->ownDiscounts();

        return $subscription;
    }

    private function ofChange(Subscription $subscription, Customer $customer, PlanChange $change, Subscription $real, Parameters $details, string $prefix, ApiVersion $version): Invoice
    {
        if ($real->hasEnded()) {
            throw StripeError::nothingUpcoming();
        }
        if ($details->boolean("{$prefix}cancel_now")) {
            return $this->ofEnd($subscription, $customer, $change, $real, $details, $prefix);
        }
        $subscription->automaticTax?->ensureFits($change->items, $subscription->taxRates);
        $oldEnd = $subscription->periodEnd;
        $this->terms->end($subscription, $details, $prefix);
        $moved = $this->changes->moveEnd($subscription, $oldEnd, $change->proration !== 'none', $version);
        // The flexible billing mode has nothing to prorate when a subscription ends with its period.
        $isMoved = $real->ending() !== $subscription->ending() && ($subscription->isClassic() || ! $subscription->cancelsAtPeriodEnd);
        $from = $isMoved || $change->changes($real) ? $change->from ?? $real->now() : null;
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
            [$new, $full] = $this->changes->prorate($subscription, $change, $version);
        }
        $new = [...$moved, ...$new];
        if ($full !== [] || ($new !== [] && $change->proration === 'always_invoice')) {
            $lines = [...$this->changes->withWaiting($subscription, $new, $change, startsPeriod: $full !== []), ...$full];

            return Invoice::preview($subscription, $customer, 'upcoming', $lines, ['start' => $subscription->periodStart, 'end' => $subscription->now()], isLater: false, from: $from);
        }
        $period = ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
        if ($subscription->endsWithPeriod()) {
            $next = $this->catalogue->lastUsage($subscription, $subscription->periodEnd);
        } else {
            $subscription->startNextPeriod();
            $next = $this->periods->lines($subscription, $version);
        }
        $lines = [...$this->changes->together($subscription, $new, $waiting), ...$next];
        if ($lines === []) {
            throw StripeError::nothingUpcoming();
        }
        $preview = Invoice::preview($subscription, $customer, 'upcoming', $lines, $period, isLater: true, from: $from);
        $preview->isUpcoming = ! $subscription->isClassic() || (! $subscription->endsWithPeriod() && ! $subscription->isPartial()); // There the last invoice has an ID like any other, and so has one for a part of a period.

        return $preview;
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
        if ($details->has("{$prefix}items")) {
            throw StripeError::refusedValue('A subscription that ends now has no other items.', $details->name("{$prefix}cancel_now"));
        }
        foreach (['billing_cycle_anchor', 'cancel_at', 'cancel_at_period_end', 'proration_date', 'trial_end'] as $name) {
            if ($details->has("{$prefix}{$name}")) {
                throw $details->unsupported("{$details->name("{$prefix}cancel_now")} with {$name}");
            }
        }
        $credits = $change->proration === 'none' ? [] : $this->changes->creditsAtEnd($subscription);
        $lines = [...$this->changes->together($subscription, $credits, $this->billing->waitingFor($real)), ...$this->catalogue->lastUsage($subscription, $subscription->now())];

        return $lines === [] ? throw StripeError::nothingUpcoming() : Invoice::previewOfEnd($subscription, $customer, $lines);
    }
}
