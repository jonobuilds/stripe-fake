<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use Stripe\Payout;

/** Stories about payouts of a connected account to Stripe's test bank accounts, some of which send the money back. */
final class PayoutSandboxStories
{
    private const BANKS = ['noAccount', 'accountClosed', 'insufficientFunds', 'debitNotAuthorized', 'invalidCurrency'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (self::BANKS as $bank) {
            $stories["payout: to a bank account that fails with {$bank}"] = function (Story $story) use ($bank): void {
                $id = self::seller($story);
                $its = ['stripe_account' => $id];
                $of = $story->stripe->payouts;
                $to = $story->stripe->accounts->createExternalAccount($id, ['external_account' => "btok_us_verified_{$bank}"])->id;
                $payout = $story->tell('made', fn () => $of->create(['amount' => 1000, 'currency' => 'usd', 'destination' => $to] + ($bank === 'noAccount' ? ['description' => 'Tea money'] : []), $its));
                $failed = self::end($story, $payout->id, $its);
                $story->tell('failed', fn () => $failed);
                $story->tell('its money', fn () => $story->stripe->balanceTransactions->all(['limit' => 2], $its));
                $story->tell('the bank account', fn () => $story->stripe->accounts->retrieveExternalAccount($id, $to));
                $story->tell('the account', fn () => $story->stripe->accounts->retrieve($id)->payouts_enabled);
                $story->tell('again', fn () => $of->create(['amount' => 1000, 'currency' => 'usd', 'destination' => $to], $its));
                $story->tell('cancelled', fn () => $of->cancel($payout->id, [], $its));
            };
        }

        return $stories + [
            'payout: paid and reversed' => function (Story $story): void { // Stripe pays at once in test mode, so none can be cancelled.
                $id = self::seller($story);
                $its = ['stripe_account' => $id];
                $of = $story->stripe->payouts;
                $story->tell('too much', fn () => $of->create(['amount' => 90000, 'currency' => 'usd'], $its));
                $story->tell('another currency', fn () => $of->create(['amount' => 1000, 'currency' => 'eur'], $its));
                $payout = $story->tell('made', fn () => $of->create(['amount' => 2000, 'currency' => 'usd', 'metadata' => ['a' => 'b']], $its));
                $paid = self::end($story, $payout->id, $its);
                $story->tell('paid', fn () => $paid);
                $story->tell('cancelled too late', fn () => $of->cancel($payout->id, [], $its));
                $back = $of->reverse($payout->id, ['metadata' => ['c' => 'd']], $its);
                $story->tell('money back', fn () => $story->stripe->balanceTransactions->all(['limit' => 2], $its));
                $story->tell('the first of them', fn () => $of->retrieve($payout->id, [], $its));
                $story->tell('reversed again', fn () => $of->reverse($payout->id, [], $its));
                $reversed = self::end($story, $back->id, $its);
                $story->tell('reversed', fn () => $reversed);
                $story->tell('expanded', fn () => $of->retrieve($payout->id, ['expand' => ['balance_transaction']], $its));
            },
        ];
    }

    /** Stripe looks at one that only gets transfers at once, so each story has its own. */
    private static function seller(Story $story): string
    {
        $stripe = $story->stripe;
        $story->leavesOutEvents();
        $story->leavesOutTimes();
        $id = AccountSandboxStories::create($stripe, [
            'type' => 'custom', 'country' => 'US', 'business_type' => 'individual', 'capabilities' => ['transfers' => ['requested' => true]], 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen'],
            'business_profile' => ['url' => 'https://accessible.stripe.com'], 'tos_acceptance' => ['date' => $story->start, 'ip' => '8.8.8.8'], 'external_account' => 'btok_us_verified',
            'settings' => ['payouts' => ['schedule' => ['interval' => 'manual']]],
        ])->id;
        $story->remove(fn () => $stripe->accounts->delete($id));
        $stripe->paymentIntents->create([
            'amount' => 50000, 'currency' => 'usd', 'confirm' => true, 'payment_method' => 'pm_card_bypassPending', 'transfer_data' => ['destination' => $id],
            'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'],
        ]);
        $story->soon(fn () => $stripe->balance->retrieve([], ['stripe_account' => $id]), fn ($balance): bool => $balance->available[0]->amount === 50000, 40);

        return $id;
    }

    /** @param  array<string, string>  $its */
    private static function end(Story $story, string $payout, array $its): Payout
    {
        $story->inTheFake(fn ($fake) => $fake->timePasses('1 day'));

        return $story->soon(fn () => $story->stripe->payouts->retrieve($payout, [], $its), fn (Payout $one): bool => in_array($one->status, ['failed', 'paid'], true), 60);
    }
}
