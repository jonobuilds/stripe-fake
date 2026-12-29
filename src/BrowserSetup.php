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
        $this->setups->succeed($setup);
        $this->setups->announce($setup);
    }

    /** @link https://docs.stripe.com/declines/codes */
    public function declines(string $declineCode = 'generic_decline'): void
    {
        CardDecline::ensureSupported($declineCode);

        $setup = $this->start();
        $setup->fail(CardDecline::error($declineCode));
        $this->setups->announce($setup);
    }

    /** The bank asks for authentication and the customer closes the page. The setup stays at requires_action. */
    public function leaves(): void
    {
        if ($this->setup()->status !== 'requires_action') {
            $setup = $this->start();
            $setup->requireAction(null);
            $this->setups->announce($setup);
        }
    }

    public function completesAuthentication(): void
    {
        $setup = $this->waitingForAuthentication();
        $this->setups->succeed($setup);
        $this->setups->announce($setup);
    }

    /** @link https://docs.stripe.com/error-codes#setup-intent-authentication-failure */
    public function failsAuthentication(): void
    {
        $setup = $this->waitingForAuthentication();
        $setup->fail([
            'type' => 'invalid_request_error',
            'code' => 'setup_intent_authentication_failure',
            'message' => 'The payment method failed authentication.',
        ]);
        $this->setups->announce($setup);
    }

    private function start(): SetupIntent
    {
        $setup = $this->setup();
        if ($setup->status === 'requires_action') {
            throw new StripeFakeException("The setup {$this->id} is waiting for authentication. Use completesAuthentication() or failsAuthentication().");
        }
        if (in_array($setup->status, ['succeeded', 'canceled'], true)) {
            throw new StripeFakeException("A customer cannot save a card with {$this->id} because its status is {$setup->status}.");
        }
        if ($this->setups->typeOf($setup) !== PaymentTypes::CARD) {
            throw new StripeFakeException("The setup {$this->id} is for {$this->setups->typeOf($setup)}, and browserSetup() saves cards only. Confirm it through stripe-php, with a test account such as pm_usBankAccount_success.");
        }
        $this->setups->start($setup);

        return $setup;
    }

    private function waitingForAuthentication(): SetupIntent
    {
        $setup = $this->setup();
        if ($setup->status === 'requires_action' && $this->setups->typeOf($setup) !== PaymentTypes::CARD) {
            throw new StripeFakeException("The setup {$this->id} is for {$this->setups->typeOf($setup)}, so it waits for microdeposits and not for authentication.");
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
