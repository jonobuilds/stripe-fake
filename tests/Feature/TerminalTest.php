<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Terminal\Reader;

/*
 * Payments in person: https://docs.stripe.com/terminal
 * TerminalStories compares them with Stripe. These tests are about what a test says to the fake.
 */

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function till(): string
{
    $place = stripe()->terminal->locations->create(['display_name' => 'Shop', 'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB']])->id;

    return stripe()->terminal->readers->create(['registration_code' => 'simulated-wpe', 'location' => $place])->id;
}

/** @param  array<string, mixed>  $extra */
function inPerson(array $extra = []): string
{
    return stripe()->paymentIntents->create($extra + ['amount' => 1000, 'currency' => 'gbp', 'capture_method' => 'automatic', ...methodTypes('card_present')])->id;
}

/** @param  array<string, mixed>  $params */
function onReader(string $reader, string $action, array $params): Reader
{
    return stripe()->request('post', "/v1/terminal/readers/{$reader}/{$action}", $params, []);
}

it('takes a payment on a reader', function () {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = inPerson()]);
    expect(stripe()->paymentIntents->retrieve($payment)->status)->toBe('requires_payment_method');

    $event = $this->fake->reader($reader)->presentsCard(tip: 200);

    $paid = stripe()->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']]);
    expect($event->type)->toBe('terminal.reader.action_succeeded')
        ->and(json_decode($event->payload)->data->object->action->status)->toBe('succeeded')
        ->and($paid->status)->toBe('succeeded')
        ->and($paid->amount_received)->toBe(1200)
        ->and($paid->amount_details->tip->amount)->toBe(200)
        ->and($paid->latest_charge->payment_method_details->type)->toBe('card_present')
        ->and($this->fake->captured('gbp'))->toBe(1200)
        ->and(contentOf('payment_intent.succeeded')->id)->toBe($payment);
});

it('declines a card on a reader', function (Closure $present, string $code) {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = inPerson()]);

    $event = $present($this->fake->reader($reader));

    expect($event->type)->toBe('terminal.reader.action_failed')
        ->and(stripe()->terminal->readers->retrieve($reader)->action->failure_code)->toBe('card_declined')
        ->and(stripe()->paymentIntents->retrieve($payment)->last_payment_error->decline_code)->toBe($code);

    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment]);
    $this->fake->reader($reader)->presentsCard('5555555555554444');
    expect(stripe()->paymentIntents->retrieve($payment)->status)->toBe('succeeded');
})->with([
    'by its number' => [fn ($reader) => $reader->presentsCard('4000000000009995'), 'insufficient_funds'],
    'by the test' => [fn ($reader) => $reader->declines('lost_card'), 'lost_card'],
]);

// https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#payment-cancellation
it('lets the customer cancel', function () {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = inPerson(), 'process_config' => ['enable_customer_cancellation' => true]]);
    $event = $this->fake->reader($reader)->cancels();

    expect($event->type)->toBe('terminal.reader.action_failed')
        ->and(stripe()->terminal->readers->retrieve($reader)->action->failure_code)->toBe('customer_canceled')
        ->and(stripe()->paymentIntents->retrieve($payment)->status)->toBe('requires_payment_method');

    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment]);
    expect(fn () => $this->fake->reader($reader)->cancels())->toThrow(StripeFakeException::class, 'no cancel button');
})->skip(Version::isBefore('2023-10-16'), 'enable_customer_cancellation came with 2023-10-16.');

// https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#reader-offline
it('has readers without a connection', function () {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = inPerson()]);
    $this->fake->reader($reader)->losesConnection();
    expect(contentOf('terminal.reader.action_failed')->action->failure_code)->toBe('connection_error');

    $this->fake->reader($reader)->goesOffline();
    $error = thrownBy(fn () => onReader($reader, 'process_payment_intent', ['payment_intent' => $payment]));
    expect($error)->toBeInstanceOf(InvalidRequestException::class)
        ->and($error->getStripeCode())->toBe('terminal_reader_offline')
        ->and(stripe()->terminal->readers->retrieve($reader)->status)->toBe('offline')
        ->and(fn () => $this->fake->reader($reader)->presentsCard())->toThrow(StripeFakeException::class, 'comesOnline()');

    $this->fake->reader($reader)->comesOnline();
    expect(onReader($reader, 'process_payment_intent', ['payment_intent' => $payment])->action->status)->toBe('in_progress');
});

