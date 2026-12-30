<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;

/** Stories about quotes, which become an invoice or a subscription when the customer accepts them. */
final class QuoteStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'quote for a plan' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = SubscriptionScenarios::price($stripe);
                $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price, 'quantity' => 2]], 'metadata' => ['a' => 'b'], 'header' => 'Hello', 'footer' => 'Bye', 'description' => 'For you']))->id;
                $story->tell('found', fn () => $stripe->quotes->retrieve($id, ['expand' => ['line_items']]));
                $line = $story->tell('lines', fn () => $stripe->quotes->allLineItems($id))->data[0]->id;
                $story->tell('changed', fn () => $stripe->quotes->update($id, ['line_items' => [['id' => $line, 'quantity' => 3]], 'metadata' => ['c' => 'd'], 'header' => '', 'subscription_data' => ['description' => 'Pro']]));
                $story->tell('lines after that', fn () => $stripe->quotes->allLineItems($id));
                $story->tell('accepted too early', fn () => $stripe->quotes->accept($id));
                $story->tell('open', fn () => $stripe->quotes->finalizeQuote($id));
                $story->tell('changed when open', fn () => $stripe->quotes->update($id, ['metadata' => ['e' => 'f']]));
                $story->tell('lines when open', fn () => $stripe->quotes->update($id, ['line_items' => [['price' => $price, 'quantity' => 9]]]));
                $story->tell('finalized again', fn () => $stripe->quotes->finalizeQuote($id));
                $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                PlanStories::look($story, 'after that', (string) $quote->subscription);
                $story->tell('accepted again', fn () => $stripe->quotes->accept($id));
                $story->tell('canceled after that', fn () => $stripe->quotes->cancel($id));
            },
            'quote for one payment' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price]], 'collection_method' => 'send_invoice', 'invoice_settings' => ['days_until_due' => 10]]))->id;
                $story->tell('upfront', fn () => $stripe->quotes->allComputedUpfrontLineItems($id));
                $story->tell('open', fn () => $stripe->quotes->finalizeQuote($id, ['expires_at' => time() + 5 * 86400]));
                $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                $story->tell('invoice', fn () => $stripe->invoices->retrieve((string) $quote->invoice));
            },
            'quote for a plan with a fee' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $rate = $story->taxRate();
                $coupon = $story->coupon(['percent_off' => 10]);
                $price = SubscriptionScenarios::price($stripe);
                $once = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price], ['price' => $once, 'quantity' => 2]], 'default_tax_rates' => [$rate], 'discounts' => [['coupon' => $coupon]]]))->id;
                $story->tell('upfront', fn () => $stripe->quotes->allComputedUpfrontLineItems($id));
                $story->tell('in parts', fn () => $stripe->quotes->retrieve($id, ['expand' => ['total_details.breakdown', 'computed.upfront.line_items']]));
                $stripe->quotes->finalizeQuote($id);
                $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                PlanStories::look($story, 'after that', (string) $quote->subscription);
            },
            ...(Version::isBefore('2023-10-16') ? [] : [
                'quote with discounts on its lines' => self::reducedLines([]),
                'quote with discounts on its lines that starts later' => self::reducedLines(['effective_date' => time() + 5 * 86400]),
                'quote for one payment with a discount on a line' => function (Story $story): void {
                    $stripe = $story->stripe;
                    $customer = $story->customer();
                    $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                    $other = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 700, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                    $reduced = ['discounts' => [['coupon' => $story->coupon(['percent_off' => 30, 'duration' => 'once'])], ['coupon' => $story->coupon(['amount_off' => 100, 'currency' => 'gbp', 'duration' => 'once'])]]];
                    $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price] + $reduced, ['price' => $other, 'quantity' => 2]]]))->id;
                    $line = $story->tell('lines', fn () => $stripe->quotes->allLineItems($id, ['expand' => ['data.discounts']]))->data[0]->id;
                    $story->tell('more of it', fn () => $stripe->quotes->update($id, ['line_items' => [['id' => $line, 'quantity' => 3]]]));
                    $stripe->quotes->finalizeQuote($id);
                    $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                    $story->tell('invoice', fn () => $stripe->invoices->retrieve((string) $quote->invoice));
                    $story->tell('one price twice', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price], ['price' => $price, 'quantity' => 2]]]));
                    $story->tell('without it', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price, 'discounts' => '']]]));
                    $story->tell('unknown coupon', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => $price, 'discounts' => [['coupon' => 'unknown']]]]]));
                },
            ]),
            'quote with a trial' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => SubscriptionScenarios::price($stripe)]], 'subscription_data' => ['trial_period_days' => 14]]))->id;
                $stripe->quotes->finalizeQuote($id);
                $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                PlanStories::look($story, 'after that', (string) $quote->subscription);
            },
            'quote that starts later' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => SubscriptionScenarios::price($stripe)]], 'subscription_data' => ['effective_date' => time() + 10 * 86400]]))->id;
                $stripe->quotes->finalizeQuote($id);
                $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                $story->tell('schedule', fn () => $stripe->subscriptionSchedules->retrieve((string) $quote->subscription_schedule));
            },
            'cancel and revise a quote' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $id = $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => SubscriptionScenarios::price($stripe)]]])->id;
                $story->tell('revision of a draft', fn () => $stripe->quotes->create(['from_quote' => ['quote' => $id, 'is_revision' => true]]));
                $story->tell('copy', fn () => $stripe->quotes->create(['from_quote' => ['quote' => $id]]));
                $stripe->quotes->finalizeQuote($id);
                $story->tell('revision', fn () => $stripe->quotes->create(['from_quote' => ['quote' => $id, 'is_revision' => true]]));
                $story->tell('canceled', fn () => $stripe->quotes->cancel($id));
                $story->tell('canceled again', fn () => $stripe->quotes->cancel($id));
                $story->tell('all canceled', fn () => $stripe->quotes->all(['customer' => $customer, 'status' => 'canceled']));
                $story->tell('all', fn () => count($stripe->quotes->all(['customer' => $customer])->data));
            },
            'quote without a customer' => function (Story $story): void {
                $stripe = $story->stripe;
                $id = $story->tell('created', fn () => $stripe->quotes->create(['line_items' => [['price' => SubscriptionScenarios::price($stripe)]]]))->id;
                $story->tell('finalized', fn () => $stripe->quotes->finalizeQuote($id));
                $empty = $story->tell('empty', fn () => $stripe->quotes->create());
                $customer = $story->customer();
                $story->tell('for a customer', fn () => $stripe->quotes->update($id, ['customer' => $customer]));
                $story->tell('open', fn () => $stripe->quotes->finalizeQuote($id));
                $stripe->quotes->update($empty->id, ['customer' => $customer]);
                $story->tell('nothing in it', fn () => $stripe->quotes->finalizeQuote($empty->id));
            },
            'quote whose first invoice becomes final' => function (Story $story): void {
                self::acceptedAndLater($story, 'pm_card_visa');
            },
            'quote whose first payment fails' => function (Story $story): void {
                self::acceptedAndLater($story, 'pm_card_chargeCustomerFail');
            },
            'quote with a trial that goes on' => function (Story $story): void {
                self::acceptedAndLater($story, 'pm_card_visa', ['subscription_data' => ['trial_period_days' => 14]]);
            },
            'quote with a card that is declined' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer('pm_card_chargeCustomerFail');
                $id = $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => SubscriptionScenarios::price($stripe)]]])->id;
                $stripe->quotes->finalizeQuote($id);
                $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
                if ($quote !== null) {
                    PlanStories::look($story, 'after that', (string) $quote->subscription);
                }
            },
            'quote with mistakes' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $price = SubscriptionScenarios::price($stripe);
                $yearly = SubscriptionScenarios::price($stripe, ['recurring' => ['interval' => 'year']]);
                $dollars = SubscriptionScenarios::price($stripe, ['currency' => 'usd']);
                foreach ([
                    'unknown customer' => ['customer' => 'cus_doesNotExist'],
                    'unknown price' => ['line_items' => [['price' => 'price_doesNotExist']]],
                    'no price' => ['line_items' => [['quantity' => 2]]],
                    'other currency' => ['line_items' => [['price' => $price], ['price' => $dollars]]],
                    'two intervals' => ['line_items' => [['price' => $price], ['price' => $yearly]]],
                    'expired' => ['expires_at' => time() - 86400],
                    'days without invoices' => ['collection_method' => 'charge_automatically', 'invoice_settings' => ['days_until_due' => 5]],
                    'invoices without days' => ['collection_method' => 'send_invoice', 'line_items' => [['price' => $price]]],
                    'unknown quote' => ['from_quote' => ['quote' => 'qt_doesNotExist']],
                ] as $name => $params) {
                    $story->tell($name, fn () => $stripe->quotes->create($params + ['customer' => $customer]));
                }
                $story->tell('unknown', fn () => $stripe->quotes->retrieve('qt_doesNotExist'));
                $story->tell('unknown to accept', fn () => $stripe->quotes->accept('qt_doesNotExist'));
                $story->tell('unknown lines', fn () => $stripe->quotes->allLineItems('qt_doesNotExist'));
            },
        ];
    }

    /**
     * A plan with a discount for one invoice, and a plan with a lasting one. With the flexible billing mode also a discount on the fee, and one on all of it.
     *
     * @param  array<string, mixed>  $data
     */
    private static function reducedLines(array $data): Closure
    {
        return function (Story $story) use ($data): void {
            $stripe = $story->stripe;
            $customer = $story->customer(hasClock: true);
            $quarter = $story->coupon(['percent_off' => 25, 'duration' => 'forever']);
            $once = $story->coupon(['amount_off' => 300, 'currency' => 'gbp', 'duration' => 'once']);
            $fee = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'stripe-fake contract test']])->id;
            // With several lasting discounts, the classic billing mode sends customer.discount.updated as if one became another. The fake does not.
            $whole = Version::isBefore('2025-09-30.clover') ? [] : ['discounts' => [['coupon' => $story->coupon(['percent_off' => 10, 'duration' => 'forever'])]]];
            $id = $story->tell('created', fn () => $stripe->quotes->create(['customer' => $customer, 'subscription_data' => $data, 'line_items' => [
                ['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 2000]), 'quantity' => 2, 'discounts' => [['coupon' => $once]]],
                ['price' => $fee] + ($whole === [] ? [] : ['discounts' => [['coupon' => $quarter]]]),
                ['price' => SubscriptionScenarios::price($stripe, ['unit_amount' => 5000]), 'discounts' => [['coupon' => $quarter]]],
            ]] + $whole))->id;
            $story->tell('lines', fn () => $stripe->quotes->allLineItems($id, ['expand' => ['data.discounts']]));
            $story->tell('upfront', fn () => $stripe->quotes->allComputedUpfrontLineItems($id));
            $stripe->quotes->finalizeQuote($id);
            $quote = $story->tell('accepted', fn () => $stripe->quotes->accept($id));
            if ($quote->subscription_schedule !== null) {
                $schedule = $story->tell('schedule', fn () => $stripe->subscriptionSchedules->retrieve((string) $quote->subscription_schedule));
                $story->timeReaches((int) $schedule->phases[0]->start_date + 7200, $schedule->id, fn (ScheduleTimes $times) => $times->starts());
                ScheduleStories::look($story, 'started', $schedule->id);

                return;
            }
            PlanStories::look($story, 'after that', (string) $quote->subscription);
            $story->periodEnds((string) $quote->subscription, fn (SubscriptionTimes $times) => $times->renews());
            PlanStories::look($story, 'renewed', (string) $quote->subscription);
        };
    }

    /** @param  array<string, mixed>  $params */
    private static function acceptedAndLater(Story $story, string $card, array $params = []): void
    {
        $stripe = $story->stripe;
        $customer = $story->customer($card, hasClock: true);
        $id = $stripe->quotes->create(['customer' => $customer, 'line_items' => [['price' => SubscriptionScenarios::price($stripe)]]] + $params)->id;
        $stripe->quotes->finalizeQuote($id);
        $subscription = (string) $stripe->quotes->accept($id)->subscription;
        $story->daysPass(1, $subscription);
        PlanStories::look($story, 'a day later', $subscription);
    }
}
