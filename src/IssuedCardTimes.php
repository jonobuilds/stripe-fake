<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What a person does with a card that your application issued.
 *
 * Each method returns the event that Stripe sends about it.
 *
 * @link https://docs.stripe.com/issuing/controls/real-time-authorizations
 */
final readonly class IssuedCardTimes
{
    /** Why Stripe or the card network says no. @link https://docs.stripe.com/issuing/purchases/authorizations#authorization-outcomes */
    private const REFUSALS = [
        'account_disabled', 'cardholder_verification_required', 'insecure_authorization_method', 'insufficient_funds', 'network_fallback', 'not_allowed', 'pin_blocked', 'suspected_fraud', 'verification_failed',
    ];

    private const WALLETS = ['apple_pay', 'google_pay', 'samsung_pay'];

    /** @internal */
    public function __construct(private Issuing $issuing, private IssuedPurchases $purchases, private Events $events, private Record $card) {}

    /**
     * The person pays, and Stripe asks your application whether that is all right.
     *
     * Give the event to your webhook route, and tell the fake what it said with answers(). Stripe does not ask when the card or its
     * spending controls say no. The event is then issuing_authorization.created, with an authorization that was declined.
     *
     * @link https://docs.stripe.com/issuing/controls/real-time-authorizations
     *
     * @param  int  $amount  In the smallest unit of the currency of the card.
     * @param  array<string, mixed>  $details  The other parameters of the test helper that creates an authorization, such as merchant_data and is_amount_controllable.
     */
    public function requests(int $amount, array $details = []): WebhookEvent
    {
        return $this->authorize($amount, $details, asks: true);
    }

    /**
     * What your application said about the request, in its answer to the event.
     *
     * @param  int|null  $amount  A lower amount that it approved, for a request with is_amount_controllable.
     * @param  bool  $sendsFraudChallenge  Whether it declined with send_fraud_challenges, so that Stripe asks the cardholder in a text message.
     */
    public function answers(bool $approved, ?int $amount = null, bool $sendsFraudChallenge = false): WebhookEvent
    {
        if ($approved && $sendsFraudChallenge) {
            throw new StripeFakeException('Stripe only sends a fraud challenge about a purchase that was declined.');
        }

        return $this->conclude($approved, $approved ? 'webhook_approved' : 'webhook_declined', $amount, $sendsFraudChallenge);
    }

    /**
     * Your application did not answer the request within 2 seconds, so Stripe decides.
     *
     * @param  bool  $isApproved  What your settings at Stripe say about requests without an answer.
     */
    public function timesOut(bool $isApproved = false): WebhookEvent
    {
        return $this->conclude($isApproved, 'webhook_timeout', null);
    }

    /**
     * The person pays, and Stripe or the card network says no without asking your application.
     *
     * @link https://docs.stripe.com/issuing/purchases/authorizations#authorization-outcomes
     */
    public function isDeclined(int $amount, string $reason = 'insufficient_funds'): WebhookEvent
    {
        if (! in_array($reason, self::REFUSALS, true)) {
            throw new StripeFakeException("'{$reason}' is not a reason that a test can give. It can give: ".implode(', ', self::REFUSALS).'. The fake finds out by itself whether the card, the cardholder or the spending controls say no.');
        }

        return $this->authorize($amount, [], asks: false, refusal: $reason);
    }

    /**
     * The person pays at a terminal or takes money from a machine, and enters the PIN of the card.
     *
     * The third wrong PIN in a row blocks it. A blocked online PIN makes the card inactive, until your application makes it active again. A blocked
     * offline PIN only stops payments with that PIN, until your application changes the PIN.
     *
     * @link https://docs.stripe.com/issuing/cards/pin-management
     *
     * @param  int  $amount  In the smallest unit of the currency of the card.
     * @param  bool  $isOffline  Whether the terminal checks the PIN by itself, as in the United Kingdom, Ireland and France.
     * @param  array<string, mixed>  $details  The other parameters of the test helper that creates an authorization, such as merchant_data.
     * @return WebhookEvent|null The authorization, or null when the terminal said no and Stripe never heard of it.
     */
    public function entersPin(int $amount, bool $isRight = true, bool $isOffline = false, array $details = []): ?WebhookEvent
    {
        $isKnown = false;
        $before = count($this->events->sent);
        $this->attempt($details, function () use ($amount, $details, $isRight, $isOffline, &$isKnown): void {
            $isKnown = $this->purchases->authorizeWithPin($this->card, ['amount' => $amount] + $details, $isRight, $isOffline);
        });

        return $isKnown ? $this->events->sent[$before] : null;
    }

    /** The person adds the card to the wallet of a phone. */
    public function isAddedTo(string $wallet = 'apple_pay'): WebhookEvent
    {
        if (! in_array($wallet, self::WALLETS, true)) {
            throw new StripeFakeException("'{$wallet}' is not a wallet for issued cards. There are: ".implode(', ', self::WALLETS).'.');
        }

        return $this->issuing->addToWallet($this->card, $wallet);
    }

    /** @param  array<string, mixed>  $details */
    private function authorize(int $amount, array $details, bool $asks, ?string $refusal = null): WebhookEvent
    {
        $this->attempt($details, function () use ($amount, $details, $asks, $refusal): void {
            $this->purchases->authorize($this->card, ['amount' => $amount] + $details, $asks, $refusal);
        });

        return $this->last();
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  Closure(): void  $pays
     */
    private function attempt(array $details, Closure $pays): void
    {
        $unknown = array_diff(array_keys($details), array_keys(Specification::parameters('POST /v1/test_helpers/issuing/authorizations', $this->events->version()) ?? []), ['expand', 'card', 'amount']);
        if ($unknown !== []) {
            throw new StripeFakeException('An authorization has no '.implode(', ', $unknown).'. See https://docs.stripe.com/api/issuing/authorizations/test_mode_create for what it has.');
        }
        try {
            $this->events->afterwards($pays);
        } catch (StripeError $error) {
            throw new StripeFakeException($error->getMessage());
        }
    }

    private function conclude(bool $isApproved, string $reason, ?int $amount, bool $isChallenged = false): WebhookEvent
    {
        $authorization = $this->purchases->waiting($this->card)
            ?? throw new StripeFakeException("The card {$this->card->id} has no request that waits for an answer. Call requests() first.");
        if ($isChallenged) {
            $this->purchases->challenge($authorization);
        }
        $this->events->afterwards(fn () => $this->purchases->conclude($authorization, $isApproved, $reason, $amount));

        return $this->last();
    }

    private function last(): WebhookEvent
    {
        return $this->events->sent[array_key_last($this->events->sent) ?? 0];
    }
}
