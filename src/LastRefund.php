<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use LogicException;

/**
 * What happens to the last refund after your application made it.
 *
 * @link https://docs.stripe.com/refunds#failed-refunds
 */
final readonly class LastRefund
{
    private const REASONS = [
        'charge_for_pending_refund_disputed', 'declined', 'expired_or_canceled_card', 'insufficient_funds',
        'lost_or_stolen_card', 'merchant_request', 'unknown',
    ];

    /** @internal */
    public function __construct(private Refunds $refunds, private Events $events) {}

    /**
     * The bank sends the money back, even if the refund had succeeded, or the customer never said where it should go. They have not been refunded.
     *
     * @return WebhookEvent refund.failed, or charge.refund.updated before API version 2024-10-28.acacia.
     */
    public function fails(string $reason = 'unknown'): WebhookEvent
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new StripeFakeException("'{$reason}' is not a reason that Stripe documents. Use one of: ".implode(', ', self::REASONS).'.');
        }

        return $this->change($this->withStatus('succeeded', 'pending', 'requires_action'), fn (Refund $refund) => $refund->fail($reason));
    }

    /**
     * A pending refund goes through.
     *
     * @return WebhookEvent refund.updated, or charge.refund.updated before API version 2024-10-28.acacia.
     */
    public function succeeds(): WebhookEvent
    {
        return $this->change($this->withStatus('pending'), function (Refund $refund): void {
            $refund->status = 'succeeded';
        });
    }

    /**
     * The customer answers the email of Stripe, and says which bank account gets the money. The refund is pending then.
     *
     * @link https://docs.stripe.com/refunds#refunds-requiring-action
     *
     * @return WebhookEvent refund.updated, or charge.refund.updated before API version 2024-10-28.acacia.
     */
    public function getsBankDetails(): WebhookEvent
    {
        return $this->change($this->withStatus('requires_action'), function (Refund $refund): void {
            $refund->status = 'pending';
        });
    }

    /** @param  callable(Refund): void  $change */
    private function change(Refund $refund, callable $change): WebhookEvent
    {
        $before = clone $refund;
        $change($refund);

        $this->refunds->returned($refund);

        return $this->events->refundChanged($before, $refund) ?? throw new LogicException('The refund did not change.');
    }

    private function withStatus(string ...$expected): Refund
    {
        $refund = $this->refunds->last() ?? throw new StripeFakeException('No refund has been made in this test.');

        if ($refund->waitsForCharge) {
            throw new StripeFakeException("The refund {$refund->id} waits for the money of its payment. Settle that first, with lastPayment().");
        }

        return in_array($refund->status, $expected, true)
            ? $refund
            : throw new StripeFakeException("The status of the last refund, {$refund->id}, is {$refund->status}. It would have to be ".implode(' or ', $expected).'.');
    }
}
