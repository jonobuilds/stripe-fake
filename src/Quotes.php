<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\Pages\QuoteFile;

/**
 * The quote endpoints. An accepted quote starts a subscription, or makes an invoice when it has no recurring price.
 *
 * The amounts, the events and the errors were checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/quotes
 */
final class Quotes implements Deadlines, Endpoints
{
    private const PATH = '/v1/quotes';

    private const DAY = 24 * 60 * 60;

    /** "If no value is passed, the default expiration date … will be used", which is 30 days. */
    private const LASTS = 30 * self::DAY;

    private const HANDLED = [
        'application_fee_amount', 'application_fee_percent', 'automatic_tax', 'collection_method', 'customer', 'default_tax_rates', 'description', 'discounts', 'expires_at', 'footer', 'from_quote', 'header', 'invoice_settings', 'line_items',
        'metadata', 'on_behalf_of', 'subscription_data', 'test_clock', 'transfer_data',
    ];

    /** What an open quote still lets you change. Its price is fixed. */
    private const FIXED = ['automatic_tax', 'line_items', 'default_tax_rates', 'discounts', 'collection_method', 'customer', 'subscription_data', 'invoice_settings'];

    /** @var array<string, Basket> What each quote offers, by quote. */
    private array $baskets = [];

    public function __construct(
        private readonly Library $library,
        private readonly Vault $vault,
        private readonly Billing $billing,
        private readonly Subscriptions $subscriptions,
        private readonly SubscriptionSchedules $schedules,
        private readonly BasketReader $reader,
        private readonly Discounts $discounts,
        private readonly Events $events,
        private readonly Accounts $accounts,
        private readonly TaxRates $taxRates,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $lines = fn (string $path, string $field): Closure => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => Basket::page($this->find($id, $request), $request, $version, 'GET '.self::PATH.'/{id}/'.$path, $field);

        return [
            'POST '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH, 'quote', ['customer' => 'customer', 'status' => 'status', 'test_clock' => 'test_clock'],
                fn (array $quote, array $given): bool => isset($given['customer']) || isset($given['test_clock']) || $quote['test_clock'] === null, // Checked in Stripe test mode on 2026-12-30.
            ),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, $id),
            'POST '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $version, $id),
            'POST '.self::PATH.'/{id}/finalize' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->finalize($request, $version, $id),
            'POST '.self::PATH.'/{id}/accept' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->accept($request, $version, $id),
            'POST '.self::PATH.'/{id}/cancel' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->cancel($request, $version, $id),
            'GET '.self::PATH.'/{id}/pdf' => $this->pdf(...),
            'GET '.self::PATH.'/{id}/line_items' => $lines('line_items', 'line_items'),
            'GET '.self::PATH.'/{id}/computed_upfront_line_items' => $lines('computed_upfront_line_items', '_upfront'),
        ];
    }

    /** @link https://docs.stripe.com/api/quotes/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH);
        $id = Id::make('qt');
        $values = isset($given['from_quote']) ? $this->copied($given['from_quote'], $id, $request) : [];
        $clock = is_string($given['test_clock'] ?? null)
            ? TestClocks::named($given['test_clock'], $this->library, Parameters::ofPage($request), $request->account())
            : (is_string($given['customer'] ?? null) ? $this->vault->customer($given['customer'], $request->account())?->clock : null);
        $now = $clock?->number('frozen_time') ?? Clock::now();
        $quote = new Record('quote', $id, $request->account(), $values + [
            'collection_method' => 'charge_automatically',
            'customer' => null,
            'default_tax_rates' => [],
            'discounts' => [],
            'expires_at' => $now + self::LASTS,
            'invoice_settings' => ['issuer' => ['type' => 'self']],
            'metadata' => [],
            'status' => 'draft',
            'status_transitions' => ['accepted_at' => null, 'canceled_at' => null, 'finalized_at' => null],
            'subscription_data' => ['billing_mode' => BillingMode::usual($version)->inQuote()],
            'test_clock' => $clock?->id,
        ], $now);
        $this->baskets[$id] ??= new Basket([], []);
        $this->change($quote, $given, $request, $version);
        $this->library->add($quote);
        $this->events->record('quote.created', $quote);

        return new Response(200, $quote->toArray($version));
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/quotes/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = $this->read($request, $version, 'POST '.self::PATH.'/{id}');
        $quote = $this->find($id, $request);
        if ($quote->text('status') !== 'draft' && array_intersect_key($given, array_flip(self::FIXED)) !== []) {
            throw StripeError::billingRule("The quote {$id} is {$quote->text('status')}, so what it offers can no longer change. Only a draft can.");
        }
        $this->change($quote, $given, $request, $version);

        return new Response(200, $quote->toArray($version));
    }

    /** @link https://docs.stripe.com/api/quotes/finalize */
    private function finalize(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/finalize');
        $quote = $this->find($id, $request);
        $this->ensureIs($quote, 'draft', 'become final');
        if ($quote->text('customer') === null) {
            throw StripeError::billingRule('A quote needs a customer before it becomes final.');
        }
        if ($this->baskets[$id]->lines === []) {
            throw StripeError::billingRule('A quote needs line_items before it becomes final.');
        }
        $this->change($quote, $given, $request, $version);
        $this->ensureSharesFit($quote);
        if ($this->baskets[$id]->automaticTax?->isLocated() === false) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::billingRule('A quote with automatic tax needs a customer whose address Stripe Tax knows before it becomes final.');
        }
        $quote->values['number'] = 'QT-'.strtoupper(bin2hex(random_bytes(4))).'-0001-1';
        $this->move($quote, 'open', 'finalized');

        return new Response(200, $quote->toArray($version));
    }

    /** @link https://docs.stripe.com/api/quotes/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/cancel');
        $quote = $this->find($id, $request);
        $status = $quote->text('status');
        if (in_array($status, ['accepted', 'canceled'], true)) {
            throw StripeError::quoteIsOver($id, $status);
        }
        $this->move($quote, 'canceled', 'canceled');

        return new Response(200, $quote->toArray($version));
    }

    /** @link https://docs.stripe.com/api/quotes/accept */
    private function accept(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/accept');
        $quote = $this->find($id, $request);
        $this->ensureIs($quote, 'open', 'be accepted');
        $customer = $this->vault->customer((string) $quote->text('customer'), $quote->account);
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer((string) $quote->text('customer'), 400, 'customer');
        }
        $basket = $this->baskets[$id];
        $start = $quote->map('subscription_data')['effective_date'] ?? null;
        if (! $basket->isRecurring()) {
            $quote->values['invoice'] = $this->invoice($quote, $customer)->id;
        } elseif (is_numeric($start) && (int) $start > $customer->now()) {
            $quote->values['subscription_schedule'] = $this->schedules->startLater($quote, $basket, (int) $start, $request, $version)->id;
        } else {
            $subscription = $this->subscribe($quote, $customer, $version);
            $quote->values = ['subscription' => $subscription->id, 'invoice' => $subscription->latestInvoice?->id] + $quote->values;
        }
        $this->move($quote, 'accepted', 'accepted');

        return new Response(200, $quote->toArray($version));
    }

    private function invoice(Record $quote, Customer $customer): Invoice
    {
        $basket = $this->baskets[$quote->id];
        $invoice = Invoice::manual($customer, $basket->currency(), array_map(InvoiceLine::ofItem(...), $this->itemsFor($basket, $customer)), null, $this->billing->nextToRenew($customer));
        $invoice->reason = 'quote_accept';
        $invoice->quote = $quote->id;
        $invoice->terms = new ConnectTerms(
            $quote->values['application_fee_amount'] === null ? null : $quote->number('application_fee_amount'),
            $quote->text('on_behalf_of'),
            is_string($quote->map('transfer_data')['destination'] ?? null) ? $quote->map('transfer_data')['destination'] : null,
            is_int($quote->map('transfer_data')['amount'] ?? null) ? $quote->map('transfer_data')['amount'] : null,
        );
        $invoice->issuer = self::issuerOf($quote->values) ?? ConnectTerms::issuer($invoice->terms->onBehalfOf);
        $invoice->taxRates = $basket->rates;
        $invoice->discounts = $basket->discounts;
        $invoice->automaticTax = $basket->automaticTax;
        $invoice->locate();
        $days = $quote->map('invoice_settings')['days_until_due'] ?? null;
        if ($quote->text('collection_method') === 'send_invoice') {
            $invoice->collectionMethod = 'send_invoice';
            $invoice->dueDate = $invoice->created + (is_int($days) ? $days : 0) * self::DAY;
        }
        foreach ($invoice->lines() as $line) {
            if ($line->item instanceof InvoiceItem) {
                $this->billing->addItem($line->item);
            }
        }
        $this->discounts->replace([], $invoice->discounts, $invoice->created);
        $this->billing->addInvoice($invoice);
        $this->events->record('invoice.created', $invoice);

        return $invoice;
    }

    private function subscribe(Record $quote, Customer $customer, ApiVersion $version): Subscription
    {
        $basket = $this->baskets[$quote->id];
        $data = $quote->map('subscription_data');
        $plans = $fees = [];
        foreach ($this->itemsFor($basket, $customer) as $item) {
            if ($item->price->recurring === null) {
                $fees[] = $item;
            } else {
                $plans[] = new SubscriptionItem($item->price, $item->quantity, [], discounts: $item->lastingDiscounts(), taxRates: $item->taxRates); // One for a single invoice is lost. Checked in Stripe test mode on 2026-12-30.
            }
        }
        assert($plans !== []);
        $days = $data['trial_period_days'] ?? null;
        $now = $customer->now();
        $subscription = new Subscription($customer->id, $basket->currency(), $plans, $now, is_int($days) ? $now + $days * self::DAY : null, $quote->account, self::modeOf($quote));
        $subscription->followClock($customer);
        $subscription->description = is_string($data['description'] ?? null) ? $data['description'] : null;
        $subscription->metadata = is_array($data['metadata'] ?? null) ? $data['metadata'] : [];
        $subscription->shared = $this->shared($quote);
        $subscription->issuer = self::issuerOf($quote->values) ?? ConnectTerms::issuer($subscription->shared->onBehalfOf);
        $subscription->taxRates = $basket->rates;
        $subscription->automaticTax = $basket->automaticTax;
        $subscription->discounts = $basket->discounts;
        $due = $quote->map('invoice_settings')['days_until_due'] ?? null;
        if ($quote->text('collection_method') === 'send_invoice') {
            $subscription->collectionMethod = 'send_invoice';
            $subscription->daysUntilDue = is_int($due) ? $due : 0;
        }
        $this->subscriptions->startByQuote($subscription, $customer, $fees, $version);

        return $subscription;
    }

    private static function modeOf(Record $quote): BillingMode
    {
        return BillingMode::shown($quote->map('subscription_data')) ?? BillingMode::Classic; // Every quote shows it.
    }

    private function shared(Record $quote): SharedRevenue
    {
        return $this->sharedIn($quote->values, $quote->account);
    }

    /** @param  array<array-key, mixed>  $values */
    private function sharedIn(array $values, ?string $account): SharedRevenue
    {
        return SharedRevenue::read(array_intersect_key($values, ['application_fee_percent' => 1, 'on_behalf_of' => 1, 'transfer_data' => 1]), $this->accounts, $account);
    }

    /** @return list<InvoiceItem> */
    private function itemsFor(Basket $basket, Customer $customer): array
    {
        return array_map(function (InvoiceItem $item) use ($customer): InvoiceItem {
            $new = new InvoiceItem($customer->id, $item->price, $item->quantity, $item->price->total($item->quantity), $item->account);
            $new->description = $item->description;
            $new->taxRates = $item->taxRates;
            $new->discounts = $item->discounts;

            return $new;
        }, $basket->items());
    }

    /**
     * A new quote with what another one offers.
     *
     * @link https://docs.stripe.com/quotes/clone
     *
     * @return array<string, mixed>
     */
    private function copied(mixed $from, string $id, RecordedRequest $request): array
    {
        $from = is_array($from) ? $from : [];
        $other = is_string($from['quote'] ?? null) ? $from['quote'] : '';
        $quote = $this->library->record('quote', $other, $request->account()) ?? throw StripeError::noSuch(400, 'quote', $other, 'from_quote[quote]');
        $isRevision = ($from['is_revision'] ?? false) === true;
        if ($isRevision && $quote->text('status') !== 'open') {
            throw StripeError::billingRule("The quote {$other} is {$quote->text('status')}. Only an open quote can have a revision.");
        }
        $this->baskets[$id] = $this->baskets[$other]->copy($quote->text('customer') ?? '');
        $this->discounts->replace([], $this->baskets[$id]->allDiscounts(), $this->now($quote));
        $kept = ['collection_method', 'customer', 'default_tax_rates', 'description', 'footer', 'header', 'invoice_settings', 'metadata', 'subscription_data'];

        return ['from_quote' => ['is_revision' => $isRevision, 'quote' => $other]] + array_intersect_key($quote->values, array_flip($kept));
    }

    /** @return array<string, mixed> */
    private function read(RecordedRequest $request, ApiVersion $version, string $endpoint): array
    {
        $given = Input::read($request, $version, $endpoint);
        foreach (array_keys($given) as $name) {
            if (! in_array($name, self::HANDLED, true)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }

        return $given;
    }

    /** @param  array<string, mixed>  $given */
    private function change(Record $quote, array $given, RecordedRequest $request, ApiVersion $version): void
    {
        $customer = is_string($given['customer'] ?? null) ? $given['customer'] : $quote->text('customer');
        $owner = $customer === null ? null : $this->vault->customer($customer, $quote->account);
        if ($customer !== null && ($owner === null || $owner->isDeleted)) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        if ($owner !== null && $owner->clock?->id !== $quote->text('test_clock')) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('A quote and its customer have the same test clock, or none.');
        }
        if (is_int($given['expires_at'] ?? null) && $given['expires_at'] <= $this->now($quote)) {
            throw StripeError::refusedValue('expires_at must be in the future.', 'expires_at');
        }
        if (is_array($given['subscription_data'] ?? null) && isset($given['subscription_data']['billing_mode'])) {
            $given['subscription_data']['billing_mode'] = BillingMode::named(Parameters::inside($request, 'subscription_data'))->inQuote();
        }
        $basket = $this->basket($quote, $given, $request, $customer ?? '');
        $rates = isset($given['default_tax_rates']) ? $this->reader->rates($given['default_tax_rates'], $quote->account, 'default_tax_rates') : $basket->rates;
        $discounts = $this->discounts->read(Parameters::ofPage($request), new Purchase($customer ?? '', $quote->account, $basket->currency() === '' ? null : $basket->currency(), $basket->subtotal(), Clock::now()), $basket->discounts);
        $tax = isset($given['automatic_tax']) ? $this->taxRates->automaticIn($given, $request) : $this->baskets[$quote->id]->automaticTax;
        if ($tax !== null) { // Checked in Stripe test mode on 2026-12-29.
            $tax->ensureFits($basket->items(), $rates);
            $tax = $tax->at($owner ?? throw StripeError::billingRule('A quote with automatic tax needs a customer.'));
        }
        $basket = $basket->taxed($tax)->with($discounts, $rates, 0);

        $lists = array_flip(['default_tax_rates', 'discounts', 'from_quote', 'line_items']);
        $data = $given['subscription_data'] ?? null;
        if (is_array($data) && is_numeric($data['effective_date'] ?? null)) {
            $given['subscription_data'] = ['effective_date' => (int) $data['effective_date']] + $data;
        }
        if (is_array($data) && ($data['effective_date'] ?? null) === 'current_period_end') { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::billingRule('You can only set `effective_date` to `current_period_end` when updating a subscription.');
        }
        $values = Input::merge($quote->values, array_diff_key($given, $lists));
        $days = is_array($values['invoice_settings']) ? $values['invoice_settings']['days_until_due'] ?? null : null;
        if ($values['collection_method'] === 'charge_automatically' && $days !== null) {
            throw StripeError::billingRule('days_until_due is only for collection_method=send_invoice.');
        }
        if ($values['collection_method'] === 'send_invoice' && $days === null) {
            throw StripeError::billingRule('collection_method=send_invoice needs invoice_settings[days_until_due].');
        }
        $this->ensureShares($values, $quote->account);
        $this->accounts->ensureIssuer(Tree::map($given, 'invoice_settings.issuer'), 'invoice_settings[issuer]');
        if (array_key_exists('on_behalf_of', $given) && ! Tree::has($given, 'invoice_settings.issuer')) {
            $values['invoice_settings'] = ['issuer' => ConnectTerms::issuer(is_string($values['on_behalf_of'] ?? null) ? $values['on_behalf_of'] : null)] + (is_array($values['invoice_settings']) ? $values['invoice_settings'] : []);
        }
        ConnectTerms::ensureOwesTax(self::issuerOf($values) ?? ConnectTerms::issuer(is_string($values['on_behalf_of'] ?? null) ? $values['on_behalf_of'] : null), $basket->automaticTax);
        $quote->values = ['automatic_tax' => AutomaticTax::show($basket->automaticTax)] + $values + ['application_fee_amount' => null];
        $this->discounts->replace($this->baskets[$quote->id]->allDiscounts(), $basket->allDiscounts(), $this->now($quote)); // Checked in Stripe test mode on 2026-12-30.
        $this->baskets[$quote->id] = $basket;
        $this->showBasket($quote, $basket);
        if ($owner !== null && $basket->lines !== []) {
            $this->billing->useCurrency($owner, $basket->currency());
        }
    }

    /**
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/quotes/create#create_quote-application_fee_amount
     *
     * @param  array<array-key, mixed>  $values
     */
    private function ensureShares(array $values, ?string $account): void
    {
        $passedOn = is_array($values['transfer_data'] ?? null) ? $values['transfer_data'] : [];
        $fees = array_values(array_filter(['application_fee_amount', 'application_fee_percent'], fn (string $name): bool => isset($values[$name])));
        if (count($fees) === 2) {
            throw StripeError::refusedValue('A quote takes application_fee_amount or application_fee_percent, not both.', 'application_fee_amount');
        }
        if (count($fees) + (isset($passedOn['amount']) ? 1 : 0) + (isset($passedOn['amount_percent']) ? 1 : 0) > 1) {
            throw StripeError::refusedValue('A quote takes a fee, transfer_data[amount] or transfer_data[amount_percent], and only one of them.');
        }
        if (isset($values['application_fee_amount']) && $account === null && ! isset($passedOn['destination'])) {
            throw StripeError::rule('application_fee_amount needs a connected account: send transfer_data[destination], or make the request for the account with Stripe-Account.', 'application_fee_amount');
        }
        $this->sharedIn($values, $account);
    }

    /** A draft takes shares that do not fit what it sells. Checked in Stripe test mode on 2026-12-30. */
    private function ensureSharesFit(Record $quote): void
    {
        $isPlan = $this->baskets[$quote->id]->isRecurring();
        $passedOn = $quote->map('transfer_data');
        [$fee, $part] = $isPlan ? ['application_fee_amount', 'amount'] : ['application_fee_percent', 'amount_percent'];
        $wrong = isset($quote->values[$fee]) ? $fee : (isset($passedOn[$part]) ? "transfer_data[{$part}]" : null);
        if ($wrong !== null) {
            throw StripeError::billingRule($isPlan ? "A quote with recurring prices does not take {$wrong}. Send a percentage." : "A quote without recurring prices does not take {$wrong}. Send an amount.");
        }
    }

    /**
     * What the quote offers after a request. An entry with the ID of a line changes that line, and the others go.
     *
     * @param  array<string, mixed>  $given
     */
    private function basket(Record $quote, array $given, RecordedRequest $request, string $customer): Basket
    {
        $old = $this->baskets[$quote->id];
        if (! is_array($given['line_items'] ?? null)) {
            return $old;
        }
        $shown = [];
        foreach ($old->items() as $place => $item) {
            $shown['li_'.substr($old->lines[$place]->id, 3)] = ['price' => $item->price->id, 'tax_rates' => array_column($item->taxRates, 'id')] + ($item->price->isMetered() ? [] : ['quantity' => $item->quantity]);
        }
        $lines = $kept = [];
        foreach (array_values($given['line_items']) as $place => $line) {
            $line = is_array($line) ? $line : [];
            $id = $line['id'] ?? null;
            if (is_string($id)) {
                $line += $shown[$id] ?? throw StripeError::noSuch(400, 'line item', $id, "line_items[{$place}][id]");
                $kept[$place] = 'il_'.substr($id, 3);
            }
            $lines[] = $line;
        }

        try {
            $basket = $this->reader->read($lines, $quote->account, for: BasketKind::Quote, ids: $kept);
        } catch (StripeError $error) {
            // Stripe does not name a whole line here. Checked in test mode on 2026-12-28.
            throw $error->isAbout('/^line_items\[\d+]$/') ? $error->withoutParam() : $error;
        }
        $prices = array_map(fn (InvoiceItem $item): string => $item->price->id, $basket->items());
        if (count(array_unique($prices)) < count($prices)) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('Two lines of a quote cannot have the same price. Give one of them a larger quantity.');
        }
        $mode = is_array($given['subscription_data'] ?? null) ? BillingMode::shown($given['subscription_data']) : null;
        $intervals = array_unique(array_filter(array_map(fn (InvoiceItem $item): string => implode(' ', $item->price->recurring ?? []), $basket->items())));
        if (($mode ?? self::modeOf($quote)) === BillingMode::Classic && count($intervals) > 1) {
            throw StripeError::billingRule('With the classic billing mode, a quote takes plans with the same interval only.');
        }

        return $this->reduced($basket, $old, $customer, $request)->with($old->discounts, $old->rates, 0);
    }

    /**
     * The lines with the discounts of their own, which one that stays keeps. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/quotes/create#create_quote-line_items-discounts
     */
    private function reduced(Basket $basket, Basket $old, string $customer, RecordedRequest $request): Basket
    {
        $kept = array_column($old->lines, 'item', 'id');
        $given = Parameters::ofPage($request)->each('line_items');
        foreach ($basket->lines as $place => $line) {
            if ($line->item instanceof InvoiceItem) {
                $current = ($kept[$line->id] ?? null)->discounts ?? [];
                $line->item->discounts = $this->discounts->read($given[$place], new Purchase($customer, $line->item->account, $basket->currency(), $line->item->amount, Clock::now()), $current);
            }
        }

        return $basket;
    }

    private function showBasket(Record $quote, Basket $basket): void
    {
        $trial = $quote->map('subscription_data')['trial_period_days'] ?? null;
        $upfront = is_int($trial) && $trial > 0 ? $basket->without(fn (InvoiceItem $item): bool => $item->price->recurring !== null, keepsFree: true)->plansFirst() : $basket->plansFirst();
        $recurring = $basket->recurring();
        $plan = $recurring->lines === [] ? null : $recurring->lines[0]->item->price->recurring;
        $sums = fn (Basket $of): array => ['amount_subtotal' => $of->subtotal(), 'amount_total' => $of->total(), 'total_details' => $of->details()];
        $url = self::PATH."/{$quote->id}";
        $upfrontLines = $upfront->list($this->library, "{$url}/computed_upfront_line_items");

        $quote->values = [
            ...$sums($basket),
            'computed' => ['recurring' => $plan === null ? null : ['interval' => $plan['interval'], 'interval_count' => $plan['interval_count'], ...$sums($recurring)], 'upfront' => $sums($upfront)],
            'currency' => $basket->lines === [] ? null : $basket->currency(),
            'default_tax_rates' => array_column($basket->rates, 'id'),
            'discounts' => array_column($basket->discounts, 'id'),
            'line_items' => $basket->list($this->library, "{$url}/line_items"),
            'total_details.breakdown' => $basket->breakdown(),
            'computed.upfront.line_items' => $upfrontLines,
            'computed.upfront.total_details.breakdown' => $upfront->breakdown(),
            'computed.recurring.total_details.breakdown' => $recurring->breakdown(),
            '_upfront' => $upfrontLines,
        ] + $quote->values;
    }

    /** A quote follows the test clock of its customer, or one of its own. */
    private function now(Record $quote): int
    {
        $clock = $quote->text('test_clock');

        return $clock === null ? Clock::now() : $this->library->record('test_helpers.test_clock', $clock, $quote->account)?->number('frozen_time') ?? Clock::now();
    }

    private function move(Record $quote, string $status, string $transition): void
    {
        $quote->values['status'] = $status;
        $quote->values['status_transitions'] = ["{$transition}_at" => $this->now($quote)] + $quote->map('status_transitions');
        $this->events->record("quote.{$transition}", $quote);
    }

    private function ensureIs(Record $quote, string $status, string $what): void
    {
        if ($quote->text('status') !== $status) {
            throw StripeError::billingRule("The quote {$quote->id} is {$quote->text('status')}. Only one that is {$status} can {$what}.");
        }
    }

    /** @link https://docs.stripe.com/api/quotes/pdf */
    private function pdf(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}/pdf');
        $quote = $this->find($id, $request);
        $file = (new QuoteFile($quote, $this->vault->customer($quote->text('customer') ?? '', $quote->account)))->answer();

        return new Response(200, [], headers: $file->headers, file: $file->body);
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('quote', $id, $request->account()) ?? throw StripeError::noSuch(404, 'quote', $id, 'quote');
    }

    /** "The date on which the quote will be canceled if in open or draft status." */
    public function deadlines(): array
    {
        return array_values(array_map(
            fn (Record $quote): array => [$quote->number('expires_at'), fn () => $this->move($quote, 'canceled', 'canceled')],
            array_filter($this->library->everywhere('quote'), fn (Record $quote): bool => in_array($quote->text('status'), ['draft', 'open'], true) && $quote->text('test_clock') === null),
        ));
    }

    /**
     * The account whose name is on what comes from the quote, when the quote names one.
     *
     * @param  array<string, mixed>  $values
     * @return array{type: string, account: string}|null
     */
    private static function issuerOf(array $values): ?array
    {
        $issuer = Tree::map($values, 'invoice_settings.issuer');
        $account = $issuer['account'] ?? null;

        return ($issuer['type'] ?? null) === 'account' && is_string($account) ? ['account' => $account, 'type' => 'account'] : null;
    }
}
