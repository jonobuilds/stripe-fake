<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\StripeObject;

/** Payments in person, with Stripe's simulated reader. */
final class TerminalStories
{
    private const ADDRESS = ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'set up a reader' => function (Story $story): void {
                $terminal = $story->stripe->terminal;
                $place = $story->tell('location', fn () => $terminal->locations->create(['display_name' => 'Leeds', 'address' => self::ADDRESS, 'metadata' => ['shop' => '1']]));
                $story->remove(fn () => $terminal->locations->delete($place->id));
                $story->tell('move', fn () => $terminal->locations->update($place->id, ['display_name' => 'York', 'address' => ['city' => 'York']]));
                $story->tell('to another country', fn () => $terminal->locations->update($place->id, ['address' => ['country' => 'US']]));
                foreach (array_keys(self::ADDRESS) as $name) {
                    $story->tell("no {$name}", fn () => $terminal->locations->create(['display_name' => 'Leeds', 'address' => array_diff_key(self::ADDRESS, [$name => 1])]));
                }
                $story->tell('no address', fn () => $terminal->locations->create(['display_name' => 'Leeds']));
                $story->tell('no state', fn () => $terminal->locations->create(['display_name' => 'Leeds', 'address' => ['country' => 'US', 'postal_code' => '94111'] + self::ADDRESS]));
                $story->tell('unknown country', fn () => $terminal->locations->create(['display_name' => 'Leeds', 'address' => ['country' => 'ZZ'] + self::ADDRESS]));
                $story->tell('unknown location', fn () => $terminal->locations->retrieve('tml_nope'));
                $reader = $story->tell('reader', fn () => $terminal->readers->create(['registration_code' => 'simulated-wpe', 'location' => $place->id, 'label' => 'Till']));
                $story->tell('rename', fn () => $terminal->readers->update($reader->id, ['label' => 'Bar', 'metadata' => ['a' => 'b']]));
                $story->tell('wrong code', fn () => $terminal->readers->create(['registration_code' => 'nope', 'location' => $place->id]));
                $story->tell('no location', fn () => $terminal->readers->create(['registration_code' => 'simulated-wpe']));
                $story->tell('other location', fn () => $terminal->readers->create(['registration_code' => 'simulated-wpe', 'location' => 'tml_nope']));
                $story->tell('unknown reader', fn () => $terminal->readers->retrieve('tmr_nope'));
                $story->tell('list', fn () => $terminal->readers->all(['location' => $place->id]));
                $story->tell('list by type', fn () => $terminal->readers->all(['location' => $place->id, 'device_type' => 'bbpos_wisepos_e']));
                $story->tell('token', fn () => count($terminal->connectionTokens->create(['location' => $place->id])->toArray()));
                $story->tell('token for an unknown location', fn () => $terminal->connectionTokens->create(['location' => 'tml_nope'])->location);
                $story->tell('delete reader', fn () => $terminal->readers->delete($reader->id));
                $story->tell('deleted reader', fn () => $terminal->readers->retrieve($reader->id));
            },
            'configure readers' => function (Story $story): void {
                $terminal = $story->stripe->terminal;
                $configuration = $story->tell('create', fn () => $terminal->configurations->create(['tipping' => ['gbp' => ['fixed_amounts' => [100, 200, 300]]], 'offline' => ['enabled' => true]]));
                $story->tell('too few', fn () => $terminal->configurations->create(['tipping' => ['gbp' => ['percentages' => [10]]]]));
                $story->tell('change', fn () => $terminal->configurations->update($configuration->id, ['tipping' => '']));
                $place = $story->tell('location', fn () => $terminal->locations->create(['display_name' => 'Leeds', 'address' => self::ADDRESS, 'configuration_overrides' => $configuration->id]));
                $story->tell('unknown', fn () => $terminal->locations->update($place->id, ['configuration_overrides' => 'tmc_nope']));
                $story->tell('delete in use', fn () => $terminal->configurations->delete($configuration->id));
                $story->tell('delete location', fn () => $terminal->locations->delete($place->id));
                $story->tell('delete', fn () => $terminal->configurations->delete($configuration->id));
                $story->tell('after', fn () => $terminal->configurations->retrieve($configuration->id));
            },
            'pay on a reader' => function (Story $story): void {
                $story->followCharges();
                $reader = self::reader($story);
                $customer = $story->customer(null);
                $payment = self::payment($story, $customer);
                self::ask($story, 'process', $reader, 'process_payment_intent', ['payment_intent' => $payment]);
                self::present($story, 'present', $reader);
                self::look($story, 'paid', $payment);
                $story->tell('present again', fn () => self::hold($story, $reader));
                self::ask($story, 'process again', $reader, 'process_payment_intent', ['payment_intent' => $payment]);
                $story->tell('refund', fn () => $story->stripe->refunds->create(['payment_intent' => $payment, 'amount' => 300]));
                $second = self::payment($story, $customer);
                self::ask($story, 'with settings', $reader, 'process_payment_intent', ['payment_intent' => $second, 'process_config' => ['skip_tipping' => false, 'tipping' => ['amount_eligible' => 900]]]);
                self::present($story, 'declined', $reader, '4000000000000002');
                self::look($story, 'not paid', $second);
                self::ask($story, 'try again', $reader, 'process_payment_intent', ['payment_intent' => $second]);
                self::present($story, 'with a tip', $reader, '5555555555554444', 150);
                self::look($story, 'paid with a tip', $second);
            },
            'hold money on a reader' => function (Story $story): void {
                $story->followCharges();
                $reader = self::reader($story);
                $customer = $story->customer(null);
                $payment = self::payment($story, $customer, ['capture_method' => 'manual']);
                self::ask($story, 'process', $reader, 'process_payment_intent', ['payment_intent' => $payment]);
                self::present($story, 'present', $reader);
                self::look($story, 'on hold', $payment);
                $story->tell('capture', fn () => $story->stripe->paymentIntents->capture($payment, ['amount_to_capture' => 600]));
            },
            'refuse what a reader cannot do' => function (Story $story): void {
                $reader = self::reader($story);
                $customer = $story->customer(null);
                $story->tell('nothing to present', fn () => self::hold($story, $reader));
                $online = $story->stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, ...self::types('card')])->id;
                self::ask($story, 'online payment', $reader, 'process_payment_intent', ['payment_intent' => $online]);
                self::ask($story, 'unknown payment', $reader, 'process_payment_intent', ['payment_intent' => 'pi_nope']);
                self::ask($story, 'no payment', $reader, 'process_payment_intent', []);
                self::ask($story, 'cancel nothing', $reader, 'cancel_action', []);
                self::ask($story, 'process', $reader, 'process_payment_intent', ['payment_intent' => $payment = self::payment($story, $customer)]);
                self::ask($story, 'cancel', $reader, 'cancel_action', []);
                self::ask($story, 'refund', $reader, 'refund_payment', ['payment_intent' => $payment]);
                self::ask($story, 'display', $reader, 'set_reader_display', ['type' => 'cart', 'cart' => ['currency' => 'gbp', 'total' => 100, 'line_items' => [['description' => 'Tea', 'amount' => 100, 'quantity' => 1]]]]);
                $story->tell('present to the display', fn () => self::hold($story, $reader));
                self::ask($story, 'no cart', $reader, 'set_reader_display', ['type' => 'cart']);
            },
            'save a card on a reader' => function (Story $story): void {
                $reader = self::reader($story);
                $customer = $story->customer(null);
                $config = match (true) {
                    ! Version::isBefore('2024-09-30.acacia') => ['allow_redisplay' => 'always'],
                    default => ['customer_consent_collected' => true],
                };
                $setup = $story->stripe->setupIntents->create(['customer' => $customer, ...self::types('card_present')])->id;
                self::ask($story, 'process', $reader, 'process_setup_intent', ['setup_intent' => $setup] + $config);
                self::present($story, 'present', $reader);
                $saved = $story->tell('saved', fn () => $story->stripe->setupIntents->retrieve($setup, ['expand' => ['latest_attempt', 'payment_method']]));
                $story->tell('card', fn () => $story->stripe->paymentMethods->retrieve((string) $saved->latest_attempt->payment_method_details->card_present->generated_card));
                self::ask($story, 'process again', $reader, 'process_setup_intent', ['setup_intent' => $setup] + $config);
                $story->tell('pay later', fn () => $story->stripe->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => $saved->latest_attempt->payment_method_details->card_present->generated_card, 'off_session' => true, 'confirm' => true]));
                $other = $story->stripe->setupIntents->create(['customer' => $customer, ...self::types('card_present')])->id;
                self::ask($story, 'process another', $reader, 'process_setup_intent', ['setup_intent' => $other] + $config);
                self::present($story, 'declined', $reader, '4000000000000002');
                $payment = self::payment($story, $customer, ['setup_future_usage' => 'off_session']);
                self::ask($story, 'pay and save', $reader, 'process_payment_intent', ['payment_intent' => $payment] + (isset($config['allow_redisplay']) ? ['process_config' => $config] : []));
                self::present($story, 'paid and saved', $reader);
                self::look($story, 'paid', $payment);
            },
            'take cards of other countries on a reader' => function (Story $story): void {
                $reader = self::reader($story);
                $customer = $story->customer(null);
                foreach (['4000050360000001', '5555050360000080', '4000002500001001', '5555552500001001', '4711009900000316877', '4000008260000075', '4000002760000008'] as $number) {
                    self::ask($story, "process {$number}", $reader, 'process_payment_intent', ['payment_intent' => $payment = self::payment($story, $customer)]);
                    self::present($story, "present {$number}", $reader, $number);
                    self::look($story, "paid {$number}", $payment);
                }
                self::ask($story, 'process eftpos', $reader, 'process_payment_intent', ['payment_intent' => $payment = self::payment($story, $customer)]);
                self::present($story, 'eftpos', $reader, '6280000360000978');
                self::look($story, 'not paid', $payment);
            },
            'ask for amounts that are declined on a reader' => function (Story $story): void {
                $reader = self::reader($story);
                $customer = $story->customer(null);
                foreach ([1001, 1005, 1055, 1065, 1075, 1002] as $amount) {
                    self::ask($story, "process {$amount}", $reader, 'process_payment_intent', ['payment_intent' => $payment = self::payment($story, $customer, ['amount' => $amount])]);
                    self::present($story, "present {$amount}", $reader);
                    self::look($story, "after {$amount}", $payment);
                }
            },
            'raise what is on hold for a card on a reader' => function (Story $story): void {
                $reader = self::reader($story);
                $customer = $story->customer(null);
                foreach (['4242424242424242', '5555555555554444'] as $number) {
                    $payment = self::payment($story, $customer, ['capture_method' => 'manual', 'payment_method_options' => ['card_present' => ['request_incremental_authorization_support' => 'true']]]);
                    self::ask($story, "process {$number}", $reader, 'process_payment_intent', ['payment_intent' => $payment]);
                    self::present($story, "present {$number}", $reader, $number);
                    $story->tell("raise {$number}", fn () => $story->stripe->paymentIntents->incrementAuthorization($payment, ['amount' => 1500]));
                    self::look($story, "raised {$number}", $payment);
                    $story->tell("capture {$number}", fn () => $story->stripe->paymentIntents->capture($payment));
                }
                self::ask($story, 'process', $reader, 'process_payment_intent', ['payment_intent' => $payment = self::payment($story, $customer, ['capture_method' => 'manual'])]);
                self::present($story, 'present', $reader);
                $story->tell('not raised', fn () => $story->stripe->paymentIntents->incrementAuthorization($payment, ['amount' => 1500]));
            },
            'hold a card on a reader when it can wait' => function (Story $story): void {
                $reader = self::reader($story);
                $customer = $story->customer(null);
                $payment = self::payment($story, $customer, ['payment_method_options' => ['card_present' => ['capture_method' => 'manual_preferred']]]);
                self::ask($story, 'process', $reader, 'process_payment_intent', ['payment_intent' => $payment]);
                self::present($story, 'present', $reader);
                self::look($story, 'on hold', $payment);
                $story->tell('capture', fn () => $story->stripe->paymentIntents->capture($payment));
            },
            'open shops in other countries' => function (Story $story): void {
                $terminal = $story->stripe->terminal;
                $open = function (string $step, array $address) use ($story, $terminal): void {
                    $place = $story->tell($step, fn () => $terminal->locations->create(['display_name' => 'Shop', 'address' => array_filter($address + self::ADDRESS, fn (?string $value): bool => $value !== null)]));
                    $place === null || $story->remove(fn () => $terminal->locations->delete($place->id));
                };
                $open('Ireland', ['country' => 'IE', 'postal_code' => 'D02 X285', 'city' => null]);
                $open('Hong Kong without a state', ['country' => 'HK', 'postal_code' => null, 'city' => null]);
                $open('France without a postal code', ['country' => 'FR', 'postal_code' => null]);
                $open('France', ['country' => 'FR', 'postal_code' => '75001']);
                $open('France with letters', ['country' => 'FR', 'postal_code' => 'ABCDE']);
                $open('Britain without letters', ['postal_code' => '12345']);
                $open('Netherlands', ['country' => 'NL', 'postal_code' => '1012']);
                $open('Spain without a state', ['country' => 'ES', 'postal_code' => '08001']);
                $open('America in full', ['country' => 'US', 'postal_code' => '94111', 'state' => 'california']);
                $open('America', ['country' => 'US', 'postal_code' => '94111', 'state' => 'ZZ']);
                $open('Japan', ['country' => 'JP', 'postal_code' => '1500001']);
                if (Version::isBefore('2025-09-30.clover')) { // Without addresses in kana and kanji.
                    return;
                }
                $latin = ['city' => 'x', 'country' => 'JP', 'line1' => '27-15', 'postal_code' => '150-0001', 'state' => 'y', 'town' => 'z'];
                $params = ['address_kana' => ['city' => 'シブヤ', 'state' => 'トウキヨウト', 'town' => 'ジングウマエ'] + $latin, 'address_kanji' => ['city' => '渋谷区', 'state' => '東京都', 'town' => '神宮前'] + $latin];
                $story->tell('no name', fn () => $terminal->locations->create($params));
                $story->tell('not in Japan', fn () => $terminal->locations->create(['address_kana' => ['country' => 'GB'] + $params['address_kana'], 'display_name_kana' => 'ミセ'] + $params));
                $place = $story->tell('Japan in kana and kanji', fn () => $terminal->locations->create(['display_name_kana' => 'ミセ', 'display_name_kanji' => '店'] + $params));
                $story->remove(fn () => $terminal->locations->delete($place->id));
                $story->tell('move in Japan', fn () => $terminal->locations->update($place->id, ['address_kana' => ['line1' => '28-1'], 'display_name' => 'Shop']));
            },
            'find the default configuration of readers' => function (Story $story): void {
                $terminal = $story->stripe->terminal;
                $story->tell('list', fn () => $terminal->configurations->all(['is_account_default' => 'true']));
            },
            ...(Version::isBefore('2025-06-30.basil') ? [] : [
                'collect a card first and confirm later' => function (Story $story): void {
                    $story->followCharges();
                    $reader = self::reader($story);
                    $customer = $story->customer(null);
                    $payment = self::payment($story, $customer);
                    self::ask($story, 'confirm too early', $reader, 'confirm_payment_intent', ['payment_intent' => $payment]);
                    self::ask($story, 'collect', $reader, 'collect_payment_method', ['payment_intent' => $payment]);
                    self::present($story, 'present', $reader);
                    self::look($story, 'collected', $payment);
                    self::ask($story, 'confirm', $reader, 'confirm_payment_intent', ['payment_intent' => $payment]);
                    $story->soon(fn () => $story->stripe->paymentIntents->retrieve($payment), fn ($now): bool => $now->status === 'succeeded');
                    self::look($story, 'paid', $payment);
                    $story->tell('reader', fn () => $story->soon(fn () => $story->stripe->terminal->readers->retrieve($reader), fn ($now): bool => $now->action?->status === 'succeeded'));
                },
                'ask questions on a reader' => function (Story $story): void {
                    $reader = self::reader($story);
                    $inputs = [
                        ['type' => 'selection', 'required' => true, 'custom_text' => ['title' => 'Size', 'description' => 'Of the shirt'], 'selection' => ['choices' => [['id' => 's', 'text' => 'Small', 'style' => 'primary'], ['id' => 'l', 'text' => 'Large']]]],
                        ['type' => 'text', 'custom_text' => ['title' => 'Name']],
                        ['type' => 'email', 'required' => true, 'custom_text' => ['title' => 'Email'], 'toggles' => [['title' => 'News', 'default_value' => 'enabled']]],
                        ['type' => 'numeric', 'custom_text' => ['title' => 'Number']],
                        ['type' => 'phone', 'custom_text' => ['title' => 'Phone']],
                    ];
                    $story->tell('too early', fn () => self::help($story, $reader, 'succeed_input_collection'));
                    $story->tell('timeout too early', fn () => self::help($story, $reader, 'timeout_input_collection'));
                    self::ask($story, 'ask', $reader, 'collect_inputs', ['inputs' => $inputs]);
                    $story->tell('answered', fn () => self::help($story, $reader, 'succeed_input_collection'));
                    self::ask($story, 'ask again', $reader, 'collect_inputs', ['inputs' => $inputs, 'metadata' => ['a' => 'b']]);
                    $story->tell('skipped', fn () => self::help($story, $reader, 'succeed_input_collection', ['skip_non_required_inputs' => 'all']));
                    self::ask($story, 'ask for the last time', $reader, 'collect_inputs', ['inputs' => array_slice($inputs, 1, 1)]);
                    $story->tell('timeout', fn () => self::help($story, $reader, 'timeout_input_collection'));
                },
            ]),
        ];
    }

    /** @return array<string, list<string>> */
    private static function types(string $type): array
    {
        return [Version::isBefore('2026-09-30.endive') ? 'payment_method_types' : 'allowed_payment_method_types' => [$type]];
    }

    private static function reader(Story $story): string
    {
        $terminal = $story->stripe->terminal;
        $place = $terminal->locations->create(['display_name' => 'stripe-fake contract test', 'address' => self::ADDRESS])->id;
        $story->remove(fn () => $terminal->locations->delete($place));
        $reader = $terminal->readers->create(['registration_code' => 'simulated-wpe', 'location' => $place, 'label' => 'Till'])->id;
        $story->remove(fn () => $terminal->readers->delete($reader));

        return $reader;
    }

    /** @param  array<string, mixed>  $params */
    private static function payment(Story $story, string $customer, array $params = []): string
    {
        return $story->stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'customer' => $customer, 'capture_method' => 'automatic', ...self::types('card_present'), ...$params])->id;
    }

    /** @param  array<string, mixed>  $params */
    private static function ask(Story $story, string $step, string $reader, string $action, array $params): void
    {
        $story->tell($step, fn (): StripeObject => $story->stripe->request('post', "/v1/terminal/readers/{$reader}/{$action}", $params, []));
    }

    /** @param  array<string, mixed>  $params */
    private static function help(Story $story, string $reader, string $action, array $params = []): StripeObject
    {
        return $story->stripe->request('post', "/v1/test_helpers/terminal/readers/{$reader}/{$action}", $params, []);
    }

    private static function present(Story $story, string $step, string $reader, ?string $card = null, ?int $tip = null): void
    {
        $story->tell($step, fn (): StripeObject => self::hold($story, $reader, $card, $tip));
    }

    private static function hold(Story $story, string $reader, ?string $card = null, ?int $tip = null): StripeObject
    {
        return self::help($story, $reader, 'present_payment_method', ($card === null ? [] : ['type' => 'card_present', 'card_present' => ['number' => $card]]) + ($tip === null ? [] : ['amount_tip' => $tip]));
    }

    private static function look(Story $story, string $step, string $payment): void
    {
        $story->tell($step, fn () => $story->stripe->paymentIntents->retrieve($payment, ['expand' => ['latest_charge', 'payment_method']]));
    }
}
