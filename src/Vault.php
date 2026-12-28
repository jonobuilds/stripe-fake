<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The customers and cards that exist, and who may use which card.
 *
 * @internal
 */
final class Vault
{
    /** @var array<string, Customer> */
    private array $customers = [];

    /** @var array<string, PaymentMethod> */
    private array $cards = [];

    public function __construct(private readonly Events $events) {}

    public function addCustomer(Customer $customer): void
    {
        $this->customers[$customer->id] = $customer;
    }

    /** Each account sees only its own customers. A deleted one is still found. */
    public function customer(string $id, ?string $account): ?Customer
    {
        $customer = $this->customers[$id] ?? null;

        return $customer?->account === $account ? $customer : null;
    }

    /** The customer named by a parameter. Deleting one "prevents any further operations". */
    public function customerFrom(Parameters $params, ?string $account): ?string
    {
        $id = $params->string('customer');
        if ($id === null) {
            return null;
        }
        if ($id === '') {
            throw $params->unsupported('an empty customer');
        }
        $customer = $this->customer($id, $account);

        return $customer === null || $customer->isDeleted ? throw StripeError::noSuchCustomer($id, 400, 'customer') : $id;
    }

    public function card(?string $id): ?PaymentMethod
    {
        return $this->cards[$id] ?? null;
    }

    public function makeCard(string $testCard, ?string $account): PaymentMethod
    {
        $card = new PaymentMethod($testCard, $account);

        return $this->cards[$card->id] = $card;
    }

    /**
     * The card with this ID. The name of a test card, such as pm_card_visa, makes a new one.
     *
     * @link https://docs.stripe.com/testing
     */
    public function find(string $id, ?string $account, Parameters $params, bool $isInPath = false): PaymentMethod
    {
        if (TestCards::isKnown($id)) {
            return $this->makeCard($id, $account);
        }
        if (str_starts_with($id, 'pm_card_') || ! str_starts_with($id, 'pm_')) {
            throw $params->unsupported("the payment method '{$id}'");
        }
        $card = $this->card($id);

        return $card?->account === $account && $card !== null ? $card : throw StripeError::noSuchPaymentMethod($id, $isInPath);
    }

    /**
     * The card for a payment or a setup.
     *
     * @link https://docs.stripe.com/api/payment_intents/create "Payment methods attached to other Customers cannot be used"
     * @link https://docs.stripe.com/api/setup_intents/create The same rule.
     */
    public function useCard(string $id, ?string $customer, ?string $account, Parameters $params, ?PaymentIntent $payment = null): PaymentMethod
    {
        $card = $this->find($id, $account, $params);
        if ($payment !== null && $customer === null) {
            $this->ensureCanPayAlone($card, $payment);
        }
        $this->ensureNotOrphaned($card, $params);
        if ($card->isDetached) {
            throw StripeError::detachedCard($id);
        }
        if ($card->customer !== null && $card->customer !== $customer) {
            // A setup without a customer gets the same error as one with the wrong customer. Checked in Stripe test mode on 2026-12-28.
            throw $customer === null && $payment !== null
                ? StripeError::missingCardOwner($id)
                : StripeError::cardOfAnotherCustomer($id, 'payment_method');
        }
        if ($card->customer === null && $card->setUpFor !== null) {
            throw $params->unsupported('using a card that was set up without a customer (attach it to a customer first)');
        }
        if ($card->customer === null) {
            $this->ensureUnused($card, $params);
        }
        $card->isUsed = true;

        return $card;
    }

    /** Without a customer a card pays only once, whatever came of it. Checked in Stripe test mode on 2026-12-28. */
    private function ensureCanPayAlone(PaymentMethod $card, PaymentIntent $payment): void
    {
        if ($card->isOrphaned) {
            throw StripeError::detachedCard($card->id);
        }
        // Trying the same payment again with the card that was declined is another matter, which Stripe has not answered.
        $wasDeclined = $card->declinedPayment !== null && $card->declinedPayment !== $payment->id;
        if ($card->customer === null && ! $card->isDetached && ($card->setUpFor !== null || $wasDeclined)) {
            throw StripeError::cardUsedBefore($card->id);
        }
    }

