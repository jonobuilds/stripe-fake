<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a user does with a claimable sandbox that you made for them. Stripe sends an event of /v2 for each step.
 *
 * @link https://docs.stripe.com/sandboxes/claimable-sandboxes#have-your-user-claim-the-sandbox
 */
final readonly class ClaimableSandboxTimes
{
    /** @internal */
    public function __construct(private ClaimableSandboxes $sandboxes, public string $id) {}

    /** The user claims it into a new account, which has not finished onboarding. */
    public function isClaimed(): void
    {
        $this->sandboxes->claim($this->sandboxes->named($this->id), 'pending_onboarding');
    }

    /**
     * The user claims it into a live account that they had already.
     *
     * @param  bool  $hasApp  Whether your app is installed there, which makes the sandbox live at once.
     */
    public function isClaimedIntoExistingAccount(bool $hasApp = false): void
    {
        $this->sandboxes->claim($this->sandboxes->named($this->id), $hasApp ? 'installed' : 'pending_install');
    }

    /** The user has given Stripe everything about their new account. */
    public function finishesOnboarding(): void
    {
        $this->sandboxes->goOn($this->sandboxes->named($this->id), 'pending_install');
    }

    /** The user installs your app on their live account, and the sandbox becomes live. */
    public function installsApp(): void
    {
        $this->sandboxes->goOn($this->sandboxes->named($this->id), 'installed');
    }

    /** Nobody has claimed it, and it expires in seven days. */
    public function isAboutToExpire(): void
    {
        $this->sandboxes->warn($this->sandboxes->named($this->id));
    }

    /** Nobody has claimed it for 60 days. */
    public function expires(): void
    {
        $this->sandboxes->expire($this->sandboxes->named($this->id));
    }
}
