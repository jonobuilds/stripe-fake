<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The Invoice endpoints. Stripe makes the invoices of subscriptions itself.
 *
 * What each step does, its errors and its events come from Stripe test mode, checked on 2026-12-28. Most errors have no code.
 *
 * @internal
 *
 * @link https://docs.stripe.com/invoicing/integration/workflow-transitions
 */
final readonly class Invoices implements Deadlines, Endpoints
{
    private const CREATE = 'POST /v1/invoices';

    private const UPDATE = 'POST /v1/invoices/{invoice}';

    private const FINALIZE = 'POST /v1/invoices/{invoice}/finalize';

    private const PAY = 'POST /v1/invoices/{invoice}/pay';

    private const LIST = 'GET /v1/invoices';

    private const LINES = 'GET /v1/invoices/{invoice}/lines';

    private const STATUSES = ['draft', 'open', 'paid', 'uncollectible', 'void'];

    private const COLLECTION_METHODS = ['charge_automatically', 'send_invoice'];

    private const DAY = 24 * 60 * 60;

    public function __construct(
        private Vault $vault,
        private Billing $billing,
        private PaymentIntents $payments,
        private PlanReader $reader,
        private Events $events,
        private Discounts $discounts,
        private TaxRates $taxRates,
        private Accounts $accounts,
        private InvoiceDetails $details,
        private PaymentRecords $records,
    ) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/invoices' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->list($request, $version),
            'GET /v1/invoices/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/invoices' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'POST /v1/invoices/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'DELETE /v1/invoices/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->delete($request, $id, $version),
            'GET /v1/invoices/{id}/lines' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->lines($request, $id, $version),
            'POST /v1/invoices/{id}/finalize' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->finalize($request, $id, $version),
            'POST /v1/invoices/{id}/mark_uncollectible' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->markUncollectible($request, $id, $version),
            'POST /v1/invoices/{id}/pay' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->pay($request, $id, $version),
            'POST /v1/invoices/{id}/send' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->send($request, $id, $version),
            'POST /v1/invoices/{id}/void' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->void($request, $id, $version),
        ];
    }

    /** @link https://docs.stripe.com/api/invoices/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::CREATE, [
            'application_fee_amount', 'auto_advance', 'automatic_tax', 'collection_method', 'currency', 'customer', 'days_until_due', 'default_payment_method', 'default_source', 'default_tax_rates', 'description', 'discounts', 'due_date',
            'footer', 'metadata',
            'from_invoice', 'on_behalf_of', 'payment_settings', 'pending_invoice_items_behavior', 'statement_descriptor', 'subscription', 'transfer_data', ...InvoiceDetails::PARAMETERS,
        ]);
        if ($params->has('from_invoice')) {
            return $this->revise($params, $request, $version);
        }
        $id = $params->notEmpty('customer') ?? throw StripeError::missingInvoiceCustomer();
        $customer = $this->vault->customer($id, $request->account());
        if ($customer === null || $customer->isDeleted) {
            throw StripeError::noSuchCustomer($id, 400, 'customer');
        }
        $subscription = $this->subscription($params, $request, $customer);
        $isIncluding = $params->oneOf('pending_invoice_items_behavior', ['exclude', 'include']) === 'include';
        $known = $params->string('currency') ?? $subscription->currency ?? $customer->currency;
        $currency = $known ?? AccountSettings::current()->settlement->currency();
        $waiting = $isIncluding || $subscription !== null ? $this->billing->waitingOf($customer, $subscription, $currency) : [];
        $invoice = Invoice::manual($customer, $currency, [], $subscription, $this->billing->nextToRenew($customer));
        $this->change($invoice, $params, $request, isNew: true);

        // Everything was right, so the items now move to the invoice.
        $final = Invoice::manual($customer, $currency, PlanChanges::newestFirst($waiting), $subscription, $this->billing->nextToRenew($customer));
        $this->change($final, $params, $request, isNew: true);
        if ($known !== null) {
            $this->billing->useCurrency($customer, $currency);
        }
        $final->isCurrencyKnown = $known !== null;
        $this->discounts->replace([], $final->discounts, $final->created);
        $this->billing->addInvoice($final);
        $this->events->record('invoice.created', $final);
        $this->discounts->use($final);
        if ($subscription !== null) {
            $before = clone $subscription;
            $subscription->latestInvoice = $final;
            $this->events->changed('customer.subscription.updated', $before, $subscription);
        }

        return new Response(200, $final->toArray($version));
    }

    /**
     * A draft that takes the place of a final invoice once it is final too. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/api/invoices/create#create_invoice-from_invoice
     */
    private function revise(Parameters $params, RecordedRequest $request, ApiVersion $version): Response
    {
        foreach (array_diff(array_map(strval(...), array_keys($request->params)), ['expand', 'from_invoice']) as $name) {
            throw StripeError::refusedValue("A new invoice takes from_invoice or {$name}, not both.");
        }
        $given = $params->nested('from_invoice', ['action', 'invoice']);
        if ($given->required('action') !== 'revision') {
            throw StripeError::refusedValue('from_invoice[action] is revision.', 'from_invoice[action]');
        }
        $id = $given->required('invoice');
        $original = $this->billing->invoice($id, $request->account()) ?? throw StripeError::noSuchInvoice($id, 'from_invoice[invoice]');
        if (! in_array($original->status, ['open', 'uncollectible'], true)) {
            throw StripeError::billingRule("Only an invoice that is open or uncollectible can be revised. This one is {$original->status}.");
        }
        foreach ($this->billing->invoices($request->account()) as $other) {
            if ($other->revises === $original) {
                throw StripeError::billingRule("The invoice {$id} has a revision already: {$other->id}.");
            }
        }
        $lines = array_map(fn (InvoiceLine $line): InvoiceLine => InvoiceLine::ofItem($line->copied($original)), $original->lines());
        $invoice = Invoice::revisionOf($original, $lines, $version);
        $this->billing->addInvoice($invoice);
        foreach ($lines as $line) {
            if ($line->item instanceof InvoiceItem) {
                $this->billing->addItem($line->item);
            }
        }
        $this->events->record('invoice.created', $invoice);

        return new Response(200, $invoice->toArray($version));
    }

    /** The invoice before the revision becomes void, and all earlier ones name the newest. Checked in Stripe test mode on 2026-12-30. */
    private function replaceRevised(Invoice $revision): void
    {
        $original = $revision->revises;
        if ($original === null) {
            return;
        }
        if (! in_array($original->status, ['open', 'uncollectible'], true)) {
            throw StripeError::billingRule("The invoice {$original->id} is {$original->status}, so its revision cannot become final.");
        }
        $before = clone $original;
        $original->latestRevision = $revision->id;
        $this->billing->voidInvoice($original, $before);
    }

    private function tellEarlier(Invoice $revision): void
    {
        for ($earlier = $revision->revises?->revises; $earlier !== null; $earlier = $earlier->revises) {
            $before = clone $earlier;
            $earlier->latestRevision = $revision->id;
            $this->events->changed('invoice.updated', $before, $earlier);
        }
    }

    /** @link https://docs.stripe.com/api/invoices/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);

        $preview = $this->billing->preview($id, $request->account());

        return new Response(200, $preview?->body($request, $version) ?? $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoices/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, [
            'application_fee_amount', 'auto_advance', 'automatic_tax', 'collection_method', 'days_until_due', 'default_payment_method', 'default_source', 'default_tax_rates', 'description', 'discounts', 'due_date', 'footer', 'metadata',
            'on_behalf_of', 'payment_settings', 'statement_descriptor', 'transfer_data', ...InvoiceDetails::PARAMETERS,
        ]);
        $invoice = $this->real($id, $request);
        // Checked in Stripe test mode on 2026-12-28.
        $changeable = ['default_payment_method', 'default_source', 'metadata', 'statement_descriptor', 'auto_advance', 'expand', 'rendering', ...(in_array($invoice->status, ['paid', 'void'], true) ? [] : ['custom_fields', 'description', 'footer'])];
        foreach (array_diff(array_map(strval(...), array_keys($request->params)), $changeable) as $name) {
            if (! $invoice->isDraft()) {
                throw StripeError::billingRule("An invoice that is {$invoice->status} cannot change its {$name}.", $name === 'automatic_tax' ? 'automatic_tax[enabled]' : InvoiceDetails::NAMES_WHEN_FINAL[$name] ?? $name);
            }
        }
        if ($params->has('auto_advance') && in_array($invoice->status, ['paid', 'void', 'uncollectible'], true)) {
            throw StripeError::billingRule("An invoice that is {$invoice->status} is not collected any more.", 'auto_advance');
        }
        $this->change(clone $invoice, $params, $request);
        $before = clone $invoice;
        $this->change($invoice, $params, $request);
        $this->discounts->replace($before->discounts, $invoice->discounts, $invoice->now());
        $this->events->changed('invoice.updated', $before, $invoice);

        return new Response(200, $invoice->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoices/delete */
    public function delete(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $preview = $this->billing->preview($id, $request->account());
        if ($preview !== null) {
            $this->billing->removePreview($preview); // Checked in Stripe test mode on 2026-12-29.

            return new Response(200, ['id' => $id, 'object' => 'invoice', 'deleted' => true]);
        }
        $invoice = $this->find($id, $request);
        if (! $invoice->isDraft()) {
            throw StripeError::billingRule('This invoice is final, so it cannot be deleted. Void it instead.');
        }
        if ($invoice->reason !== 'manual' || $invoice->subscription !== null) { // Also one that you made for a subscription. Checked in Stripe test mode on 2026-12-31.
            throw StripeError::billingRule('This invoice was created by a subscription and cannot be deleted.');
        }
        $this->billing->removeInvoice($invoice);

        return new Response(200, $invoice->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoices/finalize */
    public function finalize(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::FINALIZE, ['auto_advance']);
        $invoice = $this->real($id, $request);
        if (! $invoice->isDraft()) {
            throw StripeError::billingRule('This invoice is not a draft, so it is final already.');
        }
        $this->makeFinal($invoice, $params);
        $response = new Response(200, $invoice->toArray($version));
        $this->payments->payFromCash($invoice); // A moment later. Checked in Stripe test mode on 2026-12-30.

        return $response;
    }

    /** @link https://docs.stripe.com/api/invoices/send */
    public function send(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $invoice = $this->real($id, $request, 'invoice');
        if ($invoice->collectionMethod !== 'send_invoice') {
            throw StripeError::billingRule('Only an invoice with collection_method=send_invoice can be sent.');
        }
        if ($invoice->status === 'void') {
            throw StripeError::billingRule('A void invoice cannot be sent.');
        }
        if ($invoice->isDraft()) {
            $this->makeFinal($invoice);
        }
        $this->events->record('invoice.sent', $invoice);
        $response = new Response(200, $invoice->toArray($version));
        $this->payments->payFromCash($invoice);

        return $response;
    }

    /** @link https://docs.stripe.com/api/invoices/void */
    public function void(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $invoice = $this->real($id, $request, null);
        if ($invoice->status === 'paid') {
            throw StripeError::billingRule('This invoice is paid, so it cannot become void.');
        }
        if ($invoice->paidApart() > 0) { // Checked in Stripe test mode on 2026-12-30.
            throw StripeError::billingRule('A part of this invoice is paid, so it cannot become void.');
        }
        if (! in_array($invoice->status, ['open', 'uncollectible'], true)) {
            throw StripeError::billingRule("Only an open invoice can become void. This one is {$invoice->status}.");
        }
        Billing::ensureNotAwaited($invoice);
        $this->billing->voidInvoice($invoice);

        return new Response(200, $invoice->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoices/mark_uncollectible */
    public function markUncollectible(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $invoice = $this->real($id, $request, null);
        if ($invoice->status !== 'open') {
            throw StripeError::billingRule("Only an open invoice can become uncollectible. This one is {$invoice->status}.");
        }
        Billing::ensureNotAwaited($invoice);
        $before = clone $invoice;
        $invoice->givenUpFor = 'user_forgiven'; // Checked in Stripe test mode on 2026-12-28.
        $this->billing->giveUp($invoice, $before);

        return new Response(200, $invoice->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoices/pay */
    public function pay(RecordedRequest $request, string $id, ApiVersion $version, ?Invoice $before = null): Response
    {
        $params = Parameters::read($request, $version, self::PAY, ['forgive', 'mandate', 'off_session', 'paid_out_of_band', 'payment_method', 'source']);
        $invoice = $this->real($id, $request);
        if ($invoice->status === 'paid' || $invoice->status === 'void') {
            throw StripeError::billingRule("This invoice is {$invoice->status}, so it cannot be paid.");
        }
        Billing::ensureNotAwaited($invoice);
        $params->boolean('forgive'); // It is for a payment method with less money than the invoice asks for, so it changes nothing here. Checked in Stripe test mode on 2026-12-31.
        $before ??= clone $invoice;
        $card = $this->card($invoice, $params);
        PaymentIntents::ensureCurrency($params->boolean('paid_out_of_band') ? null : $card, $invoice->currency);
        if ($params->boolean('paid_out_of_band')) {
            return $this->payElsewhere($invoice, $before, $version);
        }
        if ($invoice->isDraft()) {
            $this->fixAmounts($invoice);
            if ($invoice->amountDue() === 0) {
                $invoice->pay();
                $this->billing->applyBalance($invoice);
                $this->billing->settled($invoice, $before);

                return new Response(200, $invoice->toArray($version));
            }
            $this->payments->forInvoice($invoice, $card, isOffSession: true);
            $this->billing->applyBalance($invoice);
        }

        return $this->charge($invoice, $before, $card, $params, $version);
    }

    /** @link https://docs.stripe.com/api/invoices/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'collection_method', 'created', 'customer', 'due_date', 'status', 'subscription']);
        $customer = $params->notEmpty('customer');
        if ($customer !== null && $this->vault->customer($customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }
        $subscription = $params->notEmpty('subscription');
        if ($subscription !== null && $this->billing->subscription($subscription, $request->account()) === null) {
            throw StripeError::noSuchSubscription($subscription);
        }
        $status = $params->string('status');
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            throw StripeError::refusedValue('The status of an invoice is '.implode(', ', self::STATUSES).'.', 'status');
        }
        $method = $params->oneOf('collection_method', self::COLLECTION_METHODS);
        [$created, $due] = [Lists::range($params, 'created'), Lists::range($params, 'due_date')];

        return Page::of(
            $this->billing->invoices($request->account()),
            fn (Invoice $invoice): bool => ($customer === null || $invoice->customer->id === $customer)
                && ($customer !== null || $subscription !== null || $invoice->customer->clock === null) // Those of a test clock are only listed for their customer. Checked in Stripe test mode on 2026-12-30.
                && Lists::isWithin($created, $invoice->created)
                && ($due === null || ($invoice->dueDate !== null && Lists::isWithin($due, $invoice->dueDate)))
                && ($subscription === null || $invoice->subscription?->id === $subscription)
                && ($method === null || $invoice->collectionMethod === $method)
                && ($status === null || $invoice->status === $status),
            $params,
            $request->path,
            StripeError::noSuchInvoice(...),
            $version,
        );
    }

    /** @link https://docs.stripe.com/api/invoice-line-item/retrieve */
    public function lines(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LINES, Page::PARAMETERS);
        $preview = $this->billing->preview($id, $request->account());
        if ($preview !== null) {
            return KeptPreview::page($preview->lines($request, $version), $params, $request->path);
        }
        $invoice = $this->find($id, $request);
        $sums = $invoice->sums();

        return Page::inOrder(
            array_column($invoice->lines(), null, 'id'),
            fn (): bool => true,
            fn (InvoiceLine $line): array => $line->toArray($invoice, $version, $sums),
            $params,
            $request->path,
            fn (string $line, string $param): StripeError => StripeError::refusedValue("The invoice has no line '{$line}'.", $param),
        );
    }

    /** @link https://docs.stripe.com/invoicing/integration/workflow-transitions#finalized */
    private function makeFinal(Invoice $invoice, ?Parameters $params = null, ?Invoice $before = null): void
    {
        $before ??= clone $invoice;
        if ($params?->has('auto_advance') === true) {
            $this->collectByItself($invoice, $params->boolean('auto_advance'));
        }
        $this->replaceRevised($invoice);
        $this->fixAmounts($invoice);
        if ($invoice->amountDue() === 0) {
            $invoice->pay();
            $this->billing->applyBalance($invoice);
            $this->billing->settled($invoice, $before);
            $this->tellEarlier($invoice);

            return;
        }
        $card = $this->defaultCard($invoice);
        $isTaken = $card === null || PaymentTypes::isTaken($card->type(), $invoice->currency); // Checked in Stripe test mode on 2026-12-30.
        $this->payments->forInvoice($invoice, $isTaken ? $card : null, isOffSession: true);
        $this->billing->applyBalance($invoice);
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.finalized', $invoice);
        $this->tellEarlier($invoice);
    }

    private function fixAmounts(Invoice $invoice): void
    {
        $invoice->locate();
        if ($invoice->automaticTax?->isLocated() === false) {
            throw $this->failed($invoice, StripeError::unknownTaxLocation());
        }
        try {
            ChargeLimits::ensureInvoice($invoice->amountDue(), $invoice->currency, $invoice->reason !== 'manual' && $invoice->subscription?->isClassic() === false);
        } catch (StripeError $error) {
            throw isset($error->error['param']) ? $error : $this->failed($invoice, $error);
        }
        if ($invoice->reason !== 'manual') {
            $invoice->nextAttemptAt = $invoice->finalizesAt = null; // It does not wait for its hour.
        }
        $invoice->finalize();
        $this->discounts->use($invoice);
    }

    /**
     * The invoice stays a draft, and says why. That is so when nobody knows where the customer is, and for more than Stripe's own round
     * figure, but not for an error that names a param. Checked in Stripe test mode on 2026-12-29 and 2026-12-30.
     *
     * @link https://docs.stripe.com/tax/customer-locations#finalizing-invoices-with-finalization-failures
     */
    private function failed(Invoice $invoice, StripeError $error): StripeError
    {
        $before = clone $invoice;
        $invoice->finalizationError = array_intersect_key($error->error, ['code' => 1, 'message' => 1, 'type' => 1]);
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->events->record('invoice.finalization_failed', $invoice);

        return $error;
    }

    private function charge(Invoice $invoice, Invoice $before, ?PaymentMethod $card, Parameters $params, ApiVersion $version): Response
    {
        $payment = $invoice->payment;
        if ($card === null || $payment === null) {
            $invoice->fail();
            $this->announceFailure($invoice, $before);

            throw StripeError::noCardForInvoice();
        }
        $mandate = $params->string('mandate');
        if ($mandate !== null && $mandate !== $card->mandate) {
            throw StripeError::refusedValue("The mandate {$mandate} does not belong to this payment method.", 'mandate');
        }
        if ($card->type() === PaymentTypes::ACSS && $mandate === null && ! $card->paysBills) { // Checked in Stripe test mode on 2026-12-30.
            $invoice->isAttempted = $invoice->missedMandate = true;
            $this->announceFailure($invoice, $before);
            $this->billing->markDelinquent($invoice, true);

            throw StripeError::billingRule('An invoice is paid by acss_debit with the ID of the mandate that the customer agreed to.');
        }
        $isOffSession = ! $params->has('off_session') || $params->boolean('off_session');
        $isWaiting = $payment->status === 'requires_action' && $payment->paymentMethod === $card->id && ! $isOffSession;
        $isLost = false;
        if (! $isWaiting) {
            $payment->setupFutureUsage = $isOffSession ? null : $payment->setupFutureUsage;
            $card->isUsed = true;
            $payment->types = $card->source?->isBankAccount() === true ? $payment->types : $payment->types->adding($card->type());
            $this->payments->useForInvoice($payment, $card, $params->has('source') ? true : ($params->has('payment_method') ? false : null));
            $isLost = $this->payments->charge($payment, $isOffSession, null, $params, isByStripe: true);
            $this->events->payment($payment);
        }
        if ($payment->status === 'succeeded') {
            $invoice->pay();
            $this->billing->settled($invoice, $before);

            return new Response(200, $invoice->toArray($version), isLost: $isLost);
        }
        if ($payment->status === 'processing') {
            $this->announceFinal($invoice, $before);
            $invoice->await();
            $this->events->changed('invoice.updated', $before, $invoice);

            return new Response(200, $invoice->toArray($version));
        }
        if ($payment->status === 'requires_action') {
            $this->announceFinal($invoice, $before);
            $this->billing->waitForCustomer($invoice, $before);

            throw StripeError::invoiceNeedsAuthentication();
        }
        $invoice->fail();
        $this->announceFailure($invoice, $before);
        $this->billing->markDelinquent($invoice, true);
        $this->billing->attemptFailed($invoice);

        throw StripeError::invoiceDeclined($payment, $card, $version);
    }

    /** Paying a draft makes it final first. */
    private function announceFinal(Invoice $invoice, Invoice $before): void
    {
        if ($before->isDraft()) {
            $this->events->record('invoice.finalized', $invoice);
        }
    }

    private function announceFailure(Invoice $invoice, Invoice $before): void
    {
        $this->announceFinal($invoice, $before);
        if ($before->isAttempted || ! $invoice->isCollecting) {
            $this->events->record('invoice.payment_failed', $invoice);
            $this->events->changed('invoice.updated', $before, $invoice);

            return;
        }
        $invoice->nextAttemptAt = null;
        $this->events->changed('invoice.updated', $before, $invoice);
        $this->billing->planNextAttempt($invoice);
        $this->events->record('invoice.payment_failed', $invoice);
    }

    /** @link https://docs.stripe.com/api/invoices/pay#pay_invoice-paid_out_of_band */
    private function payElsewhere(Invoice $invoice, Invoice $before, ApiVersion $version): Response
    {
        if ($invoice->isDraft()) {
            $this->fixAmounts($invoice);
            $this->billing->applyBalance($invoice);
        }
        $invoice->isPaidElsewhere = true;
        $rest = $invoice->rest();
        $record = $this->records->outOfBand($invoice, $rest);
        $invoice->attach(InvoiceAttachment::of($record, $rest, $record->created)->paid($rest, $invoice->now()));
        $invoice->pay();
        $this->billing->settled($invoice, $before);

        return new Response(200, $invoice->toArray($version));
    }

    private function card(Invoice $invoice, Parameters $params): ?PaymentMethod
    {
        $id = $params->notEmpty('payment_method');
        $source = $params->notEmpty('source');
        if ($source !== null) { // Checked in Stripe test mode on 2026-12-30.
            if ($id !== null) {
                throw StripeError::billingRule('Send either source or payment_method, not both.', 'payment_method');
            }
            $method = $this->vault->source($source, $invoice->customer) ?? throw StripeError::noSuch(400, 'source', $source, 'source');

            return $method->isUnverified() ? throw StripeError::billingRule('This bank account is not verified, so it cannot pay.', 'source') : $method;
        }
        if ($id === null) {
            return $this->defaultCard($invoice);
        }
        $card = $this->vault->card($id);

        if ($card === null || $card->customer !== $invoice->customer->id) {
            throw StripeError::billingRule("The payment method {$id} is not attached to the customer of this invoice.", 'payment_method');
        }

        PaymentIntents::ensurePaysInvoices($card, $params);

        return $card;
    }

    private function defaultCard(Invoice $invoice): ?PaymentMethod
    {
        return $this->vault->card(Payer::ofInvoice($invoice)->id);
    }

    private function change(Invoice $invoice, Parameters $params, RecordedRequest $request, bool $isNew = false): void
    {
        $this->details->change($invoice, $params, $request->account(), $isNew);
        foreach (['description', 'footer', 'statement_descriptor'] as $name) {
            if ($params->has($name) && ! ($isNew && $params->isEmpty($name))) {
                $value = $params->isEmpty($name) ? null : $params->string($name);
                match ($name) {
                    'description' => $invoice->description = $value,
                    'footer' => $invoice->footer = $value,
                    'statement_descriptor' => $invoice->statementDescriptor = $value,
                };
            }
        }
        $invoice->terms = ConnectTerms::ofInvoice($params, $this->accounts, $request->account(), $invoice->terms);
        if ($params->has('on_behalf_of')) {
            $invoice->issuer = ConnectTerms::issuer($invoice->terms->onBehalfOf);
        }
        $invoice->metadata = Metadata::merge($invoice->metadata, $params->metadata());
        $invoice->collectionMethod = match ($params->oneOf('collection_method', self::COLLECTION_METHODS)) {
            'send_invoice' => 'send_invoice',
            'charge_automatically' => 'charge_automatically',
            default => $invoice->collectionMethod,
        };
        $days = $this->reader->count($params, 'days_until_due');
        $date = $this->reader->count($params, 'due_date');
        if ($isNew && $invoice->collectionMethod !== 'send_invoice' && ($days !== null || $date !== null)) { // Checked in Stripe test mode on 2027-01-01.
            throw StripeError::billingRule("You can only specify 'due_date' or 'days_until_due' if invoice collection method is 'send_invoice'.");
        }
        $invoice->dueDate = $invoice->collectionMethod !== 'send_invoice' ? $invoice->dueDate : $date ?? ($days === null ? $invoice->dueDate : $invoice->created + $days * self::DAY);
        if ($invoice->collectionMethod === 'send_invoice' && $invoice->dueDate === null && ($isNew || $params->has('collection_method'))) {
            throw StripeError::billingRule("If invoice collection method is 'send_invoice', you must specify 'due_date' or 'days_until_due'.");
        }
        if ($params->has('default_payment_method')) {
            $id = $params->isEmpty('default_payment_method') ? null : $params->string('default_payment_method');
            if ($id !== null && $this->vault->card($id)?->customer !== $invoice->customer->id) {
                throw $this->vault->card($id) === null ? StripeError::noSuchPaymentMethod($id, param: 'default_payment_method') : StripeError::defaultCardNotAttached($id);
            }
            $invoice->defaultPaymentMethod = $id;
        }
        if ($params->has('default_source')) {
            $source = $params->isEmpty('default_source') && ! str_ends_with($request->path, '/invoices') ? null : (string) $params->notEmpty('default_source');
            $method = $source === null ? null : $this->vault->source($source, $invoice->customer) ?? throw StripeError::noSuch(400, 'source', $source, 'default_source');
            $invoice->defaultSource = $method?->isUnverified() === true ? throw StripeError::sourceNotReady() : $source;
        }
        $settings = $params->nested('payment_settings', ['default_mandate', 'payment_method_options', 'payment_method_types']);
        if ($settings->has('default_mandate')) { // Of any customer. Checked in Stripe test mode on 2026-12-31.
            $mandate = $settings->isEmpty('default_mandate') ? null : $settings->string('default_mandate');
            $found = $mandate === null || $this->events->findMandate === null ? null : ($this->events->findMandate)($mandate);
            if ($mandate !== null && (! $found instanceof Record || $found->account !== $invoice->account)) {
                throw StripeError::refusedValue('There is no mandate with this ID.', $settings->name('default_mandate'));
            }
            $invoice->defaultMandate = $mandate;
        }
        if ($settings->isEmpty('payment_method_types')) {
            $invoice->paymentMethodTypes = null;
        } elseif ($settings->has('payment_method_types')) {
            $invoice->paymentMethodTypes = $settings->strings('payment_method_types');
            Subscriptions::ensureTypes($invoice->paymentMethodTypes, $invoice->isSent(), $settings, $params);
        }
        $invoice->bankTransfer = PaymentTypes::transferOfInvoice($settings, $invoice->bankTransfer);
        $invoice->billingOptions = BillingOptions::read($settings, $invoice->billingOptions, $invoice->currency, $invoice->isSent(), isSubscription: false);
        $invoice->cardOptions = PaymentTypes::cardOfInvoice($settings, $invoice->cardOptions, isSubscription: false);
        $invoice->taxRates = $this->taxRates->read($params, 'default_tax_rates', $request->account(), $invoice->taxRates);
        $invoice->automaticTax = $this->taxRates->automatic($params, $invoice->automaticTax);
        if ($params->has('on_behalf_of') || $params->has('automatic_tax')) {
            ConnectTerms::ensureOwesTax($invoice->issuer, $invoice->automaticTax);
        }
        $invoice->taxStoppedFor = $params->has('automatic_tax') ? null : $invoice->taxStoppedFor;
        $invoice->automaticTax?->ensureFits(array_column($invoice->lines(), 'item'), $invoice->taxRates);
        if ($invoice->isDraft()) {
            $invoice->locate();
        }
        if ($params->has('discounts')) {
            $invoice->discounts = $this->discounts->read($params, new Purchase($invoice->customer->id, $request->account(), $invoice->currency, null, $invoice->created, isOfInvoice: true), $invoice->discounts);
            foreach ($invoice->discounts as $discount) {
                $discount->invoice = $discount->hasBegun ? $discount->invoice : $invoice->id;
            }
        }
        if ($params->has('auto_advance')) {
            $this->collectByItself($invoice, $params->boolean('auto_advance'));
        }
        $this->details->finalizeLater($invoice, $params);
    }

    /** @link https://docs.stripe.com/invoicing/integration/automatic-advancement-collection */
    private function collectByItself(Invoice $invoice, bool $isCollecting): void
    {
        if (! $isCollecting) {
            $invoice->stopCollecting();
        } elseif (! $invoice->isCollecting) {
            $invoice->collectLater();
        }
    }

    private function subscription(Parameters $params, RecordedRequest $request, Customer $customer): ?Subscription
    {
        $id = $params->notEmpty('subscription');
        if ($id === null) {
            return null;
        }
        $subscription = $this->billing->subscription($id, $request->account());

        return $subscription?->customer === $customer->id ? $subscription : throw StripeError::noSuchSubscription($id, 'subscription');
    }

    /** An invoice that is not a preview. Stripe names another param at each endpoint. */
    private function real(string $id, RecordedRequest $request, ?string $param = 'id'): Invoice
    {
        return str_starts_with($id, 'upcoming_in_') ? throw StripeError::previewIsFixed($param) : $this->find($id, $request);
    }

    private function find(string $id, RecordedRequest $request): Invoice
    {
        return $this->billing->invoice($id, $request->account()) ?? throw StripeError::noSuchInvoice($id);
    }

    /** Invoices of their own that Stripe collects. Those of subscriptions are in TimePassing. */
    public function deadlines(): array
    {
        return $this->deadlinesOf(null);
    }

    /**
     * The same for a customer with a test clock, which shows the time of each step while it goes forward.
     *
     * @return list<array{int, Closure(): mixed}>
     */
    public function withClock(Customer $customer): array
    {
        $clock = $customer->clock;

        return $clock === null ? [] : array_map(fn (array $one): array => [$one[0], function () use ($clock, $one): void {
            $values = $clock->values;
            $clock->values = ['frozen_time' => max($one[0], $clock->number('frozen_time'))] + $values;
            try {
                $one[1]();
            } finally {
                $clock->values = $values;
            }
        }], $this->deadlinesOf($clock, $customer));
    }

    /** @return list<array{int, Closure(): mixed}> */
    private function deadlinesOf(?Record $clock, ?Customer $customer = null): array
    {
        $all = [];
        foreach ($this->billing->allInvoices() as $invoice) {
            $isWaiting = $invoice->isDraft() || ($invoice->status === 'open' && ! $invoice->isSent() && ! $invoice->isAwaited && $invoice->payment?->status !== 'requires_action');
            $time = $invoice->isDraft() ? $invoice->finalizesAt() : $invoice->nextAttemptAt;
            if ($invoice->subscription === null && $invoice->customer->clock === $clock && ($customer === null || $invoice->customer->id === $customer->id) && $invoice->isCollecting && $time !== null && $isWaiting) {
                $all[] = [$time, fn () => $this->advance($invoice)];
            }
        }

        return $all;
    }

    /**
     * The hour of a draft is over, or the next attempt is due. Follows the documentation.
     *
     * @link https://docs.stripe.com/invoicing/integration/automatic-advancement-collection
     */
    private function advance(Invoice $invoice): void
    {
        $isRetry = $invoice->isAttempted;
        $before = clone $invoice;
        $invoice->nextAttemptAt = $invoice->finalizesAt = null;
        try {
            if ($invoice->isDraft() && $invoice->isSent()) {
                $this->makeFinal($invoice, before: $before);
                $this->events->record('invoice.sent', $invoice);
            } else {
                $request = RecordedRequest::fromStripePhp('POST', "/v1/invoices/{$invoice->id}/pay", $invoice->account === null ? [] : ["Stripe-Account: {$invoice->account}"], [], 0);
                $this->pay($request, $invoice->id, $this->events->version(), $before);
            }
        } catch (StripeError) {
            // Its events say what went wrong.
            if ($isRetry && $invoice->status === 'open' && $invoice->payment?->status !== 'requires_action') {
                $invoice->attemptCount++;
                if ($invoice->attemptCount <= $this->billing->retries->count()) {
                    $this->billing->planNextAttempt($invoice);
                }
            }
        }
    }
}
