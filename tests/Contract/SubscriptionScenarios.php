<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use JonoBuilds\StripeFake\Tests\OpenApi;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Invoice;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Subscription;

/** The scenarios about subscriptions and their first invoice. Each one deletes its customers, so nothing goes on being billed. */
final class SubscriptionScenarios
{
    private const WAIT = ['payment_behavior' => 'default_incomplete'];

    private const TRIAL = ['trial_period_days' => 14];

    private const SAVE = ['payment_settings' => ['save_default_payment_method' => 'on_subscription']];

    /** Times that follow from when the subscription started. The others only say that they are there. */
    private const RELATIVE = ['billing_cycle_anchor', 'cancel_at', 'current_period_end', 'current_period_start', 'end', 'period_end', 'period_start', 'start', 'start_date', 'trial_end', 'trial_start'];

    /** They depend on the account or are the fake's own wording. */
    private const OWN = ['account_country', 'account_name', 'hosted_invoice_url', 'invoice_pdf', 'number', 'test_clock'];

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    public static function all(): array
    {
        $scenarios = [];
        $ways = ['' => [], ' off session' => ['off_session' => true], ' in a trial' => self::TRIAL, ' or fail' => ['payment_behavior' => 'error_if_incomplete']];
        foreach (['pm_card_visa', 'pm_card_chargeCustomerFail', 'pm_card_authenticationRequired', 'pm_card_authenticationRequiredOnSetup', 'pm_card_authenticationRequiredSetupForOffSession', 'pm_card_threeDSecure2Required'] as $card) {
            foreach ($ways as $way => $extra) {
                $scenarios["subscribe with {$card}{$way}"] = fn (StripeClient $stripe) => self::for($stripe, $card, fn (string $customer) => self::start($stripe, $customer, $extra));
            }
        }

        return [
            ...$scenarios,
            ...self::beginnings(),
            ...self::changes(),
            ...self::endings(),
            'list subscriptions and invoices' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $active = self::subscribe($stripe, $customer);
                $trial = self::subscribe($stripe, $customer, self::TRIAL);
                $canceled = self::subscribe($stripe, $customer);
                $stripe->subscriptions->cancel($canceled->id);
                $expired = self::subscribe($stripe, $customer, self::WAIT);
                $stripe->subscriptions->cancel($expired->id);
                $all = [$active, $trial, $canceled, $expired];
                $ids = array_map(fn (Subscription $subscription): string => $subscription->id, $all);
                $invoices = array_map(fn (Subscription $subscription): string => (string) $subscription->latest_invoice, $all);
                $list = fn (array $params) => self::found(fn () => $stripe->subscriptions->all($params + ['customer' => $customer]), $ids);
                $listInvoices = fn (array $params) => self::found(fn () => $stripe->invoices->all($params + ['customer' => $customer]), $invoices);

                return [
                    'subscriptions' => array_map($list, [
                        'default' => [],
                        'limit' => ['limit' => 1],
                        'after' => ['starting_after' => $ids[1]],
                        'before' => ['ending_before' => $ids[0]],
                        'after a canceled one' => ['starting_after' => $ids[2]],
                        'after a canceled one in all' => ['starting_after' => $ids[2], 'status' => 'all'],
                        'price' => ['price' => $active->items->data[0]->price->id],
                        ...array_map(fn (string $status) => ['status' => $status], ['active' => 'active', 'all' => 'all', 'canceled' => 'canceled', 'ended' => 'ended', 'expired' => 'incomplete_expired', 'incomplete' => 'incomplete', 'past_due' => 'past_due', 'trialing' => 'trialing', 'wrong' => 'paid']),
                        'unknown price' => ['price' => 'price_doesNotExist'],
                        'unknown customer' => ['customer' => 'cus_doesNotExist'],
                    ]),
                    'invoices' => array_map($listInvoices, [
                        'default' => [],
                        'open' => ['status' => 'open'],
                        'paid' => ['status' => 'paid'],
                        'void' => ['status' => 'void'],
                        'wrong' => ['status' => 'active'],
                        'subscription' => ['subscription' => $ids[0]],
                        'unknown subscription' => ['subscription' => 'sub_doesNotExist'],
                        'unknown customer' => ['customer' => 'cus_doesNotExist'],
                        'after an unknown one' => ['starting_after' => 'in_doesNotExist'],
                    ]),
                ];
            }),
            'expand a subscription' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $subscription = self::subscribe($stripe, $customer, self::SAVE);
                $id = $subscription->id;
                $kind = fn (string $path) => fn () => self::kind($stripe->subscriptions->retrieve($id, ['expand' => [$path]]), $path);
                $kindOfInvoice = fn (string $path) => fn () => self::kind($stripe->invoices->retrieve((string) $subscription->latest_invoice, ['expand' => [$path]]), $path);

