<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What a customer does with Stripe.js to save a card. It makes no request from your application, which
 * learns the result when it looks the SetupIntent up.
 *
 * @link https://docs.stripe.com/payments/save-and-reuse
 */
final readonly class BrowserSetup
{
    /** @internal */
    public function __construct(private SetupIntents $setups, private string $id) {}

    /** The card is saved, including any authentication. */
    public function savesCard(): void
    {
        $setup = $this->start();
        $card = $this->setups->methodOf($setup);
        if ($card !== null && TestCards::refusal($card->testCard, takesMoney: false) !== null) {
            throw new StripeFakeException("Banks always decline {$card->testCard}, so it cannot be saved. Use declines() for that.");
        }
        $this->setups->succeed($setup);
        $this->setups->announce($setup);
    }

    /**
     * The customer saves a payment method such as PayPal and approves that on its page. For ideal and bancontact, Stripe saves the bank
     * account behind it, as a payment method of type sepa_debit.
     *
     * @param  string  $method  One of the types that can be saved, such as paypal, klarna, cashapp or link.
     */
    public function saves(string $method): void
    {
        $setup = $this->start($this->savable($method));
        $this->setups->succeed($setup);
        $this->setups->announce($setup);
    }

    /**
     * The customer gives a bank account and agrees to its debits, as with the Payment Element.
     *
     * @param  string  $account  The name of a test account: pm_bacsDebit_success, pm_sepaDebit_success_de or pm_usBankAccount_success.
     */
    public function savesBankAccount(string $account): void
    {
        if (! TestBankAccounts::isNamed($account) || TestBankAccounts::isUnverified($account)) {
            throw new StripeFakeException("'{$account}' is no bank account that browserSetup() can save. Use one such as ".implode(', ', TestBankAccounts::SUCCESS).'.');
        }
        $setup = $this->start($account);
        $this->setups->succeed($setup);
        $this->setups->announce($setup);
    }

    /** @link https://docs.stripe.com/declines/codes */
    public function declines(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $setup = $this->start();
        $setup->fail(CardDecline::error($declineCode), $this->setups->methodOf($setup));
        $this->setups->announce($setup);
    }

    /**
     * The bank asks for authentication and the customer closes the page. The setup stays at requires_action.
     *
     * @param  string|null  $method  A type such as paypal. When null, what the setup has already, or else a card.
     */
    public function leaves(?string $method = null): void
    {
        if ($this->setup()->status !== 'requires_action') {
            $setup = $this->start($method === null ? null : $this->savable($method));
            $type = $this->setups->typeOf($setup);
            $setup->requireAction(null, RedirectMethods::isKnown($type) ? NextAction::leave($type, $setup->id, null) : null);
            $this->setups->announce($setup);
        }
    }

    public function completesAuthentication(): void
    {
        $setup = $this->waitingForAuthentication();
        if ($this->setups->typeOf($setup) === PaymentTypes::CARD) {
            $setup->authentication = ThreeDSecure::of($this->setups->methodOf($setup)->testCard ?? '');
        }
        $this->setups->authenticated($setup);
    }

    /** @link https://docs.stripe.com/error-codes#setup-intent-authentication-failure PayPal, iDEAL and the like can have another code. */
    public function failsAuthentication(): void
    {
        $setup = $this->waitingForAuthentication();
        $type = $this->setups->typeOf($setup);
        if ($type === PaymentTypes::CARD) {
            $setup->authentication = ThreeDSecure::details(isPassed: false);
        }
        $this->setups->refuse($setup, ($method = $this->setups->methodOf($setup)) !== null && RedirectMethods::isKnown($type) ? RedirectMethods::setupRefusal($method) : [
            'type' => 'invalid_request_error',
            'code' => 'setup_intent_authentication_failure',
            'message' => 'The latest attempt to set up the payment method has failed because authentication failed.',
        ]);
    }

    private function start(?string $account = null): SetupIntent
    {
        $setup = $this->setup();
        if ($setup->status === 'requires_action') {
            throw new StripeFakeException("The setup {$this->id} is waiting for authentication. Use completesAuthentication() or failsAuthentication().");
        }
        if (in_array($setup->status, ['succeeded', 'canceled'], true)) {
            throw new StripeFakeException("A customer cannot save a card with {$this->id} because its status is {$setup->status}.");
        }
        $type = $this->setups->typeOf($setup);
        if ($account === null && RedirectMethods::isKnown($type)) {
            throw new StripeFakeException("The setup {$this->id} is for {$type}. Name it: saves('{$type}') or leaves('{$type}').");
        }
        if ($account === null && $type !== PaymentTypes::CARD) {
            throw new StripeFakeException("The setup {$this->id} is for {$type}. Use savesBankAccount(), with a test account such as pm_bacsDebit_success.");
        }
        try {
            $this->setups->start($setup, $account);
        } catch (StripeError $error) {
            throw new StripeFakeException("The customer cannot save {$account} with {$this->id}. {$error->getMessage()}", previous: $error);
        }

        return $setup;
    }

    private function savable(string $method): string
    {
        return RedirectMethods::usages($method) !== [] ? $method : throw new StripeFakeException("'{$method}' is no type that browserSetup() can save. Use savesCard(), savesBankAccount() or one of: ".implode(', ', array_filter(RedirectMethods::types(), fn (string $type): bool => RedirectMethods::usages($type) !== [])).'.');
    }

    private function waitingForAuthentication(): SetupIntent
    {
        $setup = $this->setup();
        $type = $this->setups->typeOf($setup);
        if ($setup->status === 'requires_action' && $type !== PaymentTypes::CARD && ! RedirectMethods::isKnown($type)) {
            throw new StripeFakeException("The setup {$this->id} is for {$type}, so it waits for microdeposits and not for authentication.");
        }

        return $setup->status === 'requires_action'
            ? $setup
            : throw new StripeFakeException("The setup {$this->id} is not waiting for authentication. Its status is {$setup->status}.");
    }

    private function setup(): SetupIntent
    {
        return $this->setups->onAnyAccount($this->id)
            ?? throw new StripeFakeException("There is no SetupIntent '{$this->id}' in this test. Create it through stripe-php first.");
    }
}
