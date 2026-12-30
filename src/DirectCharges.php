<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * A charge without a payment. The documentation still describes it, but Stripe has stopped taking cards for it: test mode refused
 * every source in every API version from 2023-08-16 to 2026-12-16.endive. So the fake refuses it in the same way.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/charges/create
 */
final readonly class DirectCharges implements Endpoints
{
    private const CREATE = 'POST /v1/charges';

    private const INSTEAD = 'Create a PaymentIntent instead: https://docs.stripe.com/payments/payment-intents/migration';

    public function __construct(private Library $library, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [self::CREATE => $this->create(...)];
    }

    private function create(RecordedRequest $request, ApiVersion $version): never
    {
        $given = Input::read($request, $version, self::CREATE);
        $text = fn (string $name): ?string => is_string($given[$name] ?? null) ? $given[$name] : null;
        foreach (['application_fee', 'destination', 'radar_options'] as $name) {
            if (array_key_exists($name, $given)) {
                throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
            }
        }
        $customer = $text('customer');
        $source = $text('source') ?? $text('card');
        if (isset($given['card']) && $source === null) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'a card parameter with the details of a card');
        }
        if ($source === null && $customer === null) {
            throw StripeError::rule('A charge needs a source or a customer.', code: 'parameter_missing');
        }
        foreach (['amount', 'currency'] as $name) {
            if (! isset($given[$name])) {
                throw StripeError::missingParameter($name);
            }
        }
        if (! is_int($given['amount']) || $given['amount'] < 1) {
            throw StripeError::notAnInteger('amount');
        }
        $email = $text('receipt_email');
        if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw StripeError::invalidEmail($email, 'receipt_email');
        }
        $destination = is_array($given['transfer_data'] ?? null) ? $given['transfer_data']['destination'] ?? null : null;
        if (is_string($destination) && $this->library->record('account', $destination, null) === null) {
            throw StripeError::rule("No such destination: '{$destination}'.", 'destination', 'resource_missing');
        }
        if ($customer !== null && $this->vault->customer($customer, $request->account())?->isDeleted !== false) {
            throw StripeError::noSuchCustomer($customer, 400, 'customer');
        }

        $currency = is_string($given['currency']) ? strtolower($given['currency']) : ''; // Also capitals. Checked in Stripe test mode on 2026-12-29.
        if (ChargeLimits::isTooSmall($given['amount'], $currency)) {
            ChargeLimits::ensure($given['amount'], $currency, 'amount');
        }

        throw match (true) {
            $customer === null => $this->alone((string) $source, $request),
            default => $this->bySource($source, $this->vault->customer($customer, $request->account()), $currency, $request)
                ?? ($source === null ? StripeError::noCardToChargeDirectly() : $this->ofCustomer($source, $request)),
        };
    }

    /** What the customer has from before payment methods, which is what a charge without a source takes. Checked in Stripe test mode on 2026-12-30. */
    private function bySource(?string $id, ?Customer $customer, string $currency, RecordedRequest $request): ?StripeError
    {
        $method = $this->vault->source($id ?? $customer->defaultSource ?? '', $customer);

        return match (true) {
            $method === null => null,
            $method->type() === PaymentTypes::CARD => throw UnsupportedRequest::detail($request->method, $request->path, "a charge to a saved card. Stripe has ended charges from cards for most accounts, so the fake makes none. Use a PaymentIntent with payment_method={$method->id}, which"),
            $method->isUnverified() => StripeError::bankAccountUnverified(),
            $currency !== 'usd' => StripeError::rule('A bank account in the United States is only charged in usd.', 'currency'),
            default => StripeError::legacyDebitsEnded(),
        };
    }

    private function alone(string $source, RecordedRequest $request): StripeError
    {
        if (TestBankAccounts::fromToken($source) !== null) {
            return StripeError::legacyDebitsEnded();
        }
        if (str_starts_with($source, 'card_')) {
            return StripeError::refusedValue('This card belongs to a customer, and the request does not name one.');
        }

        return TestCards::fromToken($source) !== null ? StripeError::directChargesEnded(self::INSTEAD) : $this->paymentMethod($source, $request)
            ?? StripeError::rule("No such token: '{$source}'.", 'source', 'resource_missing');
    }

    private function ofCustomer(string $source, RecordedRequest $request): StripeError
    {
        if (TestCards::fromToken($source) !== null) {
            return StripeError::noSuch(404, 'token', $source, 'card');
        }

        return $this->paymentMethod($source, $request) ?? StripeError::noSuchSource($source);
    }

    /** What Stripe says about an existing payment method, and about nothing else. */
    private function paymentMethod(string $source, RecordedRequest $request): ?StripeError
    {
        if (preg_match('/^(tok|btok|card|ba|pm)_/', $source) !== 1) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the source '{$source}'");
        }

        return $this->vault->card($source)?->account === $request->account() && $this->vault->card($source) !== null
            ? StripeError::refusedValue('A payment method cannot be the source of a charge. '.self::INSTEAD, 'source')
            : null;
    }
}
