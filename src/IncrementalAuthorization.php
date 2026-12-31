<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Holds more money on a card than at first.
 *
 * Only what is refused before Stripe asks the bank was checked in Stripe test mode, on 2026-12-28, because the account that was used
 * may not raise an authorisation. The rest follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/incremental-authorization
 */
final readonly class IncrementalAuthorization implements Endpoints
{
    private const PATH = 'POST /v1/payment_intents/{id}/increment_authorization';

    /** "You have a maximum of 10 incremental authorization attempts per PaymentIntent." */
    private const ATTEMPTS = 10;

    /** "a maximum cap of either 500 USD (or local equivalent) over, or 500% over the previously authorized amount (whichever is higher)" */
    private const CAP = 50000;

    private const LONGEST_DESCRIPTOR = 22;

    public function __construct(private PaymentIntents $payments, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [self::PATH => $this->raise(...)];
    }

    /** @link https://docs.stripe.com/api/payment_intents/increment_authorization */
    private function raise(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, self::PATH);
        foreach (array_keys($given) as $name) {
            if (! in_array($name, ['amount', 'amount_details', 'application_fee_amount', 'description', 'hooks', 'metadata', 'payment_details', 'statement_descriptor', 'transfer_data'], true)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }
        $amount = is_int($given['amount'] ?? null) && $given['amount'] > 0 ? $given['amount'] : throw StripeError::notAnInteger('amount');
        $payment = $this->payments->named($id, $request->account()) ?? throw StripeError::noSuchPaymentIntent($id);
        $descriptor = $this->statementDescriptor($given['statement_descriptor'] ?? null, $request);
        $refused = fn (string $message): StripeError => StripeError::refusedValue($message)->about($payment, $version);

        if ($payment->status !== 'requires_capture') {
            throw $refused("This authorisation cannot be raised because the status of the payment is {$payment->status}.");
        }
        if ($payment->latestCharge?->mayIncrease !== true) {
            throw $refused('This authorisation cannot be raised, because the payment was not confirmed with payment_method_options[card][request_incremental_authorization]=if_available, or for a card on a reader with payment_method_options[card_present][request_incremental_authorization_support]=true.');
        }
        if ($payment->amountReceived > 0) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an increase after a part was captured');
        }
        if ($amount <= $payment->amount) {
            throw $refused("The new amount has to be more than the {$payment->amount} that is held already.");
        }
        if ($payment->increases >= self::ATTEMPTS) {
            throw $refused('An authorisation can be raised '.self::ATTEMPTS.' times at most.');
        }
        if ($amount > 6 * $payment->amount) {
            if ($payment->currency !== 'usd') {
                throw UnsupportedRequest::detail($request->method, $request->path, "an increase of more than 500% in {$payment->currency}, because its limit is worth 500 USD,");
            }
            if ($amount > $payment->amount + self::CAP) {
                throw $refused('The increase is more than 500 USD and more than 500%.');
            }
        }
        ChargeLimits::ensure($amount, $payment->currency);
        $params = Parameters::ofPage($request);
        $terms = $this->payments->terms($payment, $params);
        [$details, $order, $calculation] = $this->payments->orderAfter($payment, $params, $amount);

        $payment->increases++;
        if ($this->payments->cardOf($payment) === TestCards::NEVER_INCREASED) {
            // "The PaymentIntent object remains capturable for the previously authorized amount", and nothing else changes.
            throw StripeError::increaseDeclined($payment, $version);
        }
        $payment->terms = $terms;
        $payment->raise($amount);
        $payment->details = $details;
        $payment->paymentDetails = $order;
        $payment->taxCalculation = $calculation;
        $payment->description = is_string($given['description'] ?? null) ? $given['description'] : $payment->description;
        $payment->statementDescriptor = $descriptor ?? $payment->statementDescriptor;
        $payment->mergeMetadata(is_array($given['metadata'] ?? null) ? $given['metadata'] : []);
        $this->events->charge($payment, isSilent: true); // The documentation names no event for the charge.
        $this->events->record('payment_intent.amount_capturable_updated', $payment);

        return new Response(200, $payment->toArray($version));
    }

    /**
     * Checked in Stripe test mode on 2026-12-29, and the length with a payment by bank account.
     *
     * @link https://docs.stripe.com/get-started/account/statement-descriptors#requirements
     */
    private function statementDescriptor(mixed $given, RecordedRequest $request): ?string
    {
        if (! is_string($given)) {
            return null;
        }
        $descriptor = trim($given);
        $fault = match (true) {
            mb_strlen($descriptor) > self::LONGEST_DESCRIPTOR => 'has at most '.self::LONGEST_DESCRIPTOR.' characters',
            preg_match('/[<>]/', $descriptor) === 1 => 'cannot have < or >',
            preg_match('/\p{Latin}/u', $descriptor) !== 1 => 'needs at least one Latin letter',
            default => null,
        };
        if ($fault !== null) {
            throw StripeError::refusedValue("A statement descriptor {$fault}.", 'statement_descriptor');
        }

        return preg_match('/^[\x20-\x7E]+$/', $descriptor) === 1 ? $descriptor : throw UnsupportedRequest::detail($request->method, $request->path, "the statement_descriptor '{$descriptor}'");
    }
}
