<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What the owner of a connected account gives Stripe on the page of an account link, whether /v1 or /v2 made the account.
 *
 * What they give is named as in /v1: business_type, business_profile, company, email and person, who is the representative.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/hosted-onboarding
 */
final readonly class Onboarding
{
    /** Stripe has found nothing wrong. */
    public const APPROVED = 'approved';

    /** Stripe wants to see an identity document. */
    public const ASKED = 'asked';

    /** Stripe has not decided yet. */
    public const CHECKING = 'checking';

    public function __construct(private Library $library, private Accounts $accounts, private CoreAccounts $belowV2) {}

    /** The account, unless your platform cannot use it any more. */
    public function account(string $id): ?Record
    {
        $belowV2 = $this->library->onAnyAccount(CoreAccounts::KIND, $id);

        return $belowV2 === null ? $this->library->onAnyAccount('account', $id) : ($belowV2->is('closed') ? null : $belowV2);
    }

    /** Whether the platform rejected the account, so that nothing more is asked. */
    public function isRejected(string $id): bool
    {
        return $this->library->onAnyAccount('account', $id)?->text('is_rejected') !== null;
    }

    /** Whether the account only gets payouts. Stripe asks such an account for no documents here. */
    public function isOnlyPaid(Record $account): bool
    {
        return $account->kind === CoreAccounts::KIND && PayoutCapabilities::isWanted($account);
    }

    /** Whether the owner has sent everything before, so that they are only asked for what Stripe needs since. */
    public function isSubmitted(Record $account): bool
    {
        return $this->isOnlyPaid($account) ? $account->is('is_checked') : $this->library->onAnyAccount('account', $account->id)?->is('details_submitted') === true;
    }

    /** @return list<string> What Stripe still needs, as /v1 names it. */
    public function due(Record $account): array
    {
        if ($this->isOnlyPaid($account)) {
            return $this->belowV2->neededForPayouts($account);
        }

        return Tree::words($this->library->onAnyAccount('account', $account->id)->values ?? [], 'requirements.currently_due');
    }

    /** @return array<string, mixed> What Stripe knows already. */
    public function known(Record $account): array
    {
        return $account->kind === CoreAccounts::KIND ? $this->belowV2->given($account) : $this->accounts->given($account);
    }

    /**
     * What the owner filled in before they left the page to go on later.
     *
     * @param  array<string, mixed>  $given
     */
    public function save(Record $account, array $given): void
    {
        $this->give($account, $given, false);
    }

    /**
     * The owner has sent everything, and Stripe looks at it.
     *
     * @param  array<string, mixed>  $given
     * @param  string  $result  One of the constants above.
     */
    public function submit(Record $account, array $given, string $result): void
    {
        $this->give($account, $given, true);
        if ($result === self::APPROVED) {
            (new ConnectedAccount($this->accounts, $account->id))->finishesOnboarding();
        } elseif ($result === self::ASKED && ! $this->isOnlyPaid($account)) {
            $known = $this->known($account);
            $who = ($known['business_type'] ?? 'individual') === 'individual' ? 'individual' : Tree::get($known, 'person.id');
            (new ConnectedAccount($this->accounts, $account->id))->needsInformation((is_string($who) ? $who : 'representative').'.verification.document');
        }
    }

    /** @param  array<string, mixed>  $given */
    private function give(Record $account, array $given, bool $isEverything): void
    {
        if ($account->kind === CoreAccounts::KIND) {
            $this->belowV2->give($account, $given, $isEverything);
        } else {
            $this->accounts->give($account, fn () => $this->accounts->fill($account, $given), $isEverything);
        }
    }
}
