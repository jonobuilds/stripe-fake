<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

/** Stories about what an application says for each type of payment method, what it tells the bank about a payment, and Checkout Sessions that change while they are open. */
final class MorePaymentStories
{
    private const BACK = ['return_url' => 'https://example.com'];

    private const THANKS = ['success_url' => 'https://example.com/thanks'];

    private const MUG = ['price_data' => ['currency' => 'usd', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']], 'quantity' => 2];

    private const PEN = ['price_data' => ['currency' => 'usd', 'unit_amount' => 300, 'product_data' => ['name' => 'Pen']], 'quantity' => 1];

    private const TEA = ['price_data' => ['currency' => 'usd', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']], 'quantity' => 1];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'show whole products in lists of what is sold' => function (Story $story): void {
                $stripe = $story->stripe;
                $price = $stripe->prices->create(self::MUG['price_data'])->id;
                $session = $story->tell('session', fn () => $stripe->checkout->sessions->create(['mode' => 'payment', 'line_items' => [['price' => $price, 'quantity' => 1]], 'expand' => ['line_items.data.price.product']] + self::THANKS));
                $story->tell('its lines', fn () => $stripe->checkout->sessions->allLineItems($session->id, ['expand' => ['data.price.product']]));
                $link = $story->tell('link', fn () => $stripe->paymentLinks->create(['line_items' => [['price' => $price, 'quantity' => 1]], 'expand' => ['line_items.data.price.product']]));
                $story->tell('lines of the link', fn () => $stripe->paymentLinks->allLineItems($link->id, ['expand' => ['data.price.product']]));
                $quote = $stripe->quotes->create(['customer' => $story->customer(null), 'line_items' => [['price' => $price, 'quantity' => 1]]]);
                $story->tell('lines of the quote', fn () => $stripe->quotes->allLineItems($quote->id, ['expand' => ['data.price.product']]));
            },
            'say on the statement what was sold' => function (Story $story): void {
                $payments = $story->stripe->paymentIntents;
                foreach (['Mug 12', '123', 'A<B', 'This is much too long', ''] as $suffix) {
                    self::pay($story, "suffix '{$suffix}'", ['statement_descriptor_suffix' => $suffix]);
                }
                self::pay($story, 'whole, by card', ['statement_descriptor' => 'SHOP']);
                $payment = self::pay($story, 'held', ['capture_method' => 'manual']);
                $story->tell('captured', fn () => $payments->capture($payment->id, ['statement_descriptor_suffix' => 'Mug 12', 'expand' => ['latest_charge']]));
                $payment = self::pay($story, 'held again', ['capture_method' => 'manual']);
                $story->tell('captured wrongly', fn () => $payments->capture($payment->id, ['statement_descriptor_suffix' => '123']));
                $payment = $payments->create(['amount' => 1000, 'currency' => 'usd']);
                $story->tell('changed', fn () => $payments->update($payment->id, ['statement_descriptor_suffix' => 'Mug 12']));
                $story->tell('changed wrongly', fn () => $payments->update($payment->id, ['statement_descriptor_suffix' => '*']));
            },
            ...(Version::isBefore('2026-09-30.endive') ? [] : ['who is liable for a card without 3D Secure' => function (Story $story): void {
                foreach (['pm_card_visa', 'pm_card_mastercard', 'pm_card_amex', 'pm_card_discover'] as $card) {
                    $payment = $story->stripe->paymentIntents->create(self::payment(['payment_method' => $card, 'expand' => ['latest_charge']]));
                    $story->tell($card, fn () => self::part($payment->latest_charge, 'payment_method_details', 'card', 'electronic_commerce_indicator'));
                }
            },
            ]),
            ...(Version::isBefore('2023-10-16') ? [] : ['bring the 3D Secure of another provider' => function (Story $story): void {
                $brought = ['version' => '2.2.0', 'cryptogram' => 'AAABBBCCCDDDEEEFFFAAABBBCCC=', 'transaction_id' => '99c0085f-da72-4500-ba6c-ed712f2ef08a', 'electronic_commerce_indicator' => '05'];
                foreach (['whole' => $brought, 'without the cryptogram' => ['cryptogram' => null], 'without the version' => ['version' => null], 'without the transaction' => ['transaction_id' => null]] as $step => $given) {
                    $given = array_filter($given + $brought, fn (?string $value): bool => $value !== null);
                    $payment = self::pay($story, $step, self::card(['three_d_secure' => $given]) + ['expand' => ['latest_charge']]);
                    if ($payment !== null) {
                        $story->tell("{$step}: card", fn () => array_diff_key((array) self::part($payment->latest_charge, 'payment_method_details', 'card', 'three_d_secure'), ['result_reason' => 1]));
                    }
                }
                self::pay($story, 'and asked for as well', self::card(['three_d_secure' => $brought, 'request_three_d_secure' => 'any']));
            },
            ]),
            'options for each type of payment method' => function (Story $story): void {
                $types = ['klarna' => ['preferred_locale' => 'en-GB'], 'paypal' => ['preferred_locale' => 'en-GB', 'reference' => 'A1'], 'customer_balance' => ['funding_type' => 'bank_transfer'], 'oxxo' => ['expires_after_days' => 2], 'wechat_pay' => ['client' => 'web'], 'p24' => ['tos_shown_and_accepted' => 'true'], 'sofort' => ['preferred_language' => 'de'], 'bancontact' => ['preferred_language' => 'fr'], 'ideal' => ['setup_future_usage' => 'off_session'], 'sepa_debit' => ['setup_future_usage' => 'off_session'], 'card' => ['request_three_d_secure' => 'any'], 'us_bank_account' => ['verification_method' => 'instant'], 'afterpay_clearpay' => ['reference' => 'A1']];
                foreach ($types as $type => $options) {
                    $payment = $story->tell($type, fn () => $story->stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'automatic_payment_methods' => ['enabled' => 'true'], 'payment_method_options' => [$type => $options]]));
                    if ($payment !== null) {
                        $story->tell("{$type}: options", fn () => self::part($payment, 'payment_method_options', $type));
                    }
                }
                foreach ([['klarna', ['preferred_locale' => 'xx-XX']], ['card', ['request_three_d_secure' => 'maybe']], ['oxxo', ['expires_after_days' => 'soon']], ['card', ['other' => '1']], ['other', ['a' => '1']]] as [$type, $options]) {
                    $story->tell("{$type} ".json_encode($options), fn () => $story->stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'usd', 'automatic_payment_methods' => ['enabled' => 'true'], 'payment_method_options' => [$type => $options]]));
                }
            },
            'hold only the payments by card' => function (Story $story): void {
                $payment = self::pay($story, 'held', self::card(['capture_method' => 'manual']));
                $story->tell('captured', fn () => $story->stripe->paymentIntents->capture($payment->id));
                self::pay($story, 'automatic all the same', ['capture_method' => 'manual'] + self::card(['capture_method' => '']));
            },
            'save a card with options' => function (Story $story): void {
                $setups = $story->stripe->setupIntents;
                $setup = $story->tell('begun', fn () => $setups->create(['automatic_payment_methods' => ['enabled' => 'true']] + self::card(['request_three_d_secure' => 'any'])));
                $story->tell('options', fn () => self::part($setup, 'payment_method_options', 'card'));
                $setup = $story->tell('changed', fn () => $setups->update($setup->id, self::card(['request_three_d_secure' => 'automatic'])));
                $story->tell('options now', fn () => self::part($setup, 'payment_method_options', 'card'));
                $setup = $story->tell('confirmed', fn () => $setups->confirm($setup->id, self::BACK + ['payment_method' => 'pm_card_visa'] + self::card(['request_three_d_secure' => 'any'])));
                $story->tell('options then', fn () => self::part($setup, 'payment_method_options', 'card'));
                $story->tell('wrong', fn () => $setups->create(self::card(['request_three_d_secure' => 'maybe'])));
            },
            'choose which payment methods the Dashboard offers' => function (Story $story): void {
                $payments = $story->stripe->paymentIntents;
                $story->tell('unknown configuration', fn () => $payments->create(['amount' => 1000, 'currency' => 'usd', 'payment_method_configuration' => 'pmc_nope']));
                $story->tell('unknown configuration in Checkout', fn () => $story->stripe->checkout->sessions->create(['mode' => 'payment', 'line_items' => [self::MUG], 'payment_method_configuration' => 'pmc_nope'] + self::THANKS));
                if (Version::isBefore('2025-10-29.clover')) {
                    return;
                }
                $payment = $payments->create(['amount' => 1000, 'currency' => 'usd', 'excluded_payment_method_types' => ['card']]);
                $story->tell('left out', fn () => [$payment->excluded_payment_method_types, in_array('card', $payment->payment_method_types, true)]);
                $story->tell('paid by it', fn () => $payments->confirm($payment->id, self::BACK + ['payment_method' => 'pm_card_visa']));
                $payment = $payments->update($payment->id, ['excluded_payment_method_types' => '']);
                $story->tell('offered again', fn () => [$payment->excluded_payment_method_types, in_array('card', $payment->payment_method_types, true)]);
                $story->tell('no such type', fn () => $payments->create(['amount' => 1000, 'currency' => 'usd', 'excluded_payment_method_types' => ['card', 'link']]));
                $session = $story->stripe->checkout->sessions->create(['mode' => 'payment', 'line_items' => [self::MUG], 'excluded_payment_method_types' => ['klarna']] + self::THANKS);
                $story->tell('left out in Checkout', fn () => [$session->excluded_payment_method_types, in_array('klarna', $session->payment_method_types, true)]);
            },
            ...(Version::isBefore('2025-10-29.clover') ? [] : [
                'tell the bank what a payment is for' => function (Story $story): void {
                    $payments = $story->stripe->paymentIntents;
                    $mug = ['product_name' => 'Mug', 'quantity' => 2, 'unit_cost' => 400, 'product_code' => 'M1', 'unit_of_measure' => 'each', 'tax' => ['total_tax_amount' => 50]];
                    $details = ['line_items' => [$mug], 'shipping' => ['amount' => 150, 'from_postal_code' => '94105', 'to_postal_code' => '94110']];
                    $payment = self::pay($story, 'paid', ['amount_details' => $details, 'payment_details' => ['order_reference' => 'order-1', 'customer_reference' => 'sam-1']]);
                    $story->tell('order', fn () => self::part($payment, 'payment_details'));
                    $story->tell('lines', fn () => $payments->allAmountDetailsLineItems($payment->id));
                    $story->tell('sum is wrong', fn () => $payments->create(self::payment(['amount' => 900, 'amount_details' => $details])));
                    $story->tell('tax twice', fn () => $payments->create(self::payment(['amount_details' => $details + ['tax' => ['total_tax_amount' => 50]]])));
                    $story->tell('no quantity', fn () => $payments->create(self::payment(['amount_details' => ['line_items' => [array_diff_key($mug, ['quantity' => 1])]]])));
                    $story->tell('none of it', fn () => $payments->create(self::payment(['amount_details' => ['line_items' => [['quantity' => 0] + $mug]]])));
                    $waiting = $payments->create(['amount' => 1000, 'currency' => 'usd', 'amount_details' => $details]);
                    $story->tell('another amount', fn () => $payments->update($waiting->id, ['amount' => 500]));
                    $story->tell('without lines', fn () => $payments->update($waiting->id, ['amount' => 500, 'amount_details' => ['line_items' => '', 'shipping' => '']]));
                    $changed = $story->tell('reference changed', fn () => $payments->update($waiting->id, ['payment_details' => ['order_reference' => 'order-2']]));
                    $story->tell('order now', fn () => self::part($changed, 'payment_details'));
                    $held = self::pay($story, 'held', ['capture_method' => 'manual']);
                    $story->tell('captured with details', fn () => $payments->capture($held->id, ['amount_details' => $details]));
                    $story->tell('its lines', fn () => $payments->allAmountDetailsLineItems($held->id));
                },
            ]),
            ...(Version::isBefore('2026-09-30.endive') ? [] : [
                'ask for 3D Secure without a payment' => function (Story $story): void {
                    $of = $story->stripe->threeDSecure->authentications;
                    $details = ['expand' => ['outcome_details']];
                    foreach (['pm_card_visa', 'pm_card_amex', 'pm_card_unionpay', 'pm_card_visa_chargeDeclined', 'pm_card_threeDSecureOptionalProcessingError', 'pm_card_amex_threeDSecureNotSupported', 'pm_card_threeDSecure2Required', 'pm_nope'] as $card) {
                        $one = $story->tell($card, fn () => $of->create(self::authentication(['payment_method' => $card])));
                        if ($one?->status === 'requires_submission') {
                            $done = $story->tell("{$card} submitted", fn () => $of->submit($one->id, ['metadata' => ['order' => '1']]));
                            $story->tell("{$card} said", fn () => self::said($of->retrieve($one->id, $details)));
                            $story->tell("{$card} submitted twice", fn () => $of->submit($one->id));
                            $done->status === 'succeeded' || $story->tell("{$card} canceled", fn () => $of->cancel($one->id));
                        }
                    }
                    foreach (['cardholder_authentication', 'issuer_requested', 'liability_shift', 'processing_costs', 'regulatory_compliance'] as $reason) {
                        $story->tell($reason, fn () => $of->create(self::authentication(['reason' => $reason])));
                    }
                    $yearly = ['type' => 'recurring', 'recurring' => ['amount' => 500, 'expiry' => ['type' => 'never']]];
                    $refused = [
                        'no amount' => ['amount' => null], 'no card' => ['payment_method' => null], 'an amount without a payment' => ['message_category' => 'non_payment_authentication'], 'no currency for later' => ['message_category' => 'non_payment_authentication', 'amount' => null, 'currency' => null, 'future_usage' => $yearly],
                        'no browser' => ['channel' => ['type' => 'browser']], 'reason and preference' => ['reason' => 'liability_shift', 'flow_preference' => ['type' => 'challenge']], 'wrong preference' => ['flow_preference' => ['type' => 'challenge', 'frictionless' => ['type' => 'none']]],
                        'details without a server' => ['acquirer_details' => ['acquirer_bin' => '123456', 'acquirer_country' => 'GB', 'acquirer_merchant_id' => 'm1']], 'the wrong server' => ['directory_server' => 'cartes_bancaires'], 'a wrong date' => ['future_usage' => ['type' => 'recurring', 'recurring' => ['amount' => 500, 'expiry' => ['type' => 'date', 'date' => '2030-01-01']]]],
                    ];
                    foreach ($refused as $step => $params) {
                        $story->tell($step, fn () => $of->create(self::authentication($params)));
                    }
                    $story->tell('unknown', fn () => $of->retrieve('tdsa_nope'));
                    $story->tell('for later', fn () => $of->create(self::authentication(['future_usage' => $yearly, 'submit' => 'always'])));
                    $story->tell('without a payment', fn () => $of->create(self::authentication(['message_category' => 'non_payment_authentication', 'amount' => null, 'currency' => null])));
                },
                'answer the bank without a payment' => function (Story $story): void {
                    $of = $story->stripe->threeDSecure->authentications;
                    $details = ['expand' => ['outcome_details']];
                    foreach (['passed' => true, 'failed' => false] as $step => $succeeds) {
                        $one = $story->tell("{$step}: waits", fn () => $of->create(self::authentication(['payment_method' => 'pm_card_threeDSecure2Required', 'submit' => 'always'])));
                        $story->answersBank($one->id, $one->challenge_url, $succeeds);
                        $story->tell($step, fn () => $of->retrieve($one->id));
                        $story->tell("{$step}: said", fn () => self::said($of->retrieve($one->id, $details)));
                        $again = $story->tell("{$step}: again without the customer", fn () => $of->create(self::authentication(['submit' => 'if_fingerprinting_not_supported', 'channel' => ['type' => 'three_r_i', 'three_r_i' => ['type' => 'other_payment', 'previous_authentication' => $one->id]]])));
                    }
                },
            ]),
            'options for each type of payment method in Checkout' => function (Story $story): void {
                $begin = fn (array $params) => $story->stripe->checkout->sessions->create($params + ['mode' => 'payment', ...(($params['mode'] ?? 'payment') === 'setup' ? ['currency' => 'usd'] : ['line_items' => [($params['mode'] ?? 'payment') === 'payment' ? self::MUG : self::TEA]])] + self::THANKS);
                $cases = [
                    'nothing' => [], 'any' => self::card(['request_three_d_secure' => 'any']), 'save' => self::card(['setup_future_usage' => 'off_session']), 'empty' => ['payment_method_options' => ['card' => '']],
                    'save with a subscription' => ['mode' => 'subscription'] + self::card(['setup_future_usage' => 'off_session']), 'held longer without a hold' => self::card(['request_extended_authorization' => 'if_available']),
                    'instalments' => self::card(['installments' => ['enabled' => 'true']]), 'brands' => self::card(['restrictions' => ['brands_blocked' => ['american_express', 'visa']]]), 'a brand twice' => self::card(['restrictions' => ['brands_blocked' => ['visa', 'visa']]]),
                    'locale' => ['payment_method_options' => ['paypal' => ['preferred_locale' => 'en-GB']]], 'reference' => ['payment_method_options' => ['paypal' => ['reference' => 'A1']]], 'instant' => ['payment_method_options' => ['us_bank_account' => ['verification_method' => 'instant']]],
                    'days' => ['payment_method_options' => ['oxxo' => ['expires_after_days' => 2]]], 'client' => ['payment_method_options' => ['wechat_pay' => ['client' => 'web']]], 'terms' => ['payment_method_options' => ['p24' => ['tos_shown_and_accepted' => 'true']]],
                    'transfer' => ['payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'eu_bank_transfer', 'eu_bank_transfer' => ['country' => 'FR']]]]],
                    'schedule' => ['payment_method_options' => ['acss_debit' => ['mandate_options' => ['transaction_type' => 'personal', 'payment_schedule' => 'sporadic']]]],
                    'to save' => ['mode' => 'setup'] + self::card(['request_three_d_secure' => 'challenge']),
                    'the statement' => ['payment_intent_data' => ['statement_descriptor' => 'SHOP NAME', 'statement_descriptor_suffix' => 'Mug']], 'a wrong statement' => ['payment_intent_data' => ['statement_descriptor' => '<x>']], 'a wrong suffix' => ['payment_intent_data' => ['statement_descriptor_suffix' => '123']],
                    'for nobody' => ['mode' => 'setup', 'setup_intent_data' => ['on_behalf_of' => 'acct_nope']],
                ];
                $since = ['any' => '2023-10-16', 'to save' => '2023-10-16', 'held longer without a hold' => '2024-11-20.acacia', 'brands' => '2025-02-24.acacia', 'a brand twice' => '2025-02-24.acacia'];
                foreach (array_filter($cases, fn (string $step): bool => ! Version::isBefore($since[$step] ?? ''), ARRAY_FILTER_USE_KEY) as $step => $params) {
                    $session = $story->tell($step, fn () => $begin($params));
                    if ($session !== null) { // WeChat Pay depends on what the account offers.
                        $story->tell("{$step}: options", fn () => array_diff_key((array) self::part($session, 'payment_method_options'), $step === 'client' ? [] : ['wechat_pay' => 1]));
                    }
                }
            },
            'pay in Checkout with options and a word for the statement' => function (Story $story): void {
                $sessions = $story->stripe->checkout->sessions;
                $story->followCharges();
                $session = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG], 'customer' => $story->customer(null), 'payment_intent_data' => ['capture_method' => 'manual', 'statement_descriptor' => 'SHOP NAME', 'statement_descriptor_suffix' => 'Mug', 'setup_future_usage' => 'on_session']] + self::card(['setup_future_usage' => 'off_session']) + self::THANKS);
                $story->completes($session->id);
                $done = $story->tell('paid', fn () => $sessions->retrieve($session->id, ['expand' => ['payment_intent.latest_charge']]));
                $story->tell('options', fn () => self::part($done->payment_intent, 'payment_method_options', 'card'));
            },
            ...(Version::isBefore('2025-03-31.basil') ? [] : [
                'change the shipping of an open Checkout Session' => function (Story $story): void {
                    $sessions = $story->stripe->checkout->sessions;
                    $session = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG], 'customer' => $story->customer(null)] + self::THANKS);
                    $story->tell('two ways', fn () => $sessions->update($session->id, ['shipping_options' => [self::rate(500), self::rate(900)]]));
                    $story->tell('none', fn () => $sessions->update($session->id, ['shipping_options' => '']));
                    $story->tell('in another currency', fn () => $sessions->update($session->id, ['shipping_options' => [self::rate(500, 'eur')]]));
                    $story->tell('unknown', fn () => $sessions->update($session->id, ['shipping_options' => [['shipping_rate' => 'shr_nope']]]));
                    $story->tell('one way', fn () => $sessions->update($session->id, ['shipping_options' => [self::rate(700)]]));
                    $story->completes($session->id);
                    $story->tell('paid', fn () => $sessions->retrieve($session->id, ['expand' => ['payment_intent']]));
                    $story->tell('too late', fn () => $sessions->update($session->id, ['shipping_options' => '']));
                    $story->tell('metadata all the same', fn () => $sessions->update($session->id, ['metadata' => ['order' => '1']]));
                    $plan = $sessions->create(['mode' => 'subscription', 'line_items' => [self::TEA]] + self::THANKS);
                    $story->tell('for a subscription', fn () => $sessions->update($plan->id, ['shipping_options' => [self::rate(500)]]));
                },
                'fill in the address of an open Checkout Session' => function (Story $story): void {
                    $sessions = $story->stripe->checkout->sessions;
                    $to = fn (string $country): array => ['collected_information' => ['shipping_details' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'city' => 'Springfield', 'state' => 'IL', 'postal_code' => '62701', 'country' => $country]]]];
                    $asks = ['shipping_address_collection' => ['allowed_countries' => ['US']]];
                    $may = fn (string $who): array => ['permissions' => ['update_shipping_details' => $who]];
                    foreach (['not on their page' => $may('server_only') + $asks + self::THANKS, 'embedded' => ['ui_mode' => self::mode('embedded')] + $may('server_only') + $asks + self::BACK, 'without an address' => self::own() + $may('server_only')] as $step => $params) {
                        $story->tell($step, fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG]] + $params));
                    }
                    $session = $story->tell('begun', fn () => $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG]] + self::own() + $may('server_only') + $asks));
                    $story->tell('filled in', fn () => $sessions->update($session->id, $to('US')));
                    $story->tell('not sent there', fn () => $sessions->update($session->id, $to('FR')));
                    foreach (['only the customer' => self::own() + $asks, 'their page' => self::THANKS + $asks] as $step => $params) {
                        $other = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG]] + $params);
                        $story->tell($step, fn () => $sessions->update($other->id, $to('US')));
                    }
                },
            ]),
            ...(Version::isBefore('2025-12-15.clover') ? [] : [
                'change what an open Checkout Session sells' => function (Story $story): void {
                    $sessions = $story->stripe->checkout->sessions;
                    $session = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG, self::PEN], 'expand' => ['line_items']] + self::own());
                    [$mug, $pen] = array_column($session->line_items->toArray()['data'], 'id');
                    $eur = ['price_data' => ['currency' => 'eur'] + self::PEN['price_data'], 'quantity' => 1];
                    $changes = [
                        'more of one' => [['id' => $mug, 'quantity' => 5]], 'and another' => [['id' => $mug], self::PEN], 'at another price' => [['id' => $mug, 'price_data' => ['currency' => 'usd', 'unit_amount' => 700, 'product_data' => ['name' => 'Cup']]]],
                        'without a quantity' => [array_diff_key(self::PEN, ['quantity' => 1])], 'without a price' => [['quantity' => 1]], 'none of one' => [['id' => $mug, 'quantity' => 0]], 'one twice' => [['id' => $mug], ['id' => $mug]], 'one that went' => [['id' => $pen]],
                        'in another currency' => [['id' => $mug], $eur], 'a subscription' => [self::TEA], 'nothing' => '',
                    ];
                    foreach ($changes as $step => $lines) {
                        $story->tell($step, fn () => $sessions->update($session->id, ['line_items' => $lines, 'expand' => ['line_items']]));
                    }
                    $other = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG]] + self::THANKS);
                    $story->tell('on their page', fn () => $sessions->update($other->id, ['line_items' => [self::PEN]]));
                    $plan = $sessions->create(['mode' => 'subscription', 'line_items' => [self::TEA], 'expand' => ['line_items']] + self::own());
                    $tea = $plan->line_items->data[0]->id;
                    $story->tell('more of a plan', fn () => $sessions->update($plan->id, ['line_items' => [['id' => $tea, 'quantity' => 3], self::PEN], 'expand' => ['line_items']]));
                    $story->tell('no plan at all', fn () => $sessions->update($plan->id, ['line_items' => [self::PEN]]));
                    $reduced = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG], 'discounts' => [['coupon' => $story->coupon(['percent_off' => 10])]]] + self::own());
                    $story->tell('with a discount', fn () => $sessions->update($reduced->id, ['line_items' => [self::PEN]]));
                    $sessions->expire($plan->id);
                    $story->tell('too late', fn () => $sessions->update($plan->id, ['line_items' => [self::TEA]]));
                },
            ]),
            ...(Version::isBefore('2026-10-28.endive') ? [] : [
                'change the payment of an open Checkout Session' => function (Story $story): void {
                    $sessions = $story->stripe->checkout->sessions;
                    $session = $sessions->create(['mode' => 'payment', 'line_items' => [self::MUG]] + self::own());
                    foreach (['all' => ['description' => 'Mugs', 'setup_future_usage' => 'off_session', 'statement_descriptor' => 'SHOP', 'metadata' => ['order' => '1']], 'a wrong suffix' => ['statement_descriptor_suffix' => '123'], 'a hold' => ['capture_method' => 'manual'], 'nothing' => ''] as $step => $data) {
                        $story->tell($step, fn () => $sessions->update($session->id, ['payment_intent_data' => $data]));
                    }
                    foreach (['their page' => ['line_items' => [self::MUG], 'mode' => 'payment'] + self::THANKS, 'a subscription' => ['line_items' => [self::TEA], 'mode' => 'subscription'] + self::own()] as $step => $params) {
                        $other = $sessions->create($params);
                        $story->tell($step, fn () => $sessions->update($other->id, ['payment_intent_data' => ['description' => 'Mugs']]));
                    }
                },
            ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function authentication(array $params): array
    {
        return array_filter($params + [
            'amount' => 1000, 'currency' => 'eur', 'message_category' => 'payment_authentication', 'payment_method' => 'pm_card_visa',
            'channel' => ['type' => 'browser', 'browser' => ['accept_header' => 'text/html', 'ip_address' => '192.0.2.1', 'java_enabled' => 'false', 'javascript_enabled' => 'true', 'language' => 'en', 'color_depth' => 24, 'screen_height' => 900, 'screen_width' => 1400, 'timezone_offset' => 0, 'user_agent' => 'Mozilla/5.0']],
        ], fn (mixed $value): bool => $value !== null);
    }

    /** @return array<string, mixed> What the bank said, without what is random. */
    private static function said(StripeObject $authentication): array
    {
        $said = (array) self::part($authentication, 'outcome_details');
        foreach (['ares', 'rreq'] as $message) {
            if (isset($said[$message])) {
                $said[$message] = array_keys((array) json_decode($said[$message], true));
                $said[$message] = array_values(array_diff($said[$message], ['acsURL']));
            }
        }

        return array_map(fn (mixed $value): mixed => is_string($value) && strlen($value) > 9 ? 'random' : $value, $said);
    }

    /** @return array<string, string> A session for a page of your own. */
    private static function own(): array
    {
        return ['ui_mode' => self::mode('custom')] + self::BACK;
    }

    private static function mode(string $old): string
    {
        return Version::isBefore('2026-03-25.dahlia') ? $old : ['custom' => 'elements', 'embedded' => 'embedded_page'][$old];
    }

    /** @return array<string, array<string, mixed>> */
    private static function rate(int $amount, string $currency = 'usd'): array
    {
        return ['shipping_rate_data' => ['display_name' => 'Post', 'type' => 'fixed_amount', 'fixed_amount' => ['amount' => $amount, 'currency' => $currency]]];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private static function card(array $options): array
    {
        return ['payment_method_options' => ['card' => $options]];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function payment(array $params): array
    {
        return $params + self::BACK + ['amount' => 1000, 'currency' => 'usd', 'confirm' => 'true', 'payment_method' => 'pm_card_visa', 'capture_method' => 'automatic'];
    }

    /** @param  array<string, mixed>  $params */
    private static function pay(Story $story, string $step, array $params): ?PaymentIntent
    {
        return $story->tell($step, fn () => $story->stripe->paymentIntents->create(self::payment($params)));
    }

    /** Something inside of an answer, which other stories leave out. */
    private static function part(StripeObject $of, string ...$path): mixed
    {
        $part = $of->toArray();
        foreach ($path as $name) {
            $part = is_array($part) ? $part[$name] ?? null : null;
        }

        return is_array($part) ? self::sorted($part) : $part;
    }

    /**
     * @param  array<array-key, mixed>  $part
     * @return array<array-key, mixed>
     */
    private static function sorted(array $part): array
    {
        array_is_list($part) || ksort($part);

        return array_map(fn (mixed $one): mixed => is_array($one) ? self::sorted($one) : $one, $part);
    }
}
