<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Subscription;

/**
 * Stories about credits that pay for usage.
 *
 * No line takes two of them, because Stripe shows several credits of one line in another order each time.
 *
 * @link https://docs.stripe.com/billing/subscriptions/usage-based/billing-credits
 */
final class BillingCreditStories
{
    private const NAME = 'stripe-fake contract test';

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return ! Version::has('Billing\CreditGrant') ? [] : [
            'usage that credits pay for' => function (Story $story): void {
                $stripe = $story->stripe;
                [$subscription, $prices] = self::subscribe($story, [100, 33], ['default_tax_rates' => [$story->taxRate()]]);
                $customer = (string) $subscription->customer;
                $ofPrice = Version::isBefore('2025-02-24.acacia') ? [] : [self::credit($story, $customer, 1500, ['applicability_config' => ['scope' => ['prices' => [['id' => $prices[0]]]]]])];
                $second = self::credit($story, $customer, 200, $ofPrice === [] ? [] : ['priority' => 60, 'applicability_config' => ['scope' => ['prices' => [['id' => $prices[1]]]]]]);
                self::use($story, $subscription);
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                foreach ([...$ofPrice, $second] as $place => $grant) {
                    $story->tell("balance {$place}", fn () => $stripe->billing->creditBalanceSummary->retrieve(['customer' => $customer, 'filter' => ['type' => 'credit_grant', 'credit_grant' => $grant]]));
                    $story->tell("movements {$place}", fn () => $stripe->billing->creditBalanceTransactions->all(['customer' => $customer, 'credit_grant' => $grant]));
                    $story->tell("taken back {$place}", fn () => $stripe->billing->creditGrants->voidGrant($grant));
                    $stripe->billing->creditGrants->expire($grant);
                    $story->tell("ended {$place}", fn () => self::movements($story, $customer, ['credit_grant' => $grant]));
                }
                $invoice = $stripe->invoices->retrieve((string) $stripe->subscriptions->retrieve($subscription->id)->latest_invoice);
                $story->tell('credit note', fn () => self::withoutTimes($stripe->creditNotes->preview(['invoice' => $invoice->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $invoice->lines->data[1]->id, 'quantity' => 5]]])->toArray()));
            },
            'credits of an invoice that becomes void' => function (Story $story): void {
                $stripe = $story->stripe;
                [$subscription] = self::subscribe($story, [100], ['collection_method' => 'send_invoice', 'days_until_due' => 30] + (Version::isBefore('2025-03-31.basil') ? ['coupon' => $story->coupon(['percent_off' => 10])] : ['discounts' => [['coupon' => $story->coupon(['percent_off' => 10])]]]));
                $customer = (string) $subscription->customer;
                self::credit($story, $customer, 300);
                self::use($story, $subscription);
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                $story->tell('void', function () use ($stripe, $subscription): array { // Without its times, because the clock of Stripe is an hour ahead.
                    $invoice = $stripe->invoices->voidInvoice((string) $stripe->subscriptions->retrieve($subscription->id)->latest_invoice)->toArray();

                    return [$invoice['status'], $invoice['subtotal'], $invoice['total'], array_map(array_keys(...), $invoice['total_pretax_credit_amounts'] ?? [])];
                });
                $story->tell('balance', fn () => $stripe->billing->creditBalanceSummary->retrieve(['customer' => $customer, 'filter' => ['type' => 'applicability_scope', 'applicability_scope' => ['price_type' => 'metered']]]));
                $story->tell('movements', fn () => self::movements($story, $customer));
            },
        ];
    }

    /**
     * The clock of Stripe is an hour further than the fake, which moves the subscription and not its customer.
     *
     * @param  array<string, mixed>  $more
     * @return list<array{string, string, int}>
     */
    private static function movements(Story $story, string $customer, array $more = []): array
    {
        return array_map(function ($movement): array {
            $moved = $movement->credit ?? $movement->debit;

            return [$movement->type, $moved->type, $moved->amount->monetary->value];
        }, $story->stripe->billing->creditBalanceTransactions->all($more + ['customer' => $customer])->data);
    }

    /**
     * @param  array<string, mixed>  $note
     * @return list<mixed>
     */
    private static function withoutTimes(array $note): array
    {
        $credits = fn (array $of): array => array_map(fn (array $one): array => [$one['amount'], $one['type'], isset($one['credit_balance_transaction'])], $of['pretax_credit_amounts']);

        return [$note['subtotal'], $note['total'], $note['total_excluding_tax'], $note['out_of_band_amount'], $credits($note), $note['lines']['data'][0]['amount'], $credits($note['lines']['data'][0])];
    }

    /**
     * @param  list<int>  $amounts  What each metered price asks for one call.
     * @param  array<string, mixed>  $more
     * @return array{Subscription, list<string>}
     */
    private static function subscribe(Story $story, array $amounts, array $more): array
    {
        $stripe = $story->stripe;
        $meter = $stripe->billing->meters->create(['display_name' => self::NAME, 'event_name' => 'stripe_fake_'.bin2hex(random_bytes(4)), 'default_aggregation' => ['formula' => 'sum']])->id;
        $story->remove(fn () => $stripe->billing->meters->deactivate($meter));
        $prices = array_map(fn (int $amount): string => SubscriptionScenarios::price($stripe, ['unit_amount' => $amount, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter]]), $amounts);

        return [$stripe->subscriptions->create($more + ['customer' => $story->customer(hasClock: true), 'items' => array_map(fn (string $price): array => ['price' => $price], $prices)]), $prices];
    }

    /** @param  array<string, mixed>  $more */
    private static function credit(Story $story, string $customer, int $amount, array $more = []): string
    {
        return $story->stripe->billing->creditGrants->create($more + ['customer' => $customer, 'category' => 'paid', 'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'gbp', 'value' => $amount]], 'applicability_config' => ['scope' => ['price_type' => 'metered']]])->id;
    }

    private static function use(Story $story, Subscription $subscription): void
    {
        $billing = $story->stripe->billing;
        $customer = (string) $subscription->customer;
        $meter = (string) $subscription->items->data[0]->price->recurring?->meter;
        $billing->meterEvents->create(['event_name' => $billing->meters->retrieve($meter)->event_name, 'payload' => ['stripe_customer_id' => $customer, 'value' => '10'], 'timestamp' => time()]);
        $minute = intdiv(time(), 60) * 60;
        for ($try = 0; $story->isReal() && $try < 60; $try++) { // The clock has to stand still until Stripe has counted it.
            sleep(3);
            $sums = $billing->meters->allEventSummaries($meter, ['customer' => $customer, 'start_time' => $minute - 300, 'end_time' => $minute + 300])->data;
            if (array_sum(array_column($sums, 'aggregated_value')) > 0) {
                sleep(20); // Invoices can come after the summaries.
                break;
            }
        }
    }
}
