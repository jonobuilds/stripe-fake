<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;

/**
 * Stories that change the settings of an account, or need one in the United States. They are told in a sandbox of their own, whose key is in STRIPE_SANDBOX_TEST_KEY.
 *
 * @link https://docs.stripe.com/sandboxes
 */
final class SandboxStories
{
    private const NAME = 'stripe-fake contract test';

    private const OAKLAND = ['line1' => '1 Frank H Ogawa Plaza', 'city' => 'Oakland', 'state' => 'CA', 'postal_code' => '94612', 'country' => 'US'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [...self::settings(), ...self::taxes(), ...self::money(), ...self::methods(), ...UnpaidSandboxStories::all(), ...ShareSandboxStories::all(), ...AccountSandboxStories::all(), ...PayoutSandboxStories::all(), ...IssuingSandboxStories::all(), ...PhaseShareStories::all(), ...IssuedCardStories::all(), ...TreasuryStories::all(), ...SellerStories::all()];
    }

    /** @return array<string, Closure(Story): void> */
    private static function settings(): array
    {
        return [
            'allow and block lists of Stripe' => function (Story $story): void {
                $stripe = $story->stripe;
                $list = fn (string $alias) => $stripe->radar->valueLists->all(['alias' => $alias])->data[0];
                $put = function (string $alias, string $value) use ($stripe, $story, $list): string {
                    $id = $stripe->radar->valueListItems->create(['value_list' => $list($alias)->id, 'value' => $value])->id;
                    $story->remove(fn () => $stripe->radar->valueListItems->delete($id));

                    return $id;
                };
                $pay = fn (array $more = []) => $stripe->paymentIntents->create($more + ['amount' => 700, 'currency' => 'usd', 'confirm' => true, 'payment_method' => 'pm_card_jcb', 'return_url' => 'https://example.com', 'expand' => ['latest_charge.outcome.rule']]);
                $story->tell('all', fn () => array_map(fn (object $one): array => [$one->alias, $one->name, $one->item_type, $one->created_by], array_values(array_filter($stripe->radar->valueLists->all(['limit' => 100])->data, fn (object $one): bool => $one->created_by === 'Stripe'))));
                $story->tell('renamed', fn () => $stripe->radar->valueLists->update($list('email_blocklist')->id, ['name' => 'Mine']));
                $story->tell('deleted', fn () => $stripe->radar->valueLists->delete($list('email_blocklist')->id));
                $story->tell('taken alias', fn () => $stripe->radar->valueLists->create(['alias' => 'email_blocklist', 'name' => 'Mine']));

                $mail = 'blocked-'.bin2hex(random_bytes(4)).'@example.com';
                $customer = $stripe->customers->create(['email' => $mail])->id;
                $put('email_blocklist', $mail);
                $story->waits(5);
                $story->tell('blocked', fn () => $pay(['customer' => $customer]));
                $story->tell('blocked charge', fn () => $stripe->charges->all(['customer' => $customer, 'expand' => ['data.outcome.rule']])->data[0]);
                $put('email_allowlist', $mail);
                $story->waits(5);
                $story->tell('allowed all the same', fn () => $pay(['customer' => $customer]));
            },
            'refund for fraud' => function (Story $story): void {
                $stripe = $story->stripe;
                $mails = ['billing' => 'b'.bin2hex(random_bytes(4)).'@example.com', 'customer' => 'c'.bin2hex(random_bytes(4)).'@example.com', 'receipt' => 'r'.bin2hex(random_bytes(4)).'@example.com'];
                $found = function (string $alias) use ($stripe): array {
                    $list = $stripe->radar->valueLists->all(['alias' => $alias])->data[0];

                    return $stripe->radar->valueListItems->all(['value_list' => $list->id, 'limit' => 100])->data;
                };
                $customer = $stripe->customers->create(['email' => $mails['customer']]);
                $card = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_discover'], 'billing_details' => ['email' => $mails['billing']]]);
                $charge = $stripe->paymentIntents->create(['amount' => 700, 'currency' => 'usd', 'confirm' => true, 'customer' => $customer->id, 'payment_method' => $card->id, 'receipt_email' => $mails['receipt'], 'return_url' => 'https://example.com'])->latest_charge;
                $story->remove(function () use ($stripe, $found, $mails, $card): void {
                    foreach ([...$found('email_blocklist'), ...$found('card_fingerprint_blocklist')] as $item) {
                        if (in_array($item->value, [...$mails, $card->card->fingerprint], true)) {
                            $stripe->radar->valueListItems->delete($item->id);
                        }
                    }
                });
                $story->tell('refunded', fn () => $stripe->refunds->create(['charge' => $charge, 'reason' => 'fraudulent', 'amount' => 100]));
                $story->tell('charge', fn () => $stripe->charges->retrieve($charge)->fraud_details);
                $story->waits(4);
                $story->tell('emails', fn () => array_values(array_intersect_key(array_flip($mails), array_flip(array_map(fn (object $item): string => $item->value, $found('email_blocklist'))))));
                $story->tell('card', fn () => count(array_filter($found('card_fingerprint_blocklist'), fn (object $item): bool => $item->value === $card->card->fingerprint)));
                $story->tell('the same card', fn () => $stripe->paymentIntents->create(['amount' => 700, 'currency' => 'usd', 'confirm' => true, 'payment_method' => 'pm_card_discover', 'return_url' => 'https://example.com']));
            },
            'webhook endpoint' => function (Story $story): void {
                $of = $story->stripe->webhookEndpoints;
                $made = $story->tell('created', fn () => $of->create(['url' => 'https://example.com/webhooks', 'enabled_events' => ['charge.succeeded', 'invoice.paid'], 'description' => self::NAME, 'metadata' => ['a' => 'b'], 'api_version' => '2023-08-16']));
                $story->tell('found', fn () => $of->retrieve($made->id));
                $story->tell('listed', fn () => $of->all(['limit' => 1])->data[0]);
                $story->tell('changed', fn () => $of->update($made->id, ['url' => 'https://example.com/other', 'enabled_events' => ['*'], 'description' => '', 'metadata' => ['a' => '', 'c' => 'd']]));
                $story->tell('off', fn () => $of->update($made->id, ['disabled' => true]));
                $story->tell('on', fn () => $of->update($made->id, ['disabled' => false]));
                $story->tell('unknown event', fn () => $of->update($made->id, ['enabled_events' => ['charge.nonsense']]));
                $story->tell('no events', fn () => $of->update($made->id, ['enabled_events' => []]));
                $story->tell('deleted', fn () => $of->delete($made->id));
                $story->tell('gone', fn () => $of->retrieve($made->id));
                $story->tell('deleted twice', fn () => $of->delete($made->id));
                $story->tell('changed when gone', fn () => $of->update($made->id, ['disabled' => true]));
            },
            'webhook endpoint that is refused' => function (Story $story): void {
                $of = $story->stripe->webhookEndpoints;
                $events = ['enabled_events' => ['invoice.paid']];
                foreach (['no scheme' => 'example.com', 'nonsense' => 'nonsense', 'another scheme' => 'ftp://example.com'] as $name => $url) {
                    $story->tell($name, fn () => $of->create(['url' => $url] + $events));
                }
                $story->tell('without encryption', function () use ($of, $events, $story) {
                    $made = $of->create(['url' => 'http://example.com/webhooks'] + $events);
                    $story->remove(fn () => $of->delete($made->id));

                    return $made;
                });
                $story->tell('no url', fn () => $of->create($events));
                $story->tell('no events', fn () => $of->create(['url' => 'https://example.com']));
                $story->tell('unknown event', fn () => $of->create(['url' => 'https://example.com', 'enabled_events' => ['nonsense']]));
                $story->tell('part of a name', fn () => $of->create(['url' => 'https://example.com', 'enabled_events' => ['invoice.*']]));
                $story->tell('every event and one', fn () => $of->create(['url' => 'https://example.com', 'enabled_events' => ['*', 'invoice.paid']]));
                $story->tell('one event twice', function () use ($of, $story) {
                    $made = $of->create(['url' => 'https://example.com', 'enabled_events' => ['invoice.paid', 'invoice.paid']]);
                    $story->remove(fn () => $of->delete($made->id));

                    return $made;
                });
                $story->tell('an event that has to be named', function () use ($of, $story) {
                    $made = $of->create(['url' => 'https://example.com', 'enabled_events' => ['issuing_authorization.request']]);
                    $story->remove(fn () => $of->delete($made->id));

                    return $made;
                });
                $story->tell('an event for one endpoint only', fn () => $of->create(['url' => 'https://example.com', 'enabled_events' => ['issuing_authorization.request']]));
                $story->tell('unknown', fn () => $of->retrieve('we_doesNotExist'));
            },
            'webhook endpoint for connected accounts' => function (Story $story): void {
                $of = $story->stripe->webhookEndpoints;
                $made = $story->tell('created', fn () => $of->create(['url' => 'https://example.com/connect', 'enabled_events' => ['account.updated'], 'connect' => true]));
                $made === null || $story->remove(fn () => $of->delete($made->id));
            },
            'domain for wallets' => function (Story $story): void {
                $of = $story->stripe->paymentMethodDomains;
                $name = 'stripe-fake-'.bin2hex(random_bytes(6)).'.example.com';
                $told = fn ($domain): array => ['domain_name' => 'name'] + array_diff_key($domain->toArray(), ['id' => 1, 'created' => 1] + (Version::isBefore('2025-02-24.acacia') ? ['amazon_pay' => 1] : []) + (Version::isBefore('2025-03-31.basil') ? ['klarna' => 1] : [])); // Stripe has these before its specification does.
                $made = $of->create(['domain_name' => $name]);
                $story->tell('created', fn () => $told($made));
                $story->tell('found', fn () => $told($of->retrieve($made->id)));
                $story->tell('again', fn () => $told($of->create(['domain_name' => $name])));
                $story->tell('checked', fn () => $told($of->validate($made->id)));
                $story->tell('off', fn () => $told($of->update($made->id, ['enabled' => false])));
                $story->tell('checked when off', fn () => $told($of->validate($made->id)));
                $story->tell('listed', fn () => array_map($told, $of->all(['domain_name' => $name])->data));
                $story->tell('listed when on', fn () => array_map($told, $of->all(['domain_name' => $name, 'enabled' => true])->data));
                $story->tell('new but off', fn () => $told($of->create(['domain_name' => "a.{$name}", 'enabled' => false])));
                $story->tell('with a scheme', fn () => $of->create(['domain_name' => 'https://example.com'])->domain_name);
                $story->tell('with a path', fn () => $of->create(['domain_name' => 'example.com/shop']));
                $story->tell('one word', fn () => array_diff_key($told($of->create(['domain_name' => 'nonsense'])), ['apple_pay' => 1]));
                $story->tell('with a port', fn () => $of->create(['domain_name' => 'example.com:8080']));
                $story->tell('empty', fn () => $of->create(['domain_name' => '']));
                $story->tell('no name', fn () => $of->create([]));
                $story->tell('unknown', fn () => $of->retrieve('pmd_doesNotExist'));
                $story->tell('unknown, changed', fn () => $of->update('pmd_doesNotExist', ['enabled' => false]));
                $story->tell('unknown, checked', fn () => $of->validate('pmd_doesNotExist'));
            },
            'choice of payment methods' => function (Story $story): void {
                $of = $story->stripe->paymentMethodConfigurations;
                $prefers = fn (string $preference): array => ['display_preference' => ['preference' => $preference]];
                $told = fn ($configuration): array => array_intersect_key($configuration->toArray(), array_flip(['active', 'application', 'card', 'is_default', 'klarna', 'link', 'livemode', 'name', 'object', 'parent']));
                $made = $of->create(['name' => self::NAME, 'card' => $prefers('off'), 'klarna' => $prefers('on')]);
                $story->remove(fn () => $of->update($made->id, ['active' => false]));
                $story->tell('created', fn () => $told($made));
                $story->tell('found', fn () => $told($of->retrieve($made->id)));
                $story->tell('changed', fn () => $told($of->update($made->id, ['name' => 'Another', 'card' => $prefers('on'), 'link' => $prefers('on')])));
                $story->tell('as the parent has it', fn () => $told($of->update($made->id, ['klarna' => $prefers('none')])));
                $story->tell('off', fn () => $told($of->update($made->id, ['active' => false])));
                $story->tell('changed when off', fn () => $told($of->update($made->id, ['name' => 'Off'])));
                if (! Version::isBefore('2024-04-10')) { // The list cannot be longer before that.
                    $story->tell('the first one', fn () => array_values(array_map(fn ($one): array => array_diff_key($told($one), ['klarna' => 1]), array_filter($of->all(['limit' => 100])->data, fn ($one): bool => $one->is_default))));
                    $story->tell('the first one, off', fn () => $of->update(array_values(array_filter($of->all(['limit' => 100])->data, fn ($one): bool => $one->is_default))[0]->id, ['active' => false]));
                }
                $story->tell('no name', function () use ($of, $told, $story): array {
                    $made = $of->create();
                    $story->remove(fn () => $of->update($made->id, ['active' => false]));

                    return $told($made);
                });
                $story->tell('unknown preference', fn () => $of->create(['card' => $prefers('nonsense')]));
                $story->tell('unknown parent', fn () => $of->create(['parent' => 'pmc_doesNotExist']));
                $story->tell('unknown', fn () => $of->retrieve('pmc_doesNotExist'));
            },
            ...(Version::has('BalanceSettings', 'update') ? ['balance settings' => function (Story $story): void {
                $of = $story->stripe->balanceSettings;
                $back = fn () => $of->update(['payments' => ['payouts' => ['schedule' => ['interval' => 'daily'], 'minimum_balance_by_currency' => ''], 'settlement_timing' => ['delay_days_override' => '']]]);
                $story->remove($back);
                $told = function ($settings): array { // Whether payouts are on depends on the account.
                    $shown = $settings->toArray();
                    unset($shown['payments']['payouts']['status']);
                    if (Version::isBefore('2026-12-16.endive')) { // Stripe has these before its specification does.
                        unset($shown['payments']['default_settlement_currency'], $shown['payments']['settlement_currencies']);
                    }
                    if (Version::isBefore('2026-06-24.dahlia')) {
                        unset($shown['payments']['payouts']['automatic_transfer_rules_by_currency'], $shown['payments']['settlement_timing']['start_of_day']);
                    }

                    return $shown;
                };
                $changes = [
                    'weekly' => ['payouts' => ['schedule' => ['interval' => 'weekly', 'weekly_payout_days' => ['friday']], 'statement_descriptor' => 'SHOP']],
                    'another day' => ['payouts' => ['schedule' => ['weekly_payout_days' => ['monday', 'tuesday']]]],
                    'monthly' => ['payouts' => ['schedule' => ['interval' => 'monthly', 'monthly_payout_days' => [1, 15]]]],
                    'by hand' => ['payouts' => ['schedule' => ['interval' => 'manual']]],
                    'daily' => ['payouts' => ['schedule' => ['interval' => 'daily']]],
                    'later' => ['settlement_timing' => ['delay_days_override' => 7]],
                    'as before' => ['settlement_timing' => ['delay_days_override' => '']],
                    'something stays' => ['payouts' => ['minimum_balance_by_currency' => ['usd' => 5000]]],
                    'nothing stays' => ['payouts' => ['minimum_balance_by_currency' => '']],
                    'weekly without a day' => ['payouts' => ['schedule' => ['interval' => 'weekly']]],
                    'daily with a day' => ['payouts' => ['schedule' => ['interval' => 'daily', 'weekly_payout_days' => ['friday']]]],
                    'monthly without a day' => ['payouts' => ['schedule' => ['interval' => 'monthly']]],
                    'day 32' => ['payouts' => ['schedule' => ['interval' => 'monthly', 'monthly_payout_days' => [32]]]],
                    'too soon' => ['settlement_timing' => ['delay_days_override' => 0]],
                    ...(Version::isBefore('2026-06-24.dahlia') ? [] : [
                        'start of the day without a time zone' => ['settlement_timing' => ['start_of_day' => ['hour' => 3, 'minutes' => 0]]],
                        'start of the day without an hour' => ['settlement_timing' => ['start_of_day' => ['minutes' => 30, 'timezone' => 'America/New_York']]],
                        'start of the day without minutes' => ['settlement_timing' => ['start_of_day' => ['hour' => 3, 'timezone' => 'America/New_York']]],
                    ]),
                    'too late' => ['settlement_timing' => ['delay_days_override' => 400]],
                    'too little' => ['payouts' => ['minimum_balance_by_currency' => ['usd' => -1]]],
                    'text that is too long' => ['payouts' => ['statement_descriptor' => str_repeat('A', 23)]],
                    'text that is too short' => ['payouts' => ['statement_descriptor' => 'A']],
                    'unknown interval' => ['payouts' => ['schedule' => ['interval' => 'yearly']]],
                ];
                $back();
                $of->update(['payments' => ['payouts' => ['statement_descriptor' => 'FIRST']]]);
                $story->tell('found', fn () => $told($of->retrieve()));
                foreach ($changes as $name => $change) {
                    $story->tell($name, fn () => $told($of->update(['payments' => $change])));
                }
                $story->tell('found afterwards', fn () => $told($of->retrieve()));
            }, ] : []),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function taxes(): array
    {
        $calculation = fn (array $more = []): array => $more + [
            'currency' => 'usd',
            'line_items' => [['amount' => 1000, 'reference' => 'mug', 'tax_code' => 'txcd_99999999'], ['amount' => 5000, 'quantity' => 2, 'reference' => 'spoon', 'tax_behavior' => 'inclusive', 'tax_code' => 'txcd_99999999']],
            'customer_details' => ['address' => self::OAKLAND, 'address_source' => 'shipping'],
        ];
        $taxed = fn (Closure $tell): Closure => function (Story $story) use ($tell): void {
            $story->inTheFake(fn (StripeFake $fake) => $fake->chargesTax(10.75, 'sales_tax', country: 'US', state: 'CA'));
            $tell($story);
        };

        return [
            'tax of a sale' => $taxed(function (Story $story) use ($calculation): void {
                $of = $story->stripe->tax;
                $made = $story->tell('calculated', fn () => $of->calculations->create($calculation()));
                Version::has('Tax\Calculation', 'retrieve') && $story->tell('found', fn () => $of->calculations->retrieve($made->id));
                $story->tell('its lines', fn () => $of->calculations->allLineItems($made->id));
                $sale = $story->tell('recorded', fn () => $of->transactions->createFromCalculation(['calculation' => $made->id, 'reference' => 'order '.$made->id, 'metadata' => ['a' => 'b'], 'expand' => ['line_items']]));
                $story->tell('recorded again', fn () => $of->transactions->createFromCalculation(['calculation' => $made->id, 'reference' => 'another '.$made->id]));
                $story->tell('sale found', fn () => $of->transactions->retrieve($sale->id));
                $lines = $story->tell('lines of the sale', fn () => $of->transactions->allLineItems($sale->id));
                $back = $story->tell('part back', fn () => $of->transactions->createReversal(['mode' => 'partial', 'original_transaction' => $sale->id, 'reference' => 'part '.$made->id, 'line_items' => [['amount' => -500, 'amount_tax' => -49, 'original_line_item' => $lines->data[0]->id, 'reference' => 'half a mug']], 'expand' => ['line_items']]));
                $story->tell('an amount back', fn () => $of->transactions->createReversal(['mode' => 'partial', 'original_transaction' => $sale->id, 'reference' => 'amount '.$made->id, 'flat_amount' => -1000, 'expand' => ['line_items']]));
                $story->tell('all back', fn () => $of->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'all '.$made->id, 'expand' => ['line_items']]));
                $story->tell('back of a return', fn () => $of->transactions->createReversal(['mode' => 'full', 'original_transaction' => $back->id, 'reference' => 'back '.$made->id]));
                $story->tell('the same reference', fn () => $of->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'part '.$made->id]));
                $story->tell('unknown sale', fn () => $of->transactions->createReversal(['mode' => 'full', 'original_transaction' => 'tax_doesNotExist', 'reference' => 'none '.$made->id]));
                $story->tell('unknown calculation', fn () => $of->transactions->createFromCalculation(['calculation' => 'taxcalc_doesNotExist', 'reference' => 'none '.$made->id]));
                $story->tell('unknown transaction', fn () => $of->transactions->retrieve('tax_doesNotExist'));
            }),
            'tax of a sale that is taken back at once' => $taxed(function (Story $story) use ($calculation): void {
                $of = $story->stripe->tax;
                $made = $of->calculations->create($calculation(['shipping_cost' => ['amount' => 700, 'tax_code' => 'txcd_00000000']]));
                $sale = $story->tell('recorded', fn () => $of->transactions->createFromCalculation(['calculation' => $made->id, 'reference' => 'order '.$made->id]));
                $story->tell('all back', fn () => $of->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'all '.$made->id, 'expand' => ['line_items']]));
                $story->tell('all back again', fn () => $of->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'again '.$made->id]));
                $story->tell('part afterwards', fn () => $of->transactions->createReversal(['mode' => 'partial', 'original_transaction' => $sale->id, 'reference' => 'part '.$made->id, 'flat_amount' => -1]));
            }),
            'tax of a sale that is taken back bit by bit' => $taxed(function (Story $story) use ($calculation): void {
                $of = $story->stripe->tax;
                $sell = function (array $more = []) use ($of, $calculation) {
                    $made = $of->calculations->create($calculation($more));

                    return $of->transactions->createFromCalculation(['calculation' => $made->id, 'reference' => 'order '.$made->id, 'expand' => ['line_items']]);
                };
                $return = fn ($sale, array $params) => $of->transactions->createReversal($params + ['mode' => 'partial', 'original_transaction' => $sale->id, 'reference' => bin2hex(random_bytes(8)), 'expand' => ['line_items']]);
                $lines = fn ($made): array => [array_map(fn ($line): array => [$line->amount, $line->amount_tax, $line->reference], $made->line_items->data), $made->shipping_cost?->toArray()];
                $sale = $sell(['shipping_cost' => ['amount' => 700, 'tax_code' => 'txcd_00000000']]);
                $story->tell('first', fn () => $lines($return($sale, ['flat_amount' => -1000])));
                $story->tell('second', fn () => $lines($return($sale, ['flat_amount' => -999])));
                $story->tell('too much', fn () => $return($sale, ['flat_amount' => -9999]));
                $story->tell('the rest', fn () => $lines($return($sale, ['flat_amount' => -4809])));
                $story->tell('after everything', fn () => $return($sale, ['flat_amount' => -1]));
                $story->tell('shipping after everything', fn () => $return($sale, ['shipping_cost' => ['amount' => -100, 'amount_tax' => 0]]));
                $story->tell('nothing', fn () => $return($sale, []));
                $story->tell('more instead of less', fn () => $return($sale, ['flat_amount' => 100]));
                $sale = $sell();
                $mug = fn (int $amount, int $tax): array => ['line_items' => [['amount' => $amount, 'amount_tax' => $tax, 'original_line_item' => $sale->line_items->data[0]->id, 'reference' => 'mug again']]];
                $story->tell('too much of a line', fn () => $return($sale, $mug(-2000, -216)));
                $story->tell('more of a line', fn () => $return($sale, $mug(100, 10)));
                $story->tell('unknown line', fn () => $return($sale, ['line_items' => [['amount' => -1, 'amount_tax' => 0, 'original_line_item' => 'tax_li_nope', 'reference' => 'a']]]));
                $part = $return($sale, $mug(-1000, -108));
                $story->tell('a whole line', fn () => $lines($part));
                $story->tell('the line again', fn () => $return($sale, $mug(-1, 0)));
                $story->tell('no shipping', fn () => $return($sale, ['shipping_cost' => ['amount' => -1, 'amount_tax' => 0]]));
                $story->tell('part of a return', fn () => $return($part, ['flat_amount' => -1]));
                $story->tell('back of the return', fn () => $lines($return($part, ['mode' => 'full'])));
                $story->tell('back of it again', fn () => $return($part, ['mode' => 'full']));
                $story->tell('an amount and lines', fn () => $return($sale, ['flat_amount' => -1] + $mug(-1, 0)));
                $story->tell('everything with an amount', fn () => $return($sale, ['mode' => 'full', 'flat_amount' => -1]));
                $story->tell('everything with lines', fn () => $return($sale, ['mode' => 'full'] + $mug(-1, 0)));
                $story->tell('everything now', fn () => $lines($return($sale, ['mode' => 'full'])));
            }),
            'tax for different customers' => $taxed(function (Story $story) use ($calculation): void {
                $of = $story->stripe->tax->calculations;
                $address = fn (array $more, array $details = []): array => $calculation(['customer_details' => $details + ['address' => $more + self::OAKLAND, 'address_source' => 'billing']]);
                $story->tell('where nothing is collected', fn () => $of->create($address(['line1' => '1100 Congress Ave', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701'])));
                $story->tell('exempt', fn () => $of->create($address([], ['taxability_override' => 'customer_exempt'])));
                $story->tell('reverse charge', fn () => $of->create($address([], ['taxability_override' => 'reverse_charge'])));
                $story->tell('not taxable', fn () => $of->create($calculation(['line_items' => [['amount' => 1000, 'reference' => 'gift', 'tax_code' => 'txcd_00000000']]])));
                $story->tell('with an ID', fn () => $of->create($address([], ['tax_ids' => [['type' => 'eu_vat', 'value' => 'DE123456789']]])));
                $story->tell('no address', fn () => $of->create($calculation(['customer_details' => []])));
                $story->tell('no source', fn () => $of->create($calculation(['customer_details' => ['address' => self::OAKLAND]])));
                $story->tell('no postal code', fn () => $of->create($address(['postal_code' => ''])));
                $story->tell('nonsense as a country', fn () => $of->create($address(['country' => 'XX'])));
                $story->tell('no customer', fn () => $of->create(array_diff_key($calculation(), ['customer_details' => 1])));
                $story->tell('unknown customer', fn () => $of->create(['customer' => 'cus_doesNotExist'] + array_diff_key($calculation(), ['customer_details' => 1])));
                $story->tell('no lines', fn () => $of->create($calculation(['line_items' => []])));
                $story->tell('the same reference', fn () => $of->create($calculation(['line_items' => [['amount' => 1, 'reference' => 'a'], ['amount' => 1, 'reference' => 'a']]])));
                $story->tell('no reference', fn () => $of->create($calculation(['line_items' => [['amount' => 100], ['amount' => 200]], 'expand' => ['line_items']])));
                $story->tell('less than nothing', fn () => $of->create($calculation(['line_items' => [['amount' => -100, 'reference' => 'a']]])));
                $story->tell('nothing', fn () => $of->create($calculation(['line_items' => [['amount' => 0, 'reference' => 'a']]])));
                $story->tell('unknown tax code', fn () => $of->create($calculation(['line_items' => [['amount' => 100, 'reference' => 'a', 'tax_code' => 'txcd_1']]])));
                $story->tell('unknown', fn () => $of->allLineItems('taxcalc_doesNotExist'));
            }),
            'tax for a customer with an address' => $taxed(function (Story $story) use ($calculation): void {
                $customer = $story->customer(null);
                $of = $story->stripe->tax->calculations;
                $ofCustomer = fn (): array => ['customer' => $customer] + array_diff_key($calculation(), ['customer_details' => 1]);
                $story->tell('no address yet', fn () => $of->create($ofCustomer()));
                $story->stripe->customers->update($customer, ['address' => self::OAKLAND]);
                $story->tell('billing address', fn () => $of->create($ofCustomer()));
                $story->stripe->customers->update($customer, ['shipping' => ['name' => 'Sam', 'address' => ['line1' => '1100 Congress Ave', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701', 'country' => 'US']]]);
                $story->tell('shipping address', fn () => $of->create($ofCustomer()));
                $story->stripe->customers->update($customer, ['tax_exempt' => 'exempt', 'shipping' => '']);
                $story->tell('exempt', fn () => $of->create($ofCustomer()));
                $story->tell('both', fn () => $of->create(['customer' => $customer] + $calculation()));
            }),
            ...self::shares(),
            'places where tax is collected' => function (Story $story): void {
                if (Version::isBefore('2024-06-20')) {
                    return; // They are newer.
                }
                $of = $story->stripe->tax->registrations;
                $end = fn ($made) => $story->remove(fn () => $of->update($made->id, ['expires_at' => 'now']));
                $in = fn (string $state, array $more = []): array => $more + ['country' => 'US', 'country_options' => ['us' => ['state' => $state, 'type' => 'state_sales_tax']], 'active_from' => 'now'];
                $made = $story->tell('created', fn () => $of->create($in('WA')));
                $made === null || $end($made);
                $story->tell('found', fn () => $of->retrieve($made->id));
                $story->tell('again', fn () => $of->create($in('WA')));
                $later = $story->tell('later', fn () => $of->create($in('OH', ['active_from' => $story->start + 30 * 86400, 'expires_at' => $story->start + 60 * 86400])));
                $later === null || $end($later);
                $story->tell('later, changed', fn () => $of->update($later->id, ['active_from' => 'now', 'expires_at' => '']));
                $story->isReal() && sleep(2); // Within the same second, Stripe says that it ends before it begins.
                $story->tell('ended', fn () => $of->update($later->id, ['expires_at' => 'now']));
                $story->tell('ended, changed', fn () => $of->update($later->id, ['expires_at' => $story->start + 60 * 86400]));
                $story->tell('ended, found', fn () => $of->retrieve($later->id));
                $story->tell('end before it begins', fn () => $of->create($in('GA', ['expires_at' => $story->start - 86400])));
                $story->tell('from long ago', fn () => $of->create($in('GA', ['active_from' => $story->start - 400 * 86400])));
                $story->tell('no state', fn () => $of->create(['country' => 'US', 'country_options' => ['us' => ['type' => 'state_sales_tax']], 'active_from' => 'now']));
                $story->tell('unknown state', fn () => $of->create($in('XX')));
                $story->tell('no sales tax there', fn () => $of->create($in('OR')));
                $story->tell('another country', fn () => $of->create(['country' => 'US', 'country_options' => ['gb' => ['type' => 'standard']], 'active_from' => 'now']));
                $story->tell('no options', fn () => $of->create(['country' => 'US', 'active_from' => 'now']));
                $story->tell('no start', fn () => $of->create(['country' => 'US', 'country_options' => ['us' => ['state' => 'WA', 'type' => 'state_sales_tax']]]));
                $story->tell('unknown', fn () => $of->retrieve('taxreg_doesNotExist'));
            },
            'tax settings' => function (Story $story): void {
                if (Version::isBefore('2024-06-20')) {
                    return;
                }
                $of = $story->stripe->tax->settings;
                $home = ['line1' => '354 Oyster Point Blvd', 'city' => 'South San Francisco', 'state' => 'CA', 'postal_code' => '94080', 'country' => 'US'];
                $back = fn () => $of->update(['defaults' => ['tax_behavior' => 'exclusive', 'tax_code' => 'txcd_99999999'], 'head_office' => ['address' => $home]]);
                $story->remove($back);
                $story->tell('set', $back);
                $story->tell('found', fn () => $of->retrieve());
                $story->tell('another default', fn () => $of->update(['defaults' => ['tax_behavior' => 'inferred_by_currency']]));
                $story->tell('another code', fn () => $of->update(['defaults' => ['tax_code' => 'txcd_10103000']]));
                $story->tell('another office', fn () => $of->update(['head_office' => ['address' => self::OAKLAND]]));
                $story->tell('part of an address', fn () => $of->update(['head_office' => ['address' => ['country' => 'US']]]));
                $story->tell('unknown code', fn () => $of->update(['defaults' => ['tax_code' => 'txcd_1']]));
                $story->tell('unknown behaviour', fn () => $of->update(['defaults' => ['tax_behavior' => 'nonsense']]));
            },
        ];
    }

    /**
     * Taxes of a state, a county, a city and districts. The head office of the sandbox is in South San Francisco.
     * Stripe allows 1,000 calculations a day in test mode, and these need about 30 for each API version.
     *
     * @return array<string, Closure(Story): void>
     */
    private static function shares(): array
    {
        [$goods, $clothes, $gift, $book] = ['txcd_99999999', 'txcd_30011000', 'txcd_00000000', 'txcd_10103000'];
        $places = [
            'San Francisco Bay' => ['line1' => '354 Oyster Point Blvd', 'city' => 'South San Francisco', 'state' => 'CA', 'postal_code' => '94080', 'country' => 'US'],
            'New York City' => ['line1' => '350 5th Ave', 'city' => 'New York', 'state' => 'NY', 'postal_code' => '10118', 'country' => 'US'],
            'Garden City' => ['line1' => '630 Old Country Rd', 'city' => 'Garden City', 'state' => 'NY', 'postal_code' => '11530', 'country' => 'US'],
        ];
        $told = fn (Closure $tell): Closure => function (Story $story) use ($tell, $places, $clothes, $book): void {
            $story->inTheFake(function (StripeFake $fake) use ($story, $places, $clothes, $book): void {
                $story->stripe->tax->settings->update(['head_office' => ['address' => $places['San Francisco Bay']]]);
                $fake->chargesSalesTax('CA', 6, county: ['San Mateo' => 1.25], districts: [
                    'San Mateo County Additional Transit District' => 0.5, 'San Mateo County Retail Transactions and Use Tax' => 0.5, 'San Mateo County Transit District' => 0.5,
                    'San Mateo County Transportation Authority' => 0.5, 'South San Francisco Transactions and Use Tax' => 0.5,
                    '2020 Peninsula Corridor Joint Powers Board Retail Transactions and Use Tax' => 0.125,
                ]);
                $fake->chargesTax(0, 'sales_tax', 'US', 'CA', taxCode: $book);
                $fake->chargesTax(0, 'sales_tax', 'US', 'CA', taxCode: 'txcd_92010001'); // Shipping.
                $fake->chargesSalesTax('NY', 4, county: ['New York' => 0], city: ['New York (New York)' => 4.5], districts: ['Metropolitan Commuter Transportation District (New York City)' => 0.375], in: 'New York');
                $fake->chargesSalesTax('NY', 4, county: ['Nassau' => 4.25], districts: ['Metropolitan Commuter Transportation District (excluding New York City)' => 0.375], in: 'Garden City');
                $fake->chargesSalesTax('NY', 0, taxCode: $clothes);
                $fake->chargesSalesTax('NY', 0, city: ['New York (New York)' => 0], districts: ['Metropolitan Commuter Transportation District (New York City)' => 0], in: 'New York', taxCode: $clothes);
            });
            $tell($story);
        };
        $calculate = fn (Story $story, string $place, array $lines, array $more = [], array $customer = []) => $story->stripe->tax->calculations->create($more + [
            'currency' => 'usd',
            'line_items' => array_map(fn (array $line, int $number): array => ['amount' => $line[0], 'tax_code' => $line[1], 'tax_behavior' => $line[2] ?? 'exclusive', 'reference' => "line {$number}"], $lines, array_keys($lines)),
            'customer_details' => $customer + ['address' => $places[$place], 'address_source' => 'shipping'],
            'expand' => ['line_items.data.tax_breakdown'],
        ]);

        return [
            'taxes of a state, a county, a city and districts' => $told(function (Story $story) use ($calculate, $places, $goods, $clothes, $gift, $book): void {
                foreach (array_keys($places) as $place) {
                    foreach ([55, 999, 1234, 98765] as $amount) {
                        $story->tell("{$amount} in {$place}", fn () => $calculate($story, $place, [[$amount, $goods]]));
                    }
                    $story->tell("tax in the price in {$place}", fn () => $calculate($story, $place, [[3333, $goods, 'inclusive']]));
                    $story->tell("a gift in {$place}", fn () => $calculate($story, $place, [[3333, $gift]]));
                    $story->tell("an exempt customer in {$place}", fn () => $calculate($story, $place, [[3333, $goods]], customer: ['taxability_override' => 'customer_exempt']));
                    $story->tell("reverse charge in {$place}", fn () => $calculate($story, $place, [[3333, $goods]], customer: ['taxability_override' => 'reverse_charge']));
                }
                $story->tell('a book', fn () => $calculate($story, 'San Francisco Bay', [[3333, $book]]));
                $story->tell('clothes', fn () => $calculate($story, 'New York City', [[5000, $clothes]]));
                Version::isBefore('2024-04-10') || $story->tell('from another state', fn () => $calculate($story, 'San Francisco Bay', [[3333, $goods]], ['ship_from_details' => ['address' => $places['New York City']]]));
            }),
            'taxes of several lines, of which a state exempts some' => $told(function (Story $story) use ($calculate, $goods, $clothes, $gift): void {
                $sending = fn (int $amount): array => ['shipping_cost' => ['amount' => $amount, 'tax_code' => 'txcd_92010001'], 'expand' => ['line_items.data.tax_breakdown', 'shipping_cost.tax_breakdown']];
                $made = $story->tell('mixed', fn () => $calculate($story, 'Garden City', [[5000, $goods], [5000, $clothes], [5000, $gift], [5000, $clothes, 'inclusive']]));
                $story->tell('rounded together', fn () => $calculate($story, 'New York City', [[55, $goods], [155, $goods], [255, $goods], [355, $goods]]));
                $story->tell('with shipping', fn () => $calculate($story, 'New York City', [[3333, $goods]], $sending(700)));
                $story->tell('with shipping that is exempt', fn () => $calculate($story, 'San Francisco Bay', [[3333, $goods], [3333, $goods, 'inclusive']], $sending(700)));
                $story->tell('its lines', fn () => $story->stripe->tax->calculations->allLineItems($made->id, ['expand' => ['data.tax_breakdown']]));
                $sale = $story->tell('recorded', fn () => $story->stripe->tax->transactions->createFromCalculation(['calculation' => $made->id, 'reference' => 'order '.$made->id, 'expand' => ['line_items']]));
                $story->tell('taken back', fn () => $story->stripe->tax->transactions->createReversal(['mode' => 'full', 'original_transaction' => $sale->id, 'reference' => 'back '.$made->id, 'expand' => ['line_items']]));
            }),
            'an invoice for which a state exempts some lines' => $told(function (Story $story) use ($places, $goods, $clothes): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $stripe->customers->update($customer, ['address' => $places['Garden City']]);
                $draft = $stripe->invoices->create(['customer' => $customer, 'automatic_tax' => ['enabled' => true], 'currency' => 'usd', 'pending_invoice_items_behavior' => 'exclude']);
                foreach ([[5000, $goods, 'exclusive'], [7000, $clothes, 'exclusive'], [3333, $clothes, 'inclusive']] as [$amount, $code, $behaviour]) {
                    $stripe->invoiceItems->create(['customer' => $customer, 'invoice' => $draft->id, 'currency' => 'usd', 'amount' => $amount, 'tax_code' => $code, 'tax_behavior' => $behaviour]);
                }
                $bill = $story->tell('finalized', fn () => $stripe->invoices->finalizeInvoice($draft->id));
                $rates = [];
                foreach ($bill->total_taxes ?? $bill->total_tax_amounts as $tax) {
                    $rates[] = $tax->tax_rate_details->tax_rate ?? $tax->tax_rate;
                }
                foreach (array_unique($rates) as $number => $rate) {
                    $story->tell("tax rate {$number}", fn () => $stripe->taxRates->retrieve($rate));
                }
                $line = array_values(array_filter($bill->lines->data, fn ($line): bool => $line->amount === 7000))[0];
                $paid = $stripe->invoices->pay($bill->id);
                $story->tell('part credited', fn () => $stripe->creditNotes->create(['invoice' => $paid->id, 'lines' => [['type' => 'invoice_line_item', 'invoice_line_item' => $line->id, 'amount' => 1000]], 'credit_amount' => 1046]));
            }),
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function money(): array
    {
        return [
            'top-up' => function (Story $story): void {
                $of = $story->stripe->topups;
                $made = $of->create(['amount' => 5000, 'currency' => 'usd', 'description' => 'For refunds', 'statement_descriptor' => 'TOP UP', 'transfer_group' => 'group', 'metadata' => ['a' => 'b']]);
                $story->tell('created', fn () => $made);
                $story->tell('changed', fn () => $of->update($made->id, ['description' => 'For payouts', 'metadata' => ['a' => '', 'c' => 'd']]));
                $story->inTheFake(fn (StripeFake $fake) => $fake->topUp($made->id)->succeeds());
                $done = $story->soon(fn () => $of->retrieve($made->id), fn ($now): bool => $now->status !== 'pending');
                for ($tries = 0; $story->isReal() && $done->status === 'pending' && $tries < 60; $tries++) {
                    sleep(2);
                    $done = $of->retrieve($made->id);
                }
                $story->tell('there', fn () => $done);
                $story->tell('its money', fn () => $story->stripe->balanceTransactions->retrieve((string) $done->balance_transaction));
                $story->tell('canceled too late', fn () => $of->cancel($made->id));
                $story->tell('found', fn () => $of->retrieve($made->id));
            },
            'top-up that is canceled' => function (Story $story): void {
                $of = $story->stripe->topups;
                $made = $of->create(['amount' => 1, 'currency' => 'usd']);
                $story->tell('created', fn () => $made);
                $story->tell('canceled', fn () => $of->cancel($made->id));
                $story->tell('again', fn () => $of->cancel($made->id));
                $story->tell('nothing', fn () => $of->create(['amount' => 0, 'currency' => 'usd']));
                $story->tell('less than nothing', fn () => $of->create(['amount' => -5, 'currency' => 'usd']));
                $story->tell('no amount', fn () => $of->create(['currency' => 'usd']));
                $story->tell('no currency', fn () => $of->create(['amount' => 100]));
                $story->tell('long text', fn () => $of->create(['amount' => 100, 'currency' => 'usd', 'statement_descriptor' => str_repeat('A', 16)]));
                $story->tell('unknown', fn () => $of->retrieve('tu_doesNotExist'));
            },
            'top-up from a bank account that the application names' => function (Story $story): void {
                $of = $story->stripe->topups;
                foreach (['btok_us_verified', 'btok_us', 'btok_nope'] as $source) {
                    $story->tell($source, function () use ($of, $source): array {
                        $made = $of->create(['amount' => 100, 'currency' => 'usd', 'source' => $source])->toArray();

                        return ['payment_method' => $made['payment_method'] ?? null, 'status' => $made['status'], 'type' => $made['source']['type'], 'bank' => $made['source']['ach_debit']['last4'], 'usage' => $made['source']['usage']];
                    });
                }
            },
            'review that nobody opened' => function (Story $story): void {
                $story->tell('unknown', fn () => $story->stripe->reviews->retrieve('prv_doesNotExist'));
                $story->tell('approved', fn () => $story->stripe->reviews->approve('prv_doesNotExist'));
            },
        ];
    }

    /**
     * Payment methods that an account in the United Kingdom does not have.
     *
     * @return array<string, Closure(Story): void>
     */
    private static function methods(): array
    {
        $types = [
            'affirm' => ['usd', '2023-08-16'], 'cashapp' => ['usd', '2023-08-16'], 'zip' => ['usd', '2023-08-16'], 'kr_card' => ['krw', '2025-02-24.acacia'], 'fpx' => ['myr', '2023-08-16'],
            'upi' => ['inr', '2026-06-24.dahlia'], 'sunbit' => ['usd', '2026-06-24.dahlia'], 'scalapay' => ['eur', '2026-06-24.dahlia'], 'wero' => ['eur', '2026-12-16.endive'],
        ];
        $of = fn (string ...$types): array => [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => $types];
        $details = ['name' => 'Sam Smith', 'email' => 'sam@example.com', 'phone' => '+15555550123', 'address' => self::OAKLAND];
        $data = fn (string $type): array => ['confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => ['type' => $type, 'billing_details' => $details] + ($type === 'fpx' ? ['fpx' => ['bank' => 'affin_bank']] : [])] + $of($type);
        $stories = [];
        foreach ($types as $type => [$currency, $since]) {
            if (Version::isBefore($since)) {
                continue;
            }
            foreach (['approved' => true, 'refused' => false] as $name => $approves) {
                $stories["payment by {$type} that was {$name}"] = function (Story $story) use ($type, $currency, $approves, $data): void {
                    $stripe = $story->stripe;
                    $payment = $story->tell('waits', fn () => $stripe->paymentIntents->create(['amount' => 60000, 'currency' => $currency, 'capture_method' => 'automatic', 'shipping' => ['name' => 'Sam Smith', 'address' => self::OAKLAND]] + $data($type)));
                    $story->answersPage($payment, $approves);
                    $story->tell('answered', fn () => $stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                    if ($approves) {
                        $refund = $story->tell('refunded', fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                        $story->tell('arrived', fn () => $story->refundArrives($refund));
                    } else {
                        $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment->id));
                    }
                };
            }
        }

        $agreed = ['mandate_data' => ['customer_acceptance' => ['type' => 'offline']]];
        foreach (['cashapp' => 'usd', 'kr_card' => 'krw'] as $type => $currency) {
            if (Version::isBefore($types[$type][1])) {
                continue;
            }
            $stories["{$type} that was saved"] = function (Story $story) use ($type, $currency, $data, $agreed, $of): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null, hasClock: true);
                $story->tell('without a mandate', fn () => $stripe->setupIntents->create(['customer' => $customer] + $data($type)));
                $setup = $story->tell('waits', fn () => $stripe->setupIntents->create(['customer' => $customer] + $data($type) + $agreed));
                $story->answersPage($setup);
                $method = $story->tell('answered', fn () => $stripe->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]))->payment_method;
                $story->tell('saved', fn () => $stripe->paymentMethods->retrieve($method));
                $payment = ['amount' => 60000, 'currency' => $currency, 'customer' => $customer, 'confirm' => true, 'payment_method' => $method, 'expand' => ['latest_charge']] + $of($type);
                $story->tell('later', fn () => $stripe->paymentIntents->create(['off_session' => true] + $payment));
                $again = $story->tell('with the customer', fn () => $stripe->paymentIntents->create(['return_url' => 'https://example.com'] + $payment));
                if ($again?->status === 'requires_action') {
                    $stripe->paymentIntents->cancel($again->id);
                }
                $price = $stripe->prices->create(['currency' => $currency, 'unit_amount' => 60000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'stripe-fake contract test']])->id;
                $subscription = $story->tell('subscribed', fn () => $stripe->subscriptions->create(['customer' => $customer, 'default_payment_method' => $method, 'items' => [['price' => $price]]]));
                if ($subscription->status === 'active') {
                    $story->periodEnds($subscription->id, fn ($times) => $times->renews());
                    $story->tell('renewed', fn () => $stripe->subscriptions->retrieve($subscription->id, ['expand' => ['latest_invoice']]));
                } else { // The customer has to approve the first payment.
                    $story->tell('canceled', fn () => $stripe->subscriptions->cancel($subscription->id));
                }
            };
            $stories["{$type} that was not saved"] = function (Story $story) use ($type, $currency, $data, $agreed, $of): void {
                $stripe = $story->stripe;
                $customer = $story->customer(null);
                $setup = $story->tell('waits', fn () => $stripe->setupIntents->create(['customer' => $customer] + $data($type) + $agreed));
                $story->answersPage($setup, false);
                $story->tell('answered', fn () => $stripe->setupIntents->retrieve($setup->id, ['expand' => ['latest_attempt']]));
                $method = $story->tell('made', fn () => $stripe->paymentMethods->create(['type' => $type]))->id;
                $story->tell('attached', fn () => $stripe->paymentMethods->attach($method, ['customer' => $customer]));
                $story->tell('later', fn () => $stripe->paymentIntents->create(['amount' => 60000, 'currency' => $currency, 'customer' => $customer, 'confirm' => true, 'off_session' => true, 'payment_method' => $method] + $of($type)));
            };
        }

        $stories['money that is held by other payment methods'] = function (Story $story) use ($types, $data): void {
            foreach ($types as $type => [$currency, $since]) {
                if (Version::isBefore($since)) {
                    continue;
                }
                $payment = $story->tell("{$type} waits", fn () => $story->stripe->paymentIntents->create(['amount' => 60000, 'currency' => $currency, 'capture_method' => 'manual'] + $data($type)));
                if ($payment !== null) {
                    $story->answersPage($payment);
                    $story->tell("{$type} on hold", fn () => $story->stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                    $story->tell("{$type} captured", fn () => $story->stripe->paymentIntents->capture($payment->id, ['amount_to_capture' => 50000, 'expand' => ['latest_charge']]));
                }
            }
        };
        $stories['payments whose page was not opened'] = function (Story $story) use ($data, $agreed): void {
            foreach (['affirm' => ['usd', '2023-08-16'], 'crypto' => ['usd', '2025-08-27.basil'], 'pix' => ['brl', '2023-08-16'], 'afterpay_clearpay' => ['usd', '2023-08-16'], 'oxxo' => ['mxn', '2023-08-16']] as $type => [$currency, $since]) {
                if (Version::isBefore($since)) {
                    continue;
                }
                $payment = $story->tell("{$type} waits", fn () => $story->stripe->paymentIntents->create(['amount' => 60000, 'currency' => $currency, 'capture_method' => 'automatic', 'shipping' => ['name' => 'Sam Smith', 'address' => self::OAKLAND]] + $data($type)));
                if ($payment !== null) {
                    $story->tell("{$type} costs more", fn () => $type === 'oxxo' ? $story->stripe->paymentIntents->update($payment->id, ['amount' => 70000]) : null);
                    $story->tell("{$type} canceled", fn () => $story->stripe->paymentIntents->cancel($payment->id));
                }
                if ($type !== 'crypto') { // Saving it has to be switched on.
                    $story->tell("{$type} saved", fn () => $story->stripe->setupIntents->create($data($type) + $agreed));
                }
            }
        };

        $elsewhere = ['oxxo' => ['mxn', '2023-08-16'], 'blik' => ['pln', '2023-08-16'], 'mb_way' => ['eur', '2025-10-29.clover'], 'bizum' => ['eur', '2026-06-24.dahlia']];
        foreach ($elsewhere as $type => [$currency, $since]) {
            if (Version::isBefore($since)) {
                continue;
            }
            $stories["payment by {$type} in an app or a shop"] = function (Story $story) use ($type, $currency, $of): void {
                $details = ['name' => 'Sam Smith', 'email' => 'succeed_immediately@example.com'] + (['bizum' => ['phone' => '+34612345678'], 'mb_way' => ['phone' => '+351912345678']][$type] ?? []);
                $payment = $story->tell('waits', fn () => $story->stripe->paymentIntents->create(
                    ['amount' => 60000, 'currency' => $currency, 'capture_method' => 'automatic', 'confirm' => true, 'payment_method_data' => ['type' => $type, 'billing_details' => $details]]
                    + ($type === 'blik' ? ['payment_method_options' => ['blik' => ['code' => '123456']]] : []) + $of($type)
                ));
                $story->paysElsewhere($payment);
                $story->tell('paid', fn () => $story->stripe->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]));
                $refund = $story->tell('refunded', fn () => $story->stripe->refunds->create(['payment_intent' => $payment->id, 'amount' => 500]));
                if ($refund !== null) {
                    $story->tell('arrived', fn () => $story->refundArrives($refund));
                }
            };
        }

        return $stories;
    }
}
