<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\CheckoutPage;
use JonoBuilds\StripeFake\ScheduleTimes;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\StripeClient;

/**
 * Stories about automatic tax. Stripe tells them only in an account with Stripe Tax and a registration in the United Kingdom, and in no other country.
 *
 * No two lines of one invoice have the same tax, because Stripe does not say which of them takes what rounding leaves.
 *
 * @link https://docs.stripe.com/tax/set-up
 */
final class AutomaticTaxStories
{
    private const ON = ['automatic_tax' => ['enabled' => true]];

    private const OFF = ['automatic_tax' => ['enabled' => false]];

    private const LEEDS = ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB'];

    private const BERLIN = ['line1' => 'Hauptstr. 1', 'city' => 'Berlin', 'postal_code' => '10115', 'country' => 'DE'];

    /** Whether an account can tell these stories. */
    public static function canBeTold(StripeClient $stripe): bool
    {
        $ask = fn (string $path, array $params = []): array => $stripe->request('get', "/v1/tax/{$path}", $params, [])->toArray(); // Older releases have no method for it.

        return $ask('settings')['status'] === 'active' && array_column($ask('registrations', ['status' => 'active', 'limit' => 100])['data'], 'country') === ['GB'];
    }

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return array_map(fn (Closure $tell): Closure => function (Story $story) use ($tell): void {
            $story->inTheFake(fn (StripeFake $fake) => $fake->chargesTax(20, country: 'GB'));
            $tell($story);
        }, self::stories());
    }

    /** @return array<string, Closure(Story): void> */
    private static function stories(): array
    {
        return [
            'invoice with automatic tax' => function (Story $story): void {
                $customer = self::customer($story);
                $id = self::invoice($story, $customer, [1500, 700, 333]);
                $story->tell('changed', fn () => $story->stripe->invoices->update($id, ['description' => 'Work']));
                $story->tell('final', fn () => $story->stripe->invoices->finalizeInvoice($id));
                $story->tell('off when final', fn () => $story->stripe->invoices->update($id, ['automatic_tax' => ['enabled' => false]]));
                $story->tell('paid', fn () => $story->stripe->invoices->pay($id));
            },
            'invoice with automatic tax inside the price' => function (Story $story): void {
                $customer = self::customer($story);
                $id = self::invoice($story, $customer, [1500, 999, 700], 'inclusive', ['discounts' => [['coupon' => $story->coupon(['percent_off' => 25])]]]);
                $story->tell('final', fn () => $story->stripe->invoices->finalizeInvoice($id));
            },
            'invoice with automatic tax and no address' => function (Story $story): void {
                $customer = self::customer($story, null);
                $id = self::invoice($story, $customer, [1000]);
                $story->tell('not final', fn () => $story->stripe->invoices->finalizeInvoice($id));
                $story->tell('still a draft', fn () => $story->stripe->invoices->retrieve($id));
                $story->stripe->customers->update($customer, ['address' => self::LEEDS]);
                $story->tell('after the address', fn () => $story->stripe->invoices->retrieve($id)->total);
                $story->tell('final', fn () => $story->stripe->invoices->finalizeInvoice($id));
            },
            'invoices without automatic tax to pay' => function (Story $story): void {
                $customer = self::customer($story, self::BERLIN);
                self::invoice($story, $customer, [1000], step: 'elsewhere');
                foreach (['exempt', 'reverse'] as $exempt) {
                    $story->stripe->customers->update($customer, ['address' => self::LEEDS, 'tax_exempt' => $exempt]);
                    self::invoice($story, $customer, [1000], step: $exempt);
                }
            },
            'what does not go with automatic tax' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = self::customer($story);
                $rate = $story->taxRate();
                $price = self::price($story);
                $silent = self::price($story, ['tax_behavior' => 'unspecified']);
                $story->tell('invoice with rates', fn () => $stripe->invoices->create(self::ON + ['customer' => $customer, 'default_tax_rates' => [$rate]]));
                $story->tell('subscription with rates', fn () => $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => $price]], 'default_tax_rates' => [$rate]]));
                $story->tell('item with rates', fn () => $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => $price, 'tax_rates' => [$rate]]]]));
                $story->tell('price that does not say', fn () => $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => $silent]]]));
                $stripe->customers->update($customer, ['address' => '']);
                $story->tell('nowhere', fn () => $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => $price]]]));
            },
            'subscribe with automatic tax' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = self::customer($story, hasClock: true);
                $id = $story->tell('subscribed', fn () => $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => self::price($story)]]]))->id;
                PlanStories::look($story, 'subscribed', $id);
                $story->tell('without the address', fn () => $stripe->customers->update($customer, ['address' => '']));
                $story->daysPass(10, $id);
                $item = $stripe->subscriptions->retrieve($id)->items->data[0]->id;
                $story->tell('dearer', fn () => $stripe->subscriptions->update($id, ['items' => [['id' => $item, 'price' => self::price($story, ['unit_amount' => 3000])]], 'proration_behavior' => 'always_invoice']));
                PlanStories::look($story, 'dearer', $id);
                $story->periodEnds($id, fn ($subscription) => $subscription->renews());
                PlanStories::look($story, 'renewed', $id);
            },
            'renew with automatic tax after the address has gone' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = self::customer($story, hasClock: true);
                $id = $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => self::price($story)]]])->id;
                $stripe->customers->update($customer, ['address' => '', 'tax' => ['validate_location' => 'deferred']]);
                $story->periodEnds($id, fn ($subscription) => $subscription->renews());
                $story->tell('renewed', fn () => $stripe->subscriptions->retrieve($id));
                PlanStories::look($story, 'renewed', $id);
                $story->tell('on again', fn () => $stripe->subscriptions->update($id, self::ON));
            },
            'where a customer is' => function (Story $story): void {
                $customer = self::customer($story);
                $look = fn (string $step) => $story->tell($step, fn () => $story->stripe->customers->retrieve($customer, ['expand' => ['tax']]));
                $look('in Leeds');
                foreach (['in Berlin' => ['address' => self::BERLIN], 'sent to Leeds' => ['shipping' => ['name' => 'Sam', 'address' => self::LEEDS]], 'nowhere' => ['shipping' => '', 'address' => ['country' => 'US']]] as $step => $change) {
                    $story->stripe->customers->update($customer, $change);
                    $look($step);
                }
                $story->tell('checked', fn () => $story->stripe->customers->update($customer, ['tax' => ['validate_location' => 'immediately']]));
            },
            'credit an invoice with automatic tax' => function (Story $story): void {
                $stripe = $story->stripe;
                $id = self::invoice($story, self::customer($story), [1500, 700]);
                $stripe->invoices->finalizeInvoice($id);
                $lines = $stripe->invoices->retrieve($id)->lines->data;
                $story->tell('credited', fn () => $stripe->creditNotes->create(['invoice' => $id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $lines[0]->id, 'amount' => 333]]]));
                $story->tell('left', fn () => $stripe->invoices->retrieve($id));
            },
            'checkout with automatic tax and shipping' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = self::customer($story);
                $post = fn (int $amount, string $behaviour): array => ['shipping_rate_data' => ['display_name' => "Post {$amount}", 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => $amount, 'currency' => 'gbp'], 'tax_behavior' => $behaviour]];
                $id = $story->tell('created', fn () => $sessions->create(self::page($story) + ['customer' => $customer, 'invoice_creation' => ['enabled' => true], 'shipping_options' => [$post(300, 'exclusive')]]))->id;
                $story->tell('in parts', fn () => $sessions->retrieve($id, ['expand' => ['total_details.breakdown', 'line_items.data.taxes', 'shipping_cost.taxes']]));
                $story->completes($id);
                $story->tell('paid', fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['payment_intent', 'invoice']]), fn ($session): bool => $session->invoice !== null));
                $story->tell('inside the price', fn () => $sessions->create(self::page($story) + ['customer' => $customer, 'shipping_options' => [$post(300, 'inclusive')]]));
            },
            'checkout that asks where to tax' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(self::page($story) + ['customer' => self::customer($story, null), 'customer_update' => ['address' => 'auto']]))->id;
                $story->changesPage('address', $id, ['tax_region' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']], fn (CheckoutPage $page) => null);
                $story->completes($id);
                $story->tell('paid', fn () => $sessions->retrieve($id, ['expand' => ['payment_intent']]));
            },
            'subscribe in checkout with automatic tax' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $id = $story->tell('created', fn () => $sessions->create(['mode' => 'subscription', 'line_items' => [['price' => self::price($story), 'quantity' => 2]]] + self::page($story) + ['customer' => self::customer($story)]))->id;
                $story->completes($id);
                $subscription = $story->tell('paid', fn () => $sessions->retrieve($id))->subscription;
                $story->tell('subscription', fn () => $story->stripe->subscriptions->retrieve($subscription));
                PlanStories::look($story, 'first', $subscription);
            },
            'checkout that cannot tax' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = self::customer($story, null);
                $story->tell('nowhere', fn () => $sessions->create(self::page($story) + ['customer' => $customer]));
                $story->tell('setup', fn () => $sessions->create(self::ON + ['mode' => 'setup', 'currency' => 'gbp', 'success_url' => 'https://example.com']));
                $story->tell('sent elsewhere', fn () => $sessions->create(self::page($story) + ['customer' => $customer, 'customer_update' => ['address' => 'auto'], 'shipping_address_collection' => ['allowed_countries' => ['GB']]]));
                $story->tell('post that does not say', fn () => $sessions->create(self::page($story) + ['shipping_options' => [['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => 300, 'currency' => 'gbp']]]]]));
            },
            'quote with automatic tax' => function (Story $story): void {
                $quotes = $story->stripe->quotes;
                $customer = self::customer($story, null);
                $line = ['line_items' => [['price' => self::price($story), 'quantity' => 1]]];
                $id = $story->tell('created', fn () => $quotes->create(self::ON + $line + ['customer' => $customer]))->id;
                $story->tell('not final', fn () => $quotes->finalizeQuote($id));
                $story->stripe->customers->update($customer, ['address' => self::LEEDS]);
                $story->tell('final', fn () => $quotes->finalizeQuote($id));
                $subscription = $story->tell('accepted', fn () => $quotes->accept($id))->subscription;
                PlanStories::look($story, 'accepted', $subscription);
            },
            'quote with automatic tax that starts later' => function (Story $story): void {
                $quotes = $story->stripe->quotes;
                $customer = self::customer($story, hasClock: true);
                $id = $quotes->create(self::ON + ['customer' => $customer, 'line_items' => [['price' => self::price($story), 'quantity' => 1]], 'subscription_data' => ['effective_date' => $start = time() + 5 * 86400]])->id;
                $quotes->finalizeQuote($id);
                $schedule = (string) $story->tell('accepted', fn () => $quotes->accept($id))->subscription_schedule;
                ScheduleStories::look($story, 'waiting', $schedule);
                $story->timeReaches($start + 7200, $schedule, fn (ScheduleTimes $times) => $times->starts());
                ScheduleStories::look($story, 'started', $schedule);
            },
            'schedule that switches tax off and on' => function (Story $story): void {
                $schedules = $story->stripe->subscriptionSchedules;
                $customer = self::customer($story, hasClock: true);
                $price = self::price($story);
                $id = $story->tell('created', fn () => $schedules->create(['customer' => $customer, 'start_date' => 'now', 'default_settings' => self::ON, 'phases' => [
                    ScheduleStories::phase($price), ScheduleStories::phase(self::price($story, ['unit_amount' => 2500]), self::OFF), ScheduleStories::phase($price, self::ON),
                ]]))->id;
                ScheduleStories::look($story, 'first', $id);
                foreach (['off', 'on', 'over'] as $step) {
                    $story->phaseEnds($id, fn (ScheduleTimes $times) => $times->phaseEnds());
                    ScheduleStories::look($story, $step, $id);
                }
            },
            'schedule from a taxed subscription' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = self::customer($story, hasClock: true);
                $subscription = $stripe->subscriptions->create(self::ON + ['customer' => $customer, 'items' => [['price' => $price = self::price($story)]]])->id;
                $schedule = $story->tell('created', fn () => $stripe->subscriptionSchedules->create(['from_subscription' => $subscription]));
                $first = ['items' => [['price' => $price, 'quantity' => 1]], 'start_date' => $schedule->phases[0]->start_date, 'end_date' => $schedule->phases[0]->end_date];
                $story->daysPass(1, $subscription);
                $story->tell('switched off by itself', fn () => $stripe->subscriptions->update($subscription, self::OFF));
                $story->tell('off', fn () => $stripe->subscriptionSchedules->retrieve($schedule->id));
                $story->daysPass(1, $subscription);
                $story->tell('from the start', fn () => $stripe->subscriptionSchedules->update($schedule->id, ['phases' => [$first]]));
                $first['start_date'] = $stripe->subscriptionSchedules->retrieve($schedule->id)->phases[1]->start_date;
                $story->tell('on for all', fn () => $stripe->subscriptionSchedules->update($schedule->id, ['default_settings' => self::ON, 'phases' => [$first, ScheduleStories::phase($price)]]));
                $story->tell('on', fn () => $stripe->subscriptions->retrieve($subscription));
                $story->tell('off again', fn () => $stripe->subscriptions->update($subscription, self::OFF));
                ScheduleStories::look($story, 'at last', $schedule->id);
            },
            'taxed schedule after the address has gone' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = self::customer($story, hasClock: true);
                $id = $stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'default_settings' => self::ON, 'phases' => [
                    ScheduleStories::phase(self::price($story), [Version::isBefore('2025-07-30.basil') ? 'iterations' : 'duration' => Version::isBefore('2025-07-30.basil') ? 2 : ['interval' => 'month', 'interval_count' => 2]]),
                ]])->id;
                $subscription = (string) $stripe->subscriptionSchedules->retrieve($id)->subscription;
                $stripe->customers->update($customer, ['address' => '', 'tax' => ['validate_location' => 'deferred']]);
                $story->periodEnds($subscription, fn ($times) => $times->renews());
                ScheduleStories::look($story, 'renewed', $id);
            },
            'refuse automatic tax in a schedule' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = self::customer($story);
                $rate = $story->taxRate();
                $price = self::price($story);
                $silent = SubscriptionScenarios::price($stripe);
                $create = fn (string $step, array $phases, array $more = []) => $story->tell($step, fn () => $stripe->subscriptionSchedules->create($more + ['customer' => $customer, 'start_date' => 'now', 'default_settings' => self::ON, 'phases' => $phases]));
                $create('price that does not say', [ScheduleStories::phase($silent)]);
                $create('in a later phase', [ScheduleStories::phase($price), ScheduleStories::phase($silent)]);
                $create('that starts later', [ScheduleStories::phase($silent)], ['start_date' => time() + 5 * 86400]);
                $create('with rates', [ScheduleStories::phase($price, ['default_tax_rates' => [$rate]])]);
                $create('with rates on an item', [['items' => [['price' => $price, 'tax_rates' => [$rate]]]] + ScheduleStories::phase($price)]);
                $create('with rates and switched off', [ScheduleStories::phase($price, ['default_tax_rates' => [$rate]] + self::OFF)]);
                $plain = $create('without', [ScheduleStories::phase($silent)], ['default_settings' => self::OFF])->id;
                $story->tell('switched on', fn () => $stripe->subscriptionSchedules->update($plain, ['default_settings' => self::ON]));
                $stripe->customers->update($customer, ['address' => '']);
                $create('nowhere', [ScheduleStories::phase($price)], ['start_date' => time() + 5 * 86400]);
                $create('nowhere in a later phase', [ScheduleStories::phase($price), ScheduleStories::phase($price, self::ON)], ['default_settings' => self::OFF]);
            },
            'preview automatic tax' => function (Story $story): void {
                $customer = self::customer($story);
                $items = [['price' => self::price($story)]];
                $preview = fn (string $step, array $given) => $story->tell($step, fn () => Version::isBefore('2024-06-20')
                    ? $story->stripe->invoices->upcoming($given + self::ON + ['subscription_items' => $items])
                    : $story->stripe->invoices->createPreview($given + self::ON + ['subscription_details' => ['items' => $items]]));
                $preview('in Leeds', ['customer' => $customer]);
                $preview('in Berlin', ['customer' => $customer, 'customer_details' => ['address' => self::BERLIN]]);
                $preview('exempt', ['customer' => $customer, 'customer_details' => ['tax_exempt' => 'exempt']]);
                $story->stripe->customers->update($customer, ['address' => '']);
                $preview('nowhere', ['customer' => $customer]);
            },
        ];
    }

    /** @param  array<string, string>|null  $address */
    private static function customer(Story $story, ?array $address = self::LEEDS, bool $hasClock = false): string
    {
        $customer = $story->customer(hasClock: $hasClock);
        if ($address !== null) {
            $story->stripe->customers->update($customer, ['address' => $address]);
        }

        return $customer;
    }

    /** @param  array<string, mixed>  $params */
    private static function price(Story $story, array $params = []): string
    {
        $price = SubscriptionScenarios::price($story->stripe, $params + ['tax_behavior' => 'exclusive', 'product_data' => ['name' => CatalogueScenarios::NAME, 'tax_code' => 'txcd_10000000']]);
        $story->remove(function () use ($story, $price): void { // Stripe does not deactivate the default price of a product that is active.
            $story->stripe->products->update((string) $story->stripe->prices->retrieve($price)->product, ['active' => false]);
            $story->stripe->prices->update($price, ['active' => false]);
        });

        return $price;
    }

    /** @return array<string, mixed> */
    private static function page(Story $story): array
    {
        return self::ON + [
            'mode' => 'payment', 'success_url' => 'https://example.com',
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'tax_behavior' => 'exclusive', 'product_data' => ['name' => 'stripe-fake contract test', 'tax_code' => 'txcd_99999999']]]],
        ];
    }

    /**
     * @param  list<int>  $amounts
     * @param  array<string, mixed>  $more
     */
    private static function invoice(Story $story, string $customer, array $amounts, string $behaviour = 'exclusive', array $more = [], string $step = 'with items'): string
    {
        $id = $story->stripe->invoices->create($more + self::ON + ['customer' => $customer, 'auto_advance' => false])->id;
        foreach ($amounts as $amount) {
            $story->stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $id, 'currency' => 'gbp', 'amount' => $amount, 'tax_behavior' => $behaviour, 'tax_code' => 'txcd_10000000']);
        }
        $story->tell($step, fn () => $story->stripe->invoices->retrieve($id));

        return $id;
    }
}