                return [
                    'subscription' => self::each($kind, [
                        'customer', 'customer.subscriptions', 'default_payment_method', 'items', 'items.data', 'items.data.price', 'items.data.price.product', 'items.data.nonsense', 'items.nonsense', 'latest_invoice',
                        'latest_invoice.customer', 'latest_invoice.lines', 'latest_invoice.payment_intent', 'latest_invoice.payment_intent.payment_method', 'latest_invoice.payment_intent.latest_charge.customer', 'latest_invoice.nonsense', 'latest_invoice.lines.data.price',
                        'latest_invoice.lines.data.price.product', 'pending_setup_intent', 'nonsense', ...(Version::isBefore('2025-03-31.basil') ? ['latest_invoice.subscription', 'latest_invoice.charge'] : ['latest_invoice.confirmation_secret', 'latest_invoice.payments', 'latest_invoice.payments.data.payment', 'latest_invoice.payments.data.payment.payment_intent', 'latest_invoice.parent.subscription_details.subscription']),
                    ]),
                    'invoice' => self::each($kindOfInvoice, ['lines.data.price.product', ...(Version::isBefore('2025-03-31.basil') ? ['payment_intent.invoice'] : ['payments.data.payment.payment_intent', 'confirmation_secret'])]),
                    'list' => self::kind($stripe->subscriptions->all(['customer' => $customer, 'expand' => ['data.latest_invoice', 'data.default_payment_method']])->data[0], 'latest_invoice'),
                    'canceled' => self::kind($stripe->subscriptions->cancel($id, ['expand' => ['latest_invoice.customer']]), 'latest_invoice.customer'),
                    'none left' => count($stripe->customers->retrieve($customer, ['expand' => ['subscriptions']])->subscriptions->data ?? []),
                ];
            }),
        ];
    }

    /**
     * Each returns the IDs of the objects whose events are compared.
     *
     * @return array<string, callable(StripeClient): list<string>>
     */
    public static function events(): array
    {
        $new = fn (?string $card, array $extra = [], ?callable $then = null) => function (StripeClient $stripe) use ($card, $extra, $then): array {
            $ids = [];
            self::for($stripe, $card, function (string $customer) use ($stripe, $extra, $then, &$ids): array {
                $subscription = self::subscribe($stripe, $customer, $extra);
                $payment = self::isPaidFor($subscription) ? self::payment($stripe, $subscription) : null;
                $setups = $then === null ? null : $then($stripe, $subscription, $payment, $customer);
                $ids = array_values(array_filter([$customer, $subscription->id, $subscription->latest_invoice, $payment, $subscription->pending_setup_intent, ...(is_array($setups) ? $setups : [])]));

                return [];
            }, isDeleted: false);

            return $ids;
        };
        $pay = fn (string $card) => function (StripeClient $stripe, Subscription $subscription, ?string $payment) use ($card): void {
            Scenarios::observe(fn () => $stripe->paymentIntents->confirm((string) $payment, ['payment_method' => $card, 'return_url' => 'https://example.com']));
        };

        return [
            'subscribe' => $new('pm_card_visa'),
            'subscribe and save the card' => $new('pm_card_visa', self::SAVE),
            'subscribe with a card that is declined' => $new('pm_card_chargeCustomerFail'),
            'subscribe with a card that is declined, then pay' => $new('pm_card_chargeCustomerFail', [], $pay('pm_card_visa')),
            'subscribe with a card that is declined twice' => $new('pm_card_chargeCustomerFail', [], $pay('pm_card_visa_chargeDeclined')),
            'subscribe with authentication' => $new('pm_card_authenticationRequired'),
            'subscribe off session with authentication' => $new('pm_card_authenticationRequired', ['off_session' => true]),
            'subscribe off session with a card that the bank asks about' => $new('pm_card_authenticationRequiredOnSetup', ['off_session' => true]),
            'subscribe, then pay' => $new(null, self::WAIT + self::SAVE, $pay('pm_card_visa')),
            'subscribe, then pay with a declined card' => $new(null, self::WAIT, $pay('pm_card_visa_chargeDeclined')),
            'subscribe, then be declined and pay' => $new(null, self::WAIT, function (StripeClient $stripe, Subscription $subscription, ?string $payment) use ($pay) {
                $pay('pm_card_visa_chargeDeclined')($stripe, $subscription, $payment);
                $pay('pm_card_visa')($stripe, $subscription, $payment);
            }),
            'subscribe, then pay with authentication' => $new(null, self::WAIT, $pay('pm_card_authenticationRequired')),
            'subscribe in a trial' => $new('pm_card_visa', self::TRIAL),
            'subscribe in a trial without a card, then save one' => $new(null, self::TRIAL, fn (StripeClient $stripe, Subscription $subscription) => $stripe->setupIntents->confirm((string) $subscription->pending_setup_intent, ['payment_method' => 'pm_card_visa'])),
            'cancel a subscription' => $new('pm_card_visa', [], fn (StripeClient $stripe, Subscription $subscription) => $stripe->subscriptions->cancel($subscription->id, ['cancellation_details' => ['comment' => 'x']])),
            'cancel an unpaid subscription' => $new(null, self::WAIT, fn (StripeClient $stripe, Subscription $subscription) => $stripe->subscriptions->cancel($subscription->id)),
            'cancel at the end of the period, and change your mind' => $new('pm_card_visa', [], function (StripeClient $stripe, Subscription $subscription) {
                // Asking to end it twice renews canceled_at, which only shows when a second has passed.
                foreach ([true, false, false] as $end) {
                    $stripe->subscriptions->update($subscription->id, ['cancel_at_period_end' => $end]);
                }
            }),
            'change a subscription' => $new('pm_card_visa', [], function (StripeClient $stripe, Subscription $subscription) {
                $stripe->subscriptions->update($subscription->id, ['metadata' => ['a' => 'b'], 'description' => 'Plan'] + self::SAVE);
                $stripe->subscriptions->update($subscription->id, ['metadata' => ['a' => 'b']]);
            }),
            'change the card' => $new('pm_card_visa', [], function (StripeClient $stripe, Subscription $subscription, ?string $payment, string $customer) {
                $card = $stripe->paymentMethods->attach('pm_card_mastercard', ['customer' => $customer])->id;
                $stripe->subscriptions->update($subscription->id, ['default_payment_method' => $card]);
                $stripe->subscriptions->update($subscription->id, ['default_payment_method' => '']);
            }),
            'change the card in a trial that waits for one' => $new(null, self::TRIAL, function (StripeClient $stripe, Subscription $subscription, ?string $payment, string $customer) {
                $card = $stripe->paymentMethods->attach('pm_card_authenticationRequired', ['customer' => $customer])->id;

                return [(string) $stripe->subscriptions->update($subscription->id, ['default_payment_method' => $card])->pending_setup_intent];
            }),
            'detach the card of a subscription' => $new('pm_card_visa', self::SAVE, fn (StripeClient $stripe, Subscription $subscription) => $stripe->paymentMethods->detach((string) $subscription->default_payment_method)),
            'delete a customer with a subscription' => $new('pm_card_visa', [], fn (StripeClient $stripe, Subscription $subscription, ?string $payment, string $customer) => $stripe->customers->delete($customer)),
            'delete a customer with an unpaid subscription' => $new(null, self::WAIT, fn (StripeClient $stripe, Subscription $subscription, ?string $payment, string $customer) => $stripe->customers->delete($customer)),
        ];
    }

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    private static function beginnings(): array
    {
        return [
            'subscribe without a card' => fn (StripeClient $stripe) => self::for($stripe, null, fn (string $customer) => [
                'default' => self::start($stripe, $customer),
                'or fail' => self::start($stripe, $customer, ['payment_behavior' => 'error_if_incomplete']),
                'in a trial' => self::start($stripe, $customer, self::TRIAL),
                'waiting' => self::start($stripe, $customer, self::WAIT + ['description' => 'Plan', 'metadata' => ['a' => 'b']]),
                'free' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['unit_amount' => 0])]]]),
            ]),
            'subscribe with settings' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', fn (string $customer) => [
                'waiting' => self::start($stripe, $customer, self::WAIT),
                'waiting in a trial' => self::start($stripe, $customer, self::WAIT + self::TRIAL),
                'saving' => self::start($stripe, $customer, self::SAVE),
                'saving in a trial' => self::start($stripe, $customer, self::SAVE + self::TRIAL),
                'ending' => self::start($stripe, $customer, ['cancel_at_period_end' => true]),
                'ending with the trial' => self::start($stripe, $customer, ['cancel_at_period_end' => true, 'trial_end' => time() + 5 * 86400] + self::WAIT)['subscription']['status'] ?? null,
                'types' => self::start($stripe, $customer, ['payment_settings' => ['payment_method_types' => ['card']], 'trial_settings' => ['end_behavior' => ['missing_payment_method' => 'pause']], 'currency' => 'GBP', 'collection_method' => 'charge_automatically', 'proration_behavior' => 'none']),
                'free' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['unit_amount' => 0])]]]),
            ]),
            'subscribe to several things' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', fn (string $customer) => [
                'two prices' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe), 'quantity' => 2, 'metadata' => ['c' => 'd']], ['price' => self::price($stripe, ['unit_amount' => 500])]]]),
                'half a penny' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['unit_amount_decimal' => '10.5']), 'quantity' => 3], ['price' => self::price($stripe, ['unit_amount_decimal' => '60.4'])]]]),
                'none' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe), 'quantity' => 0]]]),
                'every two weeks' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['recurring' => ['interval' => 'week', 'interval_count' => 2]])]]]),
                'every quarter' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['recurring' => ['interval' => 'month', 'interval_count' => 3]])]]]),
                'every year' => self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['recurring' => ['interval' => 'year']])]]]),
            ]),
            'subscribe with mistakes' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $price = self::price($stripe);
                $item = ['items' => [['price' => $price]]];
                $loose = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;
                [$other, $theirs] = Scenarios::saved($stripe);
                // The first price of a product is its default, which cannot be archived.
                $archived = $stripe->prices->create(['product' => (string) $stripe->prices->retrieve($price)->product, 'currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month']])->id;
                $stripe->prices->update($archived, ['active' => false]);
                $retired = $stripe->prices->retrieve(self::price($stripe));
                $stripe->products->update((string) $retired->product, ['active' => false]);
                $gone = Scenarios::customer($stripe);
                $stripe->customers->delete($gone);
                $try = fn (array $params) => Scenarios::observe(fn () => ['status' => $stripe->subscriptions->create($params)->status]);
                $seen = array_map(fn (array $params) => $try($params + ['customer' => $customer] + $item), [
                    'unknown customer' => ['customer' => 'cus_doesNotExist'],
                    'deleted customer' => ['customer' => $gone],
                    'empty items' => ['items' => ''],
                    'item without a price' => ['items' => [['quantity' => 1]]],
                    'unknown price' => ['items' => [['price' => $price], ['price' => 'price_doesNotExist']]],
                    'price for one payment' => ['items' => [['price' => $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => CatalogueScenarios::NAME]])->id]]],
                    'archived price' => ['items' => [['price' => $archived]]],
                    'archived product' => ['items' => [['price' => $retired->id]]],
                    'other currency' => ['items' => [['price' => $price], ['price' => self::price($stripe, ['currency' => 'usd'])]]],
                    'currency' => ['currency' => 'usd'],
                    'price twice' => ['items' => [['price' => $price], ['price' => $price]]],
                    'negative quantity' => ['items' => [['price' => $price, 'quantity' => -1]]],
                    'quantity as text' => ['items' => [['price' => $price, 'quantity' => 'x']]],
                    'negative trial' => ['trial_period_days' => -1],
                    'long trial' => ['trial_period_days' => 731],
                    'trial as text' => ['trial_period_days' => 'x'],
                    'trial of no days' => ['trial_period_days' => 0],
                    'trial that ends now' => ['trial_end' => 'now'],
                    'trial in the past' => ['trial_end' => time() - 60],
                    'trial that ends too late' => ['trial_end' => time() + 800 * 86400],
                    'trial end as text' => ['trial_end' => 'x'],
                    'trial twice' => ['trial_end' => time() + 86400, 'trial_period_days' => 1],
                    'wrong behaviour' => ['payment_behavior' => 'x'],
                    'behaviour of an update' => ['payment_behavior' => 'pending_if_incomplete'],
                    'wrong setting' => ['payment_settings' => ['save_default_payment_method' => 'x']],
                    'wrong trial setting' => ['trial_settings' => ['end_behavior' => ['missing_payment_method' => 'x']]],
                    'empty card' => ['default_payment_method' => ''],
                    'unknown card' => ['default_payment_method' => 'pm_doesNotExist'],
                    'test card' => ['default_payment_method' => 'pm_card_visa'],
                    'card that is not saved' => ['default_payment_method' => $loose],
                    'card of another customer' => ['default_payment_method' => $theirs],
                    'empty description' => ['description' => ''],
                    'long description' => ['description' => str_repeat('x', 501)],
                    'unknown parameter' => ['colour' => 'red'],
                ]);
                $stripe->customers->delete($other);

                return $seen + [
                    'no customer' => $try($item),
                    'no items' => $try(['customer' => $customer]),
                    'second currency' => $try(['customer' => $customer, 'items' => [['price' => self::price($stripe, ['currency' => 'usd'])]]]),
                    'customer' => $stripe->customers->retrieve($customer)->currency,
                    ...(Version::isBefore('2025-09-30.clover') ? ['two intervals' => $try(['customer' => $customer, 'items' => [['price' => $price], ['price' => self::price($stripe, ['recurring' => ['interval' => 'year']])]]])] : []),
                ];
            }),
            'subscribe with a given card' => fn (StripeClient $stripe) => self::for($stripe, null, function (string $customer) use ($stripe) {
                $card = $stripe->paymentMethods->attach('pm_card_visa', ['customer' => $customer])->id;

                return ['no default' => self::start($stripe, $customer), 'given' => self::start($stripe, $customer, ['default_payment_method' => $card])];
            }),
            'same key after a subscription failed' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_chargeCustomerFail', function (string $customer) use ($stripe) {
                [$key, $params] = [Scenarios::key(), ['customer' => $customer, 'items' => [['price' => self::price($stripe)]], 'payment_behavior' => 'error_if_incomplete']];
                $try = fn () => Scenarios::observe(fn () => ['status' => $stripe->subscriptions->create($params, ['idempotency_key' => $key])->status]);

                return ['first' => $try(), 'second' => $try(), 'left' => count($stripe->subscriptions->all(['customer' => $customer, 'status' => 'all'])->data)];
            }),
            'unknown subscription and invoice' => fn (StripeClient $stripe) => [
                'retrieve' => Scenarios::observe(fn () => [$stripe->subscriptions->retrieve('sub_doesNotExist')]),
                'update' => Scenarios::observe(fn () => [$stripe->subscriptions->update('sub_doesNotExist', ['metadata' => ['a' => 'b']])]),
                'cancel' => Scenarios::observe(fn () => [$stripe->subscriptions->cancel('sub_doesNotExist')]),
                'invoice' => Scenarios::observe(fn () => [$stripe->invoices->retrieve('in_doesNotExist')]),
            ],
        ];
    }

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    private static function changes(): array
    {
        $wait = fn (callable $then) => fn (StripeClient $stripe) => self::for($stripe, null, function (string $customer) use ($stripe, $then) {
            $subscription = self::subscribe($stripe, $customer, self::WAIT);

            return $then($stripe, $subscription, self::payment($stripe, $subscription), $customer);
        });
        $pay = fn (StripeClient $stripe, string $payment, array $params) => Scenarios::observe(fn () => $stripe->paymentIntents->confirm($payment, $params));

        return [
            'pay for a subscription later' => $wait(fn (StripeClient $stripe, Subscription $subscription, string $payment) => [
                'declined' => $pay($stripe, $payment, ['payment_method' => 'pm_card_visa_chargeDeclined']),
                'after it' => self::view($stripe, $subscription->id),
                'paid' => $pay($stripe, $payment, ['payment_method' => 'pm_card_visa']),
                'then' => self::view($stripe, $subscription->id),
            ]),
            'pay for a subscription with authentication' => $wait(fn (StripeClient $stripe, Subscription $subscription, string $payment) => [
                'payment' => $pay($stripe, $payment, ['payment_method' => 'pm_card_authenticationRequired', 'return_url' => 'https://example.com']),
                'then' => self::view($stripe, $subscription->id),
            ]),
            'pay for a subscription that started off session' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_chargeCustomerFail', function (string $customer) use ($stripe, $pay) {
                $subscription = self::subscribe($stripe, $customer, ['off_session' => true]);
                $payment = self::payment($stripe, $subscription);
                $card = $stripe->paymentMethods->attach('pm_card_authenticationRequired', ['customer' => $customer])->id;

                return ['payment' => $pay($stripe, (string) $payment, ['payment_method' => $card, 'off_session' => true]), 'then' => self::view($stripe, $subscription->id)];
            }),
            'pay for a subscription off session' => $wait(fn (StripeClient $stripe, Subscription $subscription, string $payment) => ['payment' => $pay($stripe, $payment, ['payment_method' => 'pm_card_visa', 'off_session' => true])]),
            'change the payment of a subscription' => $wait(function (StripeClient $stripe, Subscription $subscription, string $payment) {
                $change = fn (array $params) => Scenarios::observe(fn () => $stripe->paymentIntents->update($payment, $params));

                return [
                    ...array_map($change, [
                        'amount' => ['amount' => 5], 'currency' => ['currency' => 'usd'], 'capture' => ['capture_method' => 'manual'], 'customer' => ['customer' => $subscription->customer], 'group' => ['transfer_group' => 'x'],
                        'description' => ['description' => 'x'], 'metadata' => ['metadata' => ['a' => 'b']], 'usage' => ['setup_future_usage' => 'off_session'], 'card' => ['payment_method' => 'pm_card_visa'],
                    ]),
                    'cancel' => Scenarios::observe(fn () => $stripe->paymentIntents->cancel($payment)),
                    'then' => self::view($stripe, $subscription->id),
                ];
            }),
            'save a card in a trial' => fn (StripeClient $stripe) => self::for($stripe, null, function (string $customer) use ($stripe) {
                $subscription = self::subscribe($stripe, $customer, self::TRIAL);
                $confirm = fn (string $card) => Scenarios::observe(fn () => $stripe->setupIntents->confirm((string) $subscription->pending_setup_intent, ['payment_method' => $card]));

                return ['declined' => $confirm('pm_card_visa_chargeDeclined'), 'after it' => self::view($stripe, $subscription->id), 'saved' => $confirm('pm_card_visa'), 'then' => self::viewOnce($stripe, $subscription->id, fn (Subscription $now) => $now->pending_setup_intent === null)];
            }),
            'change a subscription' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $id = self::subscribe($stripe, $customer, ['metadata' => ['a' => 'b'], 'description' => 'Plan'] + self::TRIAL)->id;
                $card = $stripe->paymentMethods->attach('pm_card_mastercard', ['customer' => $customer])->id;
                $change = fn (array $params) => self::changed($stripe, $id, $params);

                return array_map($change, [
                    'metadata' => ['metadata' => ['c' => 'd']],
                    'no metadata' => ['metadata' => ''],
                    'description' => ['description' => 'New'],
                    'no description' => ['description' => ''],
                    'settings' => self::SAVE + ['trial_settings' => ['end_behavior' => ['missing_payment_method' => 'cancel']]],
                    'card' => ['default_payment_method' => $card],
                    'no card' => ['default_payment_method' => ''],
                    'unknown card' => ['default_payment_method' => 'pm_doesNotExist'],
                    'details alone' => ['cancellation_details' => ['comment' => 'x']],
                    'empty details' => ['cancellation_details' => ''],
                    'end' => ['cancel_at_period_end' => true, 'cancellation_details' => ['comment' => 'x', 'feedback' => 'unused']],
                    'other comment' => ['cancellation_details' => ['comment' => 'y']],
                    'no feedback' => ['cancellation_details' => ['feedback' => '']],
                    'wrong feedback' => ['cancellation_details' => ['feedback' => 'x']],
                    'keep' => ['cancel_at_period_end' => false],
                    'neither' => ['cancel_at_period_end' => ''],
                    'unknown parameter' => ['colour' => 'red'],
                ]);
            }),
            'change the card of a subscription without one' => $wait(function (StripeClient $stripe, Subscription $subscription, string $payment, string $customer) {
                $card = $stripe->paymentMethods->attach('pm_card_authenticationRequired', ['customer' => $customer])->id;
                $loose = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;

                return array_map(fn (array $params) => self::changed($stripe, $subscription->id, $params), [
                    'none' => ['default_payment_method' => ''], 'card' => ['default_payment_method' => $card], 'cleared' => ['default_payment_method' => ''], 'not saved' => ['default_payment_method' => $loose],
                ]);
            }),
            'detach the card of a subscription' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $subscription = self::subscribe($stripe, $customer, self::SAVE);
                $stripe->paymentMethods->detach((string) $subscription->default_payment_method);

                return self::viewOnce($stripe, $subscription->id, fn (Subscription $now) => $now->default_payment_method === null);
            }),
        ];
    }

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    private static function endings(): array
    {
        $cancel = fn (StripeClient $stripe, string $customer, array $extra = [], array $params = []) => function () use ($stripe, $customer, $extra, $params) {
            $id = self::subscribe($stripe, $customer, $extra)->id;
            $stripe->subscriptions->cancel($id, $params);

            return self::view($stripe, $id);
        };

        return [
            'cancel subscriptions' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', fn (string $customer) => array_map(fn (callable $call) => Scenarios::observe($call), [
                'active' => $cancel($stripe, $customer),
                'with details' => $cancel($stripe, $customer, [], ['cancellation_details' => ['comment' => 'x', 'feedback' => 'too_expensive'], 'invoice_now' => false, 'prorate' => false]),
                'with wrong details' => $cancel($stripe, $customer, [], ['cancellation_details' => ['feedback' => 'x']]),
                'trial' => $cancel($stripe, $customer, self::TRIAL),
                'unpaid' => $cancel($stripe, $customer, self::WAIT),
                'ending already' => $cancel($stripe, $customer, ['cancel_at_period_end' => true]),
            ])),
            'change a canceled subscription' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $id = self::subscribe($stripe, $customer)->id;
                $stripe->subscriptions->cancel($id);

                return array_map(fn (array $params) => self::changed($stripe, $id, $params), [
                    'metadata' => ['metadata' => ['a' => 'b']], 'details' => ['cancellation_details' => ['comment' => 'x', 'feedback' => 'other']], 'description' => ['description' => 'x'], 'keep' => ['cancel_at_period_end' => false], 'both' => ['metadata' => ['c' => 'd'], 'description' => 'x'],
                ]) + ['cancel again' => Scenarios::observe(fn () => [$stripe->subscriptions->cancel($id)])];
            }),
            'subscribe in another currency after canceling' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $stripe->subscriptions->cancel(self::subscribe($stripe, $customer)->id);

                return self::start($stripe, $customer, ['items' => [['price' => self::price($stripe, ['currency' => 'usd'])]]]);
            }),
            'pay for a canceled subscription' => fn (StripeClient $stripe) => self::for($stripe, null, function (string $customer) use ($stripe) {
                $subscription = self::subscribe($stripe, $customer, self::WAIT);
                $payment = self::payment($stripe, $subscription);
                $stripe->subscriptions->cancel($subscription->id);

                return ['payment' => Scenarios::observe(fn () => $stripe->paymentIntents->retrieve($payment)), 'reason' => $stripe->paymentIntents->retrieve($payment)->cancellation_reason];
            }),
            'delete a customer with subscriptions' => fn (StripeClient $stripe) => self::for($stripe, 'pm_card_visa', function (string $customer) use ($stripe) {
                $ids = array_map(fn (array $extra) => self::subscribe($stripe, $customer, $extra)->id, ['active' => [], 'unpaid' => self::WAIT, 'trial' => self::TRIAL]);
                $stripe->customers->delete($customer);

                return array_map(fn (string $id) => self::view($stripe, $id, isDeleted: true), $ids);
            }),
        ];
    }

    /**
     * Runs a scenario with a new customer whose default card is the one given.
     *
     * @param  callable(string): array<string, mixed>  $scenario
     * @return array<string, mixed>
     */
    private static function for(StripeClient $stripe, ?string $card, callable $scenario, bool $isDeleted = true): array
    {
        $customer = $stripe->customers->create(['description' => 'stripe-fake contract test', 'email' => 'sam@example.com', 'name' => 'Sam'])->id;
        $isDone = false;
        try {
            if ($card !== null) {
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $stripe->paymentMethods->attach($card, ['customer' => $customer])->id]]);
            }

            $seen = $scenario($customer);
            $isDone = true;

            return $seen;
        } finally {
            // The events of the deletion must not be compared, so the test of the events deletes the customer once it has read them.
            if ($isDeleted || ! $isDone) {
                Scenarios::observe(fn () => [$stripe->customers->delete($customer)]);
            }
        }
    }

    /** @param  array<string, mixed>  $extra */
    public static function price(StripeClient $stripe, array $extra = []): string
    {
        $amount = isset($extra['unit_amount_decimal']) ? [] : ['unit_amount' => 1000];

        return $stripe->prices->create($extra + $amount + ['currency' => 'gbp', 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => CatalogueScenarios::NAME]])->id;
    }

    /** @param  array<string, mixed>  $extra */
    private static function subscribe(StripeClient $stripe, string $customer, array $extra = []): Subscription
    {
        return $stripe->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => self::price($stripe)]]]);
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function start(StripeClient $stripe, string $customer, array $extra = []): array
    {
        return Scenarios::observe(fn () => self::view($stripe, self::subscribe($stripe, $customer, $extra)->id));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function changed(StripeClient $stripe, string $id, array $params): array
    {
        return Scenarios::observe(fn () => self::seen($stripe->subscriptions->update($id, $params), 'subscription'));
    }

    /** @return array<string, mixed> A subscription with its invoice, payment, setup and customer. */
    public static function view(StripeClient $stripe, string $id, bool $isDeleted = false): array
    {
        $subscription = $stripe->subscriptions->retrieve($id);
        $payment = self::payment($stripe, $subscription);
        $customer = $isDeleted ? null : $stripe->customers->retrieve((string) $subscription->customer);

        return [
            'subscription' => self::seen($subscription, 'subscription'),
            'invoice' => self::seen($stripe->invoices->retrieve((string) $subscription->latest_invoice), 'invoice'),
            'payment' => $payment === null ? null : Scenarios::observe(fn () => $stripe->paymentIntents->retrieve($payment)) + ['invoice' => is_string($stripe->paymentIntents->retrieve($payment)->toArray()['invoice'] ?? null)],
            'setup' => $subscription->pending_setup_intent === null ? null : Scenarios::observe(fn () => $stripe->setupIntents->retrieve((string) $subscription->pending_setup_intent)),
            'customer' => [$customer?->currency, $customer?->delinquent],
        ];
    }

    /**
     * Stripe changes a subscription a moment after its card was saved or detached.
     *
     * @param  callable(Subscription): bool  $isReady
     * @return array<string, mixed>
     */
    public static function viewOnce(StripeClient $stripe, string $id, callable $isReady): array
    {
        for ($try = 0; $try < 20 && ! $isReady($stripe->subscriptions->retrieve($id)); $try++) {
            usleep(500_000);
        }

        return self::view($stripe, $id);
    }

    private static function isPaidFor(Subscription $subscription): bool
    {
        return $subscription->trial_end === null;
    }

    /** The ID of the payment of the latest invoice, or null when there was nothing to pay. */
    public static function payment(StripeClient $stripe, Subscription $subscription): ?string
    {
        return self::paymentOf($stripe, (string) $subscription->latest_invoice);
    }

    public static function paymentOf(StripeClient $stripe, string|Invoice $invoice): ?string
    {
        $invoice = $stripe->invoices->retrieve(is_string($invoice) ? $invoice : (string) $invoice->id, ['expand' => Version::isBefore('2025-03-31.basil') ? [] : ['payments']])->toArray();

        return Version::isBefore('2025-03-31.basil') ? $invoice['payment_intent'] : $invoice['payments']['data'][0]['payment']['payment_intent'] ?? null;
    }

    /** @return array<string, mixed> The documented part of an object, without IDs. Times count from its start. */
    private static function seen(Invoice|Subscription $object, string $schema): array
    {
        $documented = OpenApi::documented($object->toArray(), $schema);
        if (is_array($documented)) {
            unset($documented['amount_paid_off_stripe']); // Stripe leaves it out, although its specification requires it.
        }

        return self::plain(is_array($documented) ? $documented : [], $object->created);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function plain(array $values, int $start): array
    {
        foreach ($values as $name => $value) {
            $values[$name] = match (true) {
                in_array($name, self::OWN, true) => null,
                in_array($name, self::RELATIVE, true) && is_int($value) => (int) round(($value - $start) / 60) * 60, // Stripe can take a second or two.
                is_int($value) && $value > 1_000_000_000 => 'time',
                $name === 'url' && is_string($value) => (string) preg_replace('/(sub|in)_[A-Za-z0-9]+/', '$1', $value),
                is_array($value) && ($value['object'] ?? null) === 'line_item' => self::plain(['description' => is_string($value['description'])] + $value, $start),
                is_array($value) => self::plain($value, $start),
                is_string($value) && preg_match('/^(ch|cus|il|in|pi|pm|price|prod|seti|si|sub)_[A-Za-z0-9]+$/', $value, $match) === 1 => $match[1],
                default => $value,
            };
        }

        return $values;
    }

    /**
     * @param  callable(): StripeObject  $list
     * @param  list<string>  $ids
     * @return array<string, mixed> Which ones were found, by their place in $ids.
     */
    private static function found(callable $list, array $ids): array
    {
        return Scenarios::observe(function () use ($list, $ids) {
            $page = $list();

            return ['found' => array_map(fn (StripeObject $object) => array_search($object['id'], $ids, true), $page['data']), 'has_more' => $page['has_more'], 'url' => $page['url']];
        });
    }

    /**
     * @param  callable(string): (callable(): array<string, mixed>)  $try
     * @param  list<string>  $paths
     * @return array<string, mixed>
     */
    private static function each(callable $try, array $paths): array
    {
        return array_combine($paths, array_map(fn (string $path) => Scenarios::observe($try($path)), $paths));
    }

    /** @return array{kind: string|null} The kind of object at a path, or "id" where only the ID is. In a list the first one counts. */
    private static function kind(StripeObject $object, string $path): array
    {
        $value = $object->toArray();
        foreach (explode('.', $path) as $step) {
            $value = is_array($value) ? $value[$step] ?? null : null;
            $value = $step === 'data' && is_array($value) ? $value[0] ?? null : $value;
        }

        return ['kind' => is_string($value) ? 'id' : ($value === null ? null : $value['object'] ?? 'plain')];
    }
}
