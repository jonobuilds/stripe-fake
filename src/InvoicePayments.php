<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * How invoices are paid. Newer API versions have these in the place of the payment on the invoice.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/invoice-payment
 */
final readonly class InvoicePayments implements Endpoints
{
    public function __construct(private Library $library) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return ['GET /v1/invoice_payments/{id}' => $this->retrieve(...)];
    }

    /** @link https://docs.stripe.com/api/invoice-payment/retrieve */
    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET /v1/invoice_payments/{id}');
        $payment = $this->library->find('invoice_payment', $id, $request->account()) ?? throw StripeError::noSuch(404, 'invoice_payment', $id, 'invoice_payment');

        return new Response(200, Library::show($payment, $version));
    }
}