it('saves a card on a reader for later', function () {
    $reader = till();
    $customer = stripe()->customers->create()->id;
    $payment = inPerson(['customer' => $customer, 'setup_future_usage' => 'off_session']);
    $process = fn (array $config = []) => onReader($reader, 'process_payment_intent', ['payment_intent' => $payment] + $config);
    expect($process)->toThrow(InvalidRequestException::class, 'You must specify `allow_redisplay`');
    $process(['process_config' => ['allow_redisplay' => 'limited']]);
    $this->fake->reader($reader)->presentsCard();

    $saved = stripe()->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card_present->generated_card;
    $later = stripe()->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'customer' => $customer, 'payment_method' => $saved, 'off_session' => true, 'confirm' => true]);

    expect($later->status)->toBe('succeeded')
        ->and(contentOf('payment_method.attached')->id)->toBe($saved)
        ->and(stripe()->paymentMethods->retrieve($saved)->card->generated_from->payment_method_details->type)->toBe('card_present');
})->skip(Version::isBefore('2024-09-30.acacia'), 'A payment on a reader saves its card from 2024-09-30.acacia on.');

it('does not save the card of a payment on a reader in older versions', function () {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = inPerson(['customer' => stripe()->customers->create()->id, 'setup_future_usage' => 'off_session'])]);
    $this->fake->reader($reader)->presentsCard();

    expect(stripe()->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->card_present->generated_card)->toBeNull();
})->skip(! Version::isBefore('2024-09-30.acacia'), 'Later versions ask for allow_redisplay.');

// https://docs.stripe.com/terminal/features/collect-inputs?terminal-sdk-platform=server-driven
it('gets answers from a reader', function () {
    $reader = till();
    $ask = fn () => onReader($reader, 'collect_inputs', ['inputs' => [
        ['type' => 'selection', 'required' => 'true', 'custom_text' => ['title' => 'Size'], 'selection' => ['choices' => [['id' => 's', 'text' => 'Small'], ['id' => 'l', 'text' => 'Large']]]],
        ['type' => 'email', 'custom_text' => ['title' => 'Email']],
        ['type' => 'text', 'custom_text' => ['title' => 'Name']],
    ]]);
    $ask();
    $event = $this->fake->reader($reader)->entersInputs(['l', null]);
    $inputs = json_decode($event->payload)->data->object->action->collect_inputs->inputs;

    expect($event->type)->toBe('terminal.reader.action_succeeded')
        ->and($inputs[0]->selection->id)->toBe('l')
        ->and($inputs[0]->selection->text)->toBe('Large')
        ->and($inputs[1]->skipped)->toBeTrue()
        ->and($inputs[2]->text->value)->toBe('Jane Doe');

    $ask();
    expect(fn () => $this->fake->reader($reader)->entersInputs(['xl']))->toThrow(StripeFakeException::class, "'xl' is not the ID of a choice");
    $this->fake->reader($reader)->timesOut();
    expect(contentOf('terminal.reader.action_failed')->action->failure_code)->toBe('collect_inputs_timeout');
})->skip(Version::isBefore('2025-05-28.basil'), 'collect_inputs came with 2025-05-28.basil.');

/** @param  array<string, mixed>  $extra */
function byInterac(array $extra = []): string
{
    return inPerson($extra + ['currency' => 'cad', ...methodTypes('interac_present', 'card_present')]);
}

