<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The charges that payments make. DirectCharges says what comes of one without a payment.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/charges
 */
final readonly class Charges implements Endpoints
{
    private const UPDATE = 'POST /v1/charges/{id}';

    private const ADDRESS = ['city' => null, 'country' => null, 'line1' => null, 'line2' => null, 'postal_code' => null, 'state' => null];

    public function __construct(private Library $library, private Events $events, private DefaultLists $lists, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET /v1/charges/{id}' => $this->retrieve(...),
            self::UPDATE => $this->update(...),
            'POST /v1/charges/{id}/capture' => $this->capture(...),
        ];
    }

    /** @link https://docs.stripe.com/api/charges/retrieve */
    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET /v1/charges/{id}');

        $charge = $this->library->find('charge', $id, $request->account());

        return new Response(200, ($charge instanceof ReceivedPayment ? $charge : $this->find($id, $request))->toArray($version));
    }

    /** @link https://docs.stripe.com/api/charges/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, self::UPDATE);
        $charge = $this->find($id, $request);
        foreach (array_keys($given) as $name) {
            if ($name === 'transfer_group') {
                throw StripeError::refusedValue("A payment made this charge. Change the transfer_group of {$charge->payment->id} instead.");
            }
            if (! in_array($name, ['customer', 'description', 'fraud_details', 'metadata', 'receipt_email', 'shipping'], true)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }
        $text = fn (string $name, ?string $current): ?string => array_key_exists($name, $given) ? (is_string($given[$name]) ? $given[$name] : null) : $current;
        if (is_string($given['customer'] ?? null)) { // Checked in Stripe test mode on 2026-12-31.
            if ($charge->customer !== null) {
                throw StripeError::refusedValue('This charge has a customer already.', 'customer');
            }
            $charge->customer = $this->vault->customerFrom(Parameters::ofPage($request), $request->account());
        }
        $charge->description = $text('description', $charge->description);
        $charge->receiptEmail = $text('receipt_email', $charge->receiptEmail);
        if (is_array($given['fraud_details'] ?? null)) {
            $charge->fraudDetails = $given['fraud_details'];
            $this->lists->learn($charge, is_string($given['fraud_details']['user_report'] ?? null) ? $given['fraud_details']['user_report'] : null);
        }
        if (array_key_exists('metadata', $given)) {
            $charge->metadata = Metadata::merge($charge->metadata, is_array($given['metadata']) ? $given['metadata'] : '');
        }
        if (is_array($given['shipping'] ?? null)) {
            $address = is_array($given['shipping']['address'] ?? null) ? $given['shipping']['address'] : [];
            $charge->shipping = ['address' => $address + self::ADDRESS] + $given['shipping'] + ['carrier' => null, 'name' => null, 'phone' => null, 'tracking_number' => null];
        }
        $this->events->charge($charge->payment, $charge);

        return new Response(200, $charge->toArray($version));
    }

    /** Only the payment can take the money. Checked in Stripe test mode on 2026-12-28. */
    private function capture(RecordedRequest $request, ApiVersion $version, string $id): never
    {
        Input::read($request, $version, 'POST /v1/charges/{id}/capture');
        $charge = $this->find($id, $request);

        throw match (true) {
            $charge->isCaptured() => StripeError::chargeAlreadyCaptured($id),
            $charge->toArray($version)['refunded'] === true => StripeError::refundRefused('charge_already_refunded'), // Older API versions call it that when the payment was canceled.
            default => StripeError::refusedValue("A payment made this charge. Capture {$charge->payment->id} instead."),
        };
    }

    private function find(string $id, RecordedRequest $request): Charge
    {
        $charge = $this->library->find('charge', $id, $request->account());
        if ($charge instanceof ReceivedPayment) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a payment that a transfer made');
        }
        if (! $charge instanceof Charge) {
            throw StripeError::noSuch(404, 'charge', $id, 'id');
        }

        return $charge->isKnown() ? $charge : throw UnsupportedRequest::detail($request->method, $request->path, 'a charge by card whose money is on its way');
    }
}
