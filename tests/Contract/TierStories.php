<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\StripeClient;
use Stripe\Subscription;

/** Stories about prices whose cost changes with the quantity: tiers and packages. */
final class TierStories
{
    private const NAME = 'stripe-fake contract test';

    private const TIERS = [['up_to' => 5, 'unit_amount' => 500, 'flat_amount' => 1000], ['up_to' => 10, 'unit_amount' => 400, 'flat_amount' => 2000], ['up_to' => 'inf', 'unit_amount' => 300]];

    private const GRADUATED = ['billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => self::TIERS];

    private const VOLUME = ['tiers_mode' => 'volume'] + self::GRADUATED;

    private const PACKAGES = ['unit_amount' => 1000, 'transform_quantity' => ['divide_by' => 10, 'round' => 'up']];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::prices(), ...self::invoices(), ...self::changes(), ...self::sales(), ...self::uses()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function prices(): array
    {
        return [
            'tiered prices' => self::story(function (Story $story, Closure $price, string $product): void {
                $prices = $story->stripe->prices;
                $graduated = $story->tell('graduated', fn () => $price(self::GRADUATED));
                $story->tell('with its tiers', fn () => $prices->retrieve($graduated->id, ['expand' => ['tiers']]));
                $story->tell('as a plan', fn () => $story->stripe->plans->retrieve($graduated->id));
                $story->tell('as a plan with its tiers', fn () => $story->stripe->plans->retrieve($graduated->id, ['expand' => ['tiers']]));
                $story->tell('volume', fn () => $price(self::VOLUME + ['expand' => ['tiers']]));
                $story->tell('fractions', fn () => $price(['tiers' => [['up_to' => 3, 'unit_amount_decimal' => '0.50'], ['up_to' => 'inf', 'flat_amount_decimal' => '10.0']], 'expand' => ['tiers']] + self::GRADUATED));
                $packages = $story->tell('packages', fn () => $price(self::PACKAGES));
                $story->tell('packages as a plan', fn () => $story->stripe->plans->retrieve($packages->id));
                $story->tell('packages for one payment', fn () => $price(['recurring' => null, 'unit_amount' => 5, 'transform_quantity' => ['divide_by' => 3, 'round' => 'down']]));
                $story->tell('no tiers to show', fn () => $prices->retrieve($packages->id, ['expand' => ['tiers']]));
                $story->tell('all', fn () => $prices->all(['product' => $product, 'expand' => ['data.tiers']]));
                $plan = $story->tell('plan', fn () => $story->stripe->plans->create(['currency' => 'gbp', 'interval' => 'month', 'product' => $product, 'expand' => ['tiers']] + self::GRADUATED));
                $packagePlan = $story->tell('plan of packages', fn () => $story->stripe->plans->create(['currency' => 'gbp', 'interval' => 'month', 'product' => $product, 'amount' => 500, 'transform_usage' => ['divide_by' => 10, 'round' => 'up']]));
                foreach ([$plan, $packagePlan] as $made) {
                    $story->remove(fn () => $prices->update($made->id, ['active' => false]));
                }
                $story->tell('ignored without the scheme', fn () => $price(['billing_scheme' => null, 'unit_amount' => 100, 'expand' => ['tiers']] + self::GRADUATED));
                $story->tell('renamed', fn () => $prices->update($graduated->id, ['nickname' => 'Seats', 'expand' => ['tiers']]));
            }),
            'mistakes in tiers' => self::story(function (Story $story, Closure $price, string $product): void {
                $end = ['up_to' => 'inf', 'unit_amount' => 1];
                foreach ([
                    'for one payment' => ['recurring' => null],
                    'without tiers' => ['tiers' => null],
                    'without a mode' => ['tiers_mode' => null],
                    'another mode' => ['tiers_mode' => 'other'],
                    'another scheme' => ['billing_scheme' => 'other'],
                    'per unit' => ['billing_scheme' => 'per_unit', 'unit_amount' => 1],
                    'per unit with a mode' => ['billing_scheme' => 'per_unit', 'unit_amount' => 1, 'tiers' => null],
                    'per unit without an amount' => ['billing_scheme' => 'per_unit', 'tiers' => null, 'tiers_mode' => null],
                    'without a scheme or an amount' => ['billing_scheme' => null],
                    'with an amount' => ['unit_amount' => 1],
                    'with packages' => ['transform_quantity' => ['divide_by' => 10, 'round' => 'up']],
                    'no end' => ['tiers' => [['up_to' => 5, 'unit_amount' => 1], ['up_to' => 10, 'unit_amount' => 1]]],
                    'end in the middle' => ['tiers' => [$end, ['up_to' => 10, 'unit_amount' => 1]]],
                    'wrong order' => ['tiers' => [['up_to' => 10, 'unit_amount' => 1], ['up_to' => 5, 'unit_amount' => 1], $end]],
                    'up to nothing' => ['tiers' => [['up_to' => 0, 'unit_amount' => 1], $end]],
                    'up to a word' => ['tiers' => [['up_to' => 'many', 'unit_amount' => 1], $end]],
                    'up to where' => ['tiers' => [['unit_amount' => 1], $end]],
                    'no amount' => ['tiers' => [['up_to' => 5], $end]],
                    'two amounts' => ['tiers' => [['up_to' => 5, 'unit_amount' => 1, 'unit_amount_decimal' => '1'], $end]],
                    'negative amount' => ['tiers' => [['up_to' => 5, 'flat_amount' => -1], $end]],
                    'fraction of a flat amount' => ['tiers' => [['up_to' => 5, 'flat_amount_decimal' => '10.4'], $end]],
                    'two ends' => ['tiers' => [$end, $end]],
                    'the same border twice' => ['tiers' => [['up_to' => 5, 'unit_amount' => 1], ['up_to' => 5, 'unit_amount' => 1], $end]],
                    'empty tiers' => ['tiers' => ''],
                    'unknown part' => ['tiers' => [['up_to' => 5, 'unit_amount' => 1, 'other' => 1], $end]],
                ] as $mistake => $change) {
                    $story->tell($mistake, fn () => $price($change + self::GRADUATED));
                }
                foreach (['one' => ['divide_by' => 1, 'round' => 'up'], 'other rounding' => ['divide_by' => 2, 'round' => 'nearest'], 'no rounding' => ['divide_by' => 2], 'no number' => ['round' => 'up'], 'nothing' => '', 'a fraction' => ['divide_by' => '2.5', 'round' => 'up'], 'a word' => ['divide_by' => 'ten', 'round' => 'up']] as $mistake => $given) {
                    $story->tell("packages of {$mistake}", fn () => $price(['transform_quantity' => $given] + self::PACKAGES));
                }
                $story->tell('a plan with packages', fn () => $story->stripe->plans->create(['currency' => 'gbp', 'interval' => 'month', 'product' => $product, 'transform_usage' => ['divide_by' => 10, 'round' => 'up']] + self::GRADUATED));
                $customer = $story->customer(null);
                $story->tell('inside a subscription', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price_data' => ['currency' => 'gbp', 'product' => $product, 'recurring' => ['interval' => 'month'], 'tiers' => self::TIERS]]]]));
                $story->tell('packages inside a subscription', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price_data' => ['currency' => 'gbp', 'product' => $product, 'recurring' => ['interval' => 'month']] + self::PACKAGES]]]));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function invoices(): array
    {
        $flat = ['tiers' => [['up_to' => 5, 'flat_amount' => 700], ['up_to' => 10, 'unit_amount' => 0, 'flat_amount' => 0], ['up_to' => 'inf', 'unit_amount_decimal' => '33.3']]];

        return [
            'graduated plan at every border' => self::quantities(self::GRADUATED, [0, 5, 6, 12]),
            'volume plan at every border' => self::quantities(self::VOLUME, [0, 5, 6, 12]),
            'tiers with flat amounts and fractions' => self::quantities($flat + self::GRADUATED, [3, 7, 13]),
            'volume with flat amounts and fractions' => self::quantities($flat + self::VOLUME, [3, 7, 13]),
            'packages rounded up' => self::quantities(self::PACKAGES, [0, 1, 10, 11]),
            'packages rounded down' => self::quantities(['transform_quantity' => ['divide_by' => 10, 'round' => 'down']] + self::PACKAGES, [9, 10, 25]),
            'tiers with a discount' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $percent = $story->coupon(['percent_off' => 15]);
                $amount = $story->coupon(['amount_off' => 1001, 'currency' => 'gbp']);
                $graduated = $price(self::GRADUATED)->id;
                self::subscribe($story, 'of the subscription', $customer, ['items' => [['price' => $graduated, 'quantity' => 12]], ...self::reduced($percent)]);
                self::subscribe($story, 'amount of the subscription', $customer, ['items' => [['price' => $graduated, 'quantity' => 12]], ...self::reduced($amount)]);
                if (! Version::isBefore('2023-10-16')) { // Items have no discounts before.
                    self::subscribe($story, 'of the item', $customer, ['items' => [['price' => $graduated, 'quantity' => 7, 'discounts' => [['coupon' => $percent]]]]]);
                    self::subscribe($story, 'amount of the item', $customer, ['items' => [['price' => $graduated, 'quantity' => 7, 'discounts' => [['coupon' => $amount]]]]]);
                }
            }),
            'tiers with a tax' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $added = $story->taxRate(['percentage' => 17.5]);
                $inside = $story->taxRate(['percentage' => 17.5, 'inclusive' => true]);
                $graduated = $price(self::GRADUATED)->id;
                self::subscribe($story, 'added', $customer, ['items' => [['price' => $graduated, 'quantity' => 12]], 'default_tax_rates' => [$added]]);
                self::subscribe($story, 'inside', $customer, ['items' => [['price' => $graduated, 'quantity' => 12]], 'default_tax_rates' => [$inside]]);
                self::subscribe($story, 'of the item', $customer, ['items' => [['price' => $price(self::VOLUME)->id, 'quantity' => 7, 'tax_rates' => [$inside]]]]);
                self::subscribe($story, 'packages', $customer, ['items' => [['price' => $price(self::PACKAGES)->id, 'quantity' => 17]], 'default_tax_rates' => [$inside]]);
                self::subscribe($story, 'with a discount', $customer, ['items' => [['price' => $graduated, 'quantity' => 7]], 'default_tax_rates' => [$added], ...self::reduced($story->coupon(['percent_off' => 15]))]);
            }),
            'packages for one payment' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $once = $price(['recurring' => null, 'transform_quantity' => ['divide_by' => 10, 'round' => 'down']] + self::PACKAGES)->id;
                self::subscribe($story, 'with a graduated plan', $customer, ['items' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 6]], 'add_invoice_items' => [['price' => $once, 'quantity' => 25]]]);
                $item = $story->tell('item', fn () => $story->stripe->invoiceItems->create(['customer' => $customer, 'quantity' => 25] + (Version::isBefore('2025-03-31.basil') ? ['price' => $once] : ['pricing' => ['price' => $once]])));
                $story->tell('more', fn () => $story->stripe->invoiceItems->update($item->id, ['quantity' => 30]));
                $story->tell('invoice', fn () => $story->stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include', 'default_tax_rates' => [$story->taxRate(['inclusive' => true])]]));
            }),
            'credit for a part of a tier' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $id = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 6], ['price' => $price(self::PACKAGES)->id, 'quantity' => 25]], 'collection_method' => 'send_invoice', 'days_until_due' => 30])->latest_invoice;
                $story->stripe->invoices->finalizeInvoice($id, ['auto_advance' => false]); // Or Stripe sends it a moment later.
                foreach ($story->tell('invoice', fn () => $story->stripe->invoices->retrieve($id))->lines->data as $place => $line) {
                    foreach (['quantity' => 1, 'amount' => 10] as $name => $value) {
                        $story->tell("line {$place} by {$name}", fn () => $story->stripe->creditNotes->preview(['invoice' => $id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $line->id, $name => $value]]]));
                    }
                }
            }),
            'tiers in a trial' => self::changing(['trial_period_days' => 3], self::GRADUATED, 7, function (Story $story, Subscription $subscription): void {
                self::look($story, 'trial', $subscription->id);
                $story->tell('next', fn () => self::preview($story->stripe, $subscription->id));
                $story->periodEnds($subscription->id, fn ($times) => $times->trialEnds());
                self::look($story, 'paid', $subscription->id);
            }),
            'tiers for some days' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer(hasClock: true);
                $now = time();
                $items = ['items' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 7]]];
                self::subscribe($story, 'until another day', $customer, $items + ['billing_cycle_anchor' => $now + 10 * 86400]);
                self::subscribe($story, 'since another day', $customer, $items + ['backdate_start_date' => $now - 10 * 86400]);
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function changes(): array
    {
        $now = ['proration_behavior' => 'always_invoice'];

        return [
            'change the quantity across a tier' => self::changing([], self::GRADUATED, 7, function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                $item = $subscription->items->data[0]->id;
                $story->tell('lines of a preview', fn () => self::preview($story->stripe, $subscription->id, ['items' => [['id' => $item, 'quantity' => 12]]])->lines);
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'quantity' => 12]]]));
                $story->tell('items', fn () => $story->stripe->invoiceItems->all(['customer' => $subscription->customer]));
                $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                self::look($story, 'renewed', $subscription->id);
            }),
            'change between graduated and volume' => self::changing([], self::GRADUATED, 7, function (Story $story, Subscription $subscription, Closure $price) use ($now): void {
                $story->daysPass(10, $subscription->id);
                $item = $subscription->items->data[0]->id;
                $volume = $price(self::VOLUME)->id;
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'price' => $volume, 'quantity' => 7]]] + $now));
                self::look($story, 'paid', $subscription->id);
                $story->tell('fewer', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $item, 'quantity' => 3]]]));
                $story->tell('next', fn () => self::preview($story->stripe, $subscription->id));
            }),
            'end a plan with tiers' => self::changing([], self::GRADUATED, 7, function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                $story->tell('ended', fn () => $story->stripe->subscriptions->cancel($subscription->id, ['prorate' => true, 'invoice_now' => true]));
                self::look($story, 'last', $subscription->id);
            }),
            'change packages' => self::changing([], self::PACKAGES, 10, function (Story $story, Subscription $subscription) use ($now): void {
                $story->daysPass(10, $subscription->id);
                foreach (['one more' => 11, 'in the same package' => 19, 'fewer' => 3] as $step => $quantity) {
                    $story->tell($step, fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => $quantity]]] + $now));
                    self::look($story, "{$step}, invoice", $subscription->id);
                }
            }),
            'change packages with a tax inside' => self::story(function (Story $story, Closure $price) use ($now): void {
                $customer = $story->customer(hasClock: true);
                $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price(self::PACKAGES)->id, 'quantity' => 17]], 'default_tax_rates' => [$story->taxRate(['inclusive' => true])]]);
                $story->daysPass(10, $subscription->id);
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 33]]] + $now));
                self::look($story, 'paid', $subscription->id);
            }),
            'change tiers with a discount' => self::story(function (Story $story, Closure $price) use ($now): void {
                $customer = $story->customer(hasClock: true);
                $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 7]], ...self::reduced($story->coupon(['percent_off' => 15]))]);
                $story->daysPass(10, $subscription->id);
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]]] + $now));
                self::look($story, 'paid', $subscription->id);
            }),
            'start again with tiers' => self::changing([], self::GRADUATED, 7, function (Story $story, Subscription $subscription): void {
                $story->daysPass(10, $subscription->id);
                $story->tell('changed', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 12]], 'billing_cycle_anchor' => Version::isBefore('2026-09-30.endive') ? 'now' : ['type' => 'now']]));
                self::look($story, 'paid', $subscription->id);
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function sales(): array
    {
        return [
            'checkout of tiers and packages' => self::story(function (Story $story, Closure $price): void {
                $story->customer(null);
                $sessions = $story->stripe->checkout->sessions;
                $graduated = $price(self::GRADUATED)->id;
                $once = $price(['recurring' => null, 'transform_quantity' => ['divide_by' => 10, 'round' => 'down']] + self::PACKAGES)->id;
                $basket = fn (string $mode, array $lines): array => ['mode' => $mode, 'success_url' => 'https://example.com', 'line_items' => $lines, 'expand' => ['line_items']];
                $lines = fn (string $step, array $params) => $story->tell($step, fn () => array_map(fn ($line): array => [$line->quantity, $line->amount_subtotal, $line->amount_total, $line->price->tiers_mode, $line->price->unit_amount], $sessions->create($params)->line_items->data));
                $lines('graduated', $basket('subscription', [['price' => $graduated, 'quantity' => 12]]));
                $lines('volume', $basket('subscription', [['price' => $price(self::VOLUME)->id, 'quantity' => 7]]));
                $lines('packages', $basket('payment', [['price' => $once, 'quantity' => 25]]));
                $lines('not even one package', $basket('payment', [['price' => $once, 'quantity' => 9]]));
                $story->tell('tiers for one payment', fn () => $sessions->create($basket('payment', [['price' => $graduated, 'quantity' => 1]])));
            }),
            'quote with tiers and packages' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $quotes = $story->stripe->quotes;
                $once = $price(['recurring' => null] + self::PACKAGES)->id;
                $quote = $quotes->create(['customer' => $customer, 'line_items' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 12], ['price' => $once, 'quantity' => 25]]]);
                $story->tell('sums', fn () => [$quote->amount_total, $quote->computed->recurring?->amount_total, $quote->computed->upfront->amount_total]);
                $quotes->finalizeQuote($quote->id);
                $accepted = $quotes->accept($quote->id);
                self::look($story, 'invoice', (string) $accepted->subscription);
            }),
            'quote for none' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $quotes = $story->stripe->quotes;
                $id = $story->tell('created', fn () => $quotes->create(['customer' => $customer, 'line_items' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 0], ['price' => $price(['recurring' => null, 'unit_amount' => 500])->id, 'quantity' => 0]], 'expand' => ['line_items']]))->id;
                $story->tell('less than none', fn () => $quotes->create(['customer' => $customer, 'line_items' => [['price' => $price(['unit_amount' => 500])->id, 'quantity' => -1]]]));
                $quotes->finalizeQuote($id);
                $accepted = $quotes->accept($id);
                self::look($story, 'invoice', (string) $accepted->subscription);
            }),
            'schedule with tiers' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer(hasClock: true);
                $graduated = $price(self::GRADUATED)->id;
                $phase = fn (int $quantity, int $days): array => ['items' => [['price' => $graduated, 'quantity' => $quantity]], 'end_date' => time() + $days * 86400];
                $schedule = $story->stripe->subscriptionSchedules->create(['customer' => $customer, 'start_date' => 'now', 'phases' => [$phase(7, 10), $phase(12, 60)]]);
                self::look($story, 'first', (string) $schedule->subscription);
                $story->phaseEnds($schedule->id, fn ($times) => $times->phaseEnds());
                self::look($story, 'second', (string) $schedule->subscription);
                $story->tell('items', fn () => $story->stripe->invoiceItems->all(['customer' => $customer]));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function uses(): array
    {
        $prices = [self::GRADUATED, self::VOLUME, self::PACKAGES];

        return [
            'usage that is sold' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer();
                $stripe = $story->stripe;
                $metered = $price(['unit_amount' => 10, 'recurring' => self::meteredBy(self::meter($story))])->id;
                $lines = fn (string $id, ?int $quantity): array => ['line_items' => [['price' => $id] + ($quantity === null ? [] : ['quantity' => $quantity])], 'expand' => ['line_items']];
                foreach (['usage' => $metered, 'seats' => $price(['unit_amount' => 100])->id] as $kind => $id) {
                    foreach (['without a quantity' => null, 'none' => 0, 'one' => 1, 'two' => 2, 'less than none' => -1] as $step => $quantity) {
                        $story->tell("{$kind} in Checkout, {$step}", fn () => $stripe->checkout->sessions->create(['mode' => 'subscription', 'success_url' => 'https://example.com'] + $lines($id, $quantity))->line_items);
                        $quote = $story->tell("{$kind} in a quote, {$step}", fn () => $stripe->quotes->create(['customer' => $customer] + $lines($id, $quantity)));
                        if ($quote !== null) {
                            $story->remove(fn () => $stripe->quotes->cancel($quote->id));
                        }
                        if ($kind === 'usage' || (int) $quantity < 1) {
                            $story->tell("{$kind} in a payment link, {$step}", fn () => $stripe->paymentLinks->create($lines($id, $quantity)));
                        }
                    }
                }
                $quote = $stripe->quotes->create(['customer' => $customer] + $lines($metered, null));
                $kept = $quote->line_items->data[0]->id;
                $story->tell('kept with a quantity', fn () => $stripe->quotes->update($quote->id, ['line_items' => [['id' => $kept, 'quantity' => 1]]]));
                $story->tell('kept', fn () => $stripe->quotes->update($quote->id, ['line_items' => [['id' => $kept]], 'expand' => ['line_items']]));
                $stripe->quotes->finalizeQuote($quote->id);
                $accepted = $stripe->quotes->accept($quote->id);
                $story->tell('subscription', fn () => $stripe->subscriptions->retrieve((string) $accepted->subscription));
                $story->tell('invoices', fn () => $stripe->invoices->all(['customer' => $customer]));
            }),
            'checkout of usage' => self::story(function (Story $story, Closure $price): void {
                $sessions = $story->stripe->checkout->sessions;
                $customer = $story->customer(null);
                $metered = $price(['recurring' => self::meteredBy(self::meter($story))] + self::GRADUATED)->id;
                foreach (['usage alone' => [], 'usage and seats' => [['price' => $price(self::GRADUATED)->id, 'quantity' => 6]]] as $step => $more) {
                    $id = $sessions->create(['mode' => 'subscription', 'customer' => $customer, 'success_url' => 'https://example.com', 'line_items' => [['price' => $metered], ...$more]])->id;
                    $story->completes($id);
                    $story->tell($step, fn () => $story->soon(fn () => $sessions->retrieve($id, ['expand' => ['line_items', 'subscription.latest_invoice']]), fn ($session): bool => $session->status === 'complete'));
                }
            }),
            'usage until another day' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer(hasClock: true);
                $recurring = self::meteredBy(self::meter($story));
                $items = [['price' => $price(['recurring' => $recurring] + self::GRADUATED)->id], ['price' => $price(self::GRADUATED)->id, 'quantity' => 7]];
                $from = ['billing_cycle_anchor' => time() + 10 * 86400] + self::reduced($story->coupon(['percent_off' => 15]));
                foreach (['usage alone' => [$items[0]], 'usage and seats' => $items] as $step => $chosen) {
                    $id = $story->tell($step, fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => $chosen] + $from))->id;
                    $story->tell("{$step}, invoices", fn () => $story->stripe->invoices->all(['subscription' => $id]));
                    $story->tell("{$step}, next", fn () => self::preview($story->stripe, $id));
                }
            }),
            'usage since another day' => self::story(function (Story $story, Closure $price): void {
                $customer = $story->customer(hasClock: true);
                $items = [['price' => $price(['recurring' => self::meteredBy(self::meter($story))] + self::GRADUATED)->id], ['price' => $price(self::GRADUATED)->id, 'quantity' => 7]];
                foreach (['usage alone' => [$items[0]], 'usage and seats' => $items] as $step => $chosen) {
                    $id = $story->tell($step, fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => $chosen, 'backdate_start_date' => time() - 10 * 86400]))->id;
                    $story->tell("{$step}, invoices", fn () => $story->stripe->invoices->all(['subscription' => $id]));
                    $story->tell("{$step}, next", fn () => self::preview($story->stripe, $id));
                }
            }),
            'usage joins a plan' => self::changing([], self::GRADUATED, 7, function (Story $story, Subscription $subscription, Closure $price): void {
                $story->daysPass(10, $subscription->id);
                $metered = $price(['unit_amount' => 10, 'recurring' => self::meteredBy(self::meter($story))])->id;
                $story->tell('joined', fn () => $story->stripe->subscriptions->update($subscription->id, ['items' => [['price' => $metered]], 'proration_behavior' => 'always_invoice']));
                $story->tell('invoices', fn () => $story->stripe->invoices->all(['subscription' => $subscription->id]));
                $story->tell('items', fn () => $story->stripe->invoiceItems->all(['customer' => $subscription->customer]));
            }),
            // The sum of the first price ends in half a penny, which goes up.
            'a lot of usage' => self::use([['unit_amount_decimal' => '0.5'], ['unit_amount_decimal' => '0.040000000001']], 20_000_001, hasMeter: ! Version::isBefore('2025-03-31.basil')),
            ...(Version::isBefore('2025-03-31.basil') ? ['reported usage of tiers and packages' => self::use($prices, 12, hasMeter: false)] : []),
            ...(Version::has('Billing\Meter') ? [
                'metered usage of tiers and packages' => self::use($prices, 12),
                'tiers without any usage' => self::use($prices, 0),
                'metered tiers in a trial' => self::use([self::GRADUATED], 0, more: ['trial_period_days' => 3]),
            ] : []),
        ];
    }

    /**
     * A subscription that is billed by use, whose first period begins and ends in the past. Stripe takes a while to count.
     *
     * @param  list<array<string, mixed>>  $prices  All of them for the same usage.
     * @param  array<string, mixed>  $more
     * @return Closure(Story): void
     */
    private static function use(array $prices, int $quantity, bool $hasMeter = true, array $more = []): Closure
    {
        return self::story(function (Story $story, Closure $price) use ($prices, $quantity, $hasMeter, $more): void {
            $stripe = $story->stripe;
            $clocks = $stripe->testHelpers->testClocks;
            $start = intdiv(time(), 60) * 60 - 8 * 86400;
            $clock = $clocks->create(['frozen_time' => $start, 'name' => self::NAME])->id;
            $story->remove(fn () => $clocks->delete($clock));
            $customer = $stripe->customers->create(['test_clock' => $clock, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa'], 'description' => self::NAME])->id;
            $story->follow($customer);
            $name = 'stripe_fake_'.bin2hex(random_bytes(4));
            $meter = $hasMeter ? self::meter($story, $name) : null;
            $recurring = ['recurring' => self::meteredBy($meter, 'week')];
            $items = array_map(fn (array $params): array => ['price' => $price($recurring + $params)->id], $prices);
            $subscription = $story->tell('created', fn () => $stripe->subscriptions->create(['customer' => $customer, 'items' => $items] + $more));
            $story->tell('first', fn () => $stripe->invoices->all(['subscription' => $subscription->id]));
            $advance = function (int $time) use ($story, $clocks, $clock): void {
                $clocks->advance($clock, ['frozen_time' => $time]);
                do {
                    sleep($story->isReal() ? 2 : 0);
                } while ($clocks->retrieve($clock)->status !== 'ready');
            };
            $advance($start + 86400);
            if ($meter === null) {
                foreach ($subscription->items->data as $item) {
                    $stripe->subscriptionItems->createUsageRecord($item->id, ['quantity' => $quantity, 'timestamp' => $start + 3600]);
                }
            } elseif ($quantity > 0) {
                $stripe->billing->meterEvents->create(['event_name' => $name, 'payload' => ['stripe_customer_id' => $customer, 'value' => (string) $quantity], 'timestamp' => $start + 3600]);
                // Stripe took 45 seconds for the first event of a meter on 2026-12-28.
                for ($tries = 0; $tries < 60 && $story->isReal() && (int) self::preview($stripe, $subscription->id)->lines->data[0]->quantity === 0; $tries++) {
                    sleep(2);
                }
            }
            $story->tell('next', fn () => self::preview($stripe, $subscription->id));
            $advance($start + ($more === [] ? 7 : 3) * 86400 + 7200);
            $story->tell('renewed', fn () => $stripe->invoices->all(['subscription' => $subscription->id, 'limit' => 1]));
            $story->tell('ended', fn () => $stripe->subscriptions->cancel($subscription->id, ['invoice_now' => true, 'prorate' => true]));
            $story->tell('last', fn () => $stripe->invoices->all(['subscription' => $subscription->id, 'limit' => 1]));
        });
    }

    /** The ID of a new meter. Null where a price can still do without one, because usage is reported for an item. */
    private static function meter(Story $story, ?string $event = null): ?string
    {
        if ($event === null && Version::isBefore('2025-03-31.basil')) {
            return null;
        }
        $id = $story->stripe->billing->meters->create(['display_name' => self::NAME, 'event_name' => $event ?? 'stripe_fake_'.bin2hex(random_bytes(4)), 'default_aggregation' => ['formula' => 'sum']])->id;
        $story->remove(fn () => $story->stripe->billing->meters->deactivate($id));

        return $id;
    }

    /** @return array<string, string> */
    private static function meteredBy(?string $meter, string $interval = 'month'): array
    {
        return ['interval' => $interval, 'usage_type' => 'metered'] + ($meter === null ? [] : ['meter' => $meter]);
    }

    /**
     * What a subscription costs at first, for each quantity.
     *
     * @param  array<string, mixed>  $params
     * @param  list<int>  $quantities
     * @return Closure(Story): void
     */
    private static function quantities(array $params, array $quantities): Closure
    {
        return self::story(function (Story $story, Closure $price) use ($params, $quantities): void {
            $customer = $story->customer();
            $id = $price($params)->id;
            foreach ($quantities as $quantity) {
                self::subscribe($story, "quantity {$quantity}", $customer, ['items' => [['price' => $id, 'quantity' => $quantity]]]);
            }
        });
    }

    /**
     * A subscription whose time can pass.
     *
     * @param  array<string, mixed>  $more
     * @param  array<string, mixed>  $params
     * @param  Closure(Story, Subscription, Closure): void  $tell
     * @return Closure(Story): void
     */
    private static function changing(array $more, array $params, int $quantity, Closure $tell): Closure
    {
        return self::story(function (Story $story, Closure $price) use ($more, $params, $quantity, $tell): void {
            $customer = $story->customer(hasClock: true);
            $subscription = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price($params)->id, 'quantity' => $quantity]]] + $more));
            $tell($story, $subscription, $price);
        });
    }

    /**
     * @param  Closure(Story, Closure, string): void  $tell  Given what makes a price, and the ID of its product.
     * @return Closure(Story): void
     */
    private static function story(Closure $tell): Closure
    {
        return function (Story $story) use ($tell): void {
            $product = $story->stripe->products->create(['name' => self::NAME])->id;
            $story->remove(fn () => $story->stripe->products->update($product, ['active' => false]));
            $tell($story, function (array $params) use ($story, $product): mixed {
                $params += ['currency' => 'gbp', 'product' => $product, 'recurring' => ['interval' => 'month']];
                $price = $story->stripe->prices->create(array_filter($params, fn (mixed $value): bool => $value !== null));
                $story->remove(fn () => $story->stripe->prices->update($price->id, ['active' => false]));

                return $price;
            }, $product);
        };
    }

    /** @return array<string, mixed> */
    private static function reduced(string $coupon): array
    {
        return Version::isBefore('2023-10-16') ? ['coupon' => $coupon] : ['discounts' => [['coupon' => $coupon]]];
    }

    /** @param  array<string, mixed>  $params */
    private static function subscribe(Story $story, string $step, string $customer, array $params): void
    {
        $subscription = $story->stripe->subscriptions->create(['customer' => $customer] + $params);
        self::look($story, $step, $subscription->id);
        $story->stripe->subscriptions->cancel($subscription->id, ['prorate' => false]);
    }

    private static function look(Story $story, string $step, string $subscription): void
    {
        $story->tell($step, fn () => $story->stripe->invoices->retrieve((string) $story->stripe->subscriptions->retrieve($subscription)->latest_invoice));
    }

    /** @param  array<string, mixed>  $change */
    private static function preview(StripeClient $stripe, string $subscription, array $change = []): mixed
    {
        return Version::isBefore('2025-03-31.basil')
            ? $stripe->invoices->upcoming(['subscription' => $subscription] + array_combine(array_map(fn (string $name): string => "subscription_{$name}", array_keys($change)), $change))
            : $stripe->invoices->createPreview(['subscription' => $subscription] + ($change === [] ? [] : ['subscription_details' => $change]));
    }
}
