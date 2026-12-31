<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Credit notes: they lower an invoice that is open, or give money back for one that is paid.
 *
 * Amounts, events and errors come from Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/invoicing/integration/programmatic-credit-notes
 */
final readonly class CreditNotes implements Endpoints
{
    private const PATH = '/v1/credit_notes';

    private const HANDLED = ['amount', 'credit_amount', 'effective_at', 'email_type', 'expand', 'invoice', 'lines', 'memo', 'metadata', 'out_of_band_amount', 'reason', 'refund', 'refund_amount', 'refunds', 'shipping_cost'];

    public function __construct(private Library $library, private Billing $billing, private TaxRates $taxRates, private Events $events, private Inside $inside) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH, 'credit_note', ['customer' => 'customer', 'invoice' => 'invoice']),
            'GET '.self::PATH.'/preview' => fn (RecordedRequest $request, ApiVersion $version): Response => new Response(200, $this->preview($request, $version, '/preview')->toArray($version)),
            'GET '.self::PATH.'/preview/lines' => fn (RecordedRequest $request, ApiVersion $version): Response => Basket::page($this->preview($request, $version, '/preview/lines'), $request, $version, 'GET '.self::PATH.'/preview/lines', 'lines'),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, $id),
            'POST '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $version, $id),
            'GET '.self::PATH.'/{id}/lines' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => Basket::page($this->find($id, $request), $request, $version, 'GET '.self::PATH.'/{id}/lines', 'lines'),
            'POST '.self::PATH.'/{id}/void' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->void($request, $version, $id),
        ];
    }

    /** @link https://docs.stripe.com/api/credit_notes/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read(self::withoutEmptyRate($request), $version, 'POST '.self::PATH);
        $invoice = $this->invoice($given, $request);
        Billing::ensureNotAwaited($invoice, 'invoice');
        $note = $this->draw($given, $invoice, $request, $version, 'cnli');
        $total = $note->number('total');
        $before = clone $invoice;
        if ($invoice->status === 'paid') {
            $this->giveBack($note, $invoice, $given, $version);
        }
        $this->library->add($note);
        $invoice->creditNotes++;
        $this->events->record('credit_note.created', $note);
        $this->billing->credit($invoice, $total, $before);

        return new Response(200, $note->toArray($version));
    }

    /** An empty shipping rate counts as none. Checked in Stripe test mode on 2026-12-30. */
    private static function withoutEmptyRate(RecordedRequest $request): RecordedRequest
    {
        $isEmpty = is_array($request->params['shipping_cost'] ?? null) && ($request->params['shipping_cost']['shipping_rate'] ?? null) === '';

        return $isEmpty ? $request->through($request->method, $request->path, array_diff_key($request->params, ['shipping_cost' => 1])) : $request;
    }

    private function preview(RecordedRequest $request, ApiVersion $version, string $path): Record
    {
        $given = Input::read(self::withoutEmptyRate($request), $version, 'GET '.self::PATH.$path);

        return $this->draw(array_diff_key($given, array_flip(Page::PARAMETERS)), $this->invoice($given, $request), $request, $version, $path === '/preview' ? 'cnli' : 'cnli_preview', isPreview: true);
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/credit_notes/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $note = $this->find($id, $request);
        $before = clone $note;
        $note->values = Input::merge($note->values, $given);
        $this->events->changed('credit_note.updated', $before, $note);

        return new Response(200, $note->toArray($version));
    }

    /** @link https://docs.stripe.com/api/credit_notes/void */
    private function void(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/void');
        $note = $this->find($id, $request);
        $invoice = $this->billing->invoice((string) $note->text('invoice'), $request->account());
        if ($note->text('status') === 'void') {
            throw StripeError::billingRule('This credit note is void already.');
        }
        if ($invoice?->status !== 'open') {
            throw StripeError::billingRule('Only a credit note of an open invoice can become void.');
        }
        Billing::ensureNotAwaited($invoice);
        $previous = clone $note;
        $note->values = ['status' => 'void', 'voided_at' => $invoice->now()] + $note->values;
        $this->events->changed('credit_note.voided', $previous, $note);
        $this->billing->credit($invoice, -$note->number('total'), clone $invoice);

        return new Response(200, $note->toArray($version));
    }

    /** @param  array<string, mixed>  $given */
    private function invoice(array $given, RecordedRequest $request): Invoice
    {
        $id = is_string($given['invoice'] ?? null) ? $given['invoice'] : '';

        return $this->billing->invoice($id, $request->account()) ?? throw StripeError::noSuch(400, 'invoice', $id, 'invoice');
    }

    /**
     * The credit note that a request describes. Nothing keeps it yet.
     *
     * @param  array<string, mixed>  $given
     */
    private function draw(array $given, Invoice $invoice, RecordedRequest $request, ApiVersion $version, string $prefix, bool $isPreview = false): Record
    {
        foreach (array_keys($given) as $name) {
            if (! in_array($name, self::HANDLED, true)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }
        if ($invoice->isDraft()) {
            throw StripeError::refusedValue('A draft takes no credit note. Change the invoice instead.', 'invoice');
        }
        if ($invoice->status === 'void') {
            throw StripeError::refusedValue('A void invoice takes no credit note.', 'invoice');
        }
        if (is_int($given['effective_at'] ?? null) && $given['effective_at'] < ($invoice->finalizedAt() ?? 0)) {
            throw StripeError::billingRule('A credit note cannot count from before its invoice was final.');
        }
        $amount = $given['amount'] ?? null;
        if (is_int($amount) && $amount < 1) {
            throw StripeError::notAnInteger('amount');
        }
        $shipping = $this->shipping($given, $invoice, $request);
        if ($amount === null && ! isset($given['lines']) && $shipping === null) {
            throw StripeError::missingParameter('amount or lines or shipping_cost');
        }
        $lines = $this->lines($given, $invoice, $request, $prefix);
        $whole = is_int($amount) ? $amount : 0;
        $sums = $lines === [] ? ['subtotal' => $whole, 'inside' => 0, 'tax' => 0, 'total' => $whole, 'off' => 0] : $this->sums($lines);
        if (is_int($amount) && $amount !== $sums['total']) {
            throw StripeError::billingRule("The lines come to {$sums['total']}, and not to {$amount}.");
        }
        $isPaid = $invoice->status === 'paid';
        $total = $sums['total'] + ($shipping['amount_total'] ?? 0);
        if ($total > ($isPaid ? $invoice->amountDue() - $invoice->creditedAfter : $invoice->amountDue())) {
            throw StripeError::billingRule('The credit note is for more than what is left of the invoice.');
        }
        if ($isPreview && $isPaid && array_intersect_key($given, ['credit_amount' => 1, 'out_of_band_amount' => 1, 'refund' => 1, 'refund_amount' => 1, 'refunds' => 1]) === []) {
            $given['out_of_band_amount'] = $total; // Only a preview need not say where it goes. Checked in Stripe test mode on 2026-12-30.
        }
        $this->ensureCovered($given, $total, $isPaid);
        $off = $this->discounts($lines);
        $taxes = $this->taxes($lines);
        $id = Id::make('cn');

        return new Record('credit_note', $id, $request->account(), [
            'amount' => $total,
            'amount_shipping' => $shipping['amount_subtotal'] ?? 0,
            'currency' => $invoice->currency,
            'customer' => $invoice->customer->id,
            'discount_amount' => $sums['off'],
            'discount_amounts' => $off,
            'effective_at' => $given['effective_at'] ?? $invoice->now(),
            'invoice' => $invoice->id,
            'lines' => ['object' => 'list', 'data' => $lines, 'has_more' => false, 'url' => self::PATH."/{$id}/lines"],
            'memo' => $given['memo'] ?? null,
            'metadata' => $given['metadata'] ?? [],
            'number' => $invoice->number.'-CN-'.str_pad((string) ($invoice->creditNotes + 1), 2, '0', STR_PAD_LEFT),
            'out_of_band_amount' => $given['out_of_band_amount'] ?? null,
            'pdf' => "https://pay.stripe.com/credit_notes/{$id}/pdf",
            'post_payment_amount' => $isPaid ? $total : 0,
            'pre_payment_amount' => $isPaid ? 0 : $total,
            'pretax_credit_amounts' => [...array_map(fn (array $one): array => $one + ['type' => 'discount'], $off), ...self::credits($lines)],
            'reason' => $given['reason'] ?? null,
            'shipping_cost' => $shipping,
            'status' => 'issued',
            'subtotal' => $sums['subtotal'],
            'subtotal_excluding_tax' => $sums['subtotal'] - $sums['inside'],
            'tax_amounts' => InvoiceLine::taxAmounts($taxes),
            'total' => $total,
            'total_excluding_tax' => $total - $sums['tax'],
            'total_taxes' => InvoiceLine::taxes($taxes),
            'type' => $isPaid ? 'post_payment' : 'pre_payment',
        ], $invoice->now());
    }

    /**
     * What sending the goods cost, which a credit note gives back as a whole and once. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  array<string, mixed>  $given
     * @return array{amount_subtotal: int, amount_tax: int, amount_total: int, shipping_rate: string}|null
     *
     * @link https://docs.stripe.com/api/credit_notes/create#create_credit_note-shipping_cost
     */
    private function shipping(array $given, Invoice $invoice, RecordedRequest $request): ?array
    {
        $id = is_array($given['shipping_cost'] ?? null) ? $given['shipping_cost']['shipping_rate'] ?? null : null;
        if (! is_string($id) || $id === '') {
            return null;
        }
        $param = 'shipping_cost[shipping_rate]';
        $this->library->record('shipping_rate', $id, $request->account()) ?? throw StripeError::noSuch(400, 'shipping rate', $id, $param);
        if ($invoice->shippingRate?->id !== $id || $invoice->shippingCost === null) {
            throw StripeError::refusedValue("The invoice has no shipping by {$id}.", $param);
        }
        if ($invoice->automaticTax !== null) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the shipping_cost parameter for an invoice with automatic tax');
        }
        foreach ($this->library->records('credit_note', $request->account()) as $note) {
            if ($note->text('invoice') === $invoice->id && $note->text('status') !== 'void' && $note->map('shipping_cost') !== []) {
                throw StripeError::refusedValue('Another credit note gives the shipping back already.', $param);
            }
        }

        $part = fn (string $name): int => is_int($invoice->shippingCost[$name] ?? null) ? $invoice->shippingCost[$name] : 0;

        return ['amount_subtotal' => $part('amount_subtotal'), 'amount_tax' => $part('amount_tax'), 'amount_total' => $part('amount_total'), 'shipping_rate' => $id];
    }

    /**
     * What was paid goes back somewhere: to the card, to the balance of the customer, or outside Stripe.
     *
     * @param  array<string, mixed>  $given
     */
    private function ensureCovered(array $given, int $total, bool $isPaid): void
    {
        $parts = array_sum(array_filter([$given['credit_amount'] ?? 0, $given['refund_amount'] ?? 0, $given['out_of_band_amount'] ?? 0], is_int(...)));
        $refunds = is_array($given['refunds'] ?? null) ? $given['refunds'] : [];
        if (! $isPaid && ($parts > 0 || $refunds !== [] || isset($given['refund']))) {
            throw StripeError::billingRule('This invoice is not paid, so there is nothing to give back.');
        }
        if ($isPaid && $refunds === [] && ! isset($given['refund']) && $parts !== $total) {
            throw StripeError::billingRule("The invoice is paid. Say where all of the {$total} goes, with refund_amount, credit_amount or out_of_band_amount.");
        }
    }

    /**
     * @param  array<string, mixed>  $given
     *
     * @link https://docs.stripe.com/api/credit_notes/create#create_credit_note-refund_amount
     */
    private function giveBack(Record $note, Invoice $invoice, array $given, ApiVersion $version): void
    {
        $refunds = [];
        $list = is_array($given['refunds'] ?? null) ? $given['refunds'] : [];
        foreach ($list as $place => $one) {
            $id = is_array($one) && is_string($one['refund'] ?? null) ? $one['refund'] : '';
            $refunds[] = $this->earlier($id, "refunds[{$place}][refund]", $invoice, is_array($one) && is_int($one['amount_refunded'] ?? null) ? $one['amount_refunded'] : null);
        }
        if (is_string($given['refund'] ?? null)) {
            $refunds[] = $this->earlier($given['refund'], 'refunds[0][refund]', $invoice, null);
        }
        $covered = array_sum(array_column($refunds, 'amount_refunded'))
            + array_sum(array_filter([$given['credit_amount'] ?? 0, $given['refund_amount'] ?? 0, $given['out_of_band_amount'] ?? 0], is_int(...)));
        if ($covered !== $note->number('total')) {
            throw StripeError::billingRule("Refunds and credit come to {$covered}, and the credit note to {$note->number('total')}.");
        }
        $amount = $given['refund_amount'] ?? 0;
        if (is_int($amount) && $amount > 0) {
            if ($invoice->payment === null || $invoice->isPaidElsewhere) {
                throw StripeError::billingRule('This invoice has no payment that could be refunded.');
            }
            $id = $this->inside->make('POST /v1/refunds', ['payment_intent' => $invoice->payment->id, 'amount' => (string) $amount], $invoice->account, $version);
            $refunds[] = ['amount_refunded' => $amount, 'refund' => $id, 'type' => 'refund'];
        }
        $note->values['refunds'] = $refunds;
        $note->values['refund'] = $refunds[0]['refund'] ?? null;
        $credit = $given['credit_amount'] ?? 0;
        if (is_int($credit) && $credit > 0) {
            $note->values['customer_balance_transaction'] = $this->billing->creditCustomer($invoice, $credit, $note->id)->id;
        }
    }

    /**
     * A refund that was made before counts once.
     *
     * @return array{amount_refunded: int, refund: string, type: string}
     */
    private function earlier(string $id, string $param, Invoice $invoice, ?int $amount): array
    {
        $refund = $this->library->find('refund', $id, $invoice->account);
        if (! $refund instanceof Refund) {
            throw StripeError::noSuch(400, 'refund', $id, $param);
        }
        foreach ($this->library->records('credit_note', $invoice->account) as $note) {
            if ($note->text('refund') === $id || in_array($id, array_column($note->map('refunds'), 'refund'), true)) {
                throw StripeError::refusedValue("The refund {$id} belongs to another credit note.", $param);
            }
        }

        return ['amount_refunded' => $amount ?? $refund->amount, 'refund' => $id, 'type' => 'refund'];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return list<Record>
     */
    private function lines(array $given, Invoice $invoice, RecordedRequest $request, string $prefix): array
    {
        $ofInvoice = array_column($invoice->lines(), null, 'id');
        $sums = $invoice->sums();
        $lines = [];
        foreach (is_array($given['lines'] ?? null) ? array_values($given['lines']) : [] as $place => $line) {
            $line = is_array($line) ? $line : [];
            $param = "lines[{$place}]";
            if (isset($line['tax_amounts'])) {
                throw UnsupportedRequest::detail($request->method, $request->path, "{$param}[tax_amounts]");
            }
            if ($invoice->automaticTax !== null && isset($line['tax_rates'])) {
                throw UnsupportedRequest::detail($request->method, $request->path, "{$param}[tax_rates] for an invoice with automatic tax");
            }
            if ($invoice->automaticTax !== null && ($line['type'] ?? '') !== 'invoice_line_item') { // Checked in Stripe test mode on 2026-12-29.
                throw StripeError::refusedValue('An invoice with automatic tax takes no custom lines on its credit notes. Credit its own lines.');
            }
            $own = null;
            $quantity = is_int($line['quantity'] ?? null) ? $line['quantity'] : null;
            $rates = is_array($line['tax_rates'] ?? null) ? $this->taxRates->named($line['tax_rates'], $request->account(), "{$param}[tax_rates]") : null;
            if (($line['type'] ?? '') === 'invoice_line_item') {
                $id = is_string($line['invoice_line_item'] ?? null) ? $line['invoice_line_item'] : '';
                $own = $ofInvoice[$id] ?? throw StripeError::billingRule("The invoice has no line '{$id}'.");
                if ($quantity !== null && $own->quantity() === 0) {
                    throw StripeError::billingRule("{$param} has no quantity on the invoice. Credit an amount.");
                }
                $of = max(1, $own->quantity());
                $amount = is_int($line['amount'] ?? null) ? $line['amount'] : ($quantity === null ? null : Rounding::nearest($own->amount() * $quantity / $of));
                $unit = match (true) {
                    $quantity === null => null,
                    $own->item->price->transform !== null => $own->unitAmount(), // Of a package. Checked in Stripe test mode on 2026-12-28.
                    default => Rounding::nearest($own->amount() / $of),
                };
                $rates ??= array_column($sums->taxes[$id], 'rate');
            } else {
                $unit = $line['unit_amount'] ?? $line['unit_amount_decimal'] ?? throw StripeError::refusedValue("{$param} needs a unit_amount.", "{$param}[unit_amount]");
                $quantity ??= throw StripeError::refusedValue("{$param} needs a quantity.", "{$param}[quantity]");
                $amount = is_numeric($unit) ? Rounding::nearest($unit * $quantity) : null;
            }
            if ($amount === null || $amount < 0) {
                throw StripeError::refusedValue("{$param} needs an amount or a quantity.", "{$param}[amount]");
            }
            $most = $own?->amount() ?? $amount;
            if ($amount > $most) {
                throw StripeError::billingRule("{$param} is for more than the line of the invoice.");
            }
            $off = [];
            foreach ($own === null ? [] : $sums->discounts[$own->id] as $one) {
                $off[] = ['amount' => Rounding::nearest($one['amount'] * $amount / max(1, $most)), 'discount' => $one['discount']->id];
            }
            // Billing credits stay used, so they lower the credit note. Checked in Stripe test mode on 2026-12-30.
            $credits = [];
            foreach ($own === null ? [] : Credits::show($sums->credits[$own->id] ?? []) as $one) {
                $credits[] = ['amount' => Rounding::nearest($one['amount'] * $amount / max(1, $most))] + $one;
            }
            $credited = array_sum(array_column($credits, 'amount'));
            $taxes = Sums::taxesOn($amount - array_sum(array_column($off, 'amount')) - $credited, $rates ?? [], $own === null || ($sums->taxes[$own->id][0]['reason'] ?? null) === null ? null : array_map(fn (array $tax): string => (string) $tax['reason'], $sums->taxes[$own->id]));
            $inside = array_sum(array_map(fn (array $tax): int => $tax['rate']->is('inclusive') ? $tax['amount'] : 0, $taxes));
            $lines[] = new Record('credit_note_line_item', Id::make($prefix), $request->account(), [
                'amount' => $amount,
                'amount_excluding_tax' => $amount - $inside,
                'description' => $line['description'] ?? ($own === null ? null : $own->description()),
                'discount_amount' => array_sum(array_column($off, 'amount')),
                'discount_amounts' => $off,
                ...($own === null ? [] : ['invoice_line_item' => $own->id]),
                'pretax_credit_amounts' => [...array_map(fn (array $one): array => $one + ['type' => 'discount'], $off), ...$credits],
                'quantity' => $quantity,
                'tax_amounts' => InvoiceLine::taxAmounts($taxes),
                'tax_rates' => $rates ?? [],
                'taxes' => InvoiceLine::taxes($taxes),
                'type' => $own === null ? 'custom_line_item' : 'invoice_line_item',
                'unit_amount' => is_numeric($unit) && (int) $unit == $unit ? (int) $unit : null,
                'unit_amount_decimal' => is_numeric($unit) ? (string) $unit : null,
                'unit_amount_excluding_tax' => $quantity === null || $quantity === 0 ? null : (string) Rounding::nearest(($amount - $inside) / $quantity),
                'fake_taxes' => $taxes,
                'fake_credited' => $credited,
            ]);
        }

        return $lines;
    }

    /**
     * @param  list<Record>  $lines
     * @return array{subtotal: int, inside: int, tax: int, total: int, off: int}
     */
    private function sums(array $lines): array
    {
        $sums = ['subtotal' => 0, 'inside' => 0, 'tax' => 0, 'total' => 0, 'off' => 0];
        foreach ($lines as $line) {
            $tax = array_sum(array_column($line->map('fake_taxes'), 'amount'));
            $inside = $line->number('amount') - $line->number('amount_excluding_tax');
            $sums['subtotal'] += $line->number('amount') - $line->number('fake_credited');
            $sums['inside'] += $inside;
            $sums['tax'] += $tax;
            $sums['off'] += $line->number('discount_amount');
            $sums['total'] += $line->number('amount') - $line->number('fake_credited') - $line->number('discount_amount') + $tax - $inside;
        }

        return $sums;
    }

    /**
     * @param  list<Record>  $lines
     * @return list<mixed>
     */
    private static function credits(array $lines): array
    {
        return array_values(array_filter(array_merge(...array_map(fn (Record $line): array => array_values($line->map('pretax_credit_amounts')), $lines)), fn (mixed $one): bool => is_array($one) && $one['type'] !== 'discount'));
    }

    /**
     * @param  list<Record>  $lines
     * @return list<array{amount: int, discount: string}>
     */
    private function discounts(array $lines): array
    {
        $sums = [];
        foreach ($lines as $line) {
            foreach ($line->map('discount_amounts') as $one) {
                if (is_array($one) && is_string($one['discount'] ?? null) && is_int($one['amount'] ?? null)) {
                    $sums[$one['discount']] = ['amount' => ($sums[$one['discount']]['amount'] ?? 0) + $one['amount'], 'discount' => $one['discount']];
                }
            }
        }

        return array_values($sums);
    }

    /**
     * @param  list<Record>  $lines
     * @return list<array{rate: Record, amount: int, taxable: int, reason: string|null}>
     */
    private function taxes(array $lines): array
    {
        $sums = [];
        foreach ($lines as $line) {
            foreach ($line->map('fake_taxes') as $tax) {
                if (is_array($tax) && ($tax['rate'] ?? null) instanceof Record && is_int($tax['amount'] ?? null) && is_int($tax['taxable'] ?? null)) {
                    $id = $tax['rate']->id;
                    $sums[$id] = ['rate' => $tax['rate'], 'amount' => ($sums[$id]['amount'] ?? 0) + $tax['amount'], 'taxable' => ($sums[$id]['taxable'] ?? 0) + $tax['taxable'], 'reason' => is_string($tax['reason'] ?? null) ? $tax['reason'] : null];
                }
            }
        }

        return array_values($sums);
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('credit_note', $id, $request->account()) ?? throw StripeError::noSuch(404, 'credit note', $id, 'id');
    }
}
