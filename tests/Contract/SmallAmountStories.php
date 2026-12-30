<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\SubscriptionTimes;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;
use Stripe\StripeClient;

/**
 * Stories about amounts that are too small or too large to charge, and about invoices that Stripe carries over because they are too small.
 *
 * They are in pounds, because the smallest charge in another currency depends on the account.
 */
final class SmallAmountStories
{
    private const TOO_MUCH = 1_000_000_000_000;

    private const MUG = ['currency' => 'gbp', 'product_data' => ['name' => CatalogueScenarios::NAME]];

    private const THANKS = ['success_url' => 'https://shop.test/thanks'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::payments(), ...self::invoices(), ...self::subscriptions(), ...self::largeSubscriptions()];
    }

    /** @return array<string, Closure(Story): void> In each billing mode that the version knows. */
    private static function largeSubscriptions(): array
    {
        $stories = [];
        foreach (Version::isBefore('2025-06-30.basil') ? [''] : ['classic', 'flexible'] as $mode) {
            $extra = $mode === '' ? [] : ['billing_mode' => ['type' => $mode]];
            $stories['subscribe for the most that Stripe charges'.($mode === '' ? '' : ", {$mode}")] = function (Story $story) use ($extra): void {
                $subscriptions = $story->stripe->subscriptions;
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 90_909_090_909, 'recurring' => ['interval' => 'year']]);
                $create = fn (int $quantity, array $more = []): Closure => fn () => $subscriptions->create($more + $extra + ['customer' => $customer, 'items' => [['price' => $price, 'quantity' => $quantity]]]);
                $story->tell('too much', $create(12));
                $story->tell('too much to pay later', $create(12, ['payment_behavior' => 'default_incomplete']));
                $subscription = $story->tell('the most', $create(11));
                $change = fn (int $quantity, string $prorations): Closure => fn () => $subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => $quantity]], 'proration_behavior' => $prorations]);
                $story->tell('changed to too much', $change(24, 'always_invoice'));
                PlanStories::look($story, 'as it was', $subscription->id);
                $story->daysPass(100, $subscription->id);
                $story->tell('less of it', $change(5, 'create_prorations'));
                PlanStories::look($story, 'after that', $subscription->id);
            };
            $stories['renew for more than Stripe charges'.($mode === '' ? '' : ", {$mode}")] = function (Story $story) use ($extra): void {
                $customer = $story->customer(hasClock: true);
                $price = SubscriptionScenarios::price($story->stripe, ['unit_amount' => 90_909_090_909, 'recurring' => ['interval' => 'month']]);
                $subscription = $story->tell('created', fn () => $story->stripe->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => $price, 'quantity' => 12]], 'trial_period_days' => 3]));
                $story->periodEnds($subscription->id, fn (SubscriptionTimes $times) => $times->trialEnds(), hoursLater: 1);
                PlanStories::look($story, 'after the trial', $subscription->id);
                $invoice = $story->stripe->invoices->all(['customer' => $customer, 'limit' => 1])->data[0]->id;
                $story->tell('its invoice', fn () => $story->stripe->invoices->retrieve($invoice));
                $story->tell('final after all', fn () => $story->stripe->invoices->finalizeInvoice($invoice));
                $story->stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice, 'amount' => -1_000_000_000_000, 'currency' => 'gbp', 'description' => 'Less']);
                $story->tell('final when it is less', fn () => $story->stripe->invoices->finalizeInvoice($invoice));
                PlanStories::look($story, 'after that', $subscription->id);
            };
            $stories['count sums that are too large'.($mode === '' ? '' : ", {$mode}")] = function (Story $story) use ($extra): void {
                $subscriptions = $story->stripe->subscriptions;
                $customer = $story->customer(hasClock: true);
                [$price, $other, $free] = array_map(fn (int $amount): string => SubscriptionScenarios::price($story->stripe, ['unit_amount' => $amount, 'recurring' => ['interval' => 'month']]), [99_999_999_999_999, 100, 0]);
                $create = fn (array $items): Closure => fn () => $subscriptions->create($extra + ['customer' => $customer, 'items' => $items, 'trial_period_days' => 3]);
                $story->tell('the most', $create([['price' => $price]]));
                $story->tell('twice as much', $create([['price' => $price, 'quantity' => 2]]));
                $story->tell('too much together', $create([['price' => $price], ['price' => $other]]));
                $story->tell('very many for nothing', $create([['price' => $free, 'quantity' => 1_000_000_000_000_000]]));
                $story->tell('more than can be counted', $create([['price' => $free, 'quantity' => '9223372036854775808']]));
                $few = $story->tell('few', $create([['price' => $other]]));
                $story->tell('changed to too many', fn () => $subscriptions->update($few->id, ['items' => [['id' => $few->items->data[0]->id, 'quantity' => 1_000_000_000_000]]]));
                $item = fn (int $amount): Closure => fn () => $story->stripe->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp']);
                $story->tell('the most for once', $item(99_999_999_999_999));
                $story->tell('too much for once', $item(100_000_000_000_000));
            };
        }

        return $stories;
    }

    /** @return array<string, Closure(Story): void> */
    private static function payments(): array
    {
        return [
            'payment that is too small or too large' => function (Story $story): void {
                $payments = $story->stripe->paymentIntents;
                $create = fn (int $amount, array $extra = []): Closure => fn () => $payments->create($extra + ['amount' => $amount, 'currency' => 'gbp']);
                foreach (['nothing' => 0, 'too small' => 29, 'too large' => self::TOO_MUCH] as $step => $amount) {
                    $story->tell($step, $create($amount));
                }
                $story->tell('too small to confirm', $create(29, ['confirm' => true]));
                $story->tell('too small off session', $create(29, ['off_session' => true]));
                $story->tell('too small for an unknown customer', $create(29, ['customer' => 'cus_doesNotExist']));
                $story->tell('too small for an unknown card', $create(29, ['payment_method' => 'pm_doesNotExist']));
                $story->tell('too small without a return_url', $create(29, ['confirm' => true, 'payment_method' => 'pm_card_visa']));
                $story->tell('too small for the card of a customer', $create(29, ['payment_method' => $story->stripe->customers->allPaymentMethods($story->customer())->data[0]->id]));
                $id = $story->tell('smallest', $create(30))->id;
                foreach (['changed to nothing' => 0, 'changed to too little' => 29, 'changed to too much' => self::TOO_MUCH, 'changed to the most' => self::TOO_MUCH - 1] as $step => $amount) {
                    $story->tell($step, fn () => $payments->update($id, ['amount' => $amount]));
                }
                $story->tell('unchanged', fn () => $payments->update($id, ['description' => 'Large']));
                $story->remove(fn () => $payments->cancel($id));
                $charge = fn (int $amount): Closure => fn () => @$story->stripe->charges->create(['amount' => $amount, 'currency' => 'gbp', 'source' => 'tok_visa']);
                $story->tell('charge that is too small', $charge(29));
                $story->tell('charge that is too large', $charge(self::TOO_MUCH));
                $story->tell('charge that is too small in capitals', fn () => @$story->stripe->charges->create(['amount' => 29, 'currency' => 'GBP', 'source' => 'tok_visa']));
                $story->tell('too small in capitals', $create(29, ['currency' => 'GBP']));
                $inCapitals = $story->tell('smallest in capitals', $create(30, ['currency' => 'GBP']));
                $story->tell('changed in capitals', fn () => $payments->update($inCapitals->id, ['amount' => 29, 'currency' => 'GBP']));
                $story->tell('too large in yen', $create(self::TOO_MUCH, ['currency' => 'JPY']));
                $story->remove(fn () => $payments->cancel($inCapitals->id));
            },
            'capture that is too small' => function (Story $story): void {
                $payments = $story->stripe->paymentIntents;
                $id = $payments->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'capture_method' => 'manual', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
                $story->tell('too small', fn () => $payments->capture($id, ['amount_to_capture' => 29]));
                $story->tell('after that', fn () => $payments->retrieve($id));
                $story->tell('smallest', fn () => $payments->capture($id, ['amount_to_capture' => 30]));
            },
            'checkout that is too small' => function (Story $story): void {
                $stripe = $story->stripe;
                $line = fn (int $amount, int $quantity = 1): array => [['price_data' => ['unit_amount' => $amount] + self::MUG, 'quantity' => $quantity]];
                $create = fn (array $params): Closure => fn () => $stripe->checkout->sessions->create($params + ['mode' => 'payment'] + self::THANKS);
                $story->tell('too small', $create(['line_items' => $line(29)]));
                $story->tell('enough together', $create(['line_items' => $line(10, 3)]));
                $story->tell('too small after a discount', $create(['line_items' => $line(1000), 'discounts' => [['coupon' => $story->coupon(['amount_off' => 990, 'currency' => 'gbp', 'duration' => 'once'])]]]));
                foreach (['link that is too small' => false, 'link for a subscription that is too small' => true] as $step => $isMonthly) {
                    $price = self::price($story, 29, $isMonthly);
                    $story->tell($step, fn () => $stripe->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]]]));
                }
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function invoices(): array
    {
        return [
            'invoices that are too small one after another' => function (Story $story): void {
                $customer = $story->customer();
                foreach (['first' => 10, 'second' => 15, 'third' => 20] as $step => $amount) {
                    $invoice = self::invoice($story, $customer, $amount);
                    $story->tell("{$step} is final", fn () => $story->stripe->invoices->finalizeInvoice($invoice->id));
                    if ($amount === 20) {
                        $story->tell("{$step} is paid", fn () => $story->stripe->invoices->pay($invoice->id));
                    }
                }
                self::balance($story, 'at the end', $customer);
            },
            'pay a draft that is too small' => function (Story $story): void {
                $customer = $story->customer(null);
                $invoice = self::invoice($story, $customer, 10);
                $story->tell('paid', fn () => $story->stripe->invoices->pay($invoice->id));
                $story->tell('void', fn () => $story->stripe->invoices->voidInvoice($invoice->id));
                $story->tell('credited', fn () => $story->stripe->creditNotes->create(['invoice' => $invoice->id, 'amount' => 10]));
                self::balance($story, 'at the end', $customer);
            },
            'send an invoice that is too small' => function (Story $story): void {
                $customer = $story->customer(null);
                $invoice = self::invoice($story, $customer, 10, ['collection_method' => 'send_invoice', 'days_until_due' => 30]);
                $story->tell('sent', fn () => $story->stripe->invoices->sendInvoice($invoice->id));
                self::balance($story, 'at the end', $customer);
            },
            'credit that leaves too little of an invoice' => function (Story $story): void {
                $customer = $story->customer();
                $story->stripe->customers->createBalanceTransaction($customer, ['amount' => -990, 'currency' => 'gbp']);
                $invoice = self::invoice($story, $customer, 1000);
                $story->tell('final', fn () => $story->stripe->invoices->finalizeInvoice($invoice->id));
                self::balance($story, 'at the end', $customer);
            },
            'credit note that leaves too little of an invoice' => function (Story $story): void {
                $customer = $story->customer();
                $invoice = self::invoice($story, $customer, 1000);
                $story->stripe->invoices->finalizeInvoice($invoice->id);
                $story->tell('credited', fn () => $story->stripe->creditNotes->create(['invoice' => $invoice->id, 'amount' => 990]));
                $story->tell('after that', fn () => $story->stripe->invoices->retrieve($invoice->id));
                $story->tell('its payment', fn () => $story->stripe->paymentIntents->all(['customer' => $customer]));
                $story->tell('paid', fn () => $story->stripe->invoices->pay($invoice->id));
                self::balance($story, 'at the end', $customer);
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function subscriptions(): array
    {
        return [
            'subscription that is too small to charge' => function (Story $story): void {
                $customer = $story->customer(hasClock: true);
                $id = self::subscribe($story, 'created', $customer)->id;
                $story->tell('next invoice', fn () => self::nextInvoice($story->stripe, $id));
                foreach (['first', 'second', 'third'] as $period) {
                    $story->periodEnds($id, fn ($times) => $times->renews());
                    PlanStories::look($story, $period, $id);
                }
                self::balance($story, 'at the end', $customer);
            },
            'small subscription without a card' => function (Story $story): void {
                $customer = $story->customer(null);
                self::subscribe($story, 'incomplete', $customer, ['payment_behavior' => 'default_incomplete']);
                $story->tell('no card', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => self::price($story, 10)]]]));
                self::balance($story, 'at the end', $customer);
            },
            'change of a plan that is too small to charge' => function (Story $story): void {
                $customer = $story->customer(hasClock: true);
                $subscription = self::subscribe($story, 'created', $customer, amount: 1000);
                $dearer = self::price($story, 1015);
                foreach (['always_invoice', 'none'] as $how) {
                    $story->tell("changed with {$how}", fn () => $story->stripe->subscriptions->update($subscription->id, ['proration_behavior' => $how, 'items' => [['id' => $subscription->items->data[0]->id, 'price' => $dearer]]]));
                }
                PlanStories::look($story, 'changed', $subscription->id);
                $story->tell('next invoice', fn () => self::nextInvoice($story->stripe, $subscription->id));
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                PlanStories::look($story, 'renewed', $subscription->id);
                self::balance($story, 'at the end', $customer);
            },
            'checkout for a subscription that is too small to charge' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = $story->customer(null);
                $price = self::price($story, 10);
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'subscription', 'customer' => $customer, 'line_items' => [['price' => $price, 'quantity' => 1]]] + self::THANKS))->id;
                if (Version::isBefore('2025-03-31.basil')) {
                    return; // The page of Stripe test mode has an error of its own then.
                }
                $story->completes($id);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['subscription', 'invoice', 'customer']]), fn ($session): bool => $session->status === 'complete'));
                self::balance($story, 'at the end', $customer);
            },
        ];
    }

    /** @param  array<string, mixed>  $extra */
    private static function invoice(Story $story, string $customer, int $amount, array $extra = []): Invoice
    {
        $story->stripe->invoiceItems->create(['customer' => $customer, 'amount' => $amount, 'currency' => 'gbp', 'description' => 'Work']);

        return $story->tell("draft for {$amount}", fn () => $story->stripe->invoices->create($extra + ['customer' => $customer, 'pending_invoice_items_behavior' => 'include']));
    }

    /** @param  array<string, mixed>  $extra */
    private static function subscribe(Story $story, string $step, string $customer, array $extra = [], int $amount = 10): mixed
    {
        $price = self::price($story, $amount);
        $subscription = $story->tell($step, fn () => $story->stripe->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => $price]]]));
        PlanStories::look($story, $step, $subscription->id);

        return $subscription;
    }

    /** A price that can no longer be used after the story. */
    private static function price(Story $story, int $amount, bool $isMonthly = true): string
    {
        $price = $story->stripe->prices->create(['unit_amount' => $amount] + ($isMonthly ? ['recurring' => ['interval' => 'month']] : []) + self::MUG);
        $story->remove(fn () => $story->stripe->products->update((string) $price->product, ['active' => false, 'default_price' => '']));
        $story->remove(fn () => $story->stripe->prices->update($price->id, ['active' => false]));

        return $price->id;
    }

    private static function nextInvoice(StripeClient $stripe, string $subscription): Invoice
    {
        return Version::isBefore('2025-03-31.basil') ? $stripe->invoices->upcoming(['subscription' => $subscription]) : $stripe->invoices->createPreview(['subscription' => $subscription]);
    }

    private static function balance(Story $story, string $step, string $customer): void
    {
        $story->tell("{$step}: customer", fn () => $story->stripe->customers->retrieve($customer));
        $story->tell("{$step}: balance", fn () => $story->stripe->customers->allBalanceTransactions($customer));
    }
}
