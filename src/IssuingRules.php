<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What an account chose for its issued cards in the Dashboard of Stripe.
 *
 * @internal
 */
final class IssuingRules
{
    /** What the application says about a purchase, for an account with real-time authorizations. @var (Closure(WebhookEvent): mixed)|null */
    public ?Closure $answer = null;

    /** Whether the application answers in its response to the event, which the local server delivers. Without one, a request waits for the test. */
    public bool $asksByWebhook = false;

    /** Whether a person has no cards before Stripe knows their whole name, and that they accepted the terms. */
    public bool $checksCardholders = false;

    /** Whether Stripe asks the cardholder about a purchase that it declined for fraud. */
    public bool $challengesFraud = false;
}
