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

    private const DETAILS = ['billing_cycle_anchor', 'default_tax_rates', 'items', 'proration_behavior', 'proration_date', 'trial_end'];

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Billing $billing, private PlanReader $reader, private PlanChanges $changes, private Periods $periods, private Discounts $discounts, private TaxRates $taxRates) {}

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
        $params = Parameters::read($request, $version, self::UPCOMING, ['coupon', 'currency', 'customer', 'discounts', 'subscription', ...array_map(fn (string $name): string => "subscription_{$name}", self::DETAILS)]);

        return $this->answer($request, $params, $params, 'subscription_', $version);
    }

    /** @link https://docs.stripe.com/api/invoices/upcoming_invoice_lines?api-version=2023-08-16 */
    private function lines(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = array_diff_key($request->params, array_flip(Page::PARAMETERS));
        $lines = $this->upcoming($request->through('GET', '/v1/invoices/upcoming', $params), $version)->body['lines'] ?? [];
        $lines = array_filter(is_array($lines) && is_array($lines['data'] ?? null) ? $lines['data'] : [], is_array(...));

        $shown = [];
        foreach ($lines as $line) {
            $shown[is_string($line['id'] ?? null) ? $line['id'] : ''] = (object) $line;
        }

        return Page::inOrder(
            $shown, fn (): bool => true, fn (object $line): array => Library::named((array) $line),
            Parameters::ofPage($request), $request->path, fn (string $id, string $name): StripeError => StripeError::refusedValue("The invoice has no line '{$id}'.", $name),
        );
    }

    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, ['coupon', 'currency', 'customer', 'discounts', 'subscription', 'subscription_details']);
        if (! $params->has('subscription') && ! $params->has('subscription_details')) {
            throw StripeError::billingRule('A preview needs a subscription, or the subscription_details[items] of a new one.');
        }

        return $this->answer($request, $params, $params->nested('subscription_details', self::DETAILS), '', $version);
    }

    /** @param  Parameters  $details  The change, whose names begin with the prefix. */
    private function answer(RecordedRequest $request, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Response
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
        if ($subscription === null && $customer !== null && ! $details->has("{$prefix}items")) {
            $subscription = array_values($this->billing->running($customer->id))[0] ?? throw StripeError::nothingUpcoming();
        }
        $customer ??= $subscription === null ? null : $this->vault->customer($subscription->customer, $request->account());
        if ($customer === null) {
            throw StripeError::missingInvoiceCustomer();
        }
        $preview = $subscription === null
            ? $this->ofNew($customer, $params, $details, $prefix, $version)
            : $this->ofChange($this->reduced($subscription, $params, $details, $prefix, $version), $customer, $this->reader->change($subscription, $details, $version, $prefix), $subscription, $version);

        return new Response(200, $preview->toArray($version));
    }

    private function ofNew(Customer $customer, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Invoice
    {
        $now = max([time(), ...array_map(fn (Subscription $other): int => $other->now(), array_values($this->billing->running($customer->id)))]); // Their subscriptions share one time.
        $items = $this->reader->newItems($details, $customer, $now, $version, "{$prefix}items", $params->string('currency') ?? $customer->currency); // Checked in Stripe test mode on 2026-12-29.
        $subscription = $this->reduced(new Subscription($customer->id, $items[0]->price->currency, $items, $now, null, $customer->account), $params, $details, $prefix, $version);

        return Invoice::preview($subscription, $customer, 'subscription_create', $this->catalogue->invoiceLines($subscription), ['start' => $now, 'end' => $now], isLater: false, from: $now);
    }

    /** A copy with the discounts and tax rates that the request names, which nobody gets. */
    private function reduced(Subscription $real, Parameters $params, Parameters $details, string $prefix, ApiVersion $version): Subscription
    {
        $subscription = clone $real;
        $subscription->discounts = $this->discounts->readFor($params, Purchase::of($real), $version, $real->discounts);
        $subscription->taxRates = $this->taxRates->read($details, "{$prefix}default_tax_rates", $real->account, $real->taxRates);
        $subscription->ownDiscounts();

        return $subscription;
    }

    private function ofChange(Subscription $subscription, Customer $customer, PlanChange $change, Subscription $real, ApiVersion $version): Invoice
    {
        if ($real->hasEnded() || $real->endsWithPeriod()) {
            throw StripeError::nothingUpcoming();
        }
        $from = $change->changes($real) ? $change->from ?? $real->now() : null;
        $waiting = PlanChanges::newestFirst($this->billing->waitingFor($real));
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
        $new = PlanChanges::newestFirst($new);
        if ($full !== [] || ($new !== [] && $change->proration === 'always_invoice')) {
            $older = $version->billsClassically() ? [] : $waiting;

            return Invoice::preview($subscription, $customer, 'upcoming', [...$new, ...$older, ...$full], ['start' => $subscription->periodStart, 'end' => $subscription->now()], isLater: false, from: $from);
        }
        $period = ['start' => $subscription->periodStart, 'end' => $subscription->periodEnd];
        $subscription->startNextPeriod();

        return Invoice::preview($subscription, $customer, 'upcoming', [...$new, ...$waiting, ...$this->periods->lines($subscription, $version)], $period, isLater: true, from: $from);
    }
}
