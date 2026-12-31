<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the owner of a connected account does, and what Stripe finds out about them, where your application makes no request.
 *
 * @link https://docs.stripe.com/connect/hosted-onboarding
 */
final readonly class ConnectedAccount
{
    /** @internal */
    public function __construct(private Accounts $accounts, public string $id) {}

    /**
     * The owner has given Stripe everything on the page of the account link, and Stripe has checked it. The capabilities
     * that you asked for become active. Stripe sends account.updated and capability.updated, or for an account that you
     * only send payouts to, the events of /v2.
     */
    public function finishesOnboarding(): void
    {
        if ($this->accounts->approveRecipient($this->id)) {
            return;
        }
        $this->accounts->onboard($this->accounts->find($this->id));
    }

    /**
     * Stripe needs more information, and stops payments and payouts until it has that. Call finishesOnboarding() for the
     * moment when the owner has given it.
     *
     * @link https://docs.stripe.com/connect/handling-api-verification
     *
     * @param  string  ...$requirements  What Stripe asks for, such as 'individual.verification.document'.
     */
    public function needsInformation(string $requirement, string ...$requirements): void
    {
        $this->accounts->restrict($this->accounts->find($this->id), [$requirement, ...array_values($requirements)]);
    }

    /**
     * Stripe has looked at the document that your application sent for a custom account, and wants another one. Payments and payouts stop until
     * then. Call finishesOnboarding() for the moment when Stripe has found a document right, also the first one.
     *
     * @link https://docs.stripe.com/connect/handling-api-verification#document-verification
     *
     * @param  string  $code  One of the codes that begin with verification_document_.
     * @param  string|null  $person  The ID of the person, 'company', or null for the representative of the account.
     */
    public function refusesDocument(string $code = 'verification_document_not_readable', ?string $person = null): void
    {
        $this->accounts->refuseDocument($this->accounts->find($this->id), $code, $person);
    }

    /**
     * A platform has connected reserves unless Stripe set it up long ago, and may then reverse a transfer that the account has already paid out. Without
     * them, reversing a transfer fails with balance_insufficient when the available balance of the account is too low.
     *
     * @link https://docs.stripe.com/connect/separate-charges-and-transfers#reverse-transfers
     * @link https://docs.stripe.com/connect/account-balances#understanding-connected-reserve-balances
     */
    public function hasNoReserves(): void
    {
        $account = $this->accounts->find($this->id);
        $account->values = ['has_no_reserves' => true] + $account->values;
    }

    /** The owner disconnects the account from your platform, which cannot use it any more. */
    public function disconnects(): WebhookEvent
    {
        return $this->accounts->disconnect($this->accounts->find($this->id));
    }
}