// https://docs.stripe.com/terminal/payments/regional?integration-country=CA
it('takes and refunds a payment by Interac', function () {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = byInterac(['payment_method_options' => ['card_present' => ['capture_method' => 'manual_preferred']]])]);
    $this->fake->reader($reader)->presentsCard('4506445006931933');
    $paid = stripe()->paymentIntents->retrieve($payment, ['expand' => ['latest_charge', 'payment_method']]);

    expect($paid->status)->toBe('succeeded')
        ->and($paid->payment_method->type)->toBe('interac_present')
        ->and($paid->latest_charge->payment_method_details->interac_present->last4)->toBe('1933')
        ->and(thrownBy(fn () => stripe()->refunds->create(['payment_intent' => $payment])))->toBeInstanceOf(InvalidRequestException::class);

    expect(onReader($reader, 'refund_payment', ['payment_intent' => $payment, 'amount' => 401])->action->refund_payment->amount)->toBe(401)
        ->and(fn () => $this->fake->reader($reader)->presentsCard('4242424242424242'))->toThrow(StripeFakeException::class, 'the card that paid')
        ->and($this->fake->reader($reader)->presentsCard()->type)->toBe('terminal.reader.action_failed') // As the documentation has it for this amount.
        ->and(stripe()->terminal->readers->retrieve($reader)->action->refund_payment->refund ?? null)->toBeNull();

    onReader($reader, 'refund_payment', ['payment_intent' => $payment, 'amount' => 400]);
    $this->fake->reader($reader)->presentsCard();
    $refund = stripe()->refunds->retrieve(stripe()->terminal->readers->retrieve($reader)->action->refund_payment->refund);

    expect($refund->amount)->toBe(400)
        ->and(contentOf('terminal.reader.action_succeeded')->action->type)->toBe('refund_payment')
        ->and(fn () => onReader($reader, 'refund_payment', ['payment_intent' => $payment, 'amount' => 700]))->toThrow(InvalidRequestException::class);
});

it('takes no payment by Interac that has to wait', function () {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = byInterac(['capture_method' => 'manual'])]);
    expect($this->fake->reader($reader)->presentsCard('4506445006931933')->type)->toBe('terminal.reader.action_failed');
    $this->fake->reader($reader);
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment]);
    $this->fake->reader($reader)->presentsCard();

    expect(stripe()->paymentIntents->retrieve($payment)->status)->toBe('requires_capture')
        ->and(fn () => byInterac(['currency' => 'gbp', ...methodTypes('interac_present')]))->toThrow(InvalidRequestException::class, 'cad')
        ->and(fn () => byInterac(['capture_method' => 'manual', ...methodTypes('interac_present')]))->toThrow(InvalidRequestException::class, 'capture_method');
});

// https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#handle-errors
it('has readers that are busy or slow', function (string $method, string $code) {
    $reader = till();
    $this->fake->reader($reader)->{$method}();
    $ask = fn () => onReader($reader, 'process_payment_intent', ['payment_intent' => inPerson()]);

    expect(thrownBy($ask)->getStripeCode())->toBe($code)
        ->and($ask()->action->status)->toBe('in_progress');
})->with([['isBusy', 'terminal_reader_busy'], ['answersTooLate', 'terminal_reader_timeout']]);

