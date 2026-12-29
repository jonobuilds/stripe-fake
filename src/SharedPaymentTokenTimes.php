<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What happens to a shared payment token of an AI agent as time passes.
 *
 * @link https://docs.stripe.com/agentic-commerce/concepts/shared-payment-tokens
 */
final readonly class SharedPaymentTokenTimes
{
    /** @internal */
    public function __construct(private SharedPaymentTokens $tokens, private Events $events, private string $id) {}

    /** Nobody used it in time, and it cannot be charged any more. A payment that is on hold can still be captured. */
    public function expires(): WebhookEvent
    {
        $this->tokens->expire($this->id);

        return $this->events->last('shared_payment.granted_token.deactivated');
    }
}
