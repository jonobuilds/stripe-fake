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

    /**
     * @link https://docs.stripe.com/api/invoiceitems/create
     *
     * @param  list<array{rate: Record, amount: int, taxable: int, reason: string|null}>  $taxAmounts  Which only a request for the lines of an invoice has.
     */
    public function create(RecordedRequest $request, ApiVersion $version, array $taxAmounts = []): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [
            'amount', 'currency', 'customer', 'description', 'discountable', 'discounts', 'invoice', 'metadata', 'period', 'price', 'price_data', 'pricing', 'quantity', 'quantity_decimal',
            'subscription', 'tax_behavior', 'tax_code', 'tax_rates', 'unit_amount', 'unit_amount_decimal',
        ]);
        $customer = $this->customer($params, $request->account());
        $invoice = $this->invoice($params, $request->account(), $customer);
        $wanted = $invoice?->isCurrencyKnown === true ? $invoice->currency : null;
        [$price, $quantity, $amount, $name, $decimal] = $this->costs($params, $request->account(), $version, $wanted, $customer->currency);
        if ($invoice !== null && ! $invoice->isCurrencyKnown) {
            [$invoice->currency, $invoice->isCurrencyKnown] = [$price->currency, true];
        }
        if ($invoice !== null && $invoice->currency !== $price->currency) {
            throw StripeError::billingRule("The invoice is in {$invoice->currency}, not in {$price->currency}.");
        }
        $subscription = $this->subscription($params, $request->account(), $customer, $price->currency);
        $item = new InvoiceItem($customer->id, $price, $quantity, $amount, $customer->account, $subscription?->now() ?? $invoice?->now() ?? $customer->now());
        $item->decimal = $decimal;
        $item->clock = $customer->clock?->id;
        $item->subscription = $subscription;
        $item->description = $params->notEmpty('description') ?? $name;
        $item->isDiscountable = $params->has('discountable') ? $params->boolean('discountable') : $amount >= 0;
        $item->metadata = Metadata::merge([], $params->metadata());
        $item->period = $this->period($params) ?? $item->period;

        $this->reduce($item, $params);
        $item->taxAmounts = $taxAmounts;
        $invoice?->automaticTax?->ensureFits([$item], []);
        $this->discounts->replace([], $item->discounts, $item->created);
        $this->billing->useCurrency($customer, $price->currency);
        $before = $invoice === null ? null : clone $invoice;
        $invoice?->add($item);
        $invoice?->locate();
        $this->billing->addItem($item);
        if ($invoice !== null && $before !== null) {
            $this->events->changed('invoice.updated', $before, $invoice);
        }

        return new Response(200, $item->toArray($version));
    }

    /**
     * The line of a subscription can only be taxed, reduced and described with metadata, and the subscription stays as it is.
     *
     * Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/invoice-line-item/update
     *
     * @param  list<array{rate: Record, amount: int, taxable: int, reason: string|null}>|null  $taxAmounts  Null when the request does not name them.
     */
    public function updateOfSubscription(InvoiceLine $line, Invoice $invoice, Parameters $params, ?array $taxAmounts, bool $isTrial): void
    {
        $own = [
            'discounts' => $this->discounts->read($params, new Purchase($invoice->customer->id, $invoice->account, $invoice->currency, $line->amount(), $invoice->now()), $line->discounts()),
            'taxRates' => $this->taxRates->read($params, 'tax_rates', $invoice->account, $line->taxRates()),
            'taxAmounts' => $taxAmounts ?? $line->countedTaxes(),
            'metadata' => Metadata::merge($line->metadata(), $params->metadata()),
        ];
        if ($own['taxAmounts'] !== [] && $own['taxRates'] !== []) {
            throw StripeError::refusedValue('A line takes tax_amounts or tax_rates, not both.');
        }
        $invoice->automaticTax?->ensureFitsPrice($line->item->price, $own['taxRates'] !== []);
        if ($isTrial) {
            return;
        }
        $before = array_filter($line->discounts(), fn (Discount $one): bool => ! in_array($one, $line->item->discounts, true)); // Those of the subscription go on.
        $this->discounts->replace(array_values($before), $own['discounts'], $invoice->now());
        $line->own = $own;
        $invoice->locate();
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

    /**
     * @link https://docs.stripe.com/api/invoiceitems/update
     *
     * @param  list<array{rate: Record, amount: int, taxable: int, reason: string|null}>|null  $taxAmounts  Which only a request for the lines of an invoice has. Null when it does not name them.
     * @param  bool  $isTrial  Whether nothing changes, because it only has to be seen that it could.
     */
    public function update(RecordedRequest $request, string $id, ApiVersion $version, ?array $taxAmounts = null, bool $isTrial = false): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [
            'amount', 'description', 'discountable', 'discounts', 'invoicing_rules', 'metadata', 'period', 'price', 'price_data', 'pricing', 'quantity', 'quantity_decimal', 'tax_behavior', 'tax_code', 'tax_rates', 'unit_amount', 'unit_amount_decimal',
        ]);
        if ($params->has('invoicing_rules') && ! $params->isEmpty('invoicing_rules')) { // Emptying them changes nothing. Checked in Stripe test mode on 2026-12-31.
            throw $params->unsupported('invoicing_rules');
        }
        $item = $this->find($id, $request);
        if (! $item->isEditable()) {
            throw StripeError::billingRule('This invoice item is on an invoice that is final, so it can no longer change.');
        }
        $changesPrice = false;
        foreach (['amount', 'price', 'price_data', 'pricing', 'quantity', 'quantity_decimal', 'tax_behavior', 'tax_code', 'unit_amount', 'unit_amount_decimal'] as $name) {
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
        $reduced->taxAmounts = $taxAmounts ?? $item->taxAmounts;
        if ($reduced->taxAmounts !== [] && $reduced->taxRates !== []) {
            throw StripeError::refusedValue('A line takes tax_amounts or tax_rates, not both.'); // Checked in Stripe test mode on 2026-12-31.
        }
        if ($costs !== null) {
            $reduced->price = $costs[0];
        }
        $item->invoice?->automaticTax?->ensureFits([$reduced], []);
        if ($isTrial) {
            return new Response(200, $item->toArray($version));
        }

        $invoice = $item->invoice;
        $before = $invoice === null ? null : $this->events->snapshot($invoice);
        [$amount, $discounts] = [$item->amount, $item->discounts];
        if ($costs !== null) {
            [$item->price, $item->quantity, $item->amount, $item->decimal] = $costs;
        }
        $this->discounts->replace($item->discounts, $reduced->discounts, Clock::now());
        [$item->discounts, $item->taxRates, $item->taxAmounts] = [$reduced->discounts, $reduced->taxRates, $reduced->taxAmounts];
        $item->metadata = $metadata;
        $item->period = $period ?? $item->period;
        if ($params->has('description')) {
            $item->description = $params->isEmpty('description') ? null : $params->string('description');
        }
        $item->isDiscountable = $params->has('discountable') ? $params->boolean('discountable') : $item->isDiscountable;
        $invoice?->locate();
        if ($before !== null) {
            $this->events->changedFrom('invoice.updated', $before, $invoice);
        }
        // Checked in Stripe test mode on 2026-12-30.
        foreach (array_keys(array_filter([
            'invoiceitem.amount_changed' => $item->amount !== $amount,
            'invoiceitem.discount_added' => array_filter($item->discounts, fn (Discount $one): bool => ! in_array($one, $discounts, true)) !== [],
            'invoiceitem.discount_removed' => array_filter($discounts, fn (Discount $one): bool => ! in_array($one, $item->discounts, true)) !== [],
        ])) as $type) {
            $this->events->thin($type, $item);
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
        $invoice?->locate();
        if ($invoice !== null && $before !== null) {
            $this->events->changed('invoice.updated', $before, $invoice);
        }

        return new Response(200, $item->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoiceitems/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'created', 'customer', 'invoice', 'pending']);
        $customer = $params->notEmpty('customer');
        if ($customer !== null && $this->vault->customer($customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        $invoice = $params->notEmpty('invoice');
        $pending = $params->has('pending') ? $params->boolean('pending') : null;
        $created = Lists::range($params, 'created');

        return Page::of(
            $this->billing->items($request->account()),
            fn (InvoiceItem $item): bool => ($customer === null || $item->customer === $customer)
                && ($customer !== null || $invoice !== null || $item->clock === null) // Those of a test clock are only listed for their customer. Checked in Stripe test mode on 2026-12-30.
                && Lists::isWithin($created, $item->created)
                && ($invoice === null || $item->invoice?->id === $invoice)
                && ($pending === null || ($item->invoice === null) === $pending),
            $params,
            $request->path,
            StripeError::noSuchInvoiceItem(...),
            $version,
        );
    }

    /**
     * What a preview adds, and the items that wait as the preview wants them. Nothing of it is kept.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create_preview#create_create_preview-invoice_items
     *
     * @return array{list<InvoiceItem>, array<string, InvoiceItem>} The new ones in the order of the request, and the others by the ID of the one that waits.
     */
    public function forPreview(Parameters $params, Customer $customer, string $currency, int $now, ApiVersion $version): array
    {
        if ($params->isEmpty('invoice_items')) {
            throw StripeError::emptyParameter('invoice_items');
        }
        $new = [];
        $changed = [];
        foreach ($params->each('invoice_items', ['amount', 'currency', 'description', 'discountable', 'discounts', 'invoiceitem', 'metadata', 'period', 'price', 'price_data', 'quantity', 'quantity_decimal', 'tax_behavior', 'tax_code', 'tax_rates', 'unit_amount', 'unit_amount_decimal']) as $given) {
            $id = $given->notEmpty('invoiceitem');
            if ($id !== null) {
                $changed[$id] = $this->changedInPreview($id, $given, $customer, $version);

                continue;
            }
            [$price, $quantity, $amount, $name, $decimal] = $this->costs($given, $customer->account, $version, null, $currency);
            if ($price->currency !== $currency) {
                throw StripeError::refusedValue("The preview is in {$currency}, not in {$price->currency}.", $given->name($given->has('price') ? 'price' : 'currency'));
            }
            $item = new InvoiceItem($customer->id, $price, $quantity, $amount, $customer->account, $now);
            $item->decimal = $decimal;
            $item->description = $given->notEmpty('description') ?? $name;
            $item->isDiscountable = ! $given->has('discountable') || $given->boolean('discountable');
            $item->metadata = Metadata::merge([], $given->metadata());
            $item->period = $this->period($given) ?? $item->period;
            $this->reduce($item, $given);
            $new[] = $item;
        }

        return [$new, $changed];
    }

    private function changedInPreview(string $id, Parameters $given, Customer $customer, ApiVersion $version): InvoiceItem
    {
        $waiting = $this->billing->item($id, $customer->account);
        if ($waiting === null || $waiting->customer !== $customer->id || $waiting->invoice !== null) {
            throw StripeError::noSuch(400, 'invoice item', $id, $given->name('invoiceitem'));
        }
        if ($given->has('currency')) {
            throw StripeError::refusedValue('An invoice item that exists has a currency already.', $given->name('currency'));
        }
        $item = clone $waiting;
        $isPriced = array_filter(['amount', 'price', 'price_data', 'quantity', 'quantity_decimal', 'tax_behavior', 'tax_code', 'unit_amount', 'unit_amount_decimal'], $given->has(...)) !== [];
        if ($isPriced) {
            [$item->price, $item->quantity, $item->amount, $item->decimal] = $this->newCosts($waiting, $given, $customer->account, $version);
        }
        $item->description = $given->has('description') ? ($given->isEmpty('description') ? null : $given->string('description')) : $item->description;
        $item->isDiscountable = $given->has('discountable') ? $given->boolean('discountable') : $item->isDiscountable;
        $item->metadata = Metadata::merge($item->metadata, $given->metadata());
        $item->period = $this->period($given) ?? $item->period;
        $this->reduce($item, $given);

        return $item;
    }

    /**
     * What it costs: an amount, or a number of one price.
     *
     * @param  string|null  $wanted  The currency of its invoice.
     * @param  string|null  $usual  The currency of its customer.
     * @return array{Price, int, int, string|null, string|null} With the name of the product when the request names a price, and a quantity with a fraction.
     */
    private function costs(Parameters $params, ?string $account, ApiVersion $version, ?string $wanted, ?string $usual): array
    {
        $named = $this->namedPrice($params, $account, $version, $wanted, $usual);
        $this->ensureOwnTax($params, $named);
        if ($params->has('amount') && ($params->has('quantity') || $named !== null)) {
            throw StripeError::refusedValue('An invoice item takes an amount, or a price with a quantity, not both.', $params->name('amount'));
        }
        if ($named !== null) {
            [$quantity, $decimal] = $this->quantity($params, 1, null);

            return [$named, $quantity, DecimalQuantity::cost($named, $decimal ?? (string) $quantity), $this->catalogue->nameOf($named), $decimal];
        }
        $currency = $params->string('currency') ?? throw StripeError::refusedValue('You must specify a `currency`, or specify `'.($version->isBefore(ApiVersion::March2025) ? 'price' : 'pricing[price]').'` or `price_data`.');
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw $params->unsupported("the currency '{$currency}' (Stripe documents lowercase three-letter codes)");
        }
        $isOfPreview = $params->name('amount') !== 'amount';
        if ($params->has('amount') && $params->has('unit_amount_decimal')) { // This and the next one were checked in Stripe test mode on 2027-01-01.
            throw StripeError::refusedValue('You may only specify one of these parameters: amount, unit_amount_decimal.', $params->name('amount'));
        }
        if (! $params->has('amount') && ! $params->has('unit_amount') && ! $params->has('unit_amount_decimal')) {
            throw $isOfPreview
                ? StripeError::missingParameter($params->name('amount'))
                : StripeError::refusedValue('You must specify pricing for the invoice item. Provide one of the following: `pricing[price]` (or `price_data` to create a new price), `amount`, or `unit_amount_decimal` (with `quantity`).');
        }
        [$quantity, $decimal] = $this->quantity($params, 1, null);
        $price = $this->hiddenPrice($this->unitAmount($params), $currency, $account, $params->notEmpty('description'), $this->taxBehaviour($params) ?? 'unspecified');
        $this->setTaxCode($price, $params);

        return [$price, $quantity, DecimalQuantity::cost($price, $decimal ?? (string) $quantity), null, $decimal];
    }

    /** A price and its product bring their own. Checked in Stripe test mode on 2026-12-29. */
    private function ensureOwnTax(Parameters $params, ?Price $named): void
    {
        foreach ($named === null ? [] : ['tax_behavior', 'tax_code'] as $name) {
            if ($params->has($name)) {
                throw StripeError::refusedValue("An invoice item takes a price or {$name}, not both.");
            }
        }
    }

    /** @return array{int, string|null} The whole units, and the same with a fraction. */
    private function quantity(Parameters $params, int $usual, ?string $decimal): array
    {
        $given = DecimalQuantity::read($params);

        return $given !== null ? [(int) $given, $given] : [$this->reader->count($params, 'quantity') ?? $usual, $params->has('quantity') ? null : $decimal];
    }

    /** @return array{Price, int, int, string|null} */
    private function newCosts(InvoiceItem $item, Parameters $params, ?string $account, ApiVersion $version): array
    {
        $named = $this->namedPrice($params, $account, $version, $item->price->currency);
        $this->ensureOwnTax($params, $named);
        $behaviour = $this->taxBehaviour($params);
        $hasAmount = $params->has('amount') || $params->has('unit_amount') || $params->has('unit_amount_decimal');
        $price = $named ?? ($hasAmount || $behaviour !== null
            ? $this->hiddenPrice($hasAmount ? $this->unitAmount($params) : (string) $item->price->amount, $item->price->currency, $account, $item->description, $behaviour ?? $item->price->taxBehaviour, $this->ownProduct($item))
            : $item->price);
        $this->setTaxCode($price, $params);
        if ($price->currency !== $item->price->currency) {
            throw StripeError::billingRule("The invoice item is in {$item->price->currency}, not in {$price->currency}.");
        }
        [$quantity, $decimal] = $params->has('amount') ? [1, null] : $this->quantity($params, $item->quantity, $item->decimal);

        return [$price, $quantity, DecimalQuantity::cost($price, $decimal ?? (string) $quantity), $decimal];
    }

    /** Stripe makes a price of its own for an amount, which is not active and has a product with the same description. Checked in Stripe test mode on 2026-12-28. */
    private function hiddenPrice(string $amount, string $currency, ?string $account, ?string $name = null, string $taxBehaviour = 'unspecified', ?Product $product = null): Price
    {
        $product ??= new Product(Id::make('prod'), $name ?? 'Invoice item', $account);
        $product->isActive = false;
        $price = new Price($product->id, $currency, $amount, null, $taxBehaviour, $account);
        $price->isActive = false;
        $this->catalogue->add($product);
        $this->catalogue->add($price);

        return $price;
    }

    /** An item with another amount or tax behaviour gets another price of the same product. Checked in Stripe test mode on 2026-12-29. */
    private function ownProduct(InvoiceItem $item): ?Product
    {
        $product = $item->price->isActive ? null : $this->catalogue->product($item->price->product, $item->account);

        return $product?->isActive === false ? $product : null;
    }

    /** @link https://docs.stripe.com/api/invoiceitems/create#create_invoiceitem-tax_behavior */
    private function taxBehaviour(Parameters $params): ?string
    {
        return $params->oneOf('tax_behavior', ['exclusive', 'inclusive', 'unspecified']);
    }

    /** @link https://docs.stripe.com/api/invoiceitems/create#create_invoiceitem-tax_code */
    private function setTaxCode(Price $price, Parameters $params): void
    {
        $product = $this->catalogue->product($price->product, $price->account);
        if ($params->has('tax_code') && $product !== null) {
            $product->taxCode = $params->isEmpty('tax_code') ? null : TaxCodes::ensure((string) $params->string('tax_code'));
        }
    }

    /** An amount of 10,000,000,000.00 is still accepted, although nothing can charge it. Checked in Stripe test mode on 2026-12-29. */
    private function unitAmount(Parameters $params): string
    {
        $decimal = $params->string('unit_amount_decimal');
        if ($decimal !== null) {
            return preg_match('/^[0-9]{1,14}(\.[0-9]{1,12})?$/', $decimal) === 1 ? $decimal : throw $params->unsupported("the unit_amount_decimal {$decimal}");
        }
        $name = $params->has('amount') ? 'amount' : 'unit_amount';
        $amount = $params->string($name) ?? '0';

        return match (true) {
            preg_match('/^-?[0-9]{1,18}$/', $amount) !== 1 => throw StripeError::notAnInteger($params->name($name)),
            (int) $amount < -99_999_999_999_999 => throw $params->unsupported("the {$name} {$amount}"),
            default => (string) (int) $amount,
        };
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
        $isOlder = $version->isBefore(ApiVersion::March2025) || $params->has('price'); // An item of a preview has the older name in every version.
        $id = $isOlder ? $params->notEmpty('price') : $params->nested('pricing', ['price'])->string('price');
        if ($id === null) {
            return null;
        }
        $price = $this->catalogue->price($id, $account) ?? throw StripeError::noSuchPrice($id, $params->name('price'));

        if ($price->custom !== null) { // Checked in Stripe test mode on 2026-12-29.
            throw StripeError::refusedValue("The amount of the price {$id} is for a customer to choose, in Checkout or with a payment link. An invoice cannot have it.");
        }
        if ($price->recurring !== null) {
            throw StripeError::refusedValue("The price {$id} is recurring. An invoice item takes prices for one payment.", $params->name('price'));
        }
        if (! $price->isActive) {
            throw StripeError::billingRule("The price {$id} is not active, so it cannot be used for a new invoice item.", $params->name('price'));
        }
        $currency = strtolower($params->string('currency') ?? $wanted ?? '');
        if ($currency === '') {
            return $usual === null ? $price : $price->in($usual) ?? $price;
        }

        return $price->in($currency) ?? throw StripeError::refusedValue("The price {$id} is in {$price->currency}, and has no option for {$currency}.", $params->name('price'));
    }

    /** @return array{start: int, end: int}|null */
    private function period(Parameters $params): ?array
    {
        if (! $params->has('period')) {
            return null;
        }
        $period = $params->nested('period', ['end', 'start']);
        $start = $this->reader->count($period, 'start') ?? throw StripeError::missingParameter($params->name('period[start]'));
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

    private function subscription(Parameters $params, ?string $account, Customer $customer, string $currency): ?Subscription
    {
        $id = $params->notEmpty('subscription');
        $subscription = $id === null ? null : $this->billing->subscription($id, $account);

        if ($id !== null && $subscription?->customer !== $customer->id) {
            throw StripeError::noSuchSubscription($id, 'subscription');
        }

        return $subscription === null || $subscription->currency === $currency ? $subscription
            : throw StripeError::billingRule("Invoices and Invoice Items must be created in the same currency as their associated subscription (`{$subscription->currency}`)."); // Checked in Stripe test mode on 2026-12-31.
    }

    private function find(string $id, RecordedRequest $request): InvoiceItem
    {
        return $this->billing->item($id, $request->account()) ?? throw StripeError::noSuchInvoiceItem($id);
    }
}
