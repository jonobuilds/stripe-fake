<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Changes of several lines of a draft at once, and payments that were made apart from an invoice. A line is an invoice item
 * underneath, so InvoiceItems does the work.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/invoice-line-item/bulk
 */
final readonly class InvoiceLineChanges implements Endpoints
{
    private const PATH = '/v1/invoices/{id}';

    public function __construct(
        private Billing $billing,
        private InvoiceItems $items,
        private Library $library,
        private Events $events,
        private Products $products,
        private Catalogue $catalogue,
        private TaxRates $taxRates,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH.'/add_lines' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, 'add_lines', $this->addAll(...)),
            'POST '.self::PATH.'/update_lines' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, 'update_lines', $this->inTurn($this->update(...))),
            'POST '.self::PATH.'/remove_lines' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->change($request, $version, $id, 'remove_lines', $this->inTurn($this->remove(...))),
            'POST '.self::PATH.'/lines/{id}' => $this->updateOne(...),
            'POST '.self::PATH.'/attach_payment' => $this->attach(...),
        ];
    }

    /** @param  Closure(Invoice, list<array<array-key, mixed>>, RecordedRequest, ApiVersion): void  $changeAll */
    private function change(RecordedRequest $request, ApiVersion $version, string $id, string $action, Closure $changeAll): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH."/{$action}");
        $invoice = $this->draft($id, $request);
        $lines = $request->params['lines'] ?? [];
        $lines = array_map(fn (mixed $line): array => is_array($line) ? $line : [], is_array($lines) ? array_values($lines) : []);
        $before = $this->events->snapshot($invoice);
        $this->events->without('invoice.updated', fn () => $changeAll($invoice, $lines, $request, $version));
        if (is_array($given['invoice_metadata'] ?? null)) {
            $invoice->metadata = Metadata::merge($invoice->metadata, $given['invoice_metadata']);
        }
        $this->events->changedFrom('invoice.updated', $before, $invoice);

        return new Response(200, $invoice->toArray($version));
    }

    /**
     * All of them or none. New lines come before the others, in the order of the request.
     *
     * @param  list<array<array-key, mixed>>  $lines
     */
    private function addAll(Invoice $invoice, array $lines, RecordedRequest $request, ApiVersion $version): void
    {
        $old = array_column($invoice->lines(), 'id');
        try {
            foreach (array_reverse($lines, preserve_keys: true) as $position => $line) {
                $this->add($invoice, $line, $request, $version, "lines[{$position}]");
            }
        } catch (StripeError $refused) {
            foreach ($invoice->lines() as $line) {
                if (! $line->item instanceof InvoiceItem || in_array($line->id, $old, true)) {
                    continue;
                }
                if (in_array($line->item->id, array_column($lines, 'invoice_item'), true)) { // It waits again.
                    $invoice->remove($line->item);
                } else {
                    $this->billing->removeItem($line->item);
                }
            }
            throw $refused;
        }
    }

    /**
     * @param  Closure(Invoice, array<array-key, mixed>, RecordedRequest, ApiVersion, string, bool): void  $change  With the name of the line, and whether it is only tried.
     * @return Closure(Invoice, list<array<array-key, mixed>>, RecordedRequest, ApiVersion): void
     */
    private function inTurn(Closure $change): Closure
    {
        return function (Invoice $invoice, array $lines, RecordedRequest $request, ApiVersion $version) use ($change): void {
            /** @var list<array<array-key, mixed>> $lines */
            $names = array_column($lines, 'id');
            if (count(array_unique($names, SORT_REGULAR)) < count($names)) {
                throw StripeError::refusedValue('The request names a line of the invoice more than once.');
            }
            foreach ([true, false] as $isTrial) { // All of them or none, so each has to be possible first. Checked in Stripe test mode on 2026-12-31.
                foreach ($lines as $position => $line) {
                    $change($invoice, $line, $request, $version, "lines[{$position}]", $isTrial);
                }
            }
        };
    }

    /** @param  array<array-key, mixed>  $line */
    private function add(Invoice $invoice, array $line, RecordedRequest $request, ApiVersion $version, string $param): void
    {
        if (is_string($line['invoice_item'] ?? null)) {
            $item = $this->billing->item($line['invoice_item'], $request->account());
            if ($item === null) {
                throw StripeError::noSuch(400, 'invoice item', $line['invoice_item'], 'id');
            }
            if ($item->invoice !== null || $item->customer !== $invoice->customer->id) {
                throw StripeError::rule("{$line['invoice_item']} is no pending invoice item of this customer.", "{$param}[invoice_item]");
            }
            $invoice->automaticTax?->ensureFits([$item], []);
            $invoice->add($item);
            $invoice->locate();

            return;
        }
        $hasPrice = isset($line['price']) || isset($line['pricing']) || isset($line['price_data']);
        $taxAmounts = $this->taxAmounts($invoice, $line, $request, $param) ?? [];
        $this->withProduct($line, $request, $param, fn (array $line): Response => $this->items->create($request->through('POST', '/v1/invoiceitems', [
            'customer' => $invoice->customer->id, 'invoice' => $invoice->id, ...($hasPrice ? [] : ['currency' => $invoice->currency]), ...$line,
        ]), $version, $taxAmounts));
    }

    /** @param  array<array-key, mixed>  $line */
    private function update(Invoice $invoice, array $line, RecordedRequest $request, ApiVersion $version, string $param, bool $isTrial = false): void
    {
        $changed = $this->lineOf($invoice, $line['id'] ?? null, isInPath: $param === '');
        $item = $changed->item;
        if (! $item instanceof InvoiceItem) {
            $this->updateOfSubscription($changed, $invoice, $line, $request, $param, $isTrial);

            return;
        }
        $taxAmounts = $this->taxAmounts($invoice, $line, $request, $param);
        $this->withProduct(array_diff_key($line, ['id' => 1]), $request, $param, fn (array $line): Response => $this->items->update(
            $request->through('POST', "/v1/invoiceitems/{$item->id}", $line), $item->id, $version, $taxAmounts, $isTrial,
        ), $isTrial);
    }

    /** @param  array<array-key, mixed>  $line */
    private function updateOfSubscription(InvoiceLine $changed, Invoice $invoice, array $line, RecordedRequest $request, string $param, bool $isTrial): void
    {
        if (array_diff_key($line, array_flip(['id', 'discounts', 'expand', 'metadata', 'tax_amounts', 'tax_rates'])) !== []) {
            throw StripeError::refusedValue('Only the tax_rates, tax_amounts, discounts and metadata of a line that comes from a subscription can change.');
        }
        $taxAmounts = $this->taxAmounts($invoice, $line, $request, $param);
        $given = Parameters::of($request, array_diff_key($line, ['id' => 1, 'expand' => 1, 'tax_amounts' => 1]));
        try {
            $this->items->updateOfSubscription($changed, $invoice, $given, $taxAmounts, $isTrial);
        } catch (StripeError $refused) {
            throw self::within($param, $refused);
        }
    }

    /** The error names the parameter as the request for the lines does. Checked in Stripe test mode on 2026-12-31. */
    private static function within(string $param, StripeError $refused): StripeError
    {
        return $param === '' || $refused->isAbout('/^price_data$/') ? $refused : $refused->inside($param);
    }

    /**
     * Makes the product that a line describes, which is archived from the start. No event tells of it. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/invoices/add_lines#invoice_add_lines-lines-price_data-product_data
     *
     * @param  array<array-key, mixed>  $line
     * @param  Closure(array<array-key, mixed>): Response  $send  Given the line as an invoice item takes it.
     */
    private function withProduct(array $line, RecordedRequest $request, string $param, Closure $send, bool $isTrial = false): void
    {
        $change = function (array $line) use ($send, $param): void {
            try {
                $send($line);
            } catch (StripeError $refused) {
                throw self::within($param, $refused);
            }
        };
        unset($line['tax_amounts']);
        $data = is_array($line['price_data'] ?? null) ? $line['price_data'] : [];
        if (! isset($data['product_data'])) {
            $change($line);

            return;
        }
        $name = $param === '' ? 'price_data' : "{$param}[price_data]";
        if (isset($data['product'])) {
            throw StripeError::refusedValue('A price takes product or product_data, not both.', "{$name}[product]");
        }
        $product = $this->products->make(
            Parameters::of($request, [$name => $data])->nested($name, null)->nested('product_data', ['description', 'images', 'metadata', 'name', 'tax_code', 'tax_details', 'unit_label'])->notUnset(['tax_code']),
            $request->account(),
        );
        $product->isActive = false;
        $this->catalogue->add($product);
        try {
            $change(['price_data' => ['product' => $product->id] + array_diff_key($data, ['product_data' => 1])] + $line);
            if ($isTrial) {
                $this->catalogue->delete($product);
            }
        } catch (Exceptions\StripeFakeException|StripeError $refused) {
            $this->catalogue->delete($product);
            throw $refused;
        }
    }

    /**
     * Taxes that the request counted itself. Stripe takes them as they are, and keeps them when the amount changes. Checked in Stripe test mode on 2026-12-31.
     *
     * @link https://docs.stripe.com/api/invoices/add_lines#invoice_add_lines-lines-tax_amounts
     *
     * @param  array<array-key, mixed>  $line
     * @return list<array{rate: Record, amount: int, taxable: int, reason: string|null}>|null Null when the line does not name them.
     */
    private function taxAmounts(Invoice $invoice, array $line, RecordedRequest $request, string $param): ?array
    {
        $given = $line['tax_amounts'] ?? null;
        if (! is_array($given)) {
            return $given === null ? null : [];
        }
        $param = $param === '' ? 'tax_amounts' : "{$param}[tax_amounts]";
        if (is_array($line['tax_rates'] ?? null)) {
            throw StripeError::refusedValue('A line takes tax_amounts or tax_rates, not both.', $param);
        }
        if ($invoice->automaticTax !== null) {
            throw AutomaticTax::noOwnAmounts();
        }
        if ($invoice->taxRates !== []) {
            throw StripeError::refusedValue('A line takes no tax_amounts when the invoice has default_tax_rates.');
        }
        $amounts = [];
        foreach (array_values($given) as $place => $one) {
            $one = is_array($one) ? $one : [];
            $data = is_array($one['tax_rate_data'] ?? null) ? Library::named($one['tax_rate_data']) : [];
            $percentage = is_numeric($data['percentage'] ?? null) ? (float) $data['percentage'] : 0.0;
            if ($percentage < 0 || $percentage > 100) {
                throw StripeError::refusedValue('A percentage is between 0 and 100.', "{$param}[{$place}][tax_rate_data][percentage]");
            }
            $amounts[] = [
                'rate' => $this->taxRates->ofLine(['inclusive' => ($data['inclusive'] ?? null) === 'true', 'percentage' => $percentage] + $data, $request->account()),
                'amount' => is_numeric($one['amount'] ?? null) ? (int) $one['amount'] : 0,
                'taxable' => is_numeric($one['taxable_amount'] ?? null) ? (int) $one['taxable_amount'] : 0,
                'reason' => is_string($one['taxability_reason'] ?? null) ? $one['taxability_reason'] : null,
            ];
        }

        return $amounts;
    }

    /** @param  array<array-key, mixed>  $line */
    private function remove(Invoice $invoice, array $line, RecordedRequest $request, ApiVersion $version, string $param, bool $isTrial): void
    {
        $item = $this->lineOf($invoice, $line['id'] ?? null)->item;
        if (! $item instanceof InvoiceItem) {
            throw StripeError::refusedValue('A line that comes from a subscription cannot be removed from its invoice.');
        }
        if ($isTrial) {
            return;
        }
        if (($line['behavior'] ?? null) === 'unassign') {
            $invoice->remove($item);

            return;
        }
        $this->items->delete($request->through('DELETE', "/v1/invoiceitems/{$item->id}", []), $item->id, $version);
    }

    /** @link https://docs.stripe.com/api/invoice-line-item/update */
    private function updateOne(RecordedRequest $request, ApiVersion $version, string $id, string $line): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/lines/{id}');
        $invoice = $this->draft($id, $request);
        $this->update($invoice, ['id' => $line, ...$request->params], $request, $version, '');
        foreach ($invoice->lines() as $now) {
            if ($now->id === $line) {
                return new Response(200, $now->toArray($invoice, $version, $invoice->sums()));
            }
        }

        throw StripeError::noSuch(404, 'line item', $line, 'line_item_id');
    }

    /** @link https://docs.stripe.com/api/invoices/attach_payment */
    private function attach(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/attach_payment');
        $invoice = $this->find($id, $request);
        $kinds = array_keys(array_intersect_key($given, ['payment_intent' => 1, 'payment_record' => 1]));
        if ($kinds === []) {
            throw StripeError::rule('An invoice takes a payment_intent or a payment_record.'); // Without a code and a param.
        }
        if (count($kinds) > 1) {
            throw StripeError::refusedValue('An invoice takes a payment_intent or a payment_record, and not both.', 'payment_record');
        }
        [$kind] = $kinds;
        $name = is_string($given[$kind]) ? $given[$kind] : '';
        $payment = $this->library->find($kind, $name, $request->account());
        if (! $payment instanceof PaymentIntent && ! $payment instanceof Record) {
            throw $kind === 'payment_record' ? StripeError::noSuch(404, 'payment record', $name, null) : StripeError::noSuch(400, $kind, $name, $kind);
        }
        if ($invoice->status !== 'open') {
            throw StripeError::rule("Only an open invoice takes a payment. This one is {$invoice->status}.");
        }
        if ($invoice->isAwaited) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an invoice whose own payment is still processing');
        }
        $this->ensureFits($invoice, $payment);
        $this->billing->attach($invoice, $payment);

        return new Response(200, $invoice->toArray($version));
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    private function ensureFits(Invoice $invoice, PaymentIntent|Record $payment): void
    {
        $details = $payment instanceof Record ? $payment->map('customer_details') : [];
        $customer = $payment instanceof PaymentIntent ? $payment->customer : $details['customer'] ?? null;
        $amount = $payment instanceof PaymentIntent ? ['currency' => $payment->currency, 'value' => $payment->amount] : $payment->map('amount_requested');
        if ($customer !== $invoice->customer->id) {
            throw StripeError::rule('The payment has to be of the same customer as the invoice.');
        }
        if ($amount['currency'] !== $invoice->currency) {
            throw StripeError::rule("The payment is not in {$invoice->currency}, as the invoice is.");
        }
        if ($this->billing->attachedTo($payment->id) !== [] || ($payment instanceof PaymentIntent && $payment->invoice !== null)) {
            throw StripeError::rule('The payment is attached to an invoice already.');
        }
        if ($amount['value'] > $invoice->rest()) {
            throw StripeError::rule("The payment is for more than the {$invoice->rest()} that is left of the invoice.", code: 'amount_too_large');
        }
        if ($amount['value'] < $invoice->rest() && $invoice->subscription !== null && $invoice->reason !== 'manual' && ! $invoice->isSent()) {
            throw StripeError::rule('An invoice of a subscription that is charged by itself takes no payment for a part of it.');
        }
    }

    private function lineOf(Invoice $invoice, mixed $line, bool $isInPath = false): InvoiceLine
    {
        foreach ($invoice->lines() as $one) {
            if ($one->id === $line) {
                return $one;
            }
        }

        throw StripeError::noSuch($isInPath ? 404 : 400, $isInPath ? 'line_item_id' : 'line_item', is_string($line) ? $line : '', $isInPath ? 'line_item_id' : null);
    }

    private function draft(string $id, RecordedRequest $request): Invoice
    {
        $invoice = $this->find($id, $request);

        return $invoice->isDraft() ? $invoice : throw StripeError::rule('The lines of an invoice that is final cannot change.', code: 'invoice_not_editable');
    }

    private function find(string $id, RecordedRequest $request): Invoice
    {
        return $this->billing->invoice($id, $request->account()) ?? throw StripeError::noSuchInvoice($id);
    }
}
