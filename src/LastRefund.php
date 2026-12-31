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
    public function __construct(private Refunds $refunds) {}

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

        return $this->change($this->withStatus('succeeded', 'pending', 'requires_action'), 'failed', fn (Refund $refund) => $refund->fail($reason), $reason);
    }

    /**
     * A pending refund goes through.
     *
     * @return WebhookEvent refund.updated, or charge.refund.updated before API version 2024-10-28.acacia.
     */
    public function succeeds(): WebhookEvent
    {
        return $this->change($this->withStatus('pending'), 'succeeded', function (Refund $refund): void {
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
        return $this->change($this->withStatus('requires_action'), 'pending', function (Refund $refund): void {
            $refund->status = 'pending';
        });
    }

    /**
     * The bank gives the refund of a card its number, by which the customer can ask for the money. It is in "destination_details".
     *
     * @link https://docs.stripe.com/refunds#tracing-refunds
     *
     * @return WebhookEvent refund.updated, or charge.refund.updated before API version 2024-10-28.acacia.
     */
    public function getsReference(): WebhookEvent
    {
        $refund = $this->withStatus('succeeded');
        if (! $refund instanceof Refund || ! $refund->isByCard() || $refund->reference !== null) {
            throw new StripeFakeException("The last refund, {$refund->id}, ".($refund instanceof Refund && $refund->isByCard() ? 'has a reference already.' : 'is not to a card.'));
        }

        return $this->change($refund, 'succeeded', fn (Refund $refund) => $refund->refer());
    }

    /**
     * @param  callable(Refund): void  $change
     * @param  string|null  $reason  Why it failed.
     */
    private function change(Refund|Record $refund, string $status, callable $change, ?string $reason = null): WebhookEvent
    {
        if ($refund instanceof Record) {
            return $this->refunds->ofCash->become($refund, $status, $reason);
        }

        return $this->refunds->change($refund, $change) ?? throw new LogicException('The refund did not change.');
    }

    private function withStatus(string ...$expected): Refund|Record
    {
        $refund = $this->refunds->last() ?? throw new StripeFakeException('No refund has been made in this test.');

        if ($refund instanceof Refund && $refund->waitsForCharge) {
            throw new StripeFakeException("The refund {$refund->id} waits for the money of its payment. Settle that first, with lastPayment().");
        }

        $status = $refund instanceof Refund ? $refund->status : (string) $refund->text('status');

        return in_array($status, $expected, true)
            ? $refund
            : throw new StripeFakeException("The status of the last refund, {$refund->id}, is {$status}. It would have to be ".implode(' or ', $expected).'.');
    }
}