// https://docs.stripe.com/terminal/features/apps-on-devices/overview
it('puts an app on readers', function () {
    $ask = fn (string $path, array $params = [], string $method = 'post') => stripe()->request($method, "/v1/terminal/{$path}", $params, []);
    $file = stripe()->files->create(['purpose' => 'dispute_evidence', 'file' => fopen(__FILE__, 'r')])->id;
    $app = $ask('device_assets', ['name' => 'Till', 'type' => 'android_apk', 'android_apk' => ['package_name' => 'com.example.till']])->id;
    $version = $ask('device_asset_versions', ['device_asset' => $app, 'file' => $file, 'compatible_device_types' => ['stripe_s700']]);
    $group = $ask('device_deploy_groups', ['name' => 'Alpha', 'compatible_device_types' => ['stripe_s700']])->id;
    $deploy = fn () => $ask('deploy_plans', ['device_deploy_group' => $group, 'device_asset_versions_to_install' => [$version->id], 'mandatory_update_configuration' => ['type' => 'immediate'], 'rollout_percentages' => [10, 100]]);
    expect($version->status)->toBe('awaiting_review')
        ->and($deploy)->toThrow(InvalidRequestException::class, 'awaiting_review');

    $this->fake->appReview($version->id)->approves();
    $plan = $deploy();
    expect($plan->status)->toBe('submitted')
        ->and($ask("deploy_plans/{$plan->id}/activate")->status)->toBe('active')
        ->and($ask("device_deploy_groups/{$group}", [], 'get')->current_device_asset_versions)->toBe([$version->id])
        ->and($ask("deploy_plans/{$plan->id}/advance", ['target_rollout_percentage' => 100])->current_rollout_stage->rollout_percent)->toBe(100)
        ->and($ask("deploy_plans/{$plan->id}/pause")->status)->toBe('paused')
        ->and($ask('deploy_plans', ['status' => ['active']], 'get')->data)->toBe([])
        ->and(fn () => $this->fake->appReview($version->id)->rejects())->toThrow(StripeFakeException::class, 'approved');

    $place = stripe()->terminal->locations->create(['display_name' => 'Shop', 'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB']])->id;
    expect($ask("locations/{$place}", ['device_deploy_groups' => [$group]])->device_deploy_group_details->stripe_s700)->toBe($group)
        ->and(fn () => $ask("device_deploy_groups/{$group}", [], 'delete'))->toThrow(InvalidRequestException::class, 'is in it')
        ->and(fn () => $ask("device_assets/{$app}/archive"))->toThrow(InvalidRequestException::class, 'its version');
    $ask("locations/{$place}", ['device_deploy_groups' => '']);
    $ask("device_asset_versions/{$version->id}/archive");
    expect($ask("device_deploy_groups/{$group}", [], 'delete')->deleted)->toBeTrue()
        ->and($ask("device_assets/{$app}/archive")->status)->toBe('archived')
        ->and(fn () => $ask("device_asset_versions/{$version->id}/unarchive"))->toThrow(InvalidRequestException::class);
    $ask("device_assets/{$app}/unarchive");
    expect($ask("device_asset_versions/{$version->id}/unarchive")->status)->toBe('approved');
})->skip(Version::isBefore('2026-12-16.endive'), 'Apps on readers came with 2026-12-16.endive.');

it('says what a test got wrong about a reader', function () {
    $reader = till();

    expect(fn () => $this->fake->reader('tmr_nope'))->toThrow(StripeFakeException::class, "no reader 'tmr_nope'")
        ->and(fn () => $this->fake->reader($reader)->presentsCard())->toThrow(StripeFakeException::class, 'not waiting')
        ->and(fn () => $this->fake->reader($reader)->presentsCard('4111111111111111'))->toThrow(StripeFakeException::class, 'not one of Stripe')
        ->and(fn () => $this->fake->reader($reader)->declines('nope'))->toThrow(StripeFakeException::class, 'cannot decline');
});

it('keeps a payment in person apart from one online', function () {
    $payment = inPerson();

    expect(thrownBy(fn () => stripe()->paymentIntents->confirm($payment, ['payment_method' => 'pm_card_visa'])))->toBeInstanceOf(InvalidRequestException::class);
});

function chargedOn(string $payment, string $type = 'card_present'): mixed
{
    return stripe()->paymentIntents->retrieve($payment, ['expand' => ['latest_charge']])->latest_charge->payment_method_details->{$type};
}

