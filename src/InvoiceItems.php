<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The InvoiceItem endpoints.
 *
 * The errors come from Stripe test mode, checked on 2026-12-28. Most of them have no code.
 *
 * @internal
 */
final readonly class InvoiceItems implements Endpoints
{
    private const CREATE = 'POST /v1/invoiceitems';

    private const UPDATE = 'POST /v1/invoiceitems/{invoiceitem}';

    private const LIST = 'GET /v1/invoiceitems';

    public function __construct(private Vault $vault, private Catalogue $catalogue, private Billing $billing, private PlanReader $reader, private Events $events, private Discounts $discounts, private TaxRates $taxRates) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/invoiceitems' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'POST /v1/invoiceitems' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/invoiceitems/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/invoiceitems/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'DELETE /v1/invoiceitems/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->delete($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/invoiceitems/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [
            'amount', 'currency', 'customer', 'description', 'discountable', 'discounts', 'invoice', 'metadata', 'period', 'price', 'price_data', 'pricing', 'quantity',
            'subscription', 'tax_rates', 'unit_amount', 'unit_amount_decimal',
        ]);
        $customer = $this->customer($params, $request->account());
        $invoice = $this->invoice($params, $request->account(), $customer);
        $wanted = $invoice?->isCurrencyKnown === true ? $invoice->currency : null;
        [$price, $quantity, $amount, $name] = $this->costs($params, $request->account(), $version, $wanted, $customer->currency);
        if ($invoice !== null && ! $invoice->isCurrencyKnown) {
            [$invoice->currency, $invoice->isCurrencyKnown] = [$price->currency, true];
        }
        if ($invoice !== null && $invoice->currency !== $price->currency) {
            throw StripeError::billingRule("The invoice is in {$invoice->currency}, not in {$price->currency}.");
        }
        $subscription = $this->subscription($params, $request->account(), $customer);
        $item = new InvoiceItem($customer->id, $price, $quantity, $amount, $customer->account, $subscription?->now() ?? $customer->now());
        $item->clock = $customer->clock?->id;
        $item->subscription = $subscription;
        $item->description = $params->notEmpty('description') ?? $name;
        $item->isDiscountable = $params->has('discountable') ? $params->boolean('discountable') : $amount >= 0;
        $item->metadata = Metadata::merge([], $params->metadata());
        $item->period = $this->period($params) ?? $item->period;

        $this->reduce($item, $params);
        $this->discounts->replace([], $item->discounts, $item->created);
        $this->billing->useCurrency($customer, $price->currency);
        $before = $invoice === null ? null : clone $invoice;
        $invoice?->add($item);
        $this->billing->addItem($item);
        if ($invoice !== null && $before !== null) {
            $this->events->changed('invoice.updated', $before, $invoice);
        }

        return new Response(200, $item->toArray($version));
    }

    private function reduce(InvoiceItem $item, Parameters $params): void
    {
        $item->taxRates = $this->taxRates->read($params, 'tax_rates', $item->account, $item->taxRates);
        $item->discounts = $this->discounts->read($params, new Purchase($item->customer, $item->account, $item->price->currency, $item->amount, $item->created), $item->discounts);
        foreach ($item->discounts as $discount) {
            $discount->invoiceItem = $discount->hasBegun ? $discount->invoiceItem : $item->id;
        }
    }

    /** @link https://docs.stripe.com/api/invoiceitems/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoiceitems/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [
            'amount', 'description', 'discountable', 'discounts', 'metadata', 'period', 'price', 'price_data', 'pricing', 'quantity', 'tax_rates', 'unit_amount', 'unit_amount_decimal',
        ]);
        $item = $this->find($id, $request);
        if (! $item->isEditable()) {
            throw StripeError::billingRule('This invoice item is on an invoice that is final, so it can no longer change.');
        }
        $changesPrice = false;
        foreach (['amount', 'price', 'price_data', 'pricing', 'quantity', 'unit_amount', 'unit_amount_decimal'] as $name) {
            $changesPrice = $changesPrice || $params->has($name);
        }
        // With the flexible billing mode, whatever the API version. Checked in Stripe test mode with eight versions on 2026-12-29.
        if ($changesPrice && $item->isProration && $item->subscription?->isClassic() === false) {
            throw StripeError::billingRule('What Stripe charges or credits for a change of a subscription cannot get another price or quantity.');
        }
        $costs = $changesPrice ? $this->newCosts($item, $params, $request->account(), $version) : null;
        $metadata = Metadata::merge($item->metadata, $params->metadata());
        $period = $this->period($params);
        $reduced = clone $item;
        $this->reduce($reduced, $params);

        $invoice = $item->invoice;
        $before = $invoice === null ? null : $this->events->snapshot($invoice);
        if ($costs !== null) {
            [$item->price, $item->quantity, $item->amount] = $costs;
        }
        $this->discounts->replace($item->discounts, $reduced->discounts, time());
        [$item->discounts, $item->taxRates] = [$reduced->discounts, $reduced->taxRates];
        $item->metadata = $metadata;
        $item->period = $period ?? $item->period;
        if ($params->has('description')) {
            $item->description = $params->isEmpty('description') ? null : $params->string('description');
        }
        $item->isDiscountable = $params->has('discountable') ? $params->boolean('discountable') : $item->isDiscountable;
        if ($before !== null) {
            $this->events->changedFrom('invoice.updated', $before, $invoice);
        }

        return new Response(200, $item->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoiceitems/delete */
    public function delete(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $item = $this->find($id, $request);
        if (! $item->isEditable()) {
            throw StripeError::billingRule('This invoice item is on an invoice that is final, so it cannot be deleted.');
        }
        $invoice = $item->invoice;
        $before = $invoice === null ? null : clone $invoice;
        $this->billing->removeItem($item);
        if ($invoice !== null && $before !== null) {
            $this->events->changed('invoice.updated', $before, $invoice);
        }

        return new Response(200, $item->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoiceitems/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'customer', 'invoice', 'pending']);
        $customer = $params->notEmpty('customer');
        if ($customer !== null && $this->vault->customer($customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        $invoice = $params->notEmpty('invoice');
        $pending = $params->has('pending') ? $params->boolean('pending') : null;

        return Page::of(
            $this->billing->items($request->account()),
            fn (InvoiceItem $item): bool => ($customer === null || $item->customer === $customer)
                && ($invoice === null || $item->invoice?->id === $invoice)
                && ($pending === null || ($item->invoice === null) === $pending),
            $params,
            $request->path,
            StripeError::noSuchInvoiceItem(...),
            $version,
        );
    }

    /**
     * What it costs: an amount, or a number of one price.
     *
     * @param  string|null  $wanted  The currency of its invoice.
     * @param  string|null  $usual  The currency of its customer.
     * @return array{Price, int, int, string|null} With the name of the product when the request names a price.
     */
    private function costs(Parameters $params, ?string $account, ApiVersion $version, ?string $wanted, ?string $usual): array
    {
        $named = $this->namedPrice($params, $account, $version, $wanted, $usual);
        if ($params->has('amount') && ($params->has('quantity') || $named !== null)) {
            throw StripeError::refusedValue('An invoice item takes an amount, or a price with a quantity, not both.', 'amount');
        }
        if ($named !== null) {
            $quantity = $this->reader->count($params, 'quantity') ?? 1;

            return [$named, $quantity, $named->total($quantity), $this->catalogue->nameOf($named)];
        }
        $currency = $params->string('currency') ?? throw StripeError::refusedValue('An invoice item needs a currency, or a price that has one.');
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw $params->unsupported("the currency '{$currency}' (Stripe documents lowercase three-letter codes)");
        }
        $quantity = $this->reader->count($params, 'quantity') ?? 1;
        $price = $this->hiddenPrice($this->unitAmount($params), $currency, $account, $params->notEmpty('description'));

        return [$price, $quantity, $price->total($quantity), null];
    }

    /** @return array{Price, int, int} */
    private function newCosts(InvoiceItem $item, Parameters $params, ?string $account, ApiVersion $version): array
    {
        $named = $this->namedPrice($params, $account, $version, $item->price->currency);
        $price = $named ?? ($params->has('amount') || $params->has('unit_amount') || $params->has('unit_amount_decimal')
            ? $this->hiddenPrice($this->unitAmount($params), $item->price->currency, $account, $item->description)
            : $item->price);
        if ($price->currency !== $item->price->currency) {
            throw StripeError::billingRule("The invoice item is in {$item->price->currency}, not in {$price->currency}.");
        }
        $quantity = $params->has('amount') ? 1 : $this->reader->count($params, 'quantity') ?? $item->quantity;

        return [$price, $quantity, $price->total($quantity)];
    }

    /** Stripe makes a price of its own for an amount, which is not active and has a product with the same description. Checked in Stripe test mode on 2026-12-28. */
    private function hiddenPrice(string $amount, string $currency, ?string $account, ?string $name = null): Price
    {
        $product = new Product(Id::make('prod'), $name ?? 'Invoice item', $account);
        $product->isActive = false;
        $price = new Price($product->id, $currency, $amount, null, 'unspecified', $account);
        $price->isActive = false;
        $this->catalogue->add($product);
        $this->catalogue->add($price);

        return $price;
    }

    /** An amount of 10,000,000,000.00 is still accepted, although nothing can charge it. Checked in Stripe test mode on 2026-12-29. */
    private function unitAmount(Parameters $params): string
    {
        $decimal = $params->string('unit_amount_decimal');
        if ($decimal !== null) {
            return preg_match('/^[0-9]{1,8}(\.[0-9]{1,12})?$/', $decimal) === 1 ? $decimal : throw $params->unsupported("the unit_amount_decimal {$decimal}");
        }
        $name = $params->has('amount') ? 'amount' : 'unit_amount';
        $amount = $params->string($name) ?? '0';

        return preg_match('/^-?[0-9]{1,13}$/', $amount) === 1 ? (string) (int) $amount : throw StripeError::notAnInteger($name);
    }

    /**
     * In the currency that the request names, or else in that of the invoice or of the item before the update. The price needs to have it.
     * The currency of the customer only counts when the price has it.
     *
     * Checked in Stripe test mode on 2026-12-29, on 2023-08-16, 2025-08-27.basil and 2026-12-16.endive.
     *
     * @link https://docs.stripe.com/api/invoiceitems/create#create_invoiceitem-currency
     */
    private function namedPrice(Parameters $params, ?string $account, ApiVersion $version, ?string $wanted, ?string $usual = null): ?Price
    {
        if ($params->has('price_data')) {
            return $this->catalogue->priceFromData($params->nested('price_data', ['currency', 'product', 'tax_behavior', 'unit_amount', 'unit_amount_decimal']), $account);
        }
        $id = $version->isBefore(ApiVersion::March2025) ? $params->string('price') : $params->nested('pricing', ['price'])->string('price');
        if ($id === null) {
            return null;
        }
        $price = $this->catalogue->price($id, $account) ?? throw StripeError::noSuchPrice($id, 'price');

        if ($price->custom !== null) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue("The amount of the price {$id} is for a customer to choose, in Checkout or with a payment link. An invoice cannot have it.");
        }
        if ($price->recurring !== null) {
            throw StripeError::refusedValue("The price {$id} is recurring. An invoice item takes prices for one payment.", 'price');
        }
        if (! $price->isActive) {
            throw StripeError::billingRule("The price {$id} is not active, so it cannot be used for a new invoice item.", 'price');
        }
        $currency = strtolower($params->string('currency') ?? $wanted ?? '');
        if ($currency === '') {
            return $usual === null ? $price : $price->in($usual) ?? $price;
        }

        return $price->in($currency) ?? throw StripeError::refusedValue("The price {$id} is in {$price->currency}, and has no option for {$currency}.", 'price');
    }

    /** @return array{start: int, end: int}|null */
    private function period(Parameters $params): ?array
    {
        if (! $params->has('period')) {
            return null;
        }
        $period = $params->nested('period', ['end', 'start']);
        $start = $this->reader->count($period, 'start') ?? throw StripeError::missingParameter('period[start]');
        $end = $this->reader->count($period, 'end') ?? throw StripeError::missingParameter('period[end]');

        return ['start' => $start, 'end' => $end];
    }

    private function customer(Parameters $params, ?string $account): Customer
    {
        $id = $params->notEmpty('customer') ?? throw StripeError::missingInvoiceCustomer();
        $customer = $this->vault->customer($id, $account);

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 400, 'customer') : $customer;
    }

    private function invoice(Parameters $params, ?string $account, Customer $customer): ?Invoice
    {
        $id = $params->notEmpty('invoice');
        if ($id === null) {
            return null;
        }
        $invoice = $this->billing->invoice($id, $account);
        if ($invoice === null || $invoice->customer->id !== $customer->id) {
            throw StripeError::noSuchInvoice($id, 'invoice');
        }

        return $invoice->isDraft() ? $invoice : throw StripeError::invoiceNotEditable();
    }

    private function subscription(Parameters $params, ?string $account, Customer $customer): ?Subscription
    {
        $id = $params->notEmpty('subscription');
        $subscription = $id === null ? null : $this->billing->subscription($id, $account);

        return $id !== null && $subscription?->customer !== $customer->id ? throw StripeError::noSuchSubscription($id, 'subscription') : $subscription;
    }

    private function find(string $id, RecordedRequest $request): InvoiceItem
    {
        return $this->billing->item($id, $request->account()) ?? throw StripeError::noSuchInvoiceItem($id);
    }
}
