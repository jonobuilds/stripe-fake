<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use JonoBuilds\StripeFake\Tests\OpenApi;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Refund;
use Stripe\SetupIntent;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * What an application might do, written once and run against both Stripe and the fake.
 *
 * Each scenario returns only what the two should agree on: no IDs, times or message wording.
 */
final class Scenarios
{
    public const NO_REDIRECTS = ['automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']];

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    public static function all(): array
    {
        $scenarios = [
            'create' => fn (StripeClient $stripe) => self::create($stripe),
            'fields of a PaymentIntent' => function (StripeClient $stripe) {
                // Stripe also sends some fields that its OpenAPI specification does not have for this version.
                $fields = array_values(array_intersect($stripe->paymentIntents->create(self::params())->keys(), OpenApi::fields('payment_intent')));
                sort($fields);

                return ['fields' => $fields];
            },
            'create with a payment method' => fn (StripeClient $stripe) => self::create($stripe, ['payment_method' => 'pm_card_visa']),
            'pay' => fn (StripeClient $stripe) => self::create($stripe, self::confirm()),
            'pay with return_url and redirects off' => fn (StripeClient $stripe) => self::create($stripe, self::confirm() + ['return_url' => 'https://example.com/done']),
            'authorise' => fn (StripeClient $stripe) => self::create($stripe, self::confirm() + ['capture_method' => 'manual']),
            'payment_method_types' => fn (StripeClient $stripe) => self::create($stripe, ['payment_method_types' => ['card']]),

            'capture in full' => fn (StripeClient $stripe) => self::capture($stripe),
            'capture in part' => fn (StripeClient $stripe) => self::capture($stripe, ['amount_to_capture' => 400]),
            'capture too much' => fn (StripeClient $stripe) => self::capture($stripe, ['amount_to_capture' => 1001]),
            'capture with decimals' => fn (StripeClient $stripe) => self::capture($stripe, ['amount_to_capture' => 40.5]),
            'capture a negative amount' => fn (StripeClient $stripe) => self::capture($stripe, ['amount_to_capture' => -1]),
            'capture zero' => fn (StripeClient $stripe) => self::capture($stripe, ['amount_to_capture' => 0]),
            'capture twice' => function (StripeClient $stripe) {
                $id = self::authorised($stripe);
                $stripe->paymentIntents->capture($id, ['amount_to_capture' => 400]);

                return self::observe(fn () => $stripe->paymentIntents->capture($id, ['amount_to_capture' => 100]));
            },
            'capture before confirming' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params())->id;

                return self::observe(fn () => $stripe->paymentIntents->capture($id));
            },
            'capture with metadata' => function (StripeClient $stripe) {
                $id = self::authorised($stripe, ['metadata' => ['order' => '7', 'note' => 'gift']]);
                $metadata = $stripe->paymentIntents->capture($id, ['metadata' => ['shipped' => 'yes', 'note' => '']])->metadata->toArray();
                ksort($metadata);

                return ['metadata' => $metadata];
            },

            'update' => fn (StripeClient $stripe) => self::change($stripe, [], fn (string $id) => $stripe->paymentIntents->update($id, ['amount' => 2000, 'payment_method' => 'pm_card_visa'])),
            'remove the payment method' => fn (StripeClient $stripe) => self::change($stripe, ['payment_method' => 'pm_card_visa'], fn (string $id) => $stripe->paymentIntents->update($id, ['payment_method' => ''])),
            'update metadata when paid' => fn (StripeClient $stripe) => self::change($stripe, self::confirm(), fn (string $id) => $stripe->paymentIntents->update($id, ['metadata' => ['a' => 'b'], 'description' => 'Sent'])),
            'update the amount when paid' => fn (StripeClient $stripe) => self::change($stripe, self::confirm(), fn (string $id) => $stripe->paymentIntents->update($id, ['amount' => 2000])),
            'confirm again while authentication waits' => fn (StripeClient $stripe) => self::change($stripe, self::confirm('pm_card_authenticationRequired'), fn (string $id) => $stripe->paymentIntents->confirm($id)),
            'update when canceled' => fn (StripeClient $stripe) => self::change($stripe, [], function (string $id) use ($stripe) {
                $stripe->paymentIntents->cancel($id);

                return $stripe->paymentIntents->update($id, ['metadata' => ['a' => 'b'], 'description' => 'Changed']);
            }),
            'cancel' => fn (StripeClient $stripe) => self::change($stripe, [], fn (string $id) => $stripe->paymentIntents->cancel($id, ['cancellation_reason' => 'abandoned'])),
            'cancel when authorised' => fn (StripeClient $stripe) => self::change($stripe, self::confirm() + ['capture_method' => 'manual'], fn (string $id) => $stripe->paymentIntents->cancel($id)),
            'cancel when paid' => fn (StripeClient $stripe) => self::change($stripe, self::confirm(), fn (string $id) => $stripe->paymentIntents->cancel($id)),
            'cancel twice' => fn (StripeClient $stripe) => self::change($stripe, [], function (string $id) use ($stripe) {
                $stripe->paymentIntents->cancel($id);

                return $stripe->paymentIntents->cancel($id);
            }),

            'authentication on session' => fn (StripeClient $stripe) => self::create($stripe, self::confirm('pm_card_authenticationRequired')),
            'authentication with a return_url' => fn (StripeClient $stripe) => self::create($stripe, [
                'confirm' => true, 'payment_method' => 'pm_card_authenticationRequired', 'return_url' => 'https://example.com/done',
            ]),
            'authentication off session' => fn (StripeClient $stripe) => self::create($stripe, self::confirm('pm_card_authenticationRequired') + ['off_session' => true]),

            'after a decline' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS))->id;
                self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined']));

                return self::observe(fn () => $stripe->paymentIntents->retrieve($id));
            },
            'another card after a decline and during authentication' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS))->id;
                $seen = [];
                foreach (['pm_card_visa_chargeDeclined', 'pm_card_authenticationRequired', 'pm_card_threeDSecure2Required', 'pm_card_visa_chargeDeclined', 'pm_card_authenticationRequired', 'pm_card_visa'] as $try => $card) {
                    $seen["try {$try}"] = self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => $card]));
                }

                return $seen;
            },
            'cancel after a decline' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS))->id;
                self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined']));

                return self::observe(fn () => $stripe->paymentIntents->cancel($id));
            },
            'confirm without a payment method' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS))->id;

                return self::observe(fn () => $stripe->paymentIntents->confirm($id));
            },
            'confirm a paid payment' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::confirm()))->id;

                return self::observe(fn () => $stripe->paymentIntents->confirm($id));
            },

            'missing return_url' => fn (StripeClient $stripe) => self::create($stripe, ['confirm' => true, 'payment_method' => 'pm_card_visa']),
            'return_url without confirm' => fn (StripeClient $stripe) => self::create($stripe, ['return_url' => 'https://example.com/done']),
            'off_session without confirm' => fn (StripeClient $stripe) => self::create($stripe, ['off_session' => true]),
            'missing amount' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->paymentIntents->create(['currency' => 'gbp'])),
            'missing currency' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->paymentIntents->create(['amount' => 1000])),
            'amount with decimals' => fn (StripeClient $stripe) => self::create($stripe, ['amount' => 10.5]),
            'amount of zero' => fn (StripeClient $stripe) => self::create($stripe, ['amount' => 0]),
            'negative amount' => fn (StripeClient $stripe) => self::create($stripe, ['amount' => -5]),
            'unknown parameter' => fn (StripeClient $stripe) => self::create($stripe, ['recipt_email' => 'a@example.com']),
            'unknown payment method' => fn (StripeClient $stripe) => self::create($stripe, self::confirm('pm_doesNotExist')),
            'unknown payment' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->paymentIntents->retrieve('pi_doesNotExist')),

            'refund' => fn (StripeClient $stripe) => self::refunded($stripe),
            'refund in part' => fn (StripeClient $stripe) => self::refunded($stripe, ['amount' => 400, 'reason' => 'requested_by_customer', 'metadata' => ['a' => 'b']]),
            'refund the rest' => fn (StripeClient $stripe) => self::refunded($stripe, first: ['amount' => 400]),
            'refund twice' => fn (StripeClient $stripe) => self::refunded($stripe, first: []),
            'refund too much' => fn (StripeClient $stripe) => self::refunded($stripe, ['amount' => 1001]),
            'refund more than is left' => fn (StripeClient $stripe) => self::refunded($stripe, ['amount' => 601], first: ['amount' => 400]),
            'refund zero' => fn (StripeClient $stripe) => self::refunded($stripe, ['amount' => 0]),
            'refund a negative amount' => fn (StripeClient $stripe) => self::refunded($stripe, ['amount' => -1]),
            'refund with decimals' => fn (StripeClient $stripe) => self::refunded($stripe, ['amount' => 10.5]),
            'refund that starts as pending' => fn (StripeClient $stripe) => self::refunded($stripe, card: 'pm_card_pendingRefund'),
            'refund that will fail later' => fn (StripeClient $stripe) => self::refunded($stripe, card: 'pm_card_refundFail'),
            'refund by charge' => function (StripeClient $stripe) {
                $charge = $stripe->paymentIntents->create(self::params(self::confirm()))->latest_charge;

                return self::observe(fn () => $stripe->refunds->create(['charge' => $charge]));
            },
            'refund an authorised payment' => function (StripeClient $stripe) {
                $id = self::authorised($stripe);

                return self::observe(fn () => $stripe->refunds->create(['payment_intent' => $id]));
            },
            'refund an unpaid payment' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params())->id;

                return self::observe(fn () => $stripe->refunds->create(['payment_intent' => $id]));
            },
            'refund a canceled payment' => function (StripeClient $stripe) {
                $id = self::authorised($stripe);
                $stripe->paymentIntents->cancel($id);

                return self::observe(fn () => $stripe->refunds->create(['payment_intent' => $id]));
            },
            'refund nothing in particular' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->refunds->create(['amount' => 100])),
            'refund an unknown payment' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->refunds->create(['payment_intent' => 'pi_doesNotExist'])),
            'refund an unknown charge' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->refunds->create(['charge' => 'ch_doesNotExist'])),
            'unknown refund' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->refunds->retrieve('re_doesNotExist')),
            'payment after a refund' => fn (StripeClient $stripe) => self::change($stripe, self::confirm(), function (string $id) use ($stripe) {
                $stripe->refunds->create(['payment_intent' => $id]);

                return $stripe->paymentIntents->retrieve($id);
            }),
            'update a refund' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::confirm()))->id;
                $refund = $stripe->refunds->create(['payment_intent' => $id, 'metadata' => ['a' => 'b']]);

                return self::observe(fn () => $stripe->refunds->update($refund->id, ['metadata' => ['a' => '', 'c' => 'd']]));
            },
            'fields of a Refund' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::confirm()))->id;
                $fields = $stripe->refunds->create(['payment_intent' => $id])->keys();
                // The fake leaves out destination_details, as the documentation says.
                $fields = array_values(array_diff(array_intersect($fields, OpenApi::fields('refund')), ['destination_details']));
                sort($fields);

                return ['fields' => $fields];
            },
            'fields of a pending Refund' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::confirm('pm_card_pendingRefund')))->id;
                $refund = $stripe->refunds->create(['payment_intent' => $id])->toArray();
                $known = in_array('pending_reason', OpenApi::fields('refund'), true);

                return ['pending_reason' => $known ? $refund['pending_reason'] ?? null : 'not in the specification'];
            },
            'cancel a refund' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::confirm()))->id;
                $refund = $stripe->refunds->create(['payment_intent' => $id])->id;

                return self::observe(fn () => $stripe->refunds->cancel($refund));
            },
            'refund a payment and its charge' => function (StripeClient $stripe) {
                $payment = $stripe->paymentIntents->create(self::params(self::confirm()));

                return self::observe(fn () => $stripe->refunds->create(['payment_intent' => $payment->id, 'charge' => $payment->latest_charge]));
            },
            'update the amount when authorised' => fn (StripeClient $stripe) => self::change($stripe, self::confirm() + ['capture_method' => 'manual'], fn (string $id) => $stripe->paymentIntents->update($id, ['amount' => 500])),
            'same key after refunding too much' => function (StripeClient $stripe) {
                $key = self::key();
                $id = $stripe->paymentIntents->create(self::params(self::confirm()))->id;
                $refund = fn (int $amount) => self::observe(fn () => $stripe->refunds->create(['payment_intent' => $id, 'amount' => $amount], ['idempotency_key' => $key]));
                $refund(1001);

                return $refund(1000);
            },
            'same key after capturing too much' => function (StripeClient $stripe) {
                $key = self::key();
                $id = self::authorised($stripe);
                $capture = fn (int $amount) => self::observe(fn () => $stripe->paymentIntents->capture($id, ['amount_to_capture' => $amount], ['idempotency_key' => $key]));
                $capture(1001);

                return $capture(1000);
            },
            'same key for a refund' => function (StripeClient $stripe) {
                $key = self::key();
                $id = $stripe->paymentIntents->create(self::params(self::confirm()))->id;
                $refund = fn () => $stripe->refunds->create(['payment_intent' => $id, 'amount' => 400], ['idempotency_key' => $key]);

                return ['same refund' => $refund()->id === $refund()->id];
            },

            'same idempotency key' => function (StripeClient $stripe) {
                $key = self::key();
                $pay = fn () => $stripe->paymentIntents->create(self::params(self::confirm()), ['idempotency_key' => $key]);
                $first = $pay();
                $again = $pay();

                return ['same payment' => $first->id === $again->id, 'replayed' => $again->getLastResponse()->headers['Idempotent-Replayed'] ?? null];
            },
            'same key after a decline' => function (StripeClient $stripe) {
                $key = self::key();
                $pay = fn () => self::observe(fn () => $stripe->paymentIntents->create(self::params(self::confirm('pm_card_visa_chargeDeclined')), ['idempotency_key' => $key]));
                $pay();

                return $pay();
            },
            'same key after a state error' => function (StripeClient $stripe) {
                $key = self::key();
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS + ['capture_method' => 'manual']))->id;
                $capture = fn () => self::observe(fn () => $stripe->paymentIntents->capture($id, [], ['idempotency_key' => $key]));
                $capture();
                $stripe->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa']);

                return $capture();
            },
            'same key for other parameters' => function (StripeClient $stripe) {
                $key = self::key();
                $stripe->paymentIntents->create(self::params(), ['idempotency_key' => $key]);

                return self::observe(fn () => $stripe->paymentIntents->create(self::params(['amount' => 2000]), ['idempotency_key' => $key]));
            },
            'same key for another endpoint' => function (StripeClient $stripe) {
                $key = self::key();
                $id = self::authorised($stripe);
                $stripe->paymentIntents->create(self::params(), ['idempotency_key' => $key]);

                return self::observe(fn () => $stripe->paymentIntents->capture($id, [], ['idempotency_key' => $key]));
            },
            'same key after failed validation' => function (StripeClient $stripe) {
                $key = self::key();
                self::observe(fn () => $stripe->paymentIntents->create(['currency' => 'gbp'], ['idempotency_key' => $key]));

                return self::observe(fn () => $stripe->paymentIntents->create(self::params(), ['idempotency_key' => $key]));
            },
        ];

        foreach ([
            'pm_card_visa_chargeDeclined', 'pm_card_visa_chargeDeclinedInsufficientFunds', 'pm_card_visa_chargeDeclinedLostCard',
            'pm_card_visa_chargeDeclinedStolenCard', 'pm_card_visa_chargeDeclinedVelocityLimitExceeded', 'pm_card_chargeDeclinedExpiredCard',
            'pm_card_chargeDeclinedIncorrectCvc', 'pm_card_chargeDeclinedProcessingError',
        ] as $card) {
            $scenarios["decline {$card}"] = fn (StripeClient $stripe) => self::create($stripe, self::confirm($card));
        }

        return [...$scenarios, ...self::savedCards(), ...CatalogueScenarios::all(), ...CardScenarios::all(), ...ExpandScenarios::all(), ...SubscriptionScenarios::all()];
    }

    /**
     * Each returns the IDs of the objects whose events are compared.
     *
     * @return array<string, callable(StripeClient): list<string>>
     */
    public static function events(): array
    {
        return [
            'pay' => fn (StripeClient $stripe) => [$stripe->paymentIntents->create(self::params(self::confirm()))->id],
            'create with a payment method' => fn (StripeClient $stripe) => [$stripe->paymentIntents->create(self::params(['payment_method' => 'pm_card_visa']))->id],
            'capture' => function (StripeClient $stripe) {
                $id = self::authorised($stripe);
                $stripe->paymentIntents->capture($id, ['amount_to_capture' => 400]);

                return [$id];
            },
            'decline' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS))->id;
                self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa_chargeDeclined']));

                return [$id];
            },
            'authentication, then cancel' => function (StripeClient $stripe) {
                $id = $stripe->paymentIntents->create(self::params(self::confirm('pm_card_authenticationRequired')))->id;
                $stripe->paymentIntents->cancel($id);

                return [$id];
            },
            'save, choose as default and detach a card' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->paymentMethods->attach($card, ['customer' => $customer]);
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card]]);
                $stripe->paymentMethods->detach($card);
                $stripe->customers->delete($customer);

                return [$customer, $card];
            },
            'create a customer with a card' => function (StripeClient $stripe) {
                $customer = $stripe->customers->create(['payment_method' => 'pm_card_visa', 'description' => 'stripe-fake contract test']);

                return [$customer->id];
            },
            'change a customer without a difference' => function (StripeClient $stripe) {
                $customer = $stripe->customers->create(['name' => 'Sam', 'description' => 'stripe-fake contract test'])->id;
                $stripe->customers->update($customer, ['name' => 'Sam']);

                return [$customer];
            },
            'set up a card for a deleted customer' => function (StripeClient $stripe) {
                $customer = self::customer($stripe);
                $id = $stripe->setupIntents->create(['customer' => $customer] + self::NO_REDIRECTS)->id;
                $stripe->customers->delete($customer);

                return [$customer, $id, (string) $stripe->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa'])->payment_method];
            },
            'set up a card for a customer' => function (StripeClient $stripe) {
                $setup = $stripe->setupIntents->create(['customer' => self::customer($stripe), 'confirm' => true, 'payment_method' => 'pm_card_visa'] + self::NO_REDIRECTS);

                return [$setup->id, (string) $setup->payment_method];
            },
            ...CatalogueScenarios::events(),
            ...CardScenarios::events(),
            ...SubscriptionScenarios::events(),
        ];
    }

    /**
     * The part of an event that does not depend on the API version of the account.
     *
     * @return array{string, string|null, list<int|string>}
     */
    public static function event(Event $event): array
    {
        $data = $event->data->toArray();
        // The time only changes when the second does, and only older versions have paid.
        $changed = array_values(array_diff(array_keys($data['previous_attributes'] ?? []), ['paid', 'updated']));
        sort($changed);

        return [$event->type, $data['object']['status'] ?? null, $changed];
    }

    /** A card that was set up without a customer. */
    private static function setUpAlone(StripeClient $stripe): string
    {
        return (string) $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'] + self::NO_REDIRECTS)->payment_method;
    }

    /** A card that was declined for a payment without a customer. */
    private static function declined(StripeClient $stripe): string
    {
        $card = $stripe->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
        self::create($stripe, self::confirm($card));

        return $card;
    }

    /**
     * @param  callable(): (PaymentIntent|Refund|SetupIntent|array<string, mixed>)  $call
     * @return array<string, mixed>
     */
    public static function observe(callable $call): array
    {
        try {
            $result = $call();

            return match (true) {
                is_array($result) => $result,
                $result instanceof Refund => self::refund($result),
                $result instanceof SetupIntent => self::setup($result),
                default => self::payment($result),
            };
        } catch (ApiErrorException $e) {
            $error = $e->getError();
            $payment = $error?->payment_intent;
            $setup = $error?->setup_intent;

            return [
                'exception' => $e::class,
                'http status' => $e->getHttpStatus(),
                'type' => $error?->type,
                'code' => $error?->code,
                'decline code' => $error?->decline_code,
                'param' => $error?->param,
                // A customer may read what is said about their card. Most other messages are the fake's own.
                'message' => $error?->type === 'card_error' && $error?->decline_code !== null ? $error->message : null,
                'has charge' => isset($error?->charge),
                'replayed' => $e->getHttpHeaders()['Idempotent-Replayed'] ?? null,
                'payment' => $payment instanceof PaymentIntent ? self::payment($payment) : null,
                'setup' => $setup instanceof SetupIntent ? self::setup($setup) : null,
            ];
        }
    }

    /** @return array<string, mixed> */
    private static function setup(SetupIntent $setup): array
    {
        return [
            'status' => $setup->status,
            'usage' => $setup->usage,
            'automatic_payment_methods' => $setup->automatic_payment_methods?->toArray(),
            'has customer' => $setup->customer !== null,
            'has payment_method' => $setup->payment_method !== null,
            'has latest_attempt' => $setup->latest_attempt !== null,
            'next_action' => $setup->next_action?->type,
            'last error' => $setup->last_setup_error?->code,
            'last decline code' => $setup->last_setup_error?->decline_code,
        ];
    }

    /** @return array<string, mixed> */
    private static function card(PaymentMethod $card): array
    {
        return [
            'has customer' => $card->customer !== null,
            'brand' => $card->card?->brand,
            'last4' => $card->card?->last4,
            'funding' => $card->card?->funding,
            'country' => $card->card?->country,
            'cvc_check' => $card->card?->checks?->cvc_check,
        ];
    }

    public static function customer(StripeClient $stripe): string
    {
        return $stripe->customers->create(['description' => 'stripe-fake contract test'])->id;
    }

    /** @return array{string, string} The IDs of a new customer and their card. */
    public static function saved(StripeClient $stripe, string $card = 'pm_card_visa'): array
    {
        $customer = self::customer($stripe);

        return [$customer, $stripe->paymentMethods->attach($card, ['customer' => $customer])->id];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function saveWithSetup(StripeClient $stripe, string $card, array $extra = []): array
    {
        return self::observe(fn () => $stripe->setupIntents->create($extra + ['confirm' => true, 'payment_method' => $card] + self::NO_REDIRECTS));
    }

    /**
     * Only fields that the OpenAPI specification has for this version. Stripe sends a few more.
     *
     * @return array<string, mixed>
     */
    private static function fields(StripeObject $object, string $schema): array
    {
        $fields = array_values(array_intersect($object->keys(), OpenApi::fields($schema)));
        sort($fields);

        return ['fields' => $fields];
    }

    /**
     * The documented fields of an object, with only the kind of each ID and time.
     *
     * @return array<string, mixed>
     */
    public static function shape(StripeObject $object, string $schema): array
    {
        return self::withoutIds(array_intersect_key($object->toArray(), array_flip(OpenApi::fields($schema))));
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function withoutIds(array $values): array
    {
        foreach ($values as $name => $value) {
            $values[$name] = match (true) {
                in_array($name, ['created', 'updated', 'capture_before'], true) => get_debug_type($value),
                $name === 'recurring' && is_array($value) => array_intersect_key($value, array_flip(OpenApi::fields('recurring'))),
                is_array($value) => self::withoutIds($value),
                is_string($value) && preg_match('/^(ch|cus|pi|pm|price|prod|txn)_[A-Za-z0-9]+$/', $value, $match) === 1 => $match[1],
                default => $value,
            };
        }

        return $values;
    }

    /** @return array<string, callable(StripeClient): array<string, mixed>> */
    private static function savedCards(): array
    {
        $scenarios = [
            'fields of a Customer' => fn (StripeClient $stripe) => self::fields($stripe->customers->create(), 'customer'),
            'fields of a PaymentMethod' => fn (StripeClient $stripe) => self::fields($stripe->paymentMethods->attach('pm_card_visa', ['customer' => self::customer($stripe)]), 'payment_method'),
            'fields of a card' => fn (StripeClient $stripe) => self::fields($stripe->paymentMethods->attach('pm_card_visa', ['customer' => self::customer($stripe)])->card, 'payment_method_card'),
            'fields of a SetupIntent' => fn (StripeClient $stripe) => self::fields($stripe->setupIntents->create(), 'setup_intent'),
            'change a customer' => function (StripeClient $stripe) {
                $id = $stripe->customers->create(['name' => 'Sam', 'phone' => '1', 'address' => ['city' => 'Leeds'], 'metadata' => ['a' => 'b']])->id;
                $customer = $stripe->customers->update($id, ['name' => 'Lee', 'phone' => '', 'metadata' => ['a' => '', 'c' => 'd']]);

                return ['name' => $customer->name, 'phone' => $customer->phone, 'address' => $customer->address?->toArray(), 'metadata' => $customer->metadata?->toArray()];
            },
            'unknown customer' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->customers->retrieve('cus_doesNotExist')->toArray()),
            'delete a customer' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->delete($customer);

                return ['deleted' => $stripe->customers->retrieve($customer)->isDeleted(), 'card' => self::observe(fn () => self::card($stripe->paymentMethods->retrieve($card)))];
            },
            'change a deleted customer' => function (StripeClient $stripe) {
                $id = self::customer($stripe);
                $stripe->customers->delete($id);

                return self::observe(fn () => $stripe->customers->update($id, ['name' => 'Sam'])->toArray());
            },
            'pay with an unknown customer' => fn (StripeClient $stripe) => self::create($stripe, ['customer' => 'cus_doesNotExist']),
            'attach to an unknown customer' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->attach('pm_card_visa', ['customer' => 'cus_doesNotExist']))),
            'attach nothing in particular' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->attach('pm_card_visa', []))),
            'look up a test card' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->retrieve('pm_card_visa'))),
            'look up an unknown card' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->retrieve('pm_doesNotExist'))),
            'attach a card that declines' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->attach('pm_card_visa_chargeDeclined', ['customer' => self::customer($stripe)]))),
            'attach a card of another customer' => function (StripeClient $stripe) {
                [, $card] = self::saved($stripe);

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)])));
            },
            'detach a card' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->detach(self::saved($stripe)[1]))),
            'detach the default card' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $card]]);
                $stripe->paymentMethods->detach($card);

                return ['has default' => $stripe->customers->retrieve($customer)->invoice_settings?->default_payment_method !== null];
            },
            'detach twice' => function (StripeClient $stripe) {
                [, $card] = self::saved($stripe);
                $stripe->paymentMethods->detach($card);

                return self::observe(fn () => self::card($stripe->paymentMethods->detach($card)));
            },
            'attach a detached card' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->paymentMethods->detach($card);

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => $customer])));
            },
            'pay with a detached card' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->paymentMethods->detach($card);

                return self::create($stripe, self::confirm($card) + ['customer' => $customer]);
            },
            'confirm after the card was detached' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);

                return self::change($stripe, ['customer' => $customer, 'payment_method' => $card] + self::NO_REDIRECTS, function (string $id) use ($stripe, $card) {
                    $stripe->paymentMethods->detach($card);

                    return $stripe->paymentIntents->confirm($id);
                });
            },
            'pay with a saved card twice' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                self::create($stripe, self::confirm($card) + ['customer' => $customer]);

                return self::create($stripe, self::confirm($card) + ['customer' => $customer, 'off_session' => true]);
            },
            'pay with a card of another customer' => fn (StripeClient $stripe) => self::create($stripe, self::confirm(self::saved($stripe)[1]) + ['customer' => self::customer($stripe)]),
            'pay with a saved card and no customer' => fn (StripeClient $stripe) => self::create($stripe, self::confirm(self::saved($stripe)[1])),
            'set up a card of another customer' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, self::saved($stripe)[1], ['customer' => self::customer($stripe)]),
            'pay and save the card' => function (StripeClient $stripe) {
                $payment = $stripe->paymentIntents->create(self::params(self::confirm() + ['customer' => self::customer($stripe), 'setup_future_usage' => 'off_session']));

                return self::payment($payment) + ['card' => self::card($stripe->paymentMethods->retrieve((string) $payment->payment_method))];
            },
            'pay without saving the card' => function (StripeClient $stripe) {
                $payment = $stripe->paymentIntents->create(self::params(self::confirm() + ['customer' => self::customer($stripe)]));

                return self::card($stripe->paymentMethods->retrieve((string) $payment->payment_method));
            },

            'create a setup' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->setupIntents->create()),
            'create a setup with a card' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->setupIntents->create(['payment_method' => 'pm_card_visa', 'usage' => 'on_session'])),
            'set up' => function (StripeClient $stripe) {
                $setup = $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa', 'customer' => self::customer($stripe)] + self::NO_REDIRECTS);

                return self::setup($setup) + ['card' => self::card($stripe->paymentMethods->retrieve((string) $setup->payment_method))];
            },
            'attach after a setup' => function (StripeClient $stripe) {
                $card = $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'] + self::NO_REDIRECTS)->payment_method;

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)])));
            },
            'set up a card that declines' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, 'pm_card_visa_chargeDeclined'),
            'set up a card that needs authentication' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, 'pm_card_authenticationRequired'),
            'set up a card that authenticates unless set up' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, 'pm_card_authenticationRequiredOnSetup'),
            'confirm a setup without a card' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->setupIntents->confirm($stripe->setupIntents->create(self::NO_REDIRECTS)->id)),
            'confirm a setup twice' => function (StripeClient $stripe) {
                $id = $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'] + self::NO_REDIRECTS)->id;

                return self::observe(fn () => $stripe->setupIntents->confirm($id));
            },
            'set up without a return_url' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'])),
            'create a setup with a return_url' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->setupIntents->create(['return_url' => 'https://example.com/done'])),
            'refund with the same key once the payment is captured' => function (StripeClient $stripe) {
                $key = self::key();
                $id = self::authorised($stripe);
                $refund = fn () => self::observe(fn () => $stripe->refunds->create(['payment_intent' => $id], ['idempotency_key' => $key]));
                $refund();
                $stripe->paymentIntents->capture($id);

                return $refund();
            },
            'attach a card to its own customer again' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => $customer])));
            },
            'attach a card after a payment that did not save it' => function (StripeClient $stripe) {
                $card = $stripe->paymentIntents->create(self::params(self::confirm()))->payment_method;

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)])));
            },
            'pay again with a card and no customer' => function (StripeClient $stripe) {
                $card = $stripe->paymentIntents->create(self::params(self::confirm()))->payment_method;

                return self::create($stripe, self::confirm($card));
            },
            'pay with pm_card_chargeCustomerFail and no customer' => fn (StripeClient $stripe) => self::create($stripe, self::confirm('pm_card_chargeCustomerFail')),
            'set up pm_card_chargeCustomerFail' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, 'pm_card_chargeCustomerFail'),
            'set up pm_card_authenticationRequiredSetupForOffSession' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, 'pm_card_authenticationRequiredSetupForOffSession'),
            'set up pm_card_threeDSecure2Required' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, 'pm_card_threeDSecure2Required'),
            'confirm a setup again while authentication waits' => function (StripeClient $stripe) {
                $id = $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_authenticationRequired'] + self::NO_REDIRECTS)->id;

                return self::observe(fn () => $stripe->setupIntents->confirm($id));
            },
            'change part of an address' => function (StripeClient $stripe) {
                $id = $stripe->customers->create(['address' => ['city' => 'Leeds', 'line1' => '1 High Street']])->id;

                return self::observe(fn () => ['address' => $stripe->customers->update($id, ['address' => ['city' => 'York']])->address?->toArray()]);
            },
            'choose the card of another customer as default' => fn (StripeClient $stripe) => self::observe(fn () => [
                'has default' => $stripe->customers->update(self::customer($stripe), ['invoice_settings' => ['default_payment_method' => self::saved($stripe)[1]]])->invoice_settings?->default_payment_method !== null,
            ]),
            'move a payment to another customer' => fn (StripeClient $stripe) => self::change($stripe, ['customer' => self::customer($stripe)], fn (string $id) => $stripe->paymentIntents->update($id, ['customer' => self::customer($stripe)])),
            'save a card off session' => fn (StripeClient $stripe) => self::create($stripe, self::confirm() + ['customer' => self::customer($stripe), 'off_session' => true, 'setup_future_usage' => 'off_session']),
            'update the amount while authentication waits' => fn (StripeClient $stripe) => self::change($stripe, self::confirm('pm_card_authenticationRequired'), fn (string $id) => $stripe->paymentIntents->update($id, ['amount' => 500])),
            'delete a customer twice' => function (StripeClient $stripe) {
                $id = self::customer($stripe);
                $stripe->customers->delete($id);

                return self::observe(fn () => $stripe->customers->delete($id)->toArray());
            },
            'set up a saved card and no customer' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, self::saved($stripe)[1]),
            'confirm with a card of another customer' => fn (StripeClient $stripe) => self::change($stripe, ['customer' => self::customer($stripe)] + self::NO_REDIRECTS, fn (string $id) => $stripe->paymentIntents->confirm($id, ['payment_method' => self::saved($stripe)[1]])),
            'attach another card that declines' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->attach('pm_card_chargeDeclinedExpiredCard', ['customer' => self::customer($stripe)]))),
            'confirm after the customer was deleted' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);

                return self::change($stripe, ['customer' => $customer, 'payment_method' => $card] + self::NO_REDIRECTS, function (string $id) use ($stripe, $customer) {
                    $stripe->customers->delete($customer);

                    return $stripe->paymentIntents->confirm($id);
                });
            },
            'attach the card of a deleted customer' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->delete($customer);

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)])));
            },
            'detach the card of a deleted customer' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->delete($customer);

                return self::observe(fn () => self::card($stripe->paymentMethods->detach($card)));
            },
            'pay with the card of a deleted customer' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->delete($customer);

                return self::create($stripe, self::confirm($card));
            },
            'confirm a setup after its card was detached' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $id = $stripe->setupIntents->create(['customer' => $customer, 'payment_method' => $card] + self::NO_REDIRECTS)->id;
                $stripe->paymentMethods->detach($card);

                return self::observe(fn () => $stripe->setupIntents->confirm($id));
            },
            'pay after a setup without a customer' => fn (StripeClient $stripe) => self::create($stripe, self::confirm(
                (string) $stripe->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa'] + self::NO_REDIRECTS)->payment_method,
            )),
            'pay again after a decline without a customer' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
                self::create($stripe, self::confirm($card));

                return self::create($stripe, self::confirm($card));
            },
            'choose a default card that is not attached' => fn (StripeClient $stripe) => self::observe(fn () => [
                'has default' => $stripe->customers->update(self::customer($stripe), ['invoice_settings' => ['default_payment_method' => $stripe->paymentMethods->retrieve('pm_card_visa')->id]])->invoice_settings?->default_payment_method !== null,
            ]),
            'confirm with a saved card and no customer' => fn (StripeClient $stripe) => self::change($stripe, self::NO_REDIRECTS, fn (string $id) => $stripe->paymentIntents->confirm($id, ['payment_method' => self::saved($stripe)[1]])),
            'confirm with a card that has paid' => fn (StripeClient $stripe) => self::change($stripe, self::NO_REDIRECTS, fn (string $id) => $stripe->paymentIntents->confirm($id, [
                'payment_method' => (string) $stripe->paymentIntents->create(self::params(self::confirm()))->payment_method,
            ])),
            'try the same payment again with the declined card' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
                $id = $stripe->paymentIntents->create(self::params(self::NO_REDIRECTS))->id;
                self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => $card]));

                return self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => $card]));
            },
            'confirm with a new card after the customer was deleted' => fn (StripeClient $stripe) => self::change($stripe, ['customer' => $customer = self::customer($stripe)] + self::NO_REDIRECTS, function (string $id) use ($stripe, $customer) {
                $stripe->customers->delete($customer);

                return $stripe->paymentIntents->confirm($id, ['payment_method' => 'pm_card_visa']);
            }),
            'confirm a setup after its customer was deleted' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $id = $stripe->setupIntents->create(['customer' => $customer, 'payment_method' => $card] + self::NO_REDIRECTS)->id;
                $stripe->customers->delete($customer);

                return self::observe(fn () => $stripe->setupIntents->confirm($id));
            },
            'set up a new card after the customer was deleted' => function (StripeClient $stripe) {
                $customer = self::customer($stripe);
                $id = $stripe->setupIntents->create(['customer' => $customer] + self::NO_REDIRECTS)->id;
                $stripe->customers->delete($customer);

                return self::observe(fn () => $stripe->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa']));
            },
            'use a card that was set up for a deleted customer' => function (StripeClient $stripe) {
                $customer = self::customer($stripe);
                $id = $stripe->setupIntents->create(['customer' => $customer] + self::NO_REDIRECTS)->id;
                $stripe->customers->delete($customer);
                $card = (string) $stripe->setupIntents->confirm($id, ['payment_method' => 'pm_card_visa'])->payment_method;

                return [
                    'card' => self::card($stripe->paymentMethods->retrieve($card)),
                    'pays alone' => self::create($stripe, self::confirm($card)),
                    'attached to another' => self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)]))),
                    'detached' => self::observe(fn () => self::card($stripe->paymentMethods->detach($card))),
                ];
            },
            'set up the card of a deleted customer alone' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->delete($customer);

                return self::saveWithSetup($stripe, $card);
            },
            'pay for another customer with the card of a deleted one' => function (StripeClient $stripe) {
                [$customer, $card] = self::saved($stripe);
                $stripe->customers->delete($customer);

                return self::create($stripe, ['customer' => self::customer($stripe)] + self::confirm($card));
            },
            'pay for a customer after a setup without one' => fn (StripeClient $stripe) => self::create($stripe, ['customer' => self::customer($stripe)] + self::confirm(self::setUpAlone($stripe))),
            'set up a card twice without a customer' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, self::setUpAlone($stripe)),
            'attach a card after it was declined' => fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->attach(self::declined($stripe), ['customer' => self::customer($stripe)]))),
            'set up a card after it was declined' => fn (StripeClient $stripe) => self::saveWithSetup($stripe, self::declined($stripe)),
            'pay for a customer after a decline without one' => fn (StripeClient $stripe) => self::create($stripe, ['customer' => self::customer($stripe)] + self::confirm(self::declined($stripe))),
            'try the same payment of a customer again with the declined card' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
                $id = $stripe->paymentIntents->create(self::params(['customer' => self::customer($stripe)] + self::NO_REDIRECTS))->id;
                self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => $card]));

                return self::observe(fn () => $stripe->paymentIntents->confirm($id, ['payment_method' => $card]));
            },
            'pay after a setup was declined' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
                self::saveWithSetup($stripe, $card);

                return self::create($stripe, self::confirm($card));
            },
            'attach a card after its setup was declined' => function (StripeClient $stripe) {
                $card = $stripe->paymentMethods->retrieve('pm_card_visa_chargeDeclined')->id;
                self::saveWithSetup($stripe, $card);

                return self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)])));
            },
            'confirm with an unsaved card after the customer was deleted' => fn (StripeClient $stripe) => self::change($stripe, ['customer' => $customer = self::customer($stripe), 'payment_method' => 'pm_card_visa'] + self::NO_REDIRECTS, function (string $id) use ($stripe, $customer) {
                $stripe->customers->delete($customer);

                return $stripe->paymentIntents->confirm($id);
            }),
            'unknown setup' => fn (StripeClient $stripe) => self::observe(fn () => $stripe->setupIntents->retrieve('seti_doesNotExist')),
        ];

        foreach ([
            'pm_card_visa_debit', 'pm_card_mastercard', 'pm_card_mastercard_debit', 'pm_card_mastercard_prepaid', 'pm_card_amex', 'pm_card_discover',
            'pm_card_diners', 'pm_card_jcb', 'pm_card_unionpay', 'pm_card_pendingRefund', 'pm_card_refundFail', 'pm_card_chargeCustomerFail',
            'pm_card_authenticationRequired', 'pm_card_authenticationRequiredOnSetup', 'pm_card_authenticationRequiredSetupForOffSession', 'pm_card_threeDSecure2Required',
        ] as $card) {
            $scenarios["save {$card}"] = fn (StripeClient $stripe) => self::observe(fn () => self::card($stripe->paymentMethods->attach($card, ['customer' => self::customer($stripe)])));
        }
        foreach ([
            ['pm_card_chargeCustomerFail', false], ['pm_card_authenticationRequired', true], ['pm_card_authenticationRequiredOnSetup', true],
            ['pm_card_authenticationRequiredOnSetup', false], ['pm_card_authenticationRequiredSetupForOffSession', true], ['pm_card_authenticationRequiredSetupForOffSession', false],
        ] as [$card, $offSession]) {
            $scenarios["pay with saved {$card}, ".($offSession ? 'off' : 'on').' session'] = function (StripeClient $stripe) use ($card, $offSession) {
                [$customer, $saved] = self::saved($stripe, $card);

                return self::create($stripe, self::confirm($saved) + ['customer' => $customer] + ($offSession ? ['off_session' => true] : []));
            };
        }

        return $scenarios;
    }

    /** @return array<string, mixed> */
    private static function refund(Refund $refund): array
    {
        return [
            'status' => $refund->status,
            'amount' => $refund->amount,
            'currency' => $refund->currency,
            'reason' => $refund->reason,
            'metadata' => $refund->metadata?->toArray(),
            'failure_reason' => $refund->toArray()['failure_reason'] ?? null,
            'has balance_transaction' => $refund->balance_transaction !== null,
            'has charge' => $refund->charge !== null,
            'has payment_intent' => $refund->payment_intent !== null,
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>|null  $first  An earlier refund of the same payment.
     * @return array<string, mixed>
     */
    private static function refunded(StripeClient $stripe, array $params = [], ?array $first = null, string $card = 'pm_card_visa'): array
    {
        $id = $stripe->paymentIntents->create(self::params(self::confirm($card)))->id;
        if ($first !== null) {
            $stripe->refunds->create(['payment_intent' => $id] + $first);
        }

        return self::observe(fn () => $stripe->refunds->create(['payment_intent' => $id] + $params));
    }

    /** @return array<string, mixed> */
    private static function payment(PaymentIntent $payment): array
    {
        return [
            'status' => $payment->status,
            'amount' => $payment->amount,
            'amount_capturable' => $payment->amount_capturable,
            'amount_received' => $payment->amount_received,
            'capture_method' => $payment->capture_method,
            'confirmation_method' => $payment->confirmation_method,
            'automatic_payment_methods' => $payment->automatic_payment_methods?->toArray(),
            'has payment_method' => $payment->payment_method !== null,
            'has latest_charge' => $payment->latest_charge !== null,
            'cancellation_reason' => $payment->cancellation_reason,
            'next_action' => $payment->next_action?->type,
            'has customer' => $payment->customer !== null,
            'setup_future_usage' => $payment->setup_future_usage,
            'last error' => $payment->last_payment_error?->code,
            'last decline code' => $payment->last_payment_error?->decline_code,
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private static function create(StripeClient $stripe, array $extra = []): array
    {
        return self::observe(fn () => $stripe->paymentIntents->create(self::params($extra)));
    }

    /**
     * @param  array<string, mixed>  $created
     * @param  callable(string): PaymentIntent  $change
     * @return array<string, mixed>
     */
    private static function change(StripeClient $stripe, array $created, callable $change): array
    {
        $id = $stripe->paymentIntents->create(self::params($created))->id;

        return self::observe(fn () => $change($id));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function capture(StripeClient $stripe, array $params = []): array
    {
        $id = self::authorised($stripe);

        return self::observe(fn () => $stripe->paymentIntents->capture($id, $params));
    }

    /** @param  array<string, mixed>  $extra */
    private static function authorised(StripeClient $stripe, array $extra = []): string
    {
        return $stripe->paymentIntents->create(self::params($extra + self::confirm() + ['capture_method' => 'manual']))->id;
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function params(array $extra = []): array
    {
        return $extra + ['amount' => 1000, 'currency' => 'gbp', 'description' => 'stripe-fake contract test'];
    }

    /** @return array<string, mixed> */
    public static function confirm(string $paymentMethod = 'pm_card_visa'): array
    {
        return ['confirm' => true, 'payment_method' => $paymentMethod] + self::NO_REDIRECTS;
    }

    public static function key(): string
    {
        return 'stripe-fake-'.bin2hex(random_bytes(12));
    }
}
