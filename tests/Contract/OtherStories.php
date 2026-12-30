<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Dispute;
use Stripe\StripeClient;
use Stripe\StripeObject;

/** Stories about disputes, usage, credits and the smaller things that an application asks Stripe for. */
final class OtherStories
{
    private const NAME = 'stripe-fake contract test';

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [
            'dispute that is won' => self::ofDispute('pm_card_createDispute', function (Story $story, StripeClient $stripe, string $dispute, string $charge, string $payment): void {
                $story->tell('by payment', fn () => $stripe->disputes->all(['payment_intent' => $payment]));
                $story->tell('by charge', fn () => $stripe->disputes->all(['charge' => $charge]));
                $story->tell('described', fn () => $stripe->disputes->update($dispute, ['evidence' => ['product_description' => 'A mug', 'customer_name' => 'Sam'], 'metadata' => ['a' => 'b'], 'submit' => false]));
                $story->tell('charge', fn () => $stripe->charges->retrieve($charge));
                $story->tell('money', fn () => $stripe->balanceTransactions->all(['source' => $dispute]));
                $story->tell('refused refund', fn () => $stripe->refunds->create(['charge' => $charge]));
                $story->tell('sent', fn () => $stripe->disputes->update($dispute, ['evidence' => ['uncategorized_text' => 'winning_evidence']]));
                sleep($story->isReal() ? 5 : 0); // Stripe is still busy with the evidence.
                $story->tell('won', fn () => $story->soon(fn () => $stripe->disputes->retrieve($dispute), fn (Dispute $now): bool => $now->status === 'won' && count($now->balance_transactions) === 2));
                $story->tell('charge afterwards', fn () => $stripe->charges->retrieve($charge));
                $story->tell('too late', fn () => $stripe->disputes->update($dispute, ['evidence' => ['product_description' => 'Two mugs']]));
                $story->tell('closed too late', fn () => $stripe->disputes->close($dispute));
                $story->tell('refund afterwards', fn () => $stripe->refunds->create(['charge' => $charge, 'amount' => 100]));
            }),
            'dispute that is lost' => self::ofDispute('pm_card_createDisputeProductNotReceived', function (Story $story, StripeClient $stripe, string $dispute, string $charge): void {
                $story->tell('sent', fn () => $stripe->disputes->update($dispute, ['evidence' => ['uncategorized_text' => 'losing_evidence'], 'submit' => true]));
                $story->tell('lost', fn () => $story->soon(fn () => $stripe->disputes->retrieve($dispute), fn (Dispute $now): bool => $now->status === 'lost'));
                $story->tell('charge', fn () => $stripe->charges->retrieve($charge));
                $story->tell('refund afterwards', fn () => $stripe->refunds->create(['charge' => $charge]));
            }),
            'dispute that is accepted' => self::ofDispute('pm_card_createDispute', function (Story $story, StripeClient $stripe, string $dispute): void {
                $story->tell('accepted', fn () => $stripe->disputes->close($dispute));
                $story->tell('again', fn () => $stripe->disputes->close($dispute));
                $story->tell('unknown', fn () => $stripe->disputes->retrieve('dp_doesNotExist'));
            }),
            'question of a bank' => self::ofDispute('pm_card_createDisputeInquiry', function (Story $story, StripeClient $stripe, string $dispute, string $charge): void {
                $story->tell('charge', fn () => $stripe->charges->retrieve($charge));
                $story->tell('refund', fn () => $stripe->refunds->create(['charge' => $charge]));
                $story->tell('afterwards', fn () => $story->soon(fn () => $stripe->disputes->retrieve($dispute), fn (Dispute $now): bool => $now->status !== 'warning_needs_response'));
            }),
            'warning of fraud' => function (Story $story): void {
                $story->followCharges();
                $payment = $story->stripe->paymentIntents->create(self::payment('pm_card_createIssuerFraudRecord'))->id;
                $warnings = $story->soon(fn () => $story->stripe->radar->earlyFraudWarnings->all(['payment_intent' => $payment]), fn ($list): bool => $list->data !== []);
                $story->tell('found', fn () => $warnings);
                $story->tell('one', fn () => $story->stripe->radar->earlyFraudWarnings->retrieve($warnings->data[0]->id));
                $story->tell('refund', fn () => $story->stripe->refunds->create(['payment_intent' => $payment]));
                $story->tell('afterwards', fn () => $story->soon(fn () => $story->stripe->radar->earlyFraudWarnings->retrieve($warnings->data[0]->id), fn ($now): bool => ! $now->actionable));
            },
            'tax ID of a customer' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->customers;
                $id = $story->tell('created', fn () => $of->createTaxId($customer, ['type' => 'gb_vat', 'value' => 'GB123456789']))->id;
                $story->tell('found', fn () => $of->retrieveTaxId($customer, $id));
                $story->tell('verified', fn () => $story->soon(fn () => $of->retrieveTaxId($customer, $id), fn ($now): bool => $now->verification->status !== 'pending'));
                $story->tell('nonsense', fn () => $of->createTaxId($customer, ['type' => 'gb_vat', 'value' => 'nonsense']));
                $story->tell('unknown type', fn () => $of->createTaxId($customer, ['type' => 'nonsense', 'value' => '1']));
                $story->tell('twice', fn () => $of->createTaxId($customer, ['type' => 'gb_vat', 'value' => 'GB123456789']));
                $story->tell('of the customer', fn () => $of->retrieve($customer, ['expand' => ['tax_ids']]));
                $story->tell('invoice', fn () => $story->stripe->invoices->create(['customer' => $customer, 'currency' => 'gbp']));
                $story->tell('removed', fn () => $of->deleteTaxId($customer, $id));
                $story->tell('gone', fn () => $of->retrieveTaxId($customer, $id));
                $story->tell('list', fn () => $of->allTaxIds($customer));
                $story->tell('with the customer', fn () => $of->create(['description' => self::NAME, 'tax_id_data' => [['type' => 'eu_vat', 'value' => 'DE123456789']], 'expand' => ['tax_ids']]));
            },
            'plan' => function (Story $story): void {
                $plans = $story->stripe->plans;
                $made = $story->tell('created', fn () => $plans->create(['amount' => 1500, 'currency' => 'gbp', 'interval' => 'month', 'product' => ['name' => self::NAME], 'nickname' => 'Monthly', 'metadata' => ['a' => 'b']]));
                $story->remove(fn () => $story->stripe->products->update((string) $made->product, ['active' => false]));
                $story->tell('its price', fn () => $story->stripe->prices->retrieve($made->id));
                $story->tell('its product', fn () => $story->stripe->products->retrieve((string) $made->product));
                $story->tell('changed', fn () => $plans->update($made->id, ['nickname' => 'Month', 'active' => false]));
                $story->tell('listed', fn () => $plans->all(['product' => $made->product]));
                $story->tell('inactive', fn () => $plans->all(['product' => $made->product, 'active' => true]));
                $price = $story->stripe->prices->create(['unit_amount' => 900, 'currency' => 'gbp', 'recurring' => ['interval' => 'year'], 'product' => $made->product])->id;
                $story->tell('of a price', fn () => $plans->retrieve($price));
                $customer = $story->customer();
                $story->tell('subscribed', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['plan' => $price]]])->items->data[0]->price->id === $price);
                $story->tell('own ID', fn () => $plans->create(['id' => 'stripe-fake-'.bin2hex(random_bytes(4)), 'amount' => 100, 'currency' => 'gbp', 'interval' => 'week', 'product' => $made->product])->interval);
                $story->tell('no product', fn () => $plans->create(['amount' => 100, 'currency' => 'gbp', 'interval' => 'week']));
                $story->tell('no amount', fn () => $plans->create(['currency' => 'gbp', 'interval' => 'week', 'product' => $made->product]));
                $story->tell('deleted', fn () => $plans->delete($made->id));
                $story->tell('gone', fn () => $plans->retrieve($made->id));
                $story->tell('price gone', fn () => $story->stripe->prices->retrieve($made->id));
            },
            'plan of a subscription' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $tiered = $stripe->prices->create(['currency' => 'gbp', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => self::NAME], 'billing_scheme' => 'tiered', 'tiers_mode' => 'graduated', 'tiers' => [['up_to' => 5, 'unit_amount' => 100], ['up_to' => 'inf', 'unit_amount' => 50]]])->id;
                $meter = Version::isBefore('2023-10-16') ? null : $stripe->billing->meters->create(['display_name' => self::NAME, 'event_name' => 'stripe_fake_'.bin2hex(random_bytes(4)), 'default_aggregation' => ['formula' => 'sum']])->id;
                $meter === null || $story->remove(fn () => $stripe->billing->meters->deactivate($meter));
                $metered = SubscriptionScenarios::price($stripe, ['recurring' => ['interval' => 'month', 'usage_type' => 'metered'] + ($meter === null ? [] : ['meter' => $meter])]);
                $fee = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => self::NAME]])->id;
                foreach (['with a fee' => ['items' => [['price' => SubscriptionScenarios::price($stripe), 'quantity' => 3]], 'add_invoice_items' => [['price' => $fee]]], 'tiered' => ['items' => [['price' => $tiered, 'quantity' => 7]]], 'by usage' => ['items' => [['price' => $metered]]], 'two' => ['items' => [['price' => $tiered], ['price' => $metered]]]] as $name => $params) {
                    $subscription = $stripe->subscriptions->create(['customer' => $customer] + $params);
                    $ofItem = function (StripeObject $of): array {
                        $shown = $of->toArray();
                        $plan = $shown['plan'] ?? null;
                        is_array($plan) && ksort($plan);

                        return [array_key_exists('plan', $shown), $shown['quantity'] ?? null, $plan === null ? null : array_values(array_diff(array_keys($plan), Version::isBefore('2023-10-16') ? ['meter'] : [])), $plan['amount'] ?? null, $plan['tiers_mode'] ?? null, is_array($plan['product'] ?? null)];
                    };
                    $story->tell($name, fn () => [$ofItem($subscription), array_map($ofItem, $subscription->items->data)]);
                    $lines = fn (string ...$more): array => $subscription->latest_invoice === null ? [] : array_map($ofItem, $stripe->invoices->retrieve((string) $subscription->latest_invoice, ['expand' => $more])->lines->data);
                    $story->tell("{$name}, its lines", fn () => $lines());
                    foreach (['plan', 'plan.product', 'plan.tiers', 'items.data.plan.tiers', 'plan.nothing'] as $more) {
                        $story->tell("{$name}, {$more}", function () use ($ofItem, $stripe, $subscription, $more): array {
                            $found = $stripe->subscriptions->retrieve($subscription->id, ['expand' => [$more]]);

                            return array_map($ofItem, [$found, ...$found->items->data]);
                        });
                    }
                    $story->tell("{$name}, plan of its lines", fn () => $lines('lines.data.plan'));
                }
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 100, 'currency' => 'gbp']);
                $story->tell('items', fn () => array_map($ofItem, $stripe->invoiceItems->all(['customer' => $customer, 'expand' => ['data.plan']])->data));
            },
            'file and its link' => function (Story $story): void {
                $made = $story->tell('uploaded', fn () => $story->stripe->files->create(['purpose' => 'dispute_evidence', 'file' => fopen(__DIR__.'/receipt.png', 'r')]));
                if ($made === null) {
                    return;
                }
                $story->tell('found', fn () => $story->stripe->files->retrieve($made->id));
                $link = $story->tell('linked', fn () => $story->stripe->fileLinks->create(['file' => $made->id, 'expires_at' => time() + 86400, 'metadata' => ['a' => 'b']]));
                $story->tell('link found', fn () => $story->stripe->fileLinks->retrieve($link->id));
                $story->tell('links', fn () => $story->stripe->fileLinks->all(['file' => $made->id]));
                $story->tell('with links', fn () => $story->stripe->files->retrieve($made->id));
                $story->tell('expired', fn () => $story->stripe->fileLinks->update($link->id, ['expires_at' => 'now']));
                $story->tell('unknown file', fn () => $story->stripe->files->retrieve('file_doesNotExist'));
                $story->tell('link to nothing', fn () => $story->stripe->fileLinks->create(['file' => 'file_doesNotExist']));
                $story->tell('no purpose', fn () => $story->stripe->files->create(['file' => fopen(__DIR__.'/receipt.png', 'r')]));
            },
            'list of values' => function (Story $story): void {
                $lists = $story->stripe->radar->valueLists;
                $alias = 'stripe_fake_'.bin2hex(random_bytes(4));
                $made = $story->tell('created', fn () => $lists->create(['alias' => $alias, 'name' => self::NAME, 'item_type' => 'email']));
                if ($made === null) {
                    return;
                }
                $story->remove(fn () => $lists->delete($made->id));
                $items = $story->stripe->radar->valueListItems;
                $item = $story->tell('added', fn () => $items->create(['value_list' => $made->id, 'value' => 'sam@example.com']));
                $story->tell('added twice', fn () => $items->create(['value_list' => $made->id, 'value' => 'sam@example.com']));
                $story->tell('nonsense', fn () => $items->create(['value_list' => $made->id, 'value' => 'nonsense']));
                $story->tell('items', fn () => $items->all(['value_list' => $made->id]));
                $story->tell('by value', fn () => $items->all(['value_list' => $made->id, 'value' => 'sam']));
                $story->tell('found', fn () => $lists->retrieve($made->id)->list_items->data[0]->value);
                $story->tell('renamed', fn () => $lists->update($made->id, ['name' => 'Other'])->name);
                $story->tell('by what is in it', fn () => count($lists->all(['contains' => 'sam@example.com', 'alias' => $alias])->data));
                $story->tell('taken', fn () => $lists->create(['alias' => $alias, 'name' => self::NAME]));
                $story->tell('removed', fn () => $items->delete($item->id));
            },
            'test clock' => function (Story $story): void {
                $clocks = $story->stripe->testHelpers->testClocks;
                $made = $story->tell('created', fn () => $clocks->create(['frozen_time' => time(), 'name' => self::NAME]));
                $story->remove(fn () => $clocks->delete($made->id));
                $story->tell('found', fn () => $clocks->retrieve($made->id));
                $story->tell('back in time', fn () => $clocks->advance($made->id, ['frozen_time' => time() - 86400]));
                $story->tell('advancing', fn () => $clocks->advance($made->id, ['frozen_time' => $made->frozen_time + 86400]));
                $story->tell('advanced', fn () => $story->soon(fn () => $clocks->retrieve($made->id), fn ($now): bool => $now->status === 'ready'));
                $story->tell('customer', fn () => $story->stripe->customers->create(['test_clock' => $made->id, 'description' => self::NAME]));
                $story->tell('deleted', fn () => $clocks->delete($made->id));
                $story->tell('gone', fn () => $clocks->retrieve($made->id));
            },
            'clock that moves a subscription on' => function (Story $story): void {
                $clocks = $story->stripe->testHelpers->testClocks;
                $start = time();
                $clock = $clocks->create(['frozen_time' => $start, 'name' => self::NAME])->id;
                $story->remove(fn () => $clocks->delete($clock));
                $advance = function (int $days) use ($story, $clocks, $clock, $start): void {
                    $clocks->advance($clock, ['frozen_time' => $start + $days * 86400]);
                    do {
                        sleep($story->isReal() ? 2 : 0);
                    } while ($clocks->retrieve($clock)->status !== 'ready');
                };
                $product = $story->stripe->products->create(['name' => self::NAME])->id;
                $story->remove(fn () => $story->stripe->products->update($product, ['active' => false]));
                $price = $story->stripe->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => 900, 'recurring' => ['interval' => 'week']])->id;
                $customer = $story->stripe->customers->create(['test_clock' => $clock, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa'], 'description' => self::NAME])->id;
                $new = fn (array $more = []) => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]] + $more)->id;
                $plain = $new();
                $trial = $new(['trial_period_days' => 5]);
                $ending = $new(['cancel_at_period_end' => true]);
                $story->tell('at first', fn () => $story->stripe->subscriptions->retrieve($plain));
                $story->tell('too far', fn () => $clocks->advance($clock, ['frozen_time' => $start + 30 * 86400]));
                $advance(8);
                $states = fn (): array => array_map(fn (string $id): string => $story->stripe->subscriptions->retrieve($id)->status, [$plain, $trial, $ending]);
                $story->tell('states', $states);
                $story->tell('after a week', fn () => $story->stripe->subscriptions->retrieve($plain));
                $invoices = fn (): array => array_map(fn ($invoice): array => [$invoice->billing_reason, $invoice->status, $invoice->total, intdiv($invoice->created - $start + 1800, 3600)], $story->stripe->invoices->all(['customer' => $customer])->data);
                $story->tell('invoices', $invoices);
                $bad = $story->stripe->paymentMethods->attach('pm_card_chargeCustomerFail', ['customer' => $customer])->id;
                $story->stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $bad]]);
                $advance(15);
                $story->tell('declined', $states);
                $story->tell('open invoices', fn (): array => array_map(fn ($invoice): array => [$invoice->status, $invoice->attempt_count], $story->stripe->invoices->all(['subscription' => $plain, 'limit' => 1])->data));
            },
            'cash of a customer' => function (Story $story): void {
                $customer = $story->customer(null);
                $of = $story->stripe->customers;
                $story->tell('empty', fn () => $of->retrieveCashBalance($customer));
                $story->tell('settings', fn () => $of->updateCashBalance($customer, ['settings' => ['reconciliation_mode' => 'manual']]));
                $story->tell('money in', fn () => $story->stripe->testHelpers->customers->fundCashBalance($customer, ['amount' => 5000, 'currency' => 'gbp']));
                $story->tell('filled', fn () => $story->soon(fn () => $of->retrieveCashBalance($customer), fn ($now): bool => $now->available !== null));
                $story->tell('movements', fn () => $of->allCashBalanceTransactions($customer));
                $story->remove(fn () => PaymentStories::spend($story, $customer, 5000));
            },
            'events' => function (Story $story): void {
                $customer = $story->customer(null);
                $events = $story->soon(fn () => $story->stripe->events->all(['type' => 'customer.created', 'created' => ['gte' => time() - 60], 'limit' => 5]), fn ($list): bool => in_array($customer, array_map(fn ($event) => $event->data->object->id, $list->data), true));
                $mine = array_values(array_filter($events->data, fn ($event): bool => $event->data->object->id === $customer))[0];
                $story->tell('fields', fn () => array_keys($mine->toArray()));
                $story->tell('found', fn () => $story->stripe->events->retrieve($mine->id)->id === $mine->id);
                $story->tell('of types', fn () => count($story->stripe->events->all(['types' => ['customer.*'], 'created' => ['gte' => time() - 60]])->data) > 0);
                $story->tell('type and types', fn () => $story->stripe->events->all(['type' => 'customer.created', 'types' => ['customer.updated']]));
                $story->tell('unknown', fn () => $story->stripe->events->retrieve('evt_doesNotExist'));
            },
            'token' => function (Story $story): void {
                $story->tell('code of a card', fn () => $story->stripe->tokens->create(['cvc_update' => ['cvc' => '123']]));
                $story->tell('personal number', fn () => $story->stripe->tokens->create(['pii' => ['id_number' => '000000000']]));
                $story->tell('nothing', fn () => $story->stripe->tokens->create([]));
                $story->tell('test token', fn () => $story->stripe->tokens->retrieve('tok_visa'));
                $story->tell('unknown', fn () => $story->stripe->tokens->retrieve('tok_doesNotExist'));
            },
        ];
        $older = [
            'usage of a subscription' => function (Story $story): void {
                $customer = $story->customer();
                $product = $story->stripe->products->create(['name' => self::NAME])->id;
                $story->remove(fn () => $story->stripe->products->update($product, ['active' => false]));
                $price = $story->stripe->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered']])->id;
                $subscription = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]]));
                if ($subscription === null) {
                    return;
                }
                $item = $subscription->items->data[0]->id;
                $story->tell('reported', fn () => $story->stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 100]));
                $story->tell('more', fn () => $story->stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 5, 'action' => 'increment', 'timestamp' => 'now']));
                $story->tell('sums', fn () => $story->stripe->subscriptionItems->allUsageRecordSummaries($item));
                $story->tell('next invoice', fn () => $story->stripe->invoices->upcoming(['subscription' => $subscription->id])->total);
            },
            'usage that is paid at the renewal' => function (Story $story): void {
                $clocks = $story->stripe->testHelpers->testClocks;
                $start = time();
                $clock = $clocks->create(['frozen_time' => $start, 'name' => self::NAME])->id;
                $story->remove(fn () => $clocks->delete($clock));
                $product = $story->stripe->products->create(['name' => self::NAME])->id;
                $story->remove(fn () => $story->stripe->products->update($product, ['active' => false]));
                $price = fn (int $amount, array $more = []): string => $story->stripe->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'week'] + $more])->id;
                $customer = $story->stripe->customers->create(['test_clock' => $clock, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa'], 'description' => self::NAME])->id;
                $story->follow($customer);
                $subscription = $story->tell('created', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price(10, ['usage_type' => 'metered', 'aggregate_usage' => 'max'])], ['price' => $price(500), 'quantity' => 2]]]));
                $item = $subscription->items->data[0]->id;
                $story->tell('quantity', fn () => $story->stripe->subscriptionItems->update($item, ['quantity' => 2]));
                $story->tell('first', fn () => $story->stripe->invoices->retrieve($subscription->latest_invoice));
                $story->tell('reported', fn () => $story->stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 30]));
                $story->tell('replaced', fn () => $story->stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 20, 'action' => 'set']));
                $story->tell('in the future', fn () => $story->stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 1, 'timestamp' => time() + 86400]));
                $story->tell('next', fn () => $story->stripe->invoices->upcoming(['subscription' => $subscription->id]));
                $clocks->advance($clock, ['frozen_time' => $start + 7 * 86400 + 7200]);
                do {
                    sleep($story->isReal() ? 2 : 0);
                } while ($clocks->retrieve($clock)->status !== 'ready');
                $story->tell('renewed', fn () => $story->stripe->invoices->all(['subscription' => $subscription->id, 'limit' => 1]));
                $story->tell('used more', fn () => $story->stripe->subscriptionItems->createUsageRecord($item, ['quantity' => 4]));
                $story->tell('ended', fn () => $story->stripe->subscriptions->cancel($subscription->id, ['invoice_now' => true]));
                $story->tell('last', fn () => $story->stripe->invoices->all(['subscription' => $subscription->id, 'limit' => 1]));
            },
        ];
        $newer = [
            'meter and what it counts' => function (Story $story): void {
                $billing = $story->stripe->billing;
                $name = 'stripe_fake_'.bin2hex(random_bytes(4));
                $meter = $story->tell('created', fn () => $billing->meters->create(['display_name' => self::NAME, 'event_name' => $name, 'default_aggregation' => ['formula' => 'sum']]));
                $story->remove(fn () => $billing->meters->deactivate($meter->id));
                $customer = $story->customer();
                $story->tell('taken', fn () => $billing->meters->create(['display_name' => self::NAME, 'event_name' => $name, 'default_aggregation' => ['formula' => 'sum']]));
                $story->tell('renamed', fn () => $billing->meters->update($meter->id, ['display_name' => self::NAME.' 2']));
                $story->tell('sent', fn () => $billing->meterEvents->create(['event_name' => $name, 'payload' => ['stripe_customer_id' => $customer, 'value' => '25']])->toArray()['payload']['value']);
                $story->tell('sent with an ID', fn () => $billing->meterEvents->create(['event_name' => $name, 'identifier' => "{$name}_1", 'payload' => ['stripe_customer_id' => $customer, 'value' => '7']])->identifier === "{$name}_1");
                $story->tell('sent again', fn () => $billing->meterEvents->create(['event_name' => $name, 'identifier' => "{$name}_1", 'payload' => ['stripe_customer_id' => $customer, 'value' => '7']]));
                $story->tell('unknown name', fn () => $billing->meterEvents->create(['event_name' => 'doesNotExist', 'payload' => ['stripe_customer_id' => $customer, 'value' => '1']]));
                $story->tell('no value', fn () => $billing->meterEvents->create(['event_name' => $name, 'payload' => ['stripe_customer_id' => $customer]]));
                $story->tell('no customer', fn () => $billing->meterEvents->create(['event_name' => $name, 'payload' => ['value' => '1']]));
                $story->tell('too old', fn () => $billing->meterEvents->create(['event_name' => $name, 'timestamp' => time() - 40 * 86400, 'payload' => ['stripe_customer_id' => $customer, 'value' => '1']]));
                $story->tell('taken back', fn () => $billing->meterEventAdjustments->create(['event_name' => $name, 'type' => 'cancel', 'cancel' => ['identifier' => "{$name}_1"]])->status);
                $product = $story->stripe->products->create(['name' => self::NAME])->id;
                $story->remove(fn () => $story->stripe->products->update($product, ['active' => false]));
                $story->tell('no meter', fn () => $story->stripe->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered']]));
                $price = $story->tell('price', fn () => $story->stripe->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => 10, 'recurring' => ['interval' => 'month', 'usage_type' => 'metered', 'meter' => $meter->id]]))->id;
                $subscription = $story->tell('subscribed', fn () => $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]]))->id;
                $story->tell('first invoice', fn () => $story->stripe->invoices->all(['subscription' => $subscription]));
                $story->tell('sent for the subscription', fn () => $billing->meterEvents->create(['event_name' => $name, 'payload' => ['stripe_customer_id' => $customer, 'value' => '40']])->toArray()['payload']['value']);
                $story->tell('off', fn () => $billing->meters->deactivate($meter->id));
                $story->tell('sent when off', fn () => $billing->meterEvents->create(['event_name' => $name, 'payload' => ['stripe_customer_id' => $customer, 'value' => '1']]));
                $story->tell('on', fn () => $billing->meters->reactivate($meter->id));
                $story->tell('unknown', fn () => $billing->meters->retrieve('mtr_doesNotExist'));
            },
            'credits of a customer' => function (Story $story): void {
                $billing = $story->stripe->billing;
                $customer = $story->customer(null);
                $given = ['customer' => $customer, 'name' => 'Welcome', 'category' => 'promotional', 'amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'gbp', 'value' => 1000]], 'applicability_config' => ['scope' => ['price_type' => 'metered']]];
                $first = $story->tell('created', fn () => $billing->creditGrants->create($given + ['metadata' => ['a' => 'b']]));
                $story->tell('found', fn () => $billing->creditGrants->retrieve($first->id));
                $story->tell('changed', fn () => $billing->creditGrants->update($first->id, ['expires_at' => time() + 86400 * 30]));
                $story->tell('balance', fn () => $billing->creditBalanceSummary->retrieve(['customer' => $customer, 'filter' => ['type' => 'applicability_scope', 'applicability_scope' => ['price_type' => 'metered']]]));
                $story->tell('movements', fn () => $billing->creditBalanceTransactions->all(['customer' => $customer]));
                $story->tell('ended', fn () => $billing->creditGrants->expire($first->id));
                $second = $story->tell('second', fn () => $billing->creditGrants->create(['category' => 'paid', 'effective_at' => time() + 86400] + (Version::isBefore('2025-02-24.acacia') ? [] : ['priority' => 10]) + $given));
                $story->tell('taken back', fn () => $billing->creditGrants->voidGrant($second->id));
                $story->tell('all', fn () => $billing->creditGrants->all(['customer' => $customer]));
                $story->tell('no money', fn () => $billing->creditGrants->create(['amount' => ['type' => 'monetary', 'monetary' => ['currency' => 'gbp', 'value' => 0]]] + $given));
                $story->tell('unknown', fn () => $billing->creditGrants->retrieve('credgr_doesNotExist'));
            },
            'what a customer is entitled to' => function (Story $story): void {
                $key = 'stripe_fake_1'.bin2hex(random_bytes(4));
                $features = $story->stripe->entitlements->features;
                $feature = $story->tell('created', fn () => $features->create(['lookup_key' => $key, 'name' => self::NAME, 'metadata' => ['a' => 'b']]));
                $story->remove(fn () => $features->update($feature->id, ['active' => false]));
                $product = $story->stripe->products->create(['name' => self::NAME])->id;
                $story->remove(fn () => $story->stripe->products->update($product, ['active' => false]));
                $story->tell('attached', fn () => $story->stripe->products->createFeature($product, ['entitlement_feature' => $feature->id]));
                $story->tell('attached twice', fn () => $story->stripe->products->createFeature($product, ['entitlement_feature' => $feature->id]));
                $story->tell('of the product', fn () => $story->stripe->products->allFeatures($product));
                $customer = $story->customer();
                $story->tell('nothing', fn () => $story->stripe->entitlements->activeEntitlements->all(['customer' => $customer]));
                $price = $story->stripe->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month']])->id;
                $subscription = $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]]])->id;
                $now = $story->soon(fn () => $story->stripe->entitlements->activeEntitlements->all(['customer' => $customer]), fn ($list): bool => $list->data !== []);
                $story->tell('something', fn () => array_map(fn ($one): array => [array_keys(array_diff_key($one->toArray(), ['id' => 1, 'object' => 1])), $one->feature === $feature->id, $one->lookup_key === $key], $now->data));
                $story->stripe->subscriptions->cancel($subscription);
                $story->tell('nothing again', fn () => $story->soon(fn () => $story->stripe->entitlements->activeEntitlements->all(['customer' => $customer]), fn ($list): bool => $list->data === []));
                $story->tell('taken key', fn () => $features->create(['lookup_key' => $key, 'name' => self::NAME]));
                $story->tell('changed', fn () => $features->update($feature->id, ['name' => 'Other']));
                $story->tell('by key', fn () => count($features->all(['lookup_key' => $key])->data));
            },
            'tokens for the browser' => function (Story $story): void {
                $customer = $story->customer();
                $story->tell('session', fn () => $story->stripe->customerSessions->create(['customer' => $customer, 'components' => Version::isBefore('2024-06-20') ? ['buy_button' => ['enabled' => true]] : ['payment_element' => ['enabled' => true, 'features' => ['payment_method_redisplay' => 'enabled']]]]));
                $story->tell('session for nothing', fn () => $story->stripe->customerSessions->create(['customer' => $customer, 'components' => []]));
                $token = $story->tell('confirmation token', fn () => $story->stripe->testHelpers->confirmationTokens->create(['payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com', 'setup_future_usage' => 'off_session']));
                $story->tell('found', fn () => $story->stripe->confirmationTokens->retrieve($token->id));
                $story->tell('paid with it', fn () => $story->stripe->paymentIntents->create(['amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'confirmation_token' => $token->id, 'automatic_payment_methods' => ['enabled' => true]]));
                $story->tell('used', fn () => $story->stripe->confirmationTokens->retrieve($token->id));
                $story->tell('used twice', fn () => $story->stripe->paymentIntents->create(['amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'confirmation_token' => $token->id, 'automatic_payment_methods' => ['enabled' => true]]));
            },
            'lines of a draft' => function (Story $story): void {
                $customer = $story->customer();
                $of = $story->stripe->invoices;
                $invoice = $of->create(['customer' => $customer, 'currency' => 'gbp'])->id;
                $story->tell('added', fn () => $of->addLines($invoice, ['lines' => [['description' => 'Mug', 'amount' => 1000], ['description' => 'Spoon', 'amount' => 300, 'metadata' => ['a' => 'b']]]]));
                $lines = $of->allLines($invoice)->data;
                $story->tell('changed', fn () => $of->updateLines($invoice, ['lines' => [['id' => $lines[0]->id, 'amount' => 2000]]]));
                $story->tell('one changed', fn () => $of->updateLine($invoice, $lines[1]->id, ['description' => 'Other']));
                $story->tell('removed', fn () => $of->removeLines($invoice, ['lines' => [['id' => $lines[0]->id, 'behavior' => 'delete']]]));
                $of->finalizeInvoice($invoice, ['auto_advance' => false]);
                $story->tell('too late', fn () => $of->addLines($invoice, ['lines' => [['description' => 'Mug', 'amount' => 1000]]]));
                $payment = $story->stripe->paymentIntents->create(['customer' => $customer, 'amount' => (int) $of->retrieve($invoice)->amount_due, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => $story->stripe->customers->retrieve($customer)->invoice_settings->default_payment_method, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
                $story->tell('payment attached', fn () => $of->attachPayment($invoice, ['payment_intent' => $payment]));
                $story->tell('paid', fn () => $of->retrieve($invoice, ['expand' => ['payments']]));
            },
        ];

        $needs = [
            'meter and what it counts' => Version::has('Billing\\Meter'),
            'credits of a customer' => Version::has('Billing\\CreditGrant'),
            'what a customer is entitled to' => Version::has('Entitlements\\Feature'),
            'tokens for the browser' => Version::has('ConfirmationToken') && Version::has('CustomerSession'),
            'lines of a draft' => Version::has('Invoice', 'attachPayment'),
        ];

        return $stories + (Version::isBefore('2025-03-31.basil') ? $older : []) + array_filter($newer, fn (string $name): bool => $needs[$name], ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, mixed> */
    private static function payment(string $card): array
    {
        return ['amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => $card, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'], 'capture_method' => 'automatic', 'description' => 'Mug'];
    }

    /**
     * @param  Closure(Story, StripeClient, string, string, string): void  $then
     * @return Closure(Story): void
     */
    private static function ofDispute(string $card, Closure $then): Closure
    {
        return function (Story $story) use ($card, $then): void {
            $story->followCharges();
            $payment = $story->stripe->paymentIntents->create(self::payment($card));
            $charge = (string) $payment->latest_charge;
            $found = $story->soon(fn () => $story->stripe->disputes->all(['charge' => $charge]), fn ($list): bool => $list->data !== [] && ($list->data[0]->evidence->product_description !== null || $card === 'pm_card_createDisputeInquiry'));
            $dispute = $found->data[0]->id ?? 'dp_doesNotExist';
            $story->tell('dispute', fn () => $story->stripe->disputes->retrieve($dispute));
            $then($story, $story->stripe, $dispute, $charge, $payment->id);
            // Stripe sends the last event some seconds later.
            $story->soon(fn () => $story->stripe->events->all(['type' => 'charge.dispute.closed', 'limit' => 20]), fn ($list): bool => in_array($dispute, array_map(fn ($event) => $event->data->object->id, $list->data), true));
        };
    }
}
