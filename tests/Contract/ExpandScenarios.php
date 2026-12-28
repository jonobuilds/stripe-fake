<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use JonoBuilds\StripeFake\Tests\OpenApi;
use Stripe\Charge;
use Stripe\Exception\CardException;
use Stripe\StripeClient;
use Stripe\StripeObject;

/** The expand parameter, and the charge that it shows. */
final class ExpandScenarios
{
    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    public static function all(): array
    {
        $scenarios = [
            'expand a payment' => function (StripeClient $stripe) {
                [$customer, $card] = Scenarios::saved($stripe);
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card]]);
                $payment = $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm($card) + ['customer' => $customer, 'expand' => [
                    'customer.invoice_settings.default_payment_method', 'payment_method.customer', 'latest_charge.payment_intent.latest_charge',
                ]]));

                return self::kinds($payment, [
                    'customer', 'customer.invoice_settings.default_payment_method', 'payment_method', 'payment_method.customer',
                    'latest_charge', 'latest_charge.payment_intent', 'latest_charge.payment_intent.latest_charge', 'latest_charge.customer',
                ]);
            },
            'expand what is null' => function (StripeClient $stripe) {
                $payment = $stripe->paymentIntents->create(Scenarios::params(['expand' => ['customer', 'payment_method.customer', 'latest_charge', 'next_action']]));

                return self::kinds($payment, ['customer', 'payment_method', 'latest_charge', 'next_action']);
            },
            'expand a deleted customer' => function (StripeClient $stripe) {
                $customer = Scenarios::customer($stripe);
                $id = $stripe->paymentIntents->create(Scenarios::params(['customer' => $customer]))->id;
                $stripe->customers->delete($customer);

                $expand = fn (string $name) => Scenarios::observe(fn () => array_diff_key($stripe->paymentIntents->retrieve($id, ['expand' => [$name]])->customer->toArray(), ['id' => 1]));

                return ['customer' => $expand('customer'), 'its card' => $expand('customer.invoice_settings.default_payment_method')];
            },
            'expand a refund' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm()))->id;

                return self::kinds($stripe->refunds->create(['payment_intent' => $id, 'expand' => ['charge', 'payment_intent.payment_method']]), ['charge', 'payment_intent', 'payment_intent.payment_method']);
            },
            'expand a setup' => fn (StripeClient $stripe) => self::kinds(
                $stripe->setupIntents->create(['customer' => Scenarios::customer($stripe), 'payment_method' => 'pm_card_visa', 'expand' => ['customer', 'payment_method']] + Scenarios::NO_REDIRECTS),
                ['customer', 'payment_method'],
            ),
            'expand products and prices' => function (StripeClient $stripe) {
                $price = $stripe->prices->create(['currency' => 'gbp', 'unit_amount' => 1, 'product_data' => ['name' => 'stripe-fake contract test'], 'expand' => ['product.default_price']]);
                $list = $stripe->prices->all(['product' => $price->product->id, 'expand' => ['data.product']]);

                return ['price' => self::kinds($price, ['product', 'product.default_price']), 'list' => self::kinds($list->data[0], ['product', 'product.default_price'])];
            },
            'expand with the same key' => function (StripeClient $stripe) {
                $key = Scenarios::key();
                $pay = fn () => $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm() + ['expand' => ['latest_charge']]), ['idempotency_key' => $key]);
                $first = $pay();
                $second = $pay();

                return ['same' => $first->latest_charge->id === $second->latest_charge->id] + self::kinds($second, ['latest_charge']);
            },
            'expand something unknown, then use the same key' => function (StripeClient $stripe) {
                $key = Scenarios::key();
                $pay = fn (array $extra) => Scenarios::observe(fn () => $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm() + $extra), ['idempotency_key' => $key]));

                return ['refused' => $pay(['expand' => ['nonsense']]), 'then' => $pay([])];
            },
            'expand the payment of a decline' => function (StripeClient $stripe) {
                try {
                    $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm('pm_card_visa_chargeDeclined') + ['expand' => ['latest_charge']]));
                } catch (CardException $e) {
                    return ['latest_charge' => get_debug_type($e->getError()?->payment_intent?->latest_charge)];
                }

                return [];
            },
            'expand something unknown of a missing payment' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->paymentIntents->retrieve('pi_doesNotExist', ['expand' => ['nonsense']])),
            'expand something unknown without an amount' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->paymentIntents->create(['expand' => ['nonsense']])),
            'expand a list without data' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->prices->all(['limit' => 1, 'expand' => ['product']])->toArray()),
            'expand something unknown in a list' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->customers->allPaymentMethods(Scenarios::customer($stripe), ['expand' => ['data.nonsense']])->toArray()),

            'charge of a payment' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm() + ['metadata' => ['a' => 'b'], 'transfer_group' => 'g', 'statement_descriptor_suffix' => 'MUG']))->id;
                $stripe->paymentIntents->update($id, ['description' => 'changed', 'metadata' => ['c' => 'd']]);

                return self::charge($stripe, $id);
            },
            'charge of an authorised payment' => fn (StripeClient $stripe) => self::charge($stripe, self::authorised($stripe)),
            'charge of a captured payment' => function (StripeClient $stripe) {
                $stripe->paymentIntents->capture($id = self::authorised($stripe));

                return self::charge($stripe, $id);
            },
            'charge of a payment captured in part, then refunded' => function (StripeClient $stripe) {
                $stripe->paymentIntents->capture($id = self::authorised($stripe), ['amount_to_capture' => 400]);
                $captured = self::charge($stripe, $id);
                $stripe->refunds->create(['payment_intent' => $id, 'amount' => 100]);
                $part = self::charge($stripe, $id);
                $stripe->refunds->create(['payment_intent' => $id]);

                return ['captured' => $captured, 'part' => $part, 'all' => self::charge($stripe, $id)];
            },
            'charge of a canceled payment' => function (StripeClient $stripe) {
                $stripe->paymentIntents->cancel($id = self::authorised($stripe));

                return self::charge($stripe, $id);
            },
            'charge of a refunded payment' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm()))->id;
                $stripe->refunds->create(['payment_intent' => $id, 'amount' => 400]);
                $part = self::charge($stripe, $id);
                $stripe->refunds->create(['payment_intent' => $id]);

                return ['part' => $part, 'all' => self::charge($stripe, $id)];
            },
            'charge with billing details' => function (StripeClient $stripe) {
                [$customer, $card] = Scenarios::saved($stripe);
                $stripe->paymentMethods->update($card, ['billing_details' => ['name' => 'Sam', 'address' => ['line1' => 'x', 'postal_code' => 'LS1 1AA']]]);
                $id = $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm($card) + ['customer' => $customer]))->id;
                $stripe->paymentMethods->update($card, ['billing_details' => ['name' => 'Lee']]);

                return self::charge($stripe, $id);
            },
        ];

        foreach (['amount', 'nonsense', 'payment_method.nonsense', 'latest_charge.payment_method', 'payment_method.customer.invoice_settings.default_payment_method.customer'] as $name) {
            $scenarios["expand {$name}"] = fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm() + ['expand' => [$name]])));
        }
        $scenarios['expand without a list'] = fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->paymentIntents->create(Scenarios::params(['expand' => 'customer'])));
        foreach ([
            'pm_card_visa_chargeDeclined', 'pm_card_visa_chargeDeclinedInsufficientFunds', 'pm_card_visa_chargeDeclinedLostCard',
            'pm_card_visa_chargeDeclinedStolenCard', 'pm_card_visa_chargeDeclinedVelocityLimitExceeded', 'pm_card_chargeDeclinedExpiredCard',
            'pm_card_chargeDeclinedIncorrectCvc', 'pm_card_chargeDeclinedProcessingError',
        ] as $card) {
            $scenarios["charge of {$card}"] = function (StripeClient $stripe) use ($card) {
                $id = $stripe->paymentIntents->create(Scenarios::params(Scenarios::NO_REDIRECTS))->id;
                Scenarios::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => $card]));

                return self::charge($stripe, $id);
            };
        }

        return $scenarios;
    }

    /**
     * @param  list<string>  $paths
     * @return array<string, string|null> The kind of object at each path, or "id" where only the ID is.
     */
    private static function kinds(StripeObject $object, array $paths): array
    {
        $kinds = [];
        foreach ($paths as $path) {
            $value = $object;
            foreach (explode('.', $path) as $step) {
                $value = $value instanceof StripeObject ? $value[$step] : null;
            }
            $kinds[$path] = is_string($value) ? 'id' : $value['object'] ?? null;
        }

        return $kinds;
    }

    /** @return array<string, mixed> */
    private static function charge(StripeClient $stripe, string $payment): array
    {
        $charge = $stripe->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']])->latest_charge;
        assert($charge instanceof Charge);
        $seen = Scenarios::shape($charge, 'charge');
        $card = array_intersect_key($seen['payment_method_details']['card'], array_flip(OpenApi::fields('payment_method_details_card')));

        // These depend on the account, the bank or the moment, or are wording.
        foreach (['fingerprint', 'authorization_code', 'network_transaction_id', 'transaction_link_id'] as $name) {
            $card[$name] = array_key_exists($name, $card);
        }
        $card['exp_year'] = is_int($card['exp_year']);
        $card['exp_month'] = is_int($card['exp_month']);
        $outcome = array_intersect_key($seen['outcome'], array_flip(OpenApi::fields('charge_outcome')));
        unset($outcome['risk_score'], $outcome['seller_message'], $seen['calculated_statement_descriptor'], $seen['balance_transaction']);
        unset($seen['billing_details']['tax_id']);

        return [
            'outcome' => $outcome,
            'payment_method_details' => ['card' => $card, 'type' => $seen['payment_method_details']['type']],
            'failure_message' => $seen['failure_message'] !== null,
            'receipt_url' => $seen['receipt_url'] !== null,
        ] + $seen;
    }

    private static function authorised(StripeClient $stripe): string
    {
        return $stripe->paymentIntents->create(Scenarios::params(Scenarios::confirm() + ['capture_method' => 'manual']))->id;
    }
}
