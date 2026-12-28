<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The Invoice endpoints. Stripe makes the invoices of subscriptions itself.
 *
 * @internal
 */
final readonly class Invoices
{
    private const LIST = 'GET /v1/invoices';

    private const STATUSES = ['draft', 'open', 'paid', 'uncollectible', 'void'];

    public function __construct(private Vault $vault, private Billing $billing) {}

    /** @link https://docs.stripe.com/api/invoices/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::refuseAll($request);
        $invoice = $this->billing->invoice($id, $request->account()) ?? throw StripeError::noSuchInvoice($id);

        return new Response(200, $invoice->toArray($version));
    }

    /** @link https://docs.stripe.com/api/invoices/list */
    public function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::LIST, [...Page::PARAMETERS, 'customer', 'status', 'subscription']);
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

        return Page::of(
            $this->billing->invoices($request->account()),
            fn (Invoice $invoice): bool => ($customer === null || $invoice->subscription->customer === $customer)
                && ($subscription === null || $invoice->subscription->id === $subscription)
                && ($status === null || $invoice->status === $status),
            $params,
            $request->path,
            StripeError::noSuchInvoice(...),
            $version,
        );
    }
}
