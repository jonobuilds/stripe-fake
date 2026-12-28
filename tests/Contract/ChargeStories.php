<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use Stripe\StripeClient;

/** Stories about charges, and about the money that they bring. */
final class ChargeStories
{
    private const PAYMENT = ['amount' => 5000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never'], 'description' => 'Mug', 'metadata' => ['order' => '7']];

    /** Stripe puts the card and the email address of a charge that is marked as safe on lists of Radar, which changes the outcome of every later payment. */
    private static function forget(StripeClient $stripe, string $charge): void
    {
        $since = $stripe->charges->retrieve($charge)->created;
        foreach (['card_fingerprint_allowlist', 'email_allowlist'] as $alias) {
            foreach ($stripe->radar->valueLists->all(['alias' => $alias])->data as $list) {
                foreach ($stripe->radar->valueListItems->all(['value_list' => $list->id])->data as $item) {
                    if ($item->created >= $since) {
                        $stripe->radar->valueListItems->delete($item->id);
                    }
                }
            }
        }
    }

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'charge of a payment' => self::ofPayment(['capture_method' => 'automatic'], function (Story $story, StripeClient $stripe, string $charge, string $payment): void {
                $story->tell('found', fn () => $stripe->charges->retrieve($charge));
                $story->tell('changed', fn () => $stripe->charges->update($charge, ['description' => 'Two mugs', 'metadata' => ['b' => 'c'], 'receipt_email' => 'sam@example.com']));
                $story->remove(fn () => self::forget($stripe, $charge));
                $story->tell('marked', fn () => $stripe->charges->update($charge, ['fraud_details' => ['user_report' => 'safe'], 'shipping' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'country' => 'GB']]]));
                $story->tell('grouped', fn () => $stripe->charges->update($charge, ['transfer_group' => 'g']));
                $story->tell('payment', fn () => $stripe->paymentIntents->retrieve($payment));
                $story->tell('in the list', fn () => $stripe->charges->all(['payment_intent' => $payment]));
                $story->tell('captured', fn () => $stripe->charges->capture($charge));
                $story->tell('refunded in part', fn () => $stripe->refunds->create(['charge' => $charge, 'amount' => 1000]));
                $story->tell('after a refund', fn () => $stripe->charges->retrieve($charge, ['expand' => ['refunds', 'balance_transaction']]));
                $story->tell('refunds', fn () => $stripe->refunds->all(['charge' => $charge]));
                $story->tell('its refunds', fn () => $stripe->request('get', "/v1/charges/{$charge}/refunds", [], null));
                $story->tell('refunded', fn () => $stripe->refunds->create(['payment_intent' => $payment]));
                $story->tell('at the end', fn () => $stripe->charges->retrieve($charge));
                $story->tell('money', fn () => $stripe->balanceTransactions->all(['source' => $charge]));
            }),
            'charge that is captured later' => self::ofPayment(['capture_method' => 'manual'], function (Story $story, StripeClient $stripe, string $charge, string $payment): void {
                $story->tell('found', fn () => $stripe->charges->retrieve($charge));
                $story->tell('too much', fn () => $stripe->charges->capture($charge, ['amount' => 6000]));
                $story->tell('captured', fn () => $stripe->charges->capture($charge, ['amount' => 4000]));
                $story->tell('payment', fn () => $stripe->paymentIntents->retrieve($payment));
                $story->tell('captured by the payment', fn () => $stripe->paymentIntents->capture($payment, ['amount_to_capture' => 4000]));
                $story->tell('captured again', fn () => $stripe->charges->capture($charge));
                $story->tell('after', fn () => $stripe->charges->retrieve($charge));
            }),
            'charge that is given back' => self::ofPayment(['capture_method' => 'manual'], function (Story $story, StripeClient $stripe, string $charge, string $payment): void {
                $story->tell('canceled', fn () => $stripe->paymentIntents->cancel($payment));
                $story->tell('after', fn () => $stripe->charges->retrieve($charge));
                $story->tell('captured', fn () => $stripe->charges->capture($charge));
            }),
            'charge that is declined' => function (Story $story): void {
                $story->followCharges();
                $payment = null;
                $story->tell('declined', fn () => $story->stripe->paymentIntents->create(['payment_method' => 'pm_card_visa_chargeDeclined'] + self::PAYMENT));
                $payment = $story->stripe->paymentIntents->all(['limit' => 1])->data[0]->id;
                $story->tell('charges', fn () => $story->stripe->charges->all(['payment_intent' => $payment]));
            },
            'charge of a subscription that needs authentication' => function (Story $story): void {
                $story->followCharges();
                foreach (['pm_card_authenticationRequired', 'pm_card_authenticationRequiredOnSetup'] as $card) {
                    $customer = $story->customer($card);
                    $story->stripe->subscriptions->create(['customer' => $customer, 'items' => [['price' => SubscriptionScenarios::price($story->stripe)]]]);
                    $story->tell("charges with {$card}", fn () => $story->stripe->charges->all(['customer' => $customer]));
                }
            },
            'charge of a customer' => function (Story $story): void {
                $story->followCharges();
                $customer = $story->customer();
                $card = (string) $story->stripe->customers->retrieve($customer)->invoice_settings->default_payment_method;
                $story->tell('paid', fn () => $story->stripe->paymentIntents->create(['customer' => $customer, 'payment_method' => $card] + self::PAYMENT));
                $story->tell('charges', fn () => $story->stripe->charges->all(['customer' => $customer, 'limit' => 1]));
                $story->tell('unknown customer', fn () => $story->stripe->charges->all(['customer' => 'cus_doesNotExist']));
                $story->tell('unknown payment', fn () => $story->stripe->charges->all(['payment_intent' => 'pi_doesNotExist']));
                $story->tell('unknown', fn () => $story->stripe->charges->retrieve('ch_doesNotExist'));
            },
            'money of a payment' => self::ofPayment(['capture_method' => 'automatic'], function (Story $story, StripeClient $stripe, string $charge): void {
                $money = (string) $stripe->charges->retrieve($charge)->balance_transaction;
                // Stripe shows the charge inside it as another API version does, so only its amount is compared.
                $story->tell('found', fn () => $stripe->balanceTransactions->retrieve($money));
                $story->tell('amount of its source', fn () => $stripe->balanceTransactions->retrieve($money, ['expand' => ['source']])->source->amount);
                $refund = $stripe->refunds->create(['charge' => $charge]);
                $story->tell('of the refund', fn () => $stripe->balanceTransactions->retrieve((string) $refund->balance_transaction));
                $story->tell('by source', fn () => $stripe->balanceTransactions->all(['source' => $refund->id, 'type' => 'refund']));
                $story->tell('of another type', fn () => $stripe->balanceTransactions->all(['source' => $charge, 'type' => 'payout']));
                $story->tell('unknown', fn () => $stripe->balanceTransactions->retrieve('txn_doesNotExist'));
            }),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  Closure(Story, StripeClient, string, string): void  $then
     * @return Closure(Story): void
     */
    private static function ofPayment(array $extra, Closure $then): Closure
    {
        return function (Story $story) use ($extra, $then): void {
            $story->followCharges();
            $payment = $story->tell('paid', fn () => $story->stripe->paymentIntents->create($extra + self::PAYMENT));
            $then($story, $story->stripe, (string) $payment->latest_charge, $payment->id);
        };
    }
}
