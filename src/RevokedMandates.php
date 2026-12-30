<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * With a PayID such as ada+revoke@example.com, the customer agrees and then ends the mandate at their bank.
 *
 * Checked in Stripe test mode on 2026-12-30: it takes about a minute after a payment, and took four minutes after a setup.
 *
 * @internal
 *
 * @link https://docs.stripe.com/payments/payto/accept-a-payment?payment-ui=direct-api#web-test-integration
 */
final readonly class RevokedMandates implements Deadlines
{
    private const SECONDS = 60;

    public function __construct(private Vault $vault, private Events $events) {}

    public function deadlines(): array
    {
        $all = [];
        foreach ($this->vault->accounts() as $account) {
            foreach ($this->vault->cards($account) as $method) {
                $mandate = $method->mandate;
                if ($method->testsPayTo === 'revoke' && $mandate !== null && $method->mandateSince !== null && ! $method->isDetached && ! in_array($mandate, $method->revokedMandates, true)) {
                    $all[] = [$method->mandateSince + self::SECONDS, function () use ($method, $mandate): void {
                        $method->revokedMandates[] = $mandate;
                        $this->events->mandateChanged($mandate, 'active');
                    }];
                }
            }
        }

        return $all;
    }
}
