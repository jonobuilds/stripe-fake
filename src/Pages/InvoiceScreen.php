<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Browser;
use JonoBuilds\StripeFake\CardDecline;
use JonoBuilds\StripeFake\Customer;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Invoice;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Outcome;
use JonoBuilds\StripeFake\PaymentIntent;
use JonoBuilds\StripeFake\PaymentIntents;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\TestCards;
use JonoBuilds\StripeFake\Tree;

/**
 * The page of an invoice, where the customer can also pay it, and the files of invoices and credit notes.
 *
 * @internal
 *
 * @link https://docs.stripe.com/invoicing/hosted-invoice-page
 */
final readonly class InvoiceScreen
{
    public function __construct(private Library $library, private PaymentIntents $payments) {}

    /** @param  array<array-key, mixed>  $form */
    public function answer(Invoice $invoice, string $method, array $form): Answer
    {
        Words::speak(self::localeOf($invoice->customer));
        if ($invoice->isDraft() || $invoice->isDeleted) {
            return Html::say('This invoice has no page yet', 'It is a draft. Finalize it first.', status: 404);
        }
        if ($method !== 'POST') {
            return $this->show($invoice, []);
        }
        try {
            return $this->act($invoice, $form);
        } catch (Refused|StripeFakeException|StripeError $problem) {
            return $this->show($invoice, $form, $problem->getMessage());
        }
    }

    /** @param  array<array-key, mixed>  $form */
    private function act(Invoice $invoice, array $form): Answer
    {
        $payment = $this->payable($invoice) ?? throw new Refused('There is nothing to pay any more.');
        $browser = new Browser($this->payments, $payment->id);
        $do = Html::text($form, 'do');
        if ($do === 'approve') {
            $browser->completesAuthentication();

            return Html::go("/i/{$invoice->id}");
        }
        if ($do === 'refuse') {
            $browser->failsAuthentication();

            return $this->show($invoice, [], 'We could not authenticate your card. Try again, or use another one.');
        }
        if ($payment->status === 'requires_action') { // Of an attempt before this one.
            return $this->approve($invoice, $payment);
        }
        $card = CardForm::read($form);
        $planned = TestCards::onPage($card, takesMoney: true);
        if ($planned->outcome === Outcome::Declines) {
            $code = $planned->code ?? 'generic_decline';
            $browser->declines($code);

            return $this->show($invoice, $form, CardDecline::error($code)['message']);
        }
        if ($planned->outcome === Outcome::RequiresAction) {
            $browser->leaves($card);

            return $this->approve($invoice, $payment);
        }
        $browser->pays($card);

        return Html::go("/i/{$invoice->id}");
    }

    private function approve(Invoice $invoice, PaymentIntent $payment): Answer
    {
        return CardForm::approve('card', Words::in('To pay: {amount}', ['amount' => Html::money($payment->amount, $invoice->currency)]));
    }

    /** The payment that the customer can still make on the page. */
    private function payable(Invoice $invoice): ?PaymentIntent
    {
        return in_array($invoice->status, ['open', 'uncollectible'], true) && ! $invoice->isAwaited && $invoice->amountDue() > 0 && ! in_array($invoice->payment?->status, ['succeeded', 'canceled', 'processing'], true)
            ? $invoice->payment
            : null;
    }

    /** @param  array<array-key, mixed>  $form */
    private function show(Invoice $invoice, array $form, ?string $problem = null): Answer
    {
        $shown = $this->shown($invoice);
        $number = Html::text($shown, 'number');
        $written = '<h1>'.Html::e(Words::in('Invoice {number}', ['number' => $number])).'</h1><p class="big">'.Html::e(Html::money($invoice->amountDue(), $invoice->currency)).'</p><p>'.Html::e($this->state($invoice)).'</p><dl>';
        foreach ($this->facts($shown) as $name => $value) {
            $written .= Html::row($name, $value);
        }
        $written .= '</dl><h2>'.Html::e(Words::in('What it is for')).'</h2><ul class="rows">';
        foreach (Tree::map($shown, 'lines.data') as $line) {
            $written .= '<li class="row"><span>'.Html::e(Html::text($line, 'description')).'<br><span class="soft">'.Html::e(self::period($line)).'</span></span><span>'.Html::e(Html::money(Html::number($line, 'amount'), $invoice->currency)).'</span></li>';
        }
        $written .= '</ul><dl>';
        foreach ($this->sums($shown) as $name => $amount) {
            $written .= Html::row($name, Html::money($amount, $invoice->currency), $name === 'To pay' || $name === 'Total');
        }
        $written .= '</dl>';
        foreach (['description', 'footer'] as $name) {
            $written .= Html::text($shown, $name) === '' ? '' : '<p class="soft">'.nl2br(Html::e(Html::text($shown, $name))).'</p>';
        }
        $charge = $invoice->payment?->latestCharge;
        $written .= '<p><a href="/invoice/'.$invoice->id.'/pdf">'.Html::e(Words::in('Invoice as a PDF')).'</a>'.($invoice->status === 'paid' && $charge !== null ? ' &nbsp; <a href="/receipts/payment/'.$charge->id.'">'.Html::e(Words::in('Receipt')).'</a>' : '').'</p>';
        if ($this->payable($invoice) === null) {
            return Html::page(Words::in('Invoice {number}', ['number' => $number]), Html::problem($problem).$written, isNarrow: true);
        }
        $isWaiting = $invoice->payment?->status === 'requires_action';

        return Html::page(Words::in('Invoice {number}', ['number' => $number]), '<div class="two"><section>'.$written.'</section><section class="box"><h2>'.Html::e(Words::in('Pay this invoice')).'</h2>'.Html::problem($problem)
            ."<form method=\"post\" action=\"/i/{$invoice->id}\">".($isWaiting ? '<p>'.Html::in('The bank still waits for the customer to authenticate the card.').'</p>' : Html::card($form))
            .'<button class="main wide" name="do" value="pay">'.($isWaiting ? Html::in('Go to the bank') : Html::e(Words::in('Pay {amount}', ['amount' => Html::money($invoice->amountDue(), $invoice->currency)]))).'</button></form></section></div>');
    }

    private function state(Invoice $invoice): string
    {
        return match (true) {
            $invoice->status === 'paid' => Words::in('Paid'),
            $invoice->status === 'void' => Words::language() === 'en' ? 'Void, so nobody has to pay it' : Words::in('Void'),
            $invoice->isAwaited => Words::in('The money is on its way'),
            $invoice->dueDate !== null => Words::in('Due on {date}', ['date' => Html::date($invoice->dueDate)]),
            default => Words::in('Not paid yet'),
        };
    }

    /**
     * @param  array<array-key, mixed>  $shown
     * @return array<string, string>
     */
    private function facts(array $shown): array
    {
        $address = implode(', ', array_filter(array_map(fn (string $line): string => Html::text($shown, "customer_address.{$line}"), ['line1', 'line2', 'city', 'state', 'postal_code', 'country'])));

        return array_filter([
            'Date' => Html::date(Html::number($shown, 'status_transitions.finalized_at') ?: Html::number($shown, 'created')),
            'Due' => Html::number($shown, 'due_date') === 0 ? '' : Html::date(Html::number($shown, 'due_date')),
            'To' => implode(', ', array_filter([Html::text($shown, 'customer_name'), Html::text($shown, 'customer_email')])),
            'Address' => $address,
        ]);
    }

    /**
     * @param  array<array-key, mixed>  $shown
     * @return array<string, int>
     */
    private function sums(array $shown): array
    {
        $off = array_sum(array_map(fn (mixed $one): int => Html::number($one, 'amount'), Tree::map($shown, 'total_discount_amounts')));
        $tax = array_sum(array_map(fn (mixed $one): int => Html::number($one, 'amount'), Tree::map($shown, 'total_taxes')));
        $total = Html::number($shown, 'total');
        $due = Html::number($shown, 'amount_due');
        $credited = Html::number($shown, 'pre_payment_credit_notes_amount');

        return [
            'Subtotal' => Html::number($shown, 'subtotal'),
            ...($off === 0 ? [] : ['Discount' => -$off]),
            ...(Html::number($shown, 'shipping_cost.amount_subtotal') === 0 ? [] : ['Delivery' => Html::number($shown, 'shipping_cost.amount_subtotal')]),
            ...($tax === 0 ? [] : ['Tax' => $tax]),
            'Total' => $total,
            ...($credited === 0 ? [] : ['Credit notes' => -$credited]),
            ...($due === $total - $credited ? [] : ['Customer balance' => $due - $total + $credited]),
            'To pay' => Html::number($shown, 'amount_remaining'),
        ];
    }

    private static function period(mixed $line): string
    {
        [$start, $end] = [Html::number($line, 'period.start'), Html::number($line, 'period.end')];

        return $end > $start ? Words::in('{start} to {end}', ['start' => Html::date($start), 'end' => Html::date($end)]) : '';
    }

    public function file(Invoice $invoice): Answer
    {
        if ($invoice->isDraft() || $invoice->isDeleted) {
            Words::speak(self::localeOf($invoice->customer));

            return Html::say('This invoice has no file yet', 'It is a draft. Finalize it first.', status: 404);
        }
        // A file has no browser to ask, so without a language of the customer it is in English.
        Words::speak(self::localeOf($invoice->customer) ?? 'en');
        $shown = $this->shown($invoice);
        $number = Html::text($shown, 'number');
        $pdf = (new Pdf)->row(Words::in('Invoice {number}', ['number' => $number]), size: 20, isBold: true)->row(Words::in('Made by stripe-fake for a test. This is no real invoice.'), size: 9)->space();
        foreach (['Status' => $this->state($invoice)] + $this->facts($shown) as $name => $value) {
            $pdf->row(Words::in($name).": {$value}");
        }
        $pdf->space();
        foreach (Tree::map($shown, 'lines.data') as $line) {
            $period = self::period($line);
            $pdf->row(Html::text($line, 'description').($period === '' ? '' : " ({$period})"), Html::money(Html::number($line, 'amount'), $invoice->currency));
        }
        $pdf->space();
        foreach ($this->sums($shown) as $name => $amount) {
            $pdf->row(Words::in($name), Html::money($amount, $invoice->currency), isBold: $name === 'To pay' || $name === 'Total');
        }
        foreach (['description', 'footer'] as $name) {
            if (Html::text($shown, $name) !== '') {
                $pdf->space()->row(Html::text($shown, $name));
            }
        }

        return $pdf->answer("Invoice-{$number}");
    }

    public function creditNote(Record $note): Answer
    {
        Words::speak(self::localeOf($this->library->find('customer', $note->text('customer') ?? '', $note->account)) ?? 'en');
        $shown = $note->toArray(ApiVersion::newest());
        $currency = Html::text($shown, 'currency');
        $pdf = (new Pdf)->row(Words::in('Credit note {number}', ['number' => Html::text($shown, 'number')]), size: 20, isBold: true)->row(Words::in('Made by stripe-fake for a test. This is no real credit note.'), size: 9)->space()
            ->row(Words::in('Date').': '.Html::date($note->created))->row((Words::language() === 'en' ? 'For invoice: ' : '').Words::in(Words::language() === 'en' ? '{number}' : 'Invoice {number}', ['number' => $this->invoiceNumber($note) ?? '']))->row(Words::in('Status').': '.Words::in(ucfirst(Html::text($shown, 'status'))))->space();
        foreach (Tree::map($shown, 'lines.data') as $line) {
            $line = $line instanceof Record ? $line->toArray(ApiVersion::newest()) : $line;
            $pdf->row(Html::text($line, 'description'), Html::money(Html::number($line, 'amount'), $currency));
        }
        $pdf->space()->row(Words::in('Total'), Html::money(Html::number($shown, 'total'), $currency), isBold: true);

        return $pdf->answer('Credit-note-'.Html::text($shown, 'number'));
    }

    /** The first of the languages that the customer prefers. @link https://docs.stripe.com/invoicing/customize#customer-language */
    private static function localeOf(mixed $customer): ?string
    {
        return $customer instanceof Customer ? $customer->locales[0] ?? null : null;
    }

    private function invoiceNumber(Record $note): ?string
    {
        $invoice = $this->library->find('invoice', $note->text('invoice') ?? '', $note->account);

        return $invoice instanceof Invoice ? $invoice->number : null;
    }

    /** @link https://docs.stripe.com/receipts */
    public function receipt(PaymentIntent $payment, string $charge): Answer
    {
        Words::speak(self::localeOf($this->library->find('customer', $payment->customer ?? '', $payment->account)));
        $shown = null;
        foreach ($this->payments->charges($payment->account) as $one) {
            $shown = $one->id === $charge ? $one->toArray(ApiVersion::newest()) : $shown;
        }
        if ($shown === null || ! Tree::get($shown, 'paid')) {
            return Html::say('There is no receipt', 'This payment did not go through.', status: 404);
        }
        $currency = $payment->currency;
        $back = Html::number($shown, 'amount_refunded');
        $method = Html::text($shown, 'payment_method_details.type');
        $last4 = Html::text($shown, "payment_method_details.{$method}.last4");

        return Html::page('Receipt', '<div class="box"><h1>'.Html::e(Words::in('Receipt')).'</h1><p class="big">'.Html::e(Html::money(Html::number($shown, 'amount_captured'), $currency)).'</p><dl>'
            .Html::row('Paid on', Html::date(Html::number($shown, 'created')))
            .Html::row('Paid with', $last4 === '' ? CardForm::nameOf($method) : Words::in('{name} ending in {digits}', ['name' => CardForm::nameOf($method), 'digits' => $last4]))
            .(Html::text($shown, 'description') === '' ? '' : Html::row('For', Html::text($shown, 'description')))
            .($back === 0 ? '' : Html::row('Refunded', Html::money($back, $currency)))
            .Html::row('Payment', $payment->id).'</dl></div>', isNarrow: true);
    }

    /** @return array<array-key, mixed> */
    private function shown(Invoice $invoice): array
    {
        return $invoice->toArray(ApiVersion::newest());
    }
}
