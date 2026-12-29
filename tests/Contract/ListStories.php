<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\ApiResource;
use Stripe\StripeClient;

/** Stories about lists and searches. */
final class ListStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'list payments and setups' => function (Story $story): void {
                $stripe = $story->stripe;
                $customer = $story->customer();
                $card = (string) $stripe->customers->retrieve($customer)->invoice_settings->default_payment_method;
                $first = $stripe->paymentIntents->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
                $stripe->paymentIntents->create(['customer' => $customer, 'amount' => 2000, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]);
                foreach (['all' => [], 'one' => ['limit' => 1], 'before' => ['ending_before' => $first], 'after' => ['starting_after' => $first], 'long ago' => ['created' => ['lt' => 1000000]], 'lately' => ['created' => ['gte' => time() - 3600]]] as $name => $params) {
                    $story->tell("payments: {$name}", fn () => $stripe->paymentIntents->all(['customer' => $customer] + $params));
                }
                $story->tell('payments: unknown customer', fn () => $stripe->paymentIntents->all(['customer' => 'cus_doesNotExist']));
                $story->tell('payments: after an unknown one', fn () => $stripe->paymentIntents->all(['starting_after' => 'pi_doesNotExist']));
                $setup = $stripe->setupIntents->create(['customer' => $customer, 'payment_method' => $card, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'], 'confirm' => true]);
                $stripe->setupIntents->create(['customer' => $customer, 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]);
                $story->tell('setups', fn () => $stripe->setupIntents->all(['customer' => $customer]));
                $story->tell('setups of a card', fn () => $stripe->setupIntents->all(['payment_method' => $card]));
                $story->tell('attempts', fn () => $stripe->setupAttempts->all(['setup_intent' => $setup->id]));
                $story->tell('attempts of nothing', fn () => $stripe->setupAttempts->all());
                $story->tell('attempts of an unknown setup', fn () => $stripe->setupAttempts->all(['setup_intent' => 'seti_doesNotExist']));
            },
            'list the attempts of a setup that fails' => function (Story $story): void {
                $stripe = $story->stripe;
                $setup = $stripe->setupIntents->create(['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
                $story->tell('declined', fn () => $stripe->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa_chargeDeclined']));
                $story->tell('confirmed', fn () => $stripe->setupIntents->confirm($setup, ['payment_method' => 'pm_card_visa']));
                $story->tell('attempts', fn () => $stripe->setupAttempts->all(['setup_intent' => $setup]));
            },
            'list customers' => function (Story $story): void {
                $stripe = $story->stripe;
                $email = 'stripe-fake-'.bin2hex(random_bytes(6)).'@example.com';
                $made = array_map(fn (string $name): string => $stripe->customers->create(['email' => $email, 'name' => $name])->id, ['Sam', 'Alex']);
                $hide = fn ($list) => array_map(fn ($customer) => $customer->name, $list->data);
                $story->tell('by email', fn () => $hide($stripe->customers->all(['email' => $email])));
                $story->tell('one', fn () => $hide($stripe->customers->all(['email' => $email, 'limit' => 1])));
                $story->tell('after', fn () => $hide($stripe->customers->all(['email' => $email, 'starting_after' => $made[1]])));
                $stripe->customers->delete($made[0]);
                $story->tell('without a deleted one', fn () => $hide($stripe->customers->all(['email' => $email])));
                $stripe->customers->delete($made[1]);
            },
            'list refunds' => function (Story $story): void {
                $stripe = $story->stripe;
                $payment = $stripe->paymentIntents->create(['amount' => 3000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
                $first = $stripe->refunds->create(['payment_intent' => $payment, 'amount' => 1000])->id;
                $stripe->refunds->create(['payment_intent' => $payment, 'amount' => 500, 'reason' => 'duplicate']);
                $story->tell('of the payment', fn () => $stripe->refunds->all(['payment_intent' => $payment]));
                $story->tell('after', fn () => $stripe->refunds->all(['payment_intent' => $payment, 'starting_after' => $first]));
                $story->tell('of an unknown payment', fn () => $stripe->refunds->all(['payment_intent' => 'pi_doesNotExist']));
                $story->tell('of an unknown charge', fn () => $stripe->refunds->all(['charge' => 'ch_doesNotExist']));
            },
            'payments of an invoice' => function (Story $story): void {
                $stripe = $story->stripe;
                if (Version::isBefore('2025-03-31.basil')) {
                    return;
                }
                $customer = $story->customer();
                $stripe->invoiceItems->create(['customer' => $customer, 'amount' => 1000, 'currency' => 'gbp']);
                $invoice = $stripe->invoices->create(['customer' => $customer, 'pending_invoice_items_behavior' => 'include'])->id;
                $story->tell('none', fn () => $stripe->invoicePayments->all(['invoice' => $invoice]));
                $stripe->invoices->finalizeInvoice($invoice);
                $open = $story->tell('open', fn () => $stripe->invoicePayments->all(['invoice' => $invoice]));
                $story->tell('paid', fn () => $stripe->invoices->pay($invoice));
                $story->tell('after', fn () => $stripe->invoicePayments->all(['invoice' => $invoice]));
                $story->tell('found', fn () => $stripe->invoicePayments->retrieve($open->data[0]->id));
                $story->tell('of a payment', fn () => $stripe->invoicePayments->all(['payment' => ['type' => 'payment_intent', 'payment_intent' => (string) $open->data[0]->payment->payment_intent]]));
                $story->tell('unknown', fn () => $stripe->invoicePayments->retrieve('inpay_doesNotExist'));
            },
            'search with mistakes' => function (Story $story): void {
                foreach (['charges', 'customers', 'invoices', 'paymentIntents', 'prices', 'products', 'subscriptions'] as $kind) {
                    foreach (self::queries() as $name => $query) {
                        $story->tell("{$kind}: {$name}", fn () => count($story->stripe->{$kind}->search(['query' => $query])->data));
                    }
                }
                $story->tell('no query', fn () => $story->stripe->customers->search());
            },
            'search payments' => self::searching(fn (StripeClient $stripe, string $key, Closure $later) => [
                $stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'metadata' => ['key' => $key, 'n' => '1'], 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']]),
                $later()->paymentIntents->create(['amount' => 2500, 'currency' => 'gbp', 'metadata' => ['key' => $key, 'n' => '2', 'gift' => 'yes'], 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'], 'confirm' => true, 'payment_method' => 'pm_card_visa']),
            ], 'paymentIntents', fn ($found) => $found->amount, [
                'both' => '', 'paid' => ' AND status:"succeeded"', 'not paid' => ' AND -status:"succeeded"', 'more than' => ' AND amount>1000', 'at least' => ' AND amount>=1000', 'exactly' => ' AND amount:1000',
                'has a gift' => ' AND -metadata["gift"]:null', 'has no gift' => ' AND metadata["gift"]:null', 'currency' => ' AND currency:"gbp"', 'other currency' => ' AND currency:"usd"', 'since' => ' AND created>1000000', 'number' => ' AND metadata["n"]:"2"',
            ]),
            'search customers' => self::searching(fn (StripeClient $stripe, string $key, Closure $later) => [
                $stripe->customers->create(['email' => 'sam.smith@example.com', 'name' => 'Sam Smith', 'phone' => '0123', 'metadata' => ['key' => $key]]),
                $later()->customers->create(['email' => 'alex@example.org', 'name' => 'Alex Jones', 'metadata' => ['key' => $key]]),
            ], 'customers', fn ($found) => $found->name, [
                'both' => '', 'name' => ' AND name:"Sam Smith"', 'small letters' => ' AND name:"sam smith"', 'part of the name' => ' AND name~"smi"', 'part of a word' => ' AND name~"mit"', 'first name' => ' AND name:"Sam"',
                'part of the address' => ' AND email~"example"', 'whole address' => ' AND email:"alex@example.org"', 'word of the address' => ' AND email:"example"', 'end of the address' => ' AND email~"example.org"', 'phone' => ' AND phone:"0123"',
            ]),
        ];
    }

    /** @return array<string, string> */
    private static function queries(): array
    {
        return [
            'unknown field' => 'colour:"red"',
            'nonsense' => 'nonsense',
            'and with or' => 'metadata["a"]:"doesNotExist1" AND metadata["b"]:"doesNotExist2" OR metadata["c"]:"doesNotExist3"',
            'or' => 'metadata["a"]:"doesNotExist1" OR metadata["b"]:"doesNotExist2"',
            'without quotes' => 'metadata["a"]:doesNotExist1',
            'single quotes' => "metadata['a']:'doesNotExist1'",
            'too short' => 'metadata["a"]~"do"',
            'part of metadata' => 'metadata["a"]~"doesNotExist1"',
            'more than text' => 'metadata["a"]>"doesNotExist1"',
            'in brackets' => '(metadata["a"]:"doesNotExist1")',
            'part of a status' => 'status~"doesNotExist1"',
            'email' => 'email:"doesNotExist1@example.com"',
            'active' => 'active:"true" AND metadata["a"]:"doesNotExist1"',
            'customer' => 'customer:"cus_doesNotExist"',
            'created' => 'created<1000000',
        ];
    }

    /**
     * Stripe finds new objects about a minute after they were made.
     *
     * @param  Closure(StripeClient, string, Closure): list<ApiResource>  $make
     * @param  Closure(mixed): mixed  $show
     * @param  array<string, string>  $queries
     * @return Closure(Story): void
     */
    private static function searching(Closure $make, string $kind, Closure $show, array $queries): Closure
    {
        return function (Story $story) use ($make, $kind, $show, $queries): void {
            $key = bin2hex(random_bytes(8));
            $made = $make($story->stripe, $key, function () use ($story): StripeClient {
                $story->isReal() && sleep(2); // Which one is newer is only clear when they are not made in the same second.

                return $story->stripe;
            });
            $search = fn (string $query) => $story->stripe->{$kind}->search(['query' => "metadata[\"key\"]:\"{$key}\"{$query}"]);
            // It is steady once Stripe has found all of them ten times in a row.
            for ($try = $steady = 0; $try < 90 && $steady < ($story->isReal() ? 10 : 1); $try++) {
                $steady = count($search('')->data) < count($made) ? 0 : $steady + 1;
                $story->isReal() && sleep(2);
            }
            foreach ($queries as $name => $query) {
                $story->tell($name, fn () => array_map($show, $search($query)->data));
            }
            $story->tell('one', fn () => array_map($show, $story->stripe->{$kind}->search(['query' => "metadata[\"key\"]:\"{$key}\"", 'limit' => 1])->data));
            if ($kind === 'customers') {
                array_map(fn ($customer) => $customer->delete(), $made);
            }
        };
    }
}
