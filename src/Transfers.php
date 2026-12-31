<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Money that your platform sends to connected accounts, and takes back.
 *
 * Follows Stripe's documentation, and was compared with Stripe test mode on 2026-12-29, on 2026-12-16.endive.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/transfers
 */
final readonly class Transfers implements Endpoints
{
    private const PATH = '/v1/transfers';

    public function __construct(private Library $library, private Events $events, private Balance $balance, private Accounts $accounts, private ApplicationFees $fees) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH, 'transfer', ['destination' => 'destination', 'transfer_group' => 'transfer_group'],
            ),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'POST '.self::PATH.'/{id}/reversals' => $this->createReversal(...),
            'GET '.self::PATH.'/{id}/reversals' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH.'/{id}/reversals', 'transfer_reversal', [], fn (array $reversal): bool => $reversal['transfer'] === $this->find($id, $request)->id,
            ),
            'GET '.self::PATH.'/{id}/reversals/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $reversal): Response => new Response(200, $this->reversal($id, $reversal, $request)->toArray($version)),
            'POST '.self::PATH.'/{id}/reversals/{id}' => $this->updateReversal(...),
        ];
    }

    /** @link https://docs.stripe.com/api/transfers/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $text = fn (string $name): ?string => is_string($given[$name] ?? null) ? $given[$name] : null;
        $destination = (string) $text('destination');
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : null;
        if ($amount !== null && $amount < 1) {
            throw StripeError::notAnInteger('amount');
        }
        $charge = $this->source($text('source_transaction'), $request);
        $this->accounts->ensureExists($destination, 'destination', 'destination');
        $currency = strtolower((string) $text('currency'));
        if ($charge === null) {
            $amount ?? throw StripeError::missingParameter('amount');
            $isCard = ($text('source_type') ?? 'card') === 'card';
            if ($amount > ($isCard ? $this->balance->in($currency, 'available', $request->account()) : 0)) {
                throw StripeError::tooLittleBalance();
            }
        } else {
            $sent = array_sum(array_map(
                fn (Record $transfer): int => $transfer->text('source_transaction') === $charge->id ? $transfer->number('amount') : 0,
                $this->library->records('transfer', $request->account()),
            ));
            // What the balance got for it, which is in another currency when settlesIn() converts.
            $received = $this->library->record('balance_transaction', $charge->balanceTransaction, $request->account());
            $isConverted = ($received?->text('currency') ?? $charge->payment->currency) !== $charge->payment->currency;
            $settled = $isConverted ? (string) $received?->text('currency') : $charge->payment->currency;
            $all = $isConverted && $received !== null ? $received->number('amount') : $charge->payment->amountReceived;
            if ($currency !== $settled) {
                throw StripeError::rule("The currency of the transfer has to be the one of its charge, {$settled}.", 'source_transaction');
            }
            $amount ??= $all - $sent;
            if ($amount < 1 || $sent + $amount > $all) {
                throw StripeError::rule("The transfers of a charge cannot be more than its amount. Of {$charge->id}, ".($all - $sent).' is left.', 'source_transaction');
            }
        }
        $transfer = $this->send($amount, $currency, $destination, $request->account(), $charge, $text('transfer_group'));
        $transfer->values = [...$transfer->values, 'description' => $text('description'), 'metadata' => Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []), 'source_type' => $text('source_type') ?? 'card'];
        $this->announce($transfer);

        return new Response(200, $transfer->toArray($version));
    }

    /** The charge whose money a transfer passes on. */
    private function source(?string $id, RecordedRequest $request): ?Charge
    {
        if ($id === null) {
            return null;
        }
        $charge = $this->library->find('charge', $id, $request->account());

        return match (true) {
            ! $charge instanceof Charge => throw StripeError::noSuch(400, 'charge', $id, 'source_transaction'),
            $charge->mayCaptureAgain => throw StripeError::rule("The charge {$id} uses multicapture, which does not work with source_transaction.", 'source_transaction'), // "aren't supported"
            ! $charge->isCaptured() => throw StripeError::rule("The charge {$id} has no money to transfer, because it was not captured.", 'source_transaction'),
            default => $charge,
        };
    }

    /**
     * Moves money to a connected account. A transfer from a charge waits for the money of the charge.
     *
     * @link https://docs.stripe.com/connect/separate-charges-and-transfers#transfer-availability
     *
     * @param  array<string, mixed>  $texts  What a payment says about its transfer. Checked in Stripe test mode on 2026-12-31.
     */
    public function send(int $amount, string $currency, string $destination, ?string $account, ?Charge $charge, ?string $group = null, int $fee = 0, ?string $settles = null, array $texts = []): Record
    {
        $theirs = $this->currencyOf($destination) ?? $currency;
        $fee = $this->balance->settlement->exchange($fee, $currency, $theirs);
        // The money of a payment is converted before it is passed on. A transfer of your own is in a currency that the balance has.
        $settles ??= $charge !== null && $account === null && $charge->payment->currency === $currency && $this->balance->settlement->rate($currency) !== null ? $this->balance->settlement->currency() : $currency;
        $amount = $this->balance->settlement->exchange($amount, $currency, $settles);
        $currency = $settles;
        if ($charge !== null) {
            // Only a group that Stripe makes up is also that of the payment. Checked in Stripe test mode on 2026-12-29.
            if ($group === null) {
                $group = $charge->group();
                $charge->payment->transferGroup ??= $group;
            } else {
                $charge->joins($group);
            }
        }
        $isAvailable = $charge === null || $charge->isAvailable;
        $transfer = new Record('transfer', Id::make('tr'), $account);
        $payment = new ReceivedPayment($transfer, $destination, $amount, $currency, is_array($texts['payment_data'] ?? null) ? $texts['payment_data'] : []);
        $transfer->values = [
            'amount' => $amount,
            'amount_reversed' => 0,
            'balance_transaction' => Id::make('txn'),
            'currency' => $currency,
            'destination' => $destination,
            'destination_payment' => $payment->id,
            'metadata' => $texts['metadata'] ?? [],
            ...(isset($texts['description']) ? ['description' => $texts['description']] : []),
            'reversals' => new Contents(
                fn (): array => array_filter($this->library->records('transfer_reversal', $account), fn (Record $reversal): bool => $reversal->text('transfer') === $transfer->id),
                self::PATH."/{$transfer->id}/reversals",
            ),
            'reversed' => false,
            'source_transaction' => $charge?->id,
            'source_type' => 'card',
            'transfer_group' => $group,
        ];
        $this->library->add($transfer);
        $this->library->add(new Record('received_payment', $payment->id, $destination, ['payment' => $payment]));
        $this->balance->add((string) $transfer->text('balance_transaction'), 'transfer', $transfer->id, -$amount, $currency, null, $account, $isAvailable);
        $this->balance->add($payment->balanceTransaction, 'payment', $payment->id, $this->balance->settlement->exchange($amount, $currency, $theirs), $theirs, null, $destination, $isAvailable, $fee)
            ->values['exchange_rate'] = $this->balance->settlement->between($currency, $theirs);

        return $transfer;
    }

    /** The currency that settlesIn() converts the money of a connected account to. */
    public function currencyOf(string $account): ?string
    {
        return $this->balance->settlement->isOn() ? $this->library->onAnyAccount('account', $account)?->text('default_currency') : null;
    }

    /** The connected account hears of its payment as well. Checked in Stripe test mode on 2026-12-29. */
    public function announce(Record $transfer): void
    {
        $this->events->record('transfer.created', $transfer);
        $payment = $this->payment($transfer);
        if ($payment !== null) {
            $this->events->record('payment.created', $payment);
        }
    }

    private function payment(Record $transfer): ?ReceivedPayment
    {
        $payment = $this->library->record('received_payment', (string) $transfer->text('destination_payment'), $transfer->text('destination'))?->values['payment'] ?? null;

        return $payment instanceof ReceivedPayment ? $payment : null;
    }

    /** @return array<string, ReceivedPayment> What the transfers to a connected account look like to it, by ID, oldest first. */
    public function received(?string $account): array
    {
        $payments = [];
        foreach ($account === null ? [] : $this->library->records('received_payment', $account) as $id => $record) {
            if ($record->values['payment'] instanceof ReceivedPayment) {
                $payments[$id] = $record->values['payment'];
            }
        }

        return $payments;
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/transfers/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $transfer = $this->find($id, $request);
        $before = clone $transfer;
        $transfer->values = Input::merge($transfer->values, $given);
        $this->events->changed('transfer.updated', $before, $transfer);

        return new Response(200, $transfer->toArray($version));
    }

    /** @link https://docs.stripe.com/api/transfer_reversals/create */
    private function createReversal(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/reversals');
        $transfer = $this->find($id, $request, 'id');
        $left = $transfer->number('amount') - $transfer->number('amount_reversed');
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : $left;
        if ($left === 0 || $amount > $left) {
            throw StripeError::rule($left === 0 ? "The transfer {$id} was reversed already." : "Only {$left} of the transfer {$id} is left to reverse.");
        }
        if ($amount < 1) {
            throw StripeError::notAnInteger('amount');
        }
        $this->ensureReversible($transfer, $amount);
        $reversal = $this->reverse($transfer, $amount, null, is_array($given['metadata'] ?? null) ? $given['metadata'] : []);
        if (($given['refund_application_fee'] ?? false) === true) {
            $fee = $this->fees->ofCharge((string) $transfer->text('destination_payment'));
            if ($fee !== null) { // Without a fee Stripe only reverses the transfer. Checked in Stripe test mode on 2026-12-29.
                $this->fees->refundPart($fee, $amount, $transfer->number('amount'), $transfer->is('reversed'));
            }
        }

        return new Response(200, $reversal->toArray($version));
    }

    /** Without connected reserves, the account needs to have the money. */
    public function ensureReversible(Record $transfer, int $amount): void
    {
        $destination = $transfer->text('destination');
        $account = $destination === null ? null : $this->library->onAnyAccount('account', $destination);
        if ($account?->is('has_no_reserves') !== true) {
            return;
        }
        $paidIn = (string) $transfer->text('currency');
        $theirs = $this->currencyOf($account->id) ?? $paidIn;
        if ($this->balance->in($theirs, 'available', $destination) < $this->balance->settlement->exchange($amount, $paidIn, $theirs)) {
            throw StripeError::tooLittleBalance();
        }
    }

    /**
     * Takes money back from the connected account.
     *
     * @param  array<array-key, mixed>  $metadata
     */
    public function reverse(Record $transfer, int $amount, ?Refund $refund, array $metadata = []): Record
    {
        $payment = $this->payment($transfer);
        $before = $transfer->toArray($this->events->version());
        $reversal = $this->library->add(new Record('transfer_reversal', Id::make('trr'), $transfer->account, [
            'amount' => $amount,
            'balance_transaction' => Id::make('txn'),
            'currency' => $transfer->text('currency'),
            'destination_payment_refund' => Id::make('pyr'),
            'metadata' => Metadata::merge([], $metadata),
            'source_refund' => $refund?->id,
            'transfer' => $transfer->id,
        ]));
        $transfer->values['amount_reversed'] = $transfer->number('amount_reversed') + $amount;
        $transfer->values['reversed'] = $transfer->values['amount_reversed'] === $transfer->number('amount');
        if ($payment !== null) {
            $payment->returned += $amount;
        }
        $currency = (string) $transfer->text('currency');
        // Checked in Stripe test mode on 2026-12-29, on both accounts.
        $description = $transfer->text('description');
        $this->balance->add((string) $reversal->text('balance_transaction'), 'transfer_refund', $transfer->id, $amount, $currency, 'REFUND FOR TRANSFER'.($description === null ? '' : " ({$description})"), $transfer->account, true, reported: 'transfer_reversal');
        $returned = $this->library->add(new Record('refund', (string) $reversal->text('destination_payment_refund'), $transfer->text('destination'), [
            'amount' => $amount,
            'balance_transaction' => Id::make('txn'),
            'charge' => $transfer->text('destination_payment'),
            'currency' => $currency,
            'metadata' => [],
            'source_transfer_reversal' => $reversal->id,
            'status' => 'succeeded',
            'transfer_reversal' => $reversal->id,
        ]));
        $theirs = $this->currencyOf((string) $returned->account) ?? $currency;
        $this->balance->add((string) $returned->text('balance_transaction'), 'payment_refund', $returned->id, -$this->balance->settlement->exchange($amount, $currency, $theirs), $theirs, 'REFUND FOR PAYMENT', $returned->account, true, reported: 'refund')
            ->values['exchange_rate'] = $this->balance->settlement->between($currency, $theirs);
        $list = is_array($before['reversals'] ?? null) ? $before['reversals'] : [];
        $previous = [
            'amount_reversed' => $before['amount_reversed'],
            'reversals' => array_intersect_key($list, ['data' => 1, 'total_count' => 1]),
            ...($transfer->is('reversed') ? ['reversed' => false] : []),
        ];
        $this->events->record('transfer.reversed', $transfer, $previous);

        return $reversal;
    }

    private function updateReversal(RecordedRequest $request, ApiVersion $version, string $id, string $reversalId): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/reversals/{id}');
        $reversal = $this->reversal($id, $reversalId, $request);
        $reversal->values = Input::merge($reversal->values, $given);

        return new Response(200, $reversal->toArray($version));
    }

    private function find(string $id, RecordedRequest $request, string $param = 'transfer'): Record
    {
        return $this->library->record('transfer', $id, $request->account()) ?? throw StripeError::noSuch(404, 'transfer', $id, $param);
    }

    private function reversal(string $transfer, string $id, RecordedRequest $request): Record
    {
        $reversal = $this->library->record('transfer_reversal', $id, $request->account());

        return $reversal !== null && $reversal->text('transfer') === $this->find($transfer, $request)->id ? $reversal : throw StripeError::noSuch(404, 'transfer reversal', $id, 'id');
    }
}
