<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * What a reader does when an application asks it to, and what the customer does in front of it.
 *
 * Checked in Stripe test mode on 2026-12-29 and 2026-12-30, except for Interac, which follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven
 */
final readonly class ReaderActions implements Endpoints
{
    private const PATH = 'POST /v1/terminal/readers/{id}/';

    private const TEST_PATH = 'POST /v1/test_helpers/terminal/readers/{id}/';

    /** What the simulated reader enters by itself. */
    private const ENTERED = ['email' => 'someone@example.com', 'numeric' => '2907981236', 'phone' => '+15555551234', 'signature' => 'file_abcd', 'text' => 'Jane Doe'];

    /** Why a reader with a connection does nothing. @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#handle-errors */
    private const REFUSALS = [
        self::BUSY => 'The reader is busy with something else. Wait for it to finish, and try again.',
        self::TIMEOUT => 'The reader did not answer in time. It may have done what you asked all the same.',
    ];

    public const BUSY = 'terminal_reader_busy';

    public const TIMEOUT = 'terminal_reader_timeout';

    public function __construct(private Library $library, private Events $events, private PaymentIntents $payments, private SetupIntents $setups, private Refunds $refunds) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $actions = [
            'process_payment_intent' => $this->process(...),
            'collect_payment_method' => $this->collect(...),
            'confirm_payment_intent' => $this->confirm(...),
            'process_setup_intent' => $this->save(...),
            'refund_payment' => $this->refund(...),
            'set_reader_display' => $this->display(...),
            'collect_inputs' => $this->ask(...),
            'cancel_action' => $this->cancel(...),
        ];
        $routes = [];
        foreach ($actions as $name => $act) {
            $routes[self::PATH.$name] = fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->answer($request, $version, $id, self::PATH.$name, function (array $given, Record $reader, ApiVersion $version) use ($act, $request): void {
                if ($reader->text('status') === 'offline') {
                    throw StripeError::rule('The reader is offline. Check that it has power and an internet connection.', null, 'terminal_reader_offline'); // As documented.
                }
                $refusal = $reader->text('_refusal');
                if ($refusal !== null) {
                    unset($reader->values['_refusal']);

                    throw StripeError::rule(self::REFUSALS[$refusal], null, $refusal);
                }
                $act(Library::named($given), $reader, $version, $request);
            });
        }

        return [
            ...$routes,
            self::TEST_PATH.'present_payment_method' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->answer($request, $version, $id, self::TEST_PATH.'present_payment_method', function (array $given, Record $reader) use ($request): void {
                if (isset($given[PaymentTypes::CARD]) || ($given['type'] ?? null) === PaymentTypes::CARD) {
                    if (($given['type'] ?? null) !== PaymentTypes::CARD) {
                        throw StripeError::rule('Set `type` to `card` when providing `card` details.', 'type');
                    }
                    if (! isset($given[PaymentTypes::CARD]) && ! $this->isTyped($reader)) {
                        $this->type($reader, '', 0, 0);
                    }
                    $typed = is_array($given[PaymentTypes::CARD] ?? null) ? $given[PaymentTypes::CARD] : throw StripeError::missingParameter('card');
                    $this->type($reader, is_string($typed['number']) ? $typed['number'] : '', is_int($typed['exp_month']) ? $typed['exp_month'] : 0, is_int($typed['exp_year']) ? $typed['exp_year'] : 0);

                    return;
                }
                $about = $given[PaymentTypes::INTERAC] ?? $given[PaymentTypes::PRESENT] ?? null;
                $number = is_array($about) ? $about['number'] ?? null : null;
                $isInterac = ($given['type'] ?? null) === PaymentTypes::INTERAC || isset($given[PaymentTypes::INTERAC]) || $this->takesInteracOnly($reader);
                $card = TestCards::presented(is_string($number) ? $number : ($isInterac && ! $this->takesInteracOnly($reader) ? TestCards::INTERAC : $this->usualCard($reader)))
                    ?? throw UnsupportedRequest::detail($request->method, $request->path, 'a card number that is not one of the test cards for a reader that the fake knows');
                $this->present($reader, $card, is_int($given['amount_tip'] ?? null) ? $given['amount_tip'] : 0, isInterac: $isInterac);
            }),
            self::TEST_PATH.'succeed_input_collection' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->answer($request, $version, $id, self::TEST_PATH.'succeed_input_collection', function (array $given, Record $reader): void {
                $this->enter($reader, [], ($given['skip_non_required_inputs'] ?? 'none') === 'all');
            }),
            self::TEST_PATH.'timeout_input_collection' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->answer($request, $version, $id, self::TEST_PATH.'timeout_input_collection', function (array $given, Record $reader): void {
                $this->timeOut($reader);
            }),
        ];
    }

    /** The reader that a test means, whichever account it belongs to. */
    public function named(string $id): Record
    {
        return $this->library->onAnyAccount('terminal.reader', $id) ?? throw new StripeFakeException("There is no reader '{$id}' in this test. Create it through stripe-php first.");
    }

    /**
     * The customer holds a card against the reader.
     *
     * @param  string  $testCard  One of the names in TestCards.
     * @param  string|null  $declineCode  What the bank says. The card decides when null.
     * @param  bool  $isInterac  Whether a card of another brand, such as Visa, pays through Interac, which it belongs to as well.
     * @param  string|null  $network  Which network of an Australian card the customer chooses on the reader: eftpos_au, or the one of the brand.
     */
    public function present(Record $reader, string $testCard, int $tip = 0, ?string $declineCode = null, bool $isInterac = false, ?string $network = null): void
    {
        $action = $this->waiting($reader, ['process_payment_intent', 'collect_payment_method', 'process_setup_intent', 'refund_payment'])
            ?? throw StripeError::rule('The reader is not waiting for a card.');
        if ($this->isTyped($reader)) {
            throw StripeError::rule('The reader is waiting for a card number that someone types in, because the action has process_config[moto].');
        }
        $isSetup = $action === 'process_setup_intent'; // "co-branded Interac [...] cards are supported as card_present payment methods that can be saved as type card"
        $card = new PresentedCard($reader->id, $reader->text('location'), $isInterac && ! $isSetup && $testCard !== TestCards::INTERAC);
        $card->declineCode = $declineCode;
        $about = $reader->map('action')[$action];
        $about = is_array($about) ? $about : [];
        if ($action === 'refund_payment') {
            $this->giveBack($reader, $testCard, $card, $about);

            return;
        }
        if ($isSetup && TestCards::isLocalOnly($testCard)) {
            throw UnsupportedRequest::detail('POST', self::PATH.$action, 'saving a card that belongs to eftpos or Interac alone, for which Stripe may make no card to use again,');
        }
        $payment = $isSetup ? null : $this->paymentOf($reader);
        $card->network = $payment === null ? null : $this->australian($payment, $testCard, $network);
        if ($testCard === TestCards::EFTPOS && $card->network === null) {
            // The action goes on. Checked in Stripe test mode on 2026-12-30.
            throw StripeError::rule('This eftpos card needs a payment that is routed through eftpos.');
        }
        if ($payment === null) {
            $setup = $this->setupOf($reader);
            $this->setups->present($setup, $testCard, $card, $reader->text('_allow_redisplay') ?? 'always'); // Older versions ask for customer_consent_collected.
            $this->end($reader, $setup->lastSetupError, $setup->status === 'succeeded' ? ['generated_card' => $card->generatedCard, ...$about] : $about);

            return;
        }
        $payment->allowRedisplay = $reader->text('_allow_redisplay');
        $method = $this->payments->present($payment, $testCard, $card, $tip);
        if ($action === 'collect_payment_method') {
            // It goes on waiting, for the application to confirm the payment.
            $this->change($reader, ['collect_payment_method' => [...$about, 'payment_method' => $method]]);
            $this->events->record('terminal.reader.action_updated', $reader);

            return;
        }
        $this->payments->payOnReader($payment);
        $this->end($reader, $payment->lastPaymentError);
    }

    /**
     * The network for a card of eftpos, or null for the one of its brand. The customer chooses when neither the application nor the way of
     * capturing decides. Then it is the one that a contactless payment takes, unless the test says something else.
     *
     * @link https://docs.stripe.com/terminal/payments/regional?integration-country=AU#routing-multi-network-debit-cards
     */
    private function australian(PaymentIntent $payment, string $testCard, ?string $chosen): ?string
    {
        if (! TestCards::isEftpos($testCard) || $payment->currency !== 'aud') {
            return null;
        }
        $isManual = $payment->captureFor(PaymentTypes::PRESENT) === 'manual' && ! $payment->types->prefersToWait();
        $preferred = $payment->types->preferredNetwork();
        if ($testCard !== TestCards::EFTPOS && $isManual && $preferred === 'domestic') {
            throw UnsupportedRequest::detail('POST', self::PATH.'process_payment_intent', 'capture_method=manual for a card of two networks with routing[requested_priority]=domestic, because eftpos cannot hold money,');
        }
        $isEftpos = match (true) {
            $testCard === TestCards::EFTPOS => true,
            $isManual, $preferred === 'international' => false,
            $preferred === 'domestic' => true,
            $chosen !== null => $chosen === TestCards::EFTPOS_NETWORK,
            default => ! $payment->types->prefersToWait(),
        };

        return $isEftpos ? TestCards::EFTPOS_NETWORK : null;
    }

    /** Whether the reader asks for the number of a card, for an order by phone or by mail. */
    public function isTyped(Record $reader): bool
    {
        return $reader->is('_is_typed') && $this->waiting($reader, ['process_payment_intent', 'process_setup_intent']) !== null;
    }

    /**
     * Someone types in the card of a customer who orders by phone or by mail. It is an ordinary card then, and nobody can authenticate it.
     *
     * @link https://docs.stripe.com/terminal/features/mail-telephone-orders/overview
     */
    public function type(Record $reader, string $number, int $month, int $year): void
    {
        if (! $this->isTyped($reader)) {
            throw StripeError::rule('This simulated reader is not collecting a MO/TO payment. Please cancel the current reader action and retry it with process_config[moto]=true.');
        }
        $testCard = TestCards::fromNumber($number) ?? throw StripeError::refusedValue('The fake knows only the numbers of Stripe\'s test cards.', 'card[number]');
        if ($month < 1 || $month > 12 || $year * 100 + $month < (int) gmdate('Ym', Clock::now())) {
            throw StripeError::refusedValue('The card has expired, or has no such month.', $month < 1 || $month > 12 ? 'card[exp_month]' : 'card[exp_year]');
        }
        $redisplay = $reader->text('_allow_redisplay');
        if ($this->waiting($reader, ['process_setup_intent']) !== null) {
            $setup = $this->setupOf($reader);
            $this->setups->saveTyped($setup, $testCard, $month, $year, $redisplay ?? 'always');
            $this->end($reader, $setup->lastSetupError);

            return;
        }
        $payment = $this->paymentOf($reader);
        $this->payments->payTyped($payment, $testCard, $month, $year, $redisplay);
        $this->end($reader, $payment->lastPaymentError);
    }

    /**
     * The action fails on the reader itself, without the bank.
     *
     * @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#handle-errors
     */
    public function fail(Record $reader, string $code, string $message): void
    {
        $this->end($reader, ['code' => $code, 'message' => $message]);
    }

    /**
     * What the reader waits for, when it is one of these.
     *
     * @param  list<string>  $types
     */
    public function waiting(Record $reader, array $types): ?string
    {
        $action = $reader->map('action');
        $type = is_string($action['type'] ?? null) ? $action['type'] : '';
        $about = $action[$type] ?? null;
        $hasCard = $type === 'collect_payment_method' && is_array($about) && isset($about['payment_method']);

        return ($action['status'] ?? null) === 'in_progress' && in_array($type, $types, true) && ! $hasCard ? $type : null;
    }

    /**
     * The customer answers what the reader asks.
     *
     * @link https://docs.stripe.com/terminal/features/collect-inputs?terminal-sdk-platform=server-driven
     *
     * @param  array<array-key, string|null>  $answers  In the order of the questions. Null skips one. What is not here gets the answer of Stripe's simulated reader.
     */
    public function enter(Record $reader, array $answers, bool $skipsOptional): void
    {
        $this->waiting($reader, ['collect_inputs']) ?? throw StripeError::rule('The reader is not collecting inputs.');
        $asked = $reader->map('action')['collect_inputs'];
        $asked = is_array($asked) ? $asked : [];
        $inputs = [];
        foreach (is_array($asked['inputs'] ?? null) ? array_values($asked['inputs']) : [] as $place => $input) {
            $input = is_array($input) ? $input : [];
            $isSkipped = array_key_exists($place, $answers) ? $answers[$place] === null : $skipsOptional && $input['required'] !== true;
            $inputs[] = $isSkipped ? ['skipped' => true] + $input : self::answered($input, $answers[$place] ?? null);
        }
        $this->end($reader, null, ['inputs' => $inputs] + $asked);
    }

    public function timeOut(Record $reader): void
    {
        $this->waiting($reader, ['collect_inputs']) ?? throw StripeError::rule('The reader is not collecting inputs.');
        $this->fail($reader, 'collect_inputs_timeout', 'collect inputs was timed out');
    }

    /**
     * @param  array<array-key, mixed>  $input
     * @return array<array-key, mixed>
     */
    private static function answered(array $input, ?string $answer): array
    {
        $type = is_string($input['type'] ?? null) ? $input['type'] : '';
        $asked = is_array($input[$type] ?? null) ? $input[$type] : [];
        if ($type === 'selection') {
            $choices = is_array($asked['choices'] ?? null) ? $asked['choices'] : [];
            $chosen = array_values(array_filter($choices, fn (mixed $choice): bool => is_array($choice) && ($answer === null || $choice['id'] === $answer)))[0] ?? null;
            if (! is_array($chosen)) {
                throw new StripeFakeException("'{$answer}' is not the ID of a choice that the reader shows.");
            }
            $input[$type] = ['choices' => $choices, 'id' => $chosen['id'], 'text' => $chosen['text']];
        } else {
            $input[$type] = ['value' => $answer ?? self::ENTERED[$type] ?? ''];
        }
        if (is_array($input['toggles'] ?? null)) {
            $input['toggles'] = array_map(fn (mixed $toggle): array => is_array($toggle) ? ['value' => $toggle['default_value'] ?? 'disabled'] + $toggle : [], $input['toggles']);
        }

        return $input;
    }

    /**
     * Its specification does not have process_config[moto] in it, because an account gets it from Stripe's support.
     *
     * @return array{RecordedRequest, bool}
     */
    private static function withoutMoto(RecordedRequest $request): array
    {
        $config = $request->params['process_config'] ?? null;
        if (! is_array($config) || ! array_key_exists('moto', $config)) {
            return [$request, false];
        }
        $isTyped = in_array($config['moto'], [true, 'true'], true);
        unset($config['moto']);
        $rest = $request->without('process_config');

        return [$config === [] ? $rest : $rest->through($request->method, $request->path, [...$rest->params, 'process_config' => $config]), $isTyped];
    }

    /** @param  Closure(array<string, mixed>, Record, ApiVersion): void  $act */
    private function answer(RecordedRequest $request, ApiVersion $version, string $id, string $endpoint, Closure $act): Response
    {
        [$request, $isTyped] = self::withoutMoto($request);
        $given = Input::read($request, $version, $endpoint);
        $reader = $this->library->record('terminal.reader', $id, $request->account());
        if ($reader === null || $reader->isDeleted) {
            throw StripeError::noSuch(404, 'terminal.reader', $id, null);
        }
        $reader->values['_is_typed'] = $isTyped || ($reader->is('_is_typed') && str_starts_with($endpoint, self::TEST_PATH));
        $act($given, $reader, $version);
        $shown = $reader->toArray($version);
        if ($this->waiting($reader, ['confirm_payment_intent']) !== null) {
            $payment = $this->paymentOf($reader, 'requires_confirmation');
            $this->payments->payOnReader($payment);
            $this->end($reader, $payment->lastPaymentError);
        }

        // Only these answers have it. Checked in Stripe test mode on 2026-12-29.
        return new Response(200, is_array($shown['software'] ?? null) ? array_replace($shown, ['software' => ['device_asset_versions' => []] + $shown['software']]) : $shown);
    }

    /** @param  array<string, mixed>  $given */
    private function process(array $given, Record $reader, ApiVersion $version): void
    {
        $payment = $this->payment($given, $reader, 'requires_payment_method');
        self::ensureConsent($payment, $given['process_config'] ?? null, $version);
        $this->start($reader, 'process_payment_intent', ['payment_intent' => $payment->id] + self::config($given, 'process_config'), $given['process_config'] ?? null);
    }

    /** @param  array<string, mixed>  $given */
    private function collect(array $given, Record $reader, ApiVersion $version): void
    {
        $payment = $this->payment($given, $reader, 'requires_payment_method', 'Payment intent');
        self::ensureConsent($payment, $given['collect_config'] ?? null, $version);
        $this->start($reader, 'collect_payment_method', ['payment_intent' => $payment->id] + self::config($given, 'collect_config'), $given['collect_config'] ?? null);
    }

    /**
     * The answer comes before the bank has said anything.
     *
     * @param  array<string, mixed>  $given
     */
    private function confirm(array $given, Record $reader): void
    {
        $payment = $this->payment($given, $reader, 'requires_confirmation');
        $config = is_array($given['confirm_config'] ?? null) ? $given['confirm_config'] : [];
        $this->start($reader, 'confirm_payment_intent', ['payment_intent' => $payment->id, 'confirm_config' => (object) $config], null);
    }

    /** @param  array<string, mixed>  $given */
    private function save(array $given, Record $reader): void
    {
        $id = is_string($given['setup_intent'] ?? null) ? $given['setup_intent'] : '';
        $setup = $this->setups->named($id, $reader->account) ?? throw StripeError::noSuch(400, 'setupintent', $id, 'setup_intent');
        if (! in_array($setup->status, ['requires_payment_method', 'requires_confirmation'], true)) {
            throw StripeError::rule("The reader cannot use this SetupIntent, because its status is {$setup->status}.");
        }
        self::ensureInPerson($setup->types, $reader->is('_is_typed'));
        if (($given['allow_redisplay'] ?? null) === 'unspecified') {
            throw self::needsConsent();
        }
        // The specification does not have allow_redisplay in it.
        $config = array_filter(['allow_redisplay' => $given['allow_redisplay'] ?? null], is_string(...)) + (is_array($given['process_config'] ?? null) ? $given['process_config'] : []);
        $this->start($reader, 'process_setup_intent', ['setup_intent' => $setup->id] + ($config === [] ? [] : ['process_config' => $config]), $given);
    }

    /**
     * Only Interac needs the card again for a refund.
     *
     * @link https://docs.stripe.com/terminal/payments/regional?integration-country=CA#refund-an-interac-payment
     *
     * @param  array<string, mixed>  $given
     */
    private function refund(array $given, Record $reader, ApiVersion $version, RecordedRequest $request): void
    {
        $refund = $this->refunds->onReader($request);
        $config = is_array($given['refund_payment_config'] ?? null) ? ['refund_payment_config' => $given['refund_payment_config'] + ['enable_customer_cancellation' => false]] : [];
        $this->start($reader, 'refund_payment', [
            ...array_intersect_key($given, ['charge' => 1, 'metadata' => 1, 'payment_intent' => 1, 'refund_application_fee' => 1, 'reverse_transfer' => 1]), 'amount' => $refund->amount, ...$config,
        ], null);
        $reader->values['_refund'] = $refund;
    }

    /** @param  array<array-key, mixed>  $about */
    private function giveBack(Record $reader, string $testCard, PresentedCard $card, array $about): void
    {
        $refund = $reader->values['_refund'] ?? null;
        if (! $refund instanceof PendingRefund || $testCard !== $refund->payment->latestCharge?->testCard()) { // "The currency and the card used for refund processing must match those of the original charge"
            throw StripeError::rule('The refund needs the card that paid.');
        }
        // "To test a declined refund, create a partial refund with an amount ending with the following decimal values"
        $isPart = $refund->amount < $refund->payment->amountReceived;
        $code = $card->declineCode ?? ($isPart ? PresentedCard::declineByAmount($refund->amount) : null);
        $this->end($reader, $code === null ? null : CardDecline::error($code), $code === null ? [...$about, 'refund' => $this->refunds->giveOnReader($refund)->id] : $about);
    }

    /** The test card that the simulated reader holds against itself without a number. */
    public function usualCard(Record $reader): string
    {
        $refund = $this->waiting($reader, ['refund_payment']) === null ? null : $reader->values['_refund'] ?? null;

        return ($refund instanceof PendingRefund ? $refund->payment->latestCharge?->testCard() : null) ?? ($this->takesInteracOnly($reader) ? TestCards::INTERAC : 'pm_card_visa');
    }

    public function takesInteracOnly(Record $reader): bool
    {
        $action = $this->waiting($reader, ['process_payment_intent', 'collect_payment_method', 'refund_payment']);

        return $action === 'refund_payment' || ($action !== null && $this->payments->named($this->idIn($reader, 'payment_intent'), $reader->account)?->types->types === [PaymentTypes::INTERAC]);
    }

    /** @param  array<string, mixed>  $given */
    private function display(array $given, Record $reader): void
    {
        if (! is_array($given['cart'] ?? null)) {
            throw StripeError::rule('The cart field cannot be empty.');
        }
        $this->start($reader, 'set_reader_display', ['cart' => $given['cart'] + ['tax' => 0], 'type' => 'cart'], null);
    }

    /** @param  array<string, mixed>  $given */
    private function ask(array $given, Record $reader): void
    {
        $inputs = [];
        foreach (is_array($given['inputs'] ?? null) ? $given['inputs'] : [] as $place => $input) {
            $input = is_array($input) ? $input : [];
            $type = is_string($input['type'] ?? null) ? $input['type'] : '';
            $selection = is_array($input['selection'] ?? null) ? $input['selection'] : null;
            if ($type === 'selection' && $selection === null) {
                throw StripeError::missingParameter("inputs[{$place}][selection]");
            }
            foreach (is_array($input['toggles'] ?? null) ? $input['toggles'] : [] as $toggle) {
                if (! is_array($toggle) || (! isset($toggle['title']) && ! isset($toggle['description']))) {
                    throw StripeError::rule('Must provide toggle[title] or toggle[description].', "inputs[{$place}][toggles][title]", 'parameter_missing');
                }
            }
            $inputs[] = [
                'custom_text' => (is_array($input['custom_text'] ?? null) ? $input['custom_text'] : []) + ['description' => null, 'skip_button' => null, 'submit_button' => null, 'title' => null],
                'required' => $input['required'] ?? false,
                'skipped' => false,
                'toggles' => is_array($input['toggles'] ?? null)
                    ? array_map(fn (mixed $toggle): array => (is_array($toggle) ? $toggle : []) + ['default_value' => null, 'description' => null, 'title' => null, 'value' => null], array_values($input['toggles']))
                    : null,
                'type' => $type,
                $type => $type === 'selection'
                    ? ['choices' => array_map(fn (mixed $choice): array => (is_array($choice) ? $choice : []) + ['style' => null], is_array($selection['choices'] ?? null) ? array_values($selection['choices']) : []), 'id' => null, 'text' => null]
                    : ['value' => null],
            ];
        }
        $this->start($reader, 'collect_inputs', ['inputs' => $inputs, 'metadata' => (object) (is_array($given['metadata'] ?? null) ? $given['metadata'] : [])], null);
    }

    /** @param  array<string, mixed>  $given */
    private function cancel(array $given, Record $reader): void
    {
        $reader->values['action'] = null;
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, array<array-key, mixed>>
     */
    private static function config(array $given, string $name): array
    {
        return is_array($given[$name] ?? null) ? [$name => $given[$name] + ['enable_customer_cancellation' => false, 'skip_tipping' => false]] : [];
    }

    /** @param  array<string, mixed>  $given */
    private function payment(array $given, Record $reader, string $status, string $called = 'PaymentIntent'): PaymentIntent
    {
        $id = is_string($given['payment_intent'] ?? null) ? $given['payment_intent'] : '';
        $payment = $this->payments->named($id, $reader->account) ?? throw StripeError::noSuch(400, 'payment_intent', $id, 'payment_intent');
        if ($status === 'requires_confirmation' && $payment->status !== $status) {
            throw StripeError::rule('Payment intent must be in the requires_confirmation state to be confirmed by a reader.', null, 'intent_invalid_state');
        }
        self::ensureInPerson($payment->types, $reader->is('_is_typed'), $called);
        if ($payment->status !== $status) {
            throw StripeError::rule("The reader needs a PaymentIntent whose status is {$status}, and this one is {$payment->status}.", null, 'intent_invalid_state');
        }

        return $payment;
    }

    /** Before 2024-09-30.acacia, Stripe takes the payment and does not save the card. Checked in Stripe test mode on 2026-12-29. */
    private static function ensureConsent(PaymentIntent $payment, mixed $config, ApiVersion $version): void
    {
        $redisplay = is_array($config) ? $config['allow_redisplay'] ?? null : null;
        if ($payment->setupFutureUsage !== null && ! in_array($redisplay, ['always', 'limited'], true) && ! $version->isBefore(ApiVersion::September2024)) {
            throw self::needsConsent();
        }
    }

    private static function needsConsent(): StripeError
    {
        return StripeError::rule('You must specify `allow_redisplay` as `always` or `limited` when saving payment methods with Terminal.');
    }

    private static function ensureInPerson(PaymentTypes $types, bool $isTyped, string $called = 'SetupIntent'): void
    {
        if ($isTyped) {
            if (! in_array(PaymentTypes::CARD, $types->types, true)) {
                throw StripeError::rule('The payment method types have to include card for a card number that is typed in.', null, 'payment_method_unsupported_type');
            }

            return;
        }
        if (array_filter($types->types, PaymentTypes::isPresent(...)) === []) {
            throw StripeError::rule("{$called} must accept an in-person payment method.", null, 'payment_method_unsupported_type');
        }
    }

    /** @param  array<string, mixed>  $about */
    private function start(Record $reader, string $type, array $about, mixed $config): void
    {
        // A new action takes the place of one that still waits for the customer.
        $reader->values['action'] = ['failure_code' => null, 'failure_message' => null, $type => $about, 'status' => 'in_progress', 'type' => $type];
        $reader->values['_allow_redisplay'] = is_array($config) ? $config['allow_redisplay'] ?? null : null;
    }

    /** @param  array<string, mixed>  $values */
    private function change(Record $reader, array $values): void
    {
        $reader->values['action'] = [...$reader->map('action'), ...$values];
    }

    /**
     * @param  array<array-key, mixed>|null  $error
     * @param  array<array-key, mixed>|null  $about  What the action was about. As it was when null.
     */
    private function end(Record $reader, ?array $error, ?array $about = null): void
    {
        $type = $reader->map('action')['type'] ?? '';
        $this->change($reader, [
            ...($about === null || ! is_string($type) ? [] : [$type => $about]),
            'failure_code' => $error['code'] ?? null,
            'failure_message' => $error['message'] ?? null,
            'status' => $error === null ? 'succeeded' : 'failed',
        ]);
        $this->events->record($error === null ? 'terminal.reader.action_succeeded' : 'terminal.reader.action_failed', $reader);
    }

    private function paymentOf(Record $reader, string $status = 'requires_payment_method'): PaymentIntent
    {
        $id = $this->idIn($reader, 'payment_intent');
        $payment = $this->payments->named($id, $reader->account);

        return $payment?->status === $status ? $payment : throw StripeError::rule("The payment {$id} can no longer be paid on the reader.", null, 'intent_invalid_state');
    }

    private function setupOf(Record $reader): SetupIntent
    {
        $id = $this->idIn($reader, 'setup_intent');
        $setup = $this->setups->named($id, $reader->account);

        return $setup !== null && ! in_array($setup->status, ['succeeded', 'canceled'], true) ? $setup : throw StripeError::rule("The setup {$id} can no longer be used on the reader.", null, 'intent_invalid_state');
    }

    private function idIn(Record $reader, string $name): string
    {
        $action = $reader->map('action');
        $about = is_string($action['type'] ?? null) ? $action[$action['type']] ?? null : null;
        $id = is_array($about) ? $about[$name] ?? null : null;

        return is_string($id) ? $id : '';
    }
}