// https://docs.stripe.com/terminal/features/saving-payment-details/save-after-payment
it('saves a card of Interac when it belongs to Visa as well', function (?string $number, ?string $brand) {
    $reader = till();
    $customer = stripe()->customers->create()->id;
    $payment = inPerson(['currency' => 'cad', 'customer' => $customer, 'setup_future_usage' => 'off_session', ...methodTypes('interac_present')]);
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment, 'process_config' => ['allow_redisplay' => 'always']]);
    $this->fake->reader($reader)->presentsCard($number);
    $paid = chargedOn($payment, 'interac_present');

    expect($paid->network)->toBe('interac')
        ->and($paid->generated_card === null)->toBe($brand === null)
        ->and($brand === null ? null : stripe()->paymentMethods->retrieve($paid->generated_card)->card->brand)->toBe($brand);

    // The same card has to be there for the refund.
    onReader($reader, 'refund_payment', ['payment_intent' => $payment]);
    expect($this->fake->reader($reader)->presentsCard()->type)->toBe('terminal.reader.action_succeeded');
})->with([['4242424242424242', 'visa'], [null, null]])->skip(Version::isBefore('2024-09-30.acacia'), 'A payment on a reader saves its card from 2024-09-30.acacia on.');

// https://docs.stripe.com/terminal/payments/regional?integration-country=AU#routing-multi-network-debit-cards
it('sends an Australian card through eftpos or through its brand', function (string $number, array $extra, ?string $chosen, string $network, string $status) {
    $reader = till();
    onReader($reader, 'process_payment_intent', ['payment_intent' => $payment = inPerson(['currency' => 'aud', ...$extra])]);
    $this->fake->reader($reader)->presentsCard($number, network: $chosen);

    expect(chargedOn($payment)->network)->toBe($network)
        ->and(stripe()->paymentIntents->retrieve($payment)->status)->toBe($status);
})->with(function () {
    $options = fn (array $options): array => ['payment_method_options' => ['card_present' => $options]];
    $both = '4000050360000001';
    yield 'eftpos by default' => [$both, [], null, 'eftpos_au', 'succeeded'];
    yield 'chosen by the customer' => [$both, [], 'visa', 'visa', 'succeeded'];
    yield 'international' => [$both, $options(['routing' => ['requested_priority' => 'international']]), 'eftpos_au', 'visa', 'succeeded'];
    yield 'domestic' => [$both, $options(['routing' => ['requested_priority' => 'domestic']]), 'visa', 'eftpos_au', 'succeeded'];
    yield 'waits with Visa' => [$both, $options(['capture_method' => 'manual_preferred']), null, 'visa', 'requires_capture'];
    yield 'eftpos does not wait' => [$both, $options(['capture_method' => 'manual_preferred', 'routing' => ['requested_priority' => 'domestic']]), null, 'eftpos_au', 'succeeded'];
    yield 'manual' => [$both, ['capture_method' => 'manual'], null, 'visa', 'requires_capture'];
    yield 'eftpos alone' => ['6280000360000978', $options(['capture_method' => 'manual_preferred']), null, 'eftpos_au', 'succeeded'];
    yield 'eftpos alone cannot wait' => ['6280000360000978', ['capture_method' => 'manual'], null, 'eftpos_au', 'requires_payment_method'];
})->skip(Version::isBefore('2024-04-10'), 'routing came with 2024-04-10.');

// https://docs.stripe.com/terminal/features/mail-telephone-orders/overview
it('takes a card number that is typed in on a reader', function () {
    $reader = till();
    $payment = stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', ...methodTypes('card')])->id;
    $process = fn (array $config = []) => onReader($reader, 'process_payment_intent', ['payment_intent' => $payment] + $config);
    expect($process)->toThrow(InvalidRequestException::class, 'must accept an in-person payment method');
    $process(['process_config' => ['moto' => true]]);
    expect(fn () => $this->fake->reader($reader)->presentsCard())->toThrow(StripeFakeException::class, 'process_config[moto]')
        ->and($this->fake->reader($reader)->typesCard('4000000000000002')->type)->toBe('terminal.reader.action_failed');

    $process(['process_config' => ['moto' => true]]);
    expect($this->fake->reader($reader)->typesCard()->type)->toBe('terminal.reader.action_succeeded')
        ->and(chargedOn($payment, 'card')->last4)->toBe('4242');
});

