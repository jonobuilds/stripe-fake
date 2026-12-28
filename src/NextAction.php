<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/** @internal */
final class NextAction
{
    /**
     * @link https://docs.stripe.com/api/payment_intents/object#payment_intent_object-next_action
     * @link https://docs.stripe.com/api/setup_intents/object#setup_intent_object-next_action
     *
     * @return array<string, mixed>
     */
    public static function authenticate(string $id, ?string $returnUrl): array
    {
        return $returnUrl === null
            ? ['type' => 'use_stripe_sdk', 'use_stripe_sdk' => new stdClass]
            : ['type' => 'redirect_to_url', 'redirect_to_url' => [
                'return_url' => $returnUrl,
                // A reserved domain that can never resolve: https://www.rfc-editor.org/rfc/rfc2606#section-2
                'url' => "https://stripe-fake.invalid/authenticate/{$id}",
            ]];
    }
}