    /** Remembers a decline, which decides whether the card can be used again. */
    public function wasDeclined(PaymentIntent $payment): void
    {
        $card = $this->card($payment->paymentMethod);
        if ($card !== null) {
            $card->declinedPayment = $payment->id;
        }
    }

    public function ensureCustomerExists(?string $customer, Parameters $params): void
    {
        if ($this->isDeleted($customer)) {
            throw $params->unsupported('a new card for a deleted customer, which Stripe does not document,');
        }
    }

    private function isDeleted(?string $customer): bool
    {
        return $customer !== null && ($this->customers[$customer] ?? null)?->isDeleted === true;
    }

    /** For actions in the browser, where no request is there to answer with an error. */
    public function ensureUsable(?string $id, ?string $customer): void
    {
        if ($this->isDeleted($customer)) {
            throw new StripeFakeException("The customer {$customer} was deleted, and Stripe does not document what happens to their open payments and setups.");
        }
        $card = $this->card($id);
        if ($card !== null && ($card->isDetached || $card->isOrphaned)) {
            throw new StripeFakeException("The card {$id} was detached or its customer was deleted, so it cannot be used any more.");
        }
    }

    /** @link https://docs.stripe.com/api/payment_methods/attach */
    public function attach(PaymentMethod $card, string $customer, Parameters $params): void
    {
        if ($card->isDetached) {
            throw StripeError::detachedCard($card->id);
        }
        if ($card->customer === $customer) {
            return; // Nothing changes. Checked in Stripe test mode on 2026-12-28.
        }
        if ($card->customer !== null) {
            throw StripeError::cardOfAnotherCustomer($card->id);
        }
        // After a setup it is allowed: https://docs.stripe.com/payments/paymentintents/lifecycle
        if ($card->setUpFor === null) {
            $this->ensureUnused($card, $params);
        }
        // https://docs.stripe.com/testing "You can't attach cards that simulate issuer declines to a Customer object."
        $code = TestCards::decline($card->testCard);
        if ($code !== null) {
            throw StripeError::cannotAttach($code);
        }
        $card->customer = $customer;
        $card->isChecked = true;
        $this->events->record('payment_method.attached', $card);
    }

    public function ensureNotOrphaned(PaymentMethod $card, Parameters $params): void
    {
        if ($card->isOrphaned) {
            throw $params->unsupported('using the card of a deleted customer, which Stripe does not document clearly,');
        }
    }

    /** @link https://docs.stripe.com/payments/save-and-reuse Using a card again needs a customer. */
    private function ensureUnused(PaymentMethod $card, Parameters $params): void
    {
        if ($card->hasPaid) {
            throw StripeError::cardUsedBefore($card->id);
        }
        if ($card->isUsed) {
            throw $params->unsupported('using a card again after a payment or setup that did not succeed');
        }
    }

    public function hasPaid(?string $id): void
    {
        $card = $this->card($id);
        if ($card !== null) {
            $card->hasPaid = true;
            $card->isChecked = true;
        }
    }

    /** A payment or a setup succeeded, and the card may be used again in the way that it asked for. */
    public function save(?string $id, string $usage, ?string $customer): void
    {
        $card = $this->card($id);
        if ($card !== null) {
            $card->setUpFor = $usage;
            $card->isChecked = true;
            if ($card->customer === null && $customer !== null) {
                $card->customer = $customer;
                $this->events->record('payment_method.attached', $card);
            }
        }
    }

    public function detach(PaymentMethod $card): void
    {
        foreach ($this->customers as $customer) {
            if ($customer->defaultPaymentMethod === $card->id) {
                $before = clone $customer;
                $customer->defaultPaymentMethod = null;
                $this->events->customerChanged($before, $customer);
            }
        }
        $previous = $card->customer;
        $card->detach();
        $this->events->record('payment_method.detached', $card, ['customer' => $previous]);
    }

    /**
     * "Deleting customers removes all credit card details", but Stripe test mode still returns the card, with
     * its customer. Checked in Stripe test mode on 2026-12-28.
     *
     * @link https://docs.stripe.com/api/customers/delete
     */
    public function delete(Customer $customer): void
    {
        $customer->isDeleted = true;
        foreach ($this->cards as $card) {
            if ($card->customer === $customer->id) {
                $card->isOrphaned = true;
            }
        }
    }
}