it('saves a card number that is typed in on a reader', function () {
    $reader = till();
    $customer = stripe()->customers->create()->id;
    $setup = stripe()->setupIntents->create(['customer' => $customer, ...methodTypes('card')])->id;
    onReader($reader, 'process_setup_intent', ['setup_intent' => $setup, 'allow_redisplay' => 'always', 'process_config' => ['moto' => true]]);
    stripe()->testHelpers->terminal->readers->presentPaymentMethod($reader, ['type' => 'card', 'card' => ['number' => '5555555555554444', 'exp_month' => 5, 'exp_year' => (int) date('Y') + 2, 'cvc' => '123']]);
    $saved = stripe()->paymentMethods->retrieve(stripe()->setupIntents->retrieve($setup)->payment_method);

    expect([$saved->type, $saved->customer, $saved->card->last4, $saved->card->exp_month])->toBe(['card', $customer, '4444', 5]);
})->skip(Version::isBefore('2025-08-27'), 'The test helper takes a typed card since 2025-08-27.basil.');

// Checked in Stripe test mode on 2026-12-30.
it('leaves the refunds of the Terminal SDK to that', function () {
    expect(fn () => stripe()->request('post', '/v1/terminal/refunds', [], []))->toThrow(InvalidRequestException::class, 'session key');
});

it('knows the provinces of Italy and Spain and the areas of Hong Kong', function (string $country, string $state, bool $isKnown) {
    $create = fn () => stripe()->terminal->locations->create(['display_name' => 'Shop', 'address' => ['line1' => '1', 'city' => 'City', 'country' => $country, 'state' => $state] + ($country === 'HK' ? [] : ['postal_code' => '28001'])]);
    $isKnown ? expect($create()->address->state)->toBe($state) : expect($create)->toThrow(InvalidRequestException::class, 'state or province');
})->with([['IT', 'RM', true], ['IT', 'Forlì-Cesena', true], ['IT', 'Rome', false], ['ES', 'málaga', true], ['ES', 'XX', false], ['HK', 'Kowloon', true], ['HK', 'KO', false]]);

/** The file of an app, with nothing in it but its version. */
function androidApp(int $code, string $name): string
{
    $text = fn (string $one): string => pack('v', strlen($one)).mb_convert_encoding($one, 'UTF-16LE').pack('v', 0);
    $texts = [$text($name), $text('manifest')];
    $pool = pack('V2', 0, strlen($texts[0])).implode('', $texts);
    $pool = str_pad($pool, (int) ceil(strlen($pool) / 4) * 4, "\0");
    $attribute = fn (int $attribute, int $type, int $value): string => pack('V3vCCV', 0xFFFFFFFF, $attribute, $type === 3 ? $value : 0xFFFFFFFF, 8, 0, $type, $value);
    $chunk = fn (int $type, string $rest, int $header): string => pack('vvV', $type, $header, 8 + strlen($rest)).$rest;
    $manifest = $chunk(3, $chunk(1, pack('V5', 2, 0, 0, 36, 0).$pool, 28)
        .$chunk(0x180, pack('V2', 0x0101021B, 0x0101021C), 8)
        .$chunk(0x102, pack('V4v6', 1, 0xFFFFFFFF, 0xFFFFFFFF, 1, 20, 20, 2, 0, 0, 0).$attribute(0, 0x10, $code).$attribute(1, 3, 0), 16), 8);
    $packed = gzdeflate($manifest);
    $file = 'AndroidManifest.xml';
    $about = pack('v5V3v2', 20, 0, 8, 0, 0, crc32($manifest), strlen($packed), strlen($manifest), strlen($file), 0);
    $local = "PK\3\4{$about}{$file}{$packed}";
    $central = "PK\1\2".pack('v', 20).$about.pack('v3V2', 0, 0, 0, 0, 0).$file;

    return $local.$central."PK\5\6".pack('v4V2v', 0, 0, 1, 1, strlen($central), strlen($local), 0);
}

