<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;

/** Stories about money that was held but never taken. */
final class HoldStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'cancel a payment that is on hold' => function (Story $story): void {
                $id = self::hold($story);
                $story->tell('canceled', fn () => $story->stripe->paymentIntents->cancel($id));
                self::look($story, 'after that', $id);
                $story->tell('refund', fn () => $story->stripe->refunds->create(['payment_intent' => $id]));
            },
            'take less than what is on hold' => function (Story $story): void {
                $id = self::hold($story);
                $story->tell('captured', fn () => $story->stripe->paymentIntents->capture($id, ['amount_to_capture' => 400]));
                self::look($story, 'after that', $id);
                $story->tell('part comes back', fn () => $story->stripe->refunds->create(['payment_intent' => $id, 'amount' => 100])->amount);
                $story->tell('the rest comes back', fn () => $story->stripe->refunds->create(['payment_intent' => $id])->amount);
                $story->tell('charge at the end', fn () => $story->stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge']])->latest_charge);
                $story->tell('amounts at the end', fn () => array_column($story->stripe->refunds->all(['payment_intent' => $id])->toArray()['data'], 'amount'));
            },
        ];
    }

    private static function hold(Story $story): string
    {
        $story->followCharges();

        return $story->tell('on hold', fn () => $story->stripe->paymentIntents->create([
            'amount' => 1000, 'currency' => 'gbp', 'description' => 'Tea', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'capture_method' => 'manual',
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
        ]))->id;
    }

    private static function look(Story $story, string $step, string $id): void
    {
        $stripe = $story->stripe;
        $charge = $story->tell("{$step}: charge", fn () => $stripe->paymentIntents->retrieve($id, ['expand' => ['latest_charge.refunds']])->latest_charge);
        $story->tell("{$step}: money of the charge", fn () => $stripe->balanceTransactions->all(['source' => $charge->id]));
        $story->tell("{$step}: refunds of the charge", fn () => $stripe->refunds->all(['charge' => $charge->id]));
        $refunds = $story->tell("{$step}: refunds", fn () => $stripe->refunds->all(['payment_intent' => $id]));
        foreach ($refunds->data as $refund) {
            $story->tell("{$step}: canceled refund", fn () => $stripe->refunds->cancel($refund->id));
            $story->tell("{$step}: named refund", fn () => $stripe->refunds->update($refund->id, ['metadata' => ['order' => '1']]));
            $story->tell("{$step}: refund", fn () => $stripe->refunds->retrieve($refund->id));
            if ($refund->balance_transaction !== null) {
                $story->tell("{$step}: money of the refund", fn () => $stripe->balanceTransactions->retrieve((string) $refund->balance_transaction));
            }
        }
    }
}
