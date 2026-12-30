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

    private const UNSUPPORTED = ['quantity_decimal', 'tax_amounts'];

    public function __construct(private Billing $billing, private InvoiceItems $items, private Library $library, private Events $events) {}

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
        foreach ($lines as $line) {
            foreach (self::UNSUPPORTED as $name) {
                if (isset($line[$name])) {
                    throw UnsupportedRequest::detail($request->method, $request->path, "lines[{$name}]");
                }
            }
        }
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
            foreach (array_reverse($lines) as $line) {
                $this->add($invoice, $line, $request, $version);
            }
        } catch (StripeError $refused) {
            foreach ($invoice->lines() as $line) {
                if ($line->item instanceof InvoiceItem && ! in_array($line->id, $old, true)) {
                    $this->billing->removeItem($line->item);
                }
            }
            throw $refused;
        }
    }

    /**
     * @param  Closure(Invoice, array<array-key, mixed>, RecordedRequest, ApiVersion): void  $change
     * @return Closure(Invoice, list<array<array-key, mixed>>, RecordedRequest, ApiVersion): void
     */
    private function inTurn(Closure $change): Closure
    {
        return function (Invoice $invoice, array $lines, RecordedRequest $request, ApiVersion $version) use ($change): void {
            /** @var list<array<array-key, mixed>> $lines */
            foreach ($lines as $position => $line) {
                try {
                    $change($invoice, $line, $request, $version);
                } catch (StripeError $refused) {
                    // Stripe would leave the lines before it as they were, which the fake cannot.
                    throw $position === 0 ? $refused : UnsupportedRequest::detail($request->method, $request->path, 'several lines when one of them is refused');
                }
            }
        };
    }

    /** @param  array<array-key, mixed>  $line */
    private function add(Invoice $invoice, array $line, RecordedRequest $request, ApiVersion $version): void
    {
        if (is_string($line['invoice_item'] ?? null)) {
            $item = $this->billing->item($line['invoice_item'], $request->account());
            if ($item === null || $item->invoice !== null || $item->customer !== $invoice->customer->id) {
                throw StripeError::rule("{$line['invoice_item']} is no pending invoice item of this customer.", 'lines[0][invoice_item]');
            }
            $invoice->automaticTax?->ensureFits([$item], []);
            $invoice->add($item);
            $invoice->locate();

            return;
        }
        $hasPrice = isset($line['price']) || isset($line['pricing']) || isset($line['price_data']);
        $this->items->create($request->through('POST', '/v1/invoiceitems', ['customer' => $invoice->customer->id, 'invoice' => $invoice->id, ...($hasPrice ? [] : ['currency' => $invoice->currency]), ...$line]), $version);
    }

    /** @param  array<array-key, mixed>  $line */
    private function update(Invoice $invoice, array $line, RecordedRequest $request, ApiVersion $version): void
    {
        $item = $this->itemOf($invoice, $line['id'] ?? null, $request);
        $this->items->update($request->through('POST', "/v1/invoiceitems/{$item->id}", array_diff_key($line, ['id' => 1])), $item->id, $version);
    }

    /** @param  array<array-key, mixed>  $line */
    private function remove(Invoice $invoice, array $line, RecordedRequest $request, ApiVersion $version): void
    {
        $item = $this->itemOf($invoice, $line['id'] ?? null, $request);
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
        $this->update($invoice, ['id' => $line, ...$request->params], $request, $version);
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

    private function itemOf(Invoice $invoice, mixed $line, RecordedRequest $request): InvoiceItem
    {
        foreach ($invoice->lines() as $one) {
            if ($one->id === $line) {
                return $one->item instanceof InvoiceItem ? $one->item : throw UnsupportedRequest::detail($request->method, $request->path, 'a line that comes from a subscription');
            }
        }

        throw StripeError::noSuch(400, 'line item', is_string($line) ? $line : '', 'lines[0][id]');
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
