<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Stripe\Collection;
use Stripe\PaymentMethod;
use Stripe\StripeClient;

/**
 * Listing, creating and changing cards, and changing and cancelling setups.
 *
 * Cards come from test tokens only. Stripe warns the account when it is sent a card number, even in test mode.
 */
final class CardScenarios
{
    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    public static function all(): array
    {
        $scenarios = [
            'list the cards of a customer' => function (StripeClient $stripe) {
                [$customer, $first] = Scenarios::saved($stripe);
                $second = $stripe->paymentMethods->attach('pm_card_amex', ['customer' => $customer])->id;
                $third = $stripe->paymentMethods->attach('pm_card_mastercard', ['customer' => $customer])->id;
                [, $another] = Scenarios::saved($stripe);
                $ids = [$first, $second, $third];
                $seen = [];
                foreach ([
                    'nested' => fn (array $params) => $stripe->customers->allPaymentMethods($customer, $params),
                    'filtered' => fn (array $params) => $stripe->paymentMethods->all($params + ['customer' => $customer]),
                ] as $how => $list) {
                    foreach ([
                        'all' => [], 'cards' => ['type' => 'card'], 'one' => ['limit' => 1], 'after' => ['starting_after' => $third], 'before' => ['ending_before' => $first, 'limit' => 1],
                        'after a card of another customer' => ['starting_after' => $another], 'after an unknown card' => ['starting_after' => 'pm_doesNotExist'],
                    ] as $what => $params) {
                        $seen["{$how}, {$what}"] = self::see(fn () => $list($params), $ids);
                    }
                }
                foreach ($seen as $name => $result) {
                    unset($seen[$name]['url']); // It has the ID of the customer.
                }

                return $seen;
            },
            'list the cards of an unknown customer' => fn (StripeClient $stripe) => [
                'nested' => self::see(fn () => $stripe->customers->allPaymentMethods('cus_doesNotExist')),
                'filtered' => self::see(fn () => $stripe->paymentMethods->all(['customer' => 'cus_doesNotExist'])),
            ],
            'list the cards of a deleted customer' => function (StripeClient $stripe) {
                [$customer] = Scenarios::saved($stripe);
                $stripe->customers->delete($customer);

                return [
                    'nested' => self::see(fn () => $stripe->customers->allPaymentMethods($customer)),
                    'filtered' => self::see(fn () => $stripe->paymentMethods->all(['customer' => $customer])),
                ];
            },
            'find a card of a customer' => function (StripeClient $stripe) {
                [$customer, $card] = Scenarios::saved($stripe);
                [, $another] = Scenarios::saved($stripe);
                $find = fn (string $id) => self::see(fn () => $stripe->customers->retrievePaymentMethod($customer, $id));
                $seen = ['own' => $find($card), 'of another' => $find($another), 'unknown' => $find('pm_doesNotExist')];
                $stripe->paymentMethods->detach($card);

                return $seen + ['detached' => $find($card)];
            },
            'create a card with details and save it' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->create([
                    'type' => 'card', 'card' => ['token' => 'tok_visa'], 'metadata' => ['a' => 'b'],
                    'billing_details' => ['name' => 'Sam', 'address' => ['line1' => '1 High St', 'postal_code' => 'LS1 1AA', 'country' => 'GB']],
                ]);

                return [
                    'created' => self::card($card),
                    'saved' => self::card($stripe->paymentMethods->attach($card->id, ['customer' => Scenarios::customer($stripe)])),
                ];
            },
            'create a card without a type' => fn (StripeClient $stripe) => self::see(fn () => $stripe->paymentMethods->create(['card' => ['token' => 'tok_visa']])),
            'create a card without a card' => fn (StripeClient $stripe) => self::see(fn () => $stripe->paymentMethods->create(['type' => 'card'])),
            'create a card for a customer' => fn (StripeClient $stripe) => self::see(
                fn () => $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa'], 'customer' => Scenarios::customer($stripe)]),
            ),
            'change a card step by step' => function (StripeClient $stripe) {
                [, $card] = Scenarios::saved($stripe);
                $change = fn (array $params) => self::see(fn () => $stripe->paymentMethods->update($card, $params));

                return [
                    'details' => $change(['billing_details' => ['name' => 'Sam', 'email' => 'sam@example.com', 'address' => ['city' => 'Leeds', 'line1' => 'x']], 'metadata' => ['a' => 'b']]),
                    'part of the address' => $change(['billing_details' => ['email' => '', 'address' => ['city' => 'York']]]),
                    'no address' => $change(['billing_details' => ['address' => '']]),
                    'expiry' => $change(['card' => ['exp_month' => 5, 'exp_year' => 2031]]),
                    'month alone' => $change(['card' => ['exp_month' => 6]]),
                    'two digits' => $change(['card' => ['exp_year' => 32]]),
                    'month 13' => $change(['card' => ['exp_month' => 13]]),
                    'past year' => $change(['card' => ['exp_month' => 1, 'exp_year' => 2020]]),
                    'bad email' => $change(['billing_details' => ['email' => 'nope']]),
                    'bad country' => $change(['billing_details' => ['address' => ['country' => 'Britain']]]),
                ];
            },
            'change a card that is not saved' => function (StripeClient $stripe) {
                [, $detached] = Scenarios::saved($stripe);
                $stripe->paymentMethods->detach($detached);
                $change = fn (string $id) => self::see(fn () => $stripe->paymentMethods->update($id, ['metadata' => ['a' => 'b']]));

                return [
                    'new' => $change($stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id),
                    'detached' => $change($detached),
                    'unknown' => $change('pm_doesNotExist'),
                ];
            },
            'change the card of a deleted customer' => function (StripeClient $stripe) {
                [$customer, $card] = Scenarios::saved($stripe);
                $stripe->customers->delete($customer);

                return self::see(fn () => $stripe->paymentMethods->update($card, ['metadata' => ['a' => 'b']]));
            },

            'change a setup' => function (StripeClient $stripe) {
                [$customer, $card] = Scenarios::saved($stripe);
                [, $another] = Scenarios::saved($stripe);
                $id = $stripe->setupIntents->create(Scenarios::NO_REDIRECTS)->id;
                $change = fn (array $params) => Scenarios::observe(fn () => $stripe->setupIntents->update($id, $params));

                return [
                    'customer' => $change(['customer' => $customer, 'description' => 'x']),
                    'card of another customer' => $change(['payment_method' => $another]),
                    'card' => $change(['payment_method' => $card]),
                    'same customer' => $change(['customer' => $customer]),
                    'another customer' => $change(['customer' => Scenarios::customer($stripe)]),
                    'no customer' => $change(['customer' => '']),
                    'no card' => $change(['payment_method' => '']),
                ];
            },
            'change a setup that waits for authentication' => function (StripeClient $stripe) {
                $id = $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_authenticationRequired'] + Scenarios::NO_REDIRECTS)->id;
                $change = fn (array $params) => Scenarios::observe(fn () => $stripe->setupIntents->update($id, $params));

                return ['customer' => $change(['customer' => Scenarios::customer($stripe)]), 'card' => $change(['payment_method' => 'pm_card_visa'])];
            },
            'change a finished setup' => function (StripeClient $stripe) {
                $id = $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'] + Scenarios::NO_REDIRECTS)->id;
                $change = fn (array $params) => Scenarios::observe(fn () => $stripe->setupIntents->update($id, $params));

                return ['metadata' => $change(['metadata' => ['a' => 'b']]), 'card' => $change(['payment_method' => 'pm_card_visa']), 'customer' => $change(['customer' => Scenarios::customer($stripe)])];
            },
            'change an unknown setup' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->setupIntents->update('seti_doesNotExist', ['description' => 'x'])),
            'cancel an unknown setup' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->setupIntents->cancel('seti_doesNotExist')),
            'cancel a finished setup' => fn (StripeClient $stripe) => Scenarios::observe(fn () => $stripe->setupIntents->cancel(
                $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'] + Scenarios::NO_REDIRECTS)->id,
            )),
            'cancel a declined setup' => function (StripeClient $stripe) {
                $id = $stripe->setupIntents->create(Scenarios::NO_REDIRECTS)->id;
                Scenarios::observe(fn () => $stripe->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined']));

                return Scenarios::observe(fn () => $stripe->setupIntents->cancel($id));
            },
            'use the card of a canceled setup' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;
                $stripe->setupIntents->cancel($stripe->setupIntents->create(['payment_method' => $card] + Scenarios::NO_REDIRECTS)->id);

                return self::see(fn () => $stripe->paymentMethods->attach($card, ['customer' => Scenarios::customer($stripe)]));
            },
        ];

        foreach ([
            'without a card' => [],
            'with a card' => ['payment_method' => 'pm_card_visa'],
            'that waits for authentication' => ['confirm' => true, 'payment_method' => 'pm_card_authenticationRequired'],
        ] as $what => $params) {
            $scenarios["cancel a setup {$what}"] = function (StripeClient $stripe) use ($params) {
                $id = $stripe->setupIntents->create($params + Scenarios::NO_REDIRECTS)->id;
                $setup = $stripe->setupIntents->cancel($id, ['cancellation_reason' => 'duplicate']);

                return [
                    'canceled' => Scenarios::observe(fn () => $setup) + ['reason' => $setup->cancellation_reason],
                    'again' => Scenarios::observe(fn () => $stripe->setupIntents->cancel($id)),
                    'confirmed' => Scenarios::observe(fn () => $stripe->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa'])),
                    'described' => Scenarios::observe(fn () => $stripe->setupIntents->update($id, ['description' => 'x'])),
                    'given a card' => Scenarios::observe(fn () => $stripe->setupIntents->update($id, ['payment_method' => 'pm_card_visa'])),
                ];
            };
        }
        foreach (['tok_visa', 'tok_visa_debit', 'tok_mastercard', 'tok_amex', 'tok_visa_chargeDeclined', 'tok_authenticationRequired'] as $token) {
            $scenarios["create a card from {$token}"] = fn (StripeClient $stripe) => self::see(fn () => $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => $token]]));
        }

        return $scenarios;
    }

    /** @return array<string, callable(StripeClient): list<string>> */
    public static function events(): array
    {
        return [
            'create, save and change a card' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_visa']])->id;
                $stripe->paymentMethods->attach($card, ['customer' => Scenarios::customer($stripe)]);
                $stripe->paymentMethods->update($card, ['metadata' => ['a' => 'b'], 'billing_details' => ['name' => 'Sam']]);
                $stripe->paymentMethods->update($card, ['metadata' => ['a' => 'b']]);

                return [$card];
            },
            'change and cancel a setup' => function (StripeClient $stripe) {
                $id = $stripe->setupIntents->create(['payment_method' => 'pm_card_visa'] + Scenarios::NO_REDIRECTS)->id;
                $stripe->setupIntents->update($id, ['description' => 'x']);
                $stripe->setupIntents->cancel($id);

                return [$id];
            },
        ];
    }

    /**
     * @param  callable(): (PaymentMethod|Collection)  $call
     * @param  list<string>  $ids
     * @return array<string, mixed>
     */
    private static function see(callable $call, array $ids = []): array
    {
        return Scenarios::observe(function () use ($call, $ids): array {
            $result = $call();

            return $result instanceof Collection
                ? ['data' => array_map(fn (array $item): int|false => array_search($item['id'], $ids, true), $result->toArray()['data']), 'has_more' => $result->has_more, 'url' => $result->url]
                : self::card($result);
        });
    }

    /** @return array<string, mixed> */
    private static function card(PaymentMethod $card): array
    {
        $details = $card->billing_details->toArray();
        unset($details['tax_id']); // Only the newer API version documents it.

        return [
            'has customer' => $card->customer !== null,
            'brand' => $card->card?->brand,
            'last4' => $card->card?->last4,
            'expiry' => $card->metadata->count() > 0 ? [$card->card?->exp_month, $card->card?->exp_year > 2030 ? $card->card->exp_year : null] : null,
            'checks' => $card->card?->checks?->toArray(),
            'billing_details' => $details,
            'metadata' => $card->metadata->toArray(),
        ];
    }
}