it('reads the version of an app from its file', function () {
    $path = tempnam(sys_get_temp_dir(), 'apk').'.apk';
    file_put_contents($path, androidApp(42, '1.4.2'));
    $ask = fn (string $path, array $params) => stripe()->request('post', "/v1/terminal/{$path}", $params, []);
    $app = $ask('device_assets', ['name' => 'Till', 'type' => 'android_apk', 'android_apk' => ['package_name' => 'com.example.till']])->id;
    $file = stripe()->files->create(['purpose' => 'dispute_evidence', 'file' => fopen($path, 'r')])->id;
    unlink($path);
    $version = $ask('device_asset_versions', ['device_asset' => $app, 'file' => $file, 'compatible_device_types' => ['stripe_s700']]);

    expect([$version->android_apk->version_code, $version->android_apk->version_name])->toBe([42, '1.4.2']);
})->skip(Version::isBefore('2026-12-16.endive'), 'Apps came later.');

it('counts the readers that installed an app', function () {
    $ask = fn (string $path, array $params = [], string $method = 'post') => stripe()->request($method, "/v1/terminal/{$path}", $params, []);
    $file = stripe()->files->create(['purpose' => 'dispute_evidence', 'file' => fopen(__FILE__, 'r')])->id;
    $app = $ask('device_assets', ['name' => 'Till', 'type' => 'android_apk', 'android_apk' => ['package_name' => 'com.example.till']])->id;
    $version = $ask('device_asset_versions', ['device_asset' => $app, 'file' => $file, 'compatible_device_types' => ['stripe_s700']])->id;
    $this->fake->appReview($version)->approves();
    $group = $ask('device_deploy_groups', ['name' => 'Alpha', 'compatible_device_types' => ['stripe_s700']])->id;
    $place = stripe()->terminal->locations->create(['display_name' => 'Shop', 'address' => ['line1' => '1 High Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB']])->id;
    $ask("locations/{$place}", ['device_deploy_groups' => [$group]]);
    $readers = array_map(fn (string $code) => stripe()->terminal->readers->create(['registration_code' => $code, 'location' => $place])->id, ['simulated-s700', 'simulated-s700', 'simulated-s700', 'simulated-wpe']);
    $this->fake->reader($readers[2])->goesOffline();
    $plan = $ask('deploy_plans', ['device_deploy_group' => $group, 'device_asset_versions_to_install' => [$version], 'mandatory_update_configuration' => ['type' => 'immediate'], 'rollout_percentages' => [10, 100]])->id;
    $installed = fn ($plan) => $plan->install_deploy_statuses[0]->progress->toArray();

    expect($installed($ask("deploy_plans/{$plan}/activate")))->toBe(['applied' => 1, 'error' => 0, 'pending' => 2, 'served' => 0]);
    $all = $ask("deploy_plans/{$plan}/advance", ['target_rollout_percentage' => 100]);
    expect($installed($all)['applied'])->toBe(2)
        ->and([$all->total_device_count, $all->current_rollout_stage->served_device_count, $all->current_rollout_stage->cumulative_served_device_count])->toBe([3, 1, 2]);

    $this->fake->reader($readers[2])->comesOnline();
    expect($installed($ask("deploy_plans/{$plan}", [], 'get'))['applied'])->toBe(3)
        ->and($ask("device_deploy_groups/{$group}", [], 'get')->total_device_count)->toBe(3);
})->skip(Version::isBefore('2026-12-16.endive'), 'Apps came later.');

// Checked in Stripe test mode on 2026-12-31.
it('shows a picture on a reader only when it is a file', function () {
    expect(refusal(fn () => stripe()->terminal->configurations->create(['bbpos_wisepos_e' => ['splashscreen' => 'file_nope']])))
        ->toBe([400, 'resource_missing', 'bbpos_wisepos_e[splashscreen]']);
});
