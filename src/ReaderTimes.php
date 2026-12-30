<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What happens at a reader, after your application gave it something to do.
 *
 * Each method returns the event that Stripe sends about it.
 *
 * @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven
 */
final readonly class ReaderTimes
{
    /** @internal */
    public function __construct(private ReaderActions $actions, private Events $events, private Record $reader) {}

    /**
     * The customer holds a card against the reader.
     *
     * After collect_payment_method the reader still waits for your application to confirm the payment.
     *
     * @link https://docs.stripe.com/terminal/references/testing#simulated-test-cards
     *
     * @param  string|null  $card  The number of one of Stripe's test cards. Null for a Visa card, for the one of Interac when nothing else can pay, or for the one that paid when it is a refund.
     * @param  int  $tip  What the customer adds to the amount, in its smallest unit.
     * @param  string|null  $network  Which network the customer chooses for an Australian card that belongs to two: eftpos_au, visa or mastercard. It counts where your application leaves the choice to them.
     */
    public function presentsCard(?string $card = null, int $tip = 0, ?string $network = null): WebhookEvent
    {
        $card ??= $this->actions->usualCard($this->reader);
        $name = TestCards::presented($card) ?? throw new StripeFakeException("'{$card}' is not one of Stripe's test cards for a reader that the fake knows. See https://docs.stripe.com/terminal/references/testing");

        return $this->present($name, $tip, null, $network);
    }

    /**
     * Someone types in the card of a customer who orders by phone or by mail, after an action with process_config[moto].
     *
     * @link https://docs.stripe.com/terminal/features/mail-telephone-orders/overview
     *
     * @param  string  $number  The number of one of Stripe's test cards.
     */
    public function typesCard(string $number = '4242424242424242'): WebhookEvent
    {
        $this->ensureWaiting(['process_payment_intent', 'process_setup_intent']);
        if (! $this->actions->isTyped($this->reader)) {
            throw new StripeFakeException("The reader {$this->reader->id} does not ask for a card number. Send process_config[moto] with the action first.");
        }
        $this->actions->type($this->reader, $number, 12, (int) gmdate('Y', Clock::now()) + 1);

        return $this->last();
    }

    /**
     * The customer holds a card against the reader, and the bank says no.
     *
     * @link https://docs.stripe.com/declines/codes
     */
    public function declines(string $declineCode = 'generic_decline'): WebhookEvent
    {
        CardDecline::ensureSupported($declineCode);

        return $this->present($this->actions->usualCard($this->reader), 0, $declineCode);
    }

    /** The customer presses the cancel button, which is there when your application sent enable_customer_cancellation. */
    public function cancels(): WebhookEvent
    {
        $type = $this->ensureWaiting(['process_payment_intent', 'collect_payment_method', 'process_setup_intent', 'refund_payment']);
        $about = $this->reader->map('action')[$type] ?? null;
        $config = is_array($about) ? $about['process_config'] ?? $about['collect_config'] ?? $about['refund_payment_config'] ?? null : null;
        if ((((array) $config)['enable_customer_cancellation'] ?? false) !== true) {
            throw new StripeFakeException("The reader {$this->reader->id} shows no cancel button. Send enable_customer_cancellation with the action first.");
        }
        $this->actions->fail($this->reader, 'customer_canceled', 'The customer canceled this on the reader.');

        return $this->last();
    }

    /** The reader has no connection at the moment that it asks the bank. */
    public function losesConnection(): WebhookEvent
    {
        $this->ensureWaiting(['process_payment_intent', 'process_setup_intent', 'refund_payment']);
        $this->actions->fail($this->reader, 'connection_error', 'The reader could not reach Stripe.');

        return $this->last();
    }

    /**
     * The customer answers what the reader asks with collect_inputs.
     *
     * @param  list<string|null>  $answers  In the order of the questions: a text, or the ID of a choice. Null skips one. For a question without an answer here, the reader enters one of its own.
     */
    public function entersInputs(array $answers = []): WebhookEvent
    {
        $this->ensureWaiting(['collect_inputs']);
        $this->actions->enter($this->reader, $answers, skipsOptional: false);

        return $this->last();
    }

    /** Nobody answers what the reader asks with collect_inputs. */
    public function timesOut(): WebhookEvent
    {
        $this->ensureWaiting(['collect_inputs']);
        $this->actions->timeOut($this->reader);

        return $this->last();
    }

    /** The reader has no power or no internet. Whatever your application asks of it fails with terminal_reader_offline. Stripe sends no event. */
    public function goesOffline(): void
    {
        $this->reader->values['status'] = 'offline';
    }

    public function comesOnline(): void
    {
        $this->reader->values['status'] = 'online';
        $this->reader->values['last_seen_at'] = Clock::now() * 1000;
    }

    /**
     * The reader is in the middle of something, so the next request to it fails with terminal_reader_busy.
     *
     * @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#reader-busy
     */
    public function isBusy(): void
    {
        $this->reader->values['_refusal'] = ReaderActions::BUSY;
    }

    /**
     * The reader does not answer the next request in time, so it fails with terminal_reader_timeout.
     *
     * @link https://docs.stripe.com/terminal/payments/collect-card-payment?terminal-sdk-platform=server-driven#reader-timeout
     */
    public function answersTooLate(): void
    {
        $this->reader->values['_refusal'] = ReaderActions::TIMEOUT;
    }

    private function present(string $card, int $tip, ?string $declineCode, ?string $network = null): WebhookEvent
    {
        $this->ensureWaiting(['process_payment_intent', 'collect_payment_method', 'process_setup_intent', 'refund_payment']);
        try {
            $this->actions->present($this->reader, $card, $tip, $declineCode, $this->actions->takesInteracOnly($this->reader), $network);
        } catch (StripeError $error) {
            throw new StripeFakeException($error->getMessage());
        }

        return $this->last();
    }

    /** @param  list<string>  $types */
    private function ensureWaiting(array $types): string
    {
        if ($this->reader->text('status') === 'offline') {
            throw new StripeFakeException("The reader {$this->reader->id} is offline. Call comesOnline() first.");
        }

        return $this->actions->waiting($this->reader, $types)
            ?? throw new StripeFakeException("The reader {$this->reader->id} is not waiting for this. Your application has to call one of these first: ".implode(', ', $types).'.');
    }

    private function last(): WebhookEvent
    {
        return $this->events->sent[array_key_last($this->events->sent) ?? 0];
    }
}
