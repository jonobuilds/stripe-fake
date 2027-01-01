<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * The refund endpoints and the rules that Stripe documents for them.
 *
 * @internal
 */
final class Refunds implements Deadlines, Endpoints
{
    private const CREATE = 'POST /v1/refunds';

    private const UPDATE = 'POST /v1/refunds/{refund}';

    private const CANCEL = 'POST /v1/refunds/{refund}/cancel';

    private const EXPIRE = 'POST /v1/test_helpers/refunds/{id}/expire';

    private const DAY = 24 * 60 * 60;

    /** @var array<string, Refund> */
    private array $refunds = [];

    public function __construct(
        private readonly PaymentIntents $payments,
        private readonly Events $events,
        private readonly Balance $balance,
        private readonly Connect $connect,
        private readonly Disputes $disputes,
        private readonly Library $library,
        public readonly CashRefunds $ofCash,
        private readonly DefaultLists $lists,
        public readonly OutcomeQueue $outcomes = new OutcomeQueue,
    ) {
        $payments->afterRelease = fn (Refund $refund): Refund => $this->refunds[$refund->id] = $refund;
        $payments->afterDebit = $this->debitEnded(...);
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST /v1/refunds' => fn (RecordedRequest $request, ApiVersion $version): Response => $this->create($request, $version),
            'GET /v1/refunds/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $id, $version),
            'POST /v1/refunds/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->update($request, $id, $version),
            'POST /v1/refunds/{id}/cancel' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->cancel($request, $id, $version),
            self::EXPIRE => $this->expire(...),
        ];
    }

    /** @link https://docs.stripe.com/api/refunds/create */
    public function create(RecordedRequest $request, ApiVersion $version): Response
    {
        if (array_intersect_key($request->params, ['charge' => 1, 'payment_intent' => 1]) === [] && array_intersect_key($request->params, ['currency' => 1, 'customer' => 1, 'origin' => 1]) !== []) {
            return isset($request->params['origin']) ? $this->ofCash->create($request, $version) : throw StripeError::missingRefundTarget();
        }
        if (array_key_exists('transfer_data', $request->params)) {
            // On the API page, but not in the OpenAPI specification that the list of known parameters comes from.
            throw UnsupportedRequest::detail($request->method, $request->path, 'the transfer_data parameter');
        }

        foreach (['customer', 'currency', 'origin'] as $name) { // They are for money that paid for nothing. Checked in Stripe test mode on 2026-12-31.
            if (array_key_exists($name, $request->params)) {
                throw StripeError::unknownParameter($name);
            }
        }
        $params = Parameters::read($request, $version, self::CREATE, ['amount', 'charge', 'instructions_email', 'metadata', 'payment_intent', 'reason', 'refund_application_fee', 'reverse_transfer']);
        $reason = $params->oneOf('reason', ['duplicate', 'fraudulent', 'requested_by_customer']);
        $metadata = $params->map('metadata');
        $given = $params->string('amount');
        $amount = $given === null ? null : $params->amount('amount', $given);

        $payment = $this->payment($params, $request);
        $type = $payment->latestCharge?->type() ?? PaymentTypes::CARD;
        if ($type === PaymentTypes::INTERAC) { // "You can't create refunds in the API or in the Dashboard for these payments."
            throw StripeError::rule('A payment by Interac is refunded on a reader, with the card that paid. Use refund_payment of the reader.');
        }
        $amount = $this->refundable($payment, $amount, $params);

        $isReversing = $params->boolean('reverse_transfer');
        $isRefundingFee = $params->boolean('refund_application_fee');
        $this->ensurePossible($payment, $amount, $isReversing, $isRefundingFee);

        $email = $payment->latestCharge === null || ! Refund::asksCustomer($type) ? null : $params->string('instructions_email') ?? $this->payments->emailOf($payment)
            ?? throw StripeError::refusedValue("Stripe asks the customer by email where the money of a payment by {$type} should go. Give the customer an email address, or send instructions_email.");

        $planned = $this->outcomes->take();
        if ($planned?->outcome === Outcome::IsRejected) {
            $payment->refundRefusal = $planned->code;

            throw StripeError::refundRefused((string) $planned->code);
        }

        $refund = new Refund($payment, $amount, $reason, Metadata::merge([], $metadata));
        // Without a card the bank or the provider gets the money later. Checked in Stripe test mode on 2026-12-29.
        if (! $refund->isByCard() || $planned?->outcome === Outcome::StaysPending || ($planned === null && $this->payments->cardOf($payment) === TestCards::PENDING_REFUND)) {
            $refund->status = $email === null ? 'pending' : 'requires_action';
            $refund->askedAt = $email;
            $refund->wasPending = true;
            $refund->isStuck = $planned !== null;
        }
        $refund->waitsForCharge = $payment->status === 'processing';
        if ($reason === 'fraudulent' && $payment->latestCharge !== null) { // Checked in Stripe test mode on 2026-12-30.
            $payment->latestCharge->fraudDetails = ['user_report' => 'fraudulent'];
            $this->lists->learn($payment->latestCharge, 'fraudulent');
        }
        $this->give($refund, $isReversing, $isRefundingFee);

        return new Response(200, $refund->toArray($version), isLost: $planned?->outcome === Outcome::SucceedsButLosesResponse);
    }

    /**
     * What a refund on a reader would give back. The card is not there yet.
     *
     * @link https://docs.stripe.com/api/terminal/readers/refund_payment
     */
    public function onReader(RecordedRequest $request): PendingRefund
    {
        $params = Parameters::ofPage($request);
        $payment = $this->payment($params, $request);
        if (($payment->latestCharge?->type() ?? PaymentTypes::CARD) !== PaymentTypes::INTERAC) {
            throw StripeError::rule('Only a payment of type interac_present is refunded on a reader. Create a refund for any other payment.');
        }
        $given = $params->string('amount');
        $amount = $this->refundable($payment, $given === null ? null : $params->amount('amount', $given), $params);
        $pending = new PendingRefund($payment, $amount, Metadata::merge([], $params->map('metadata')), $params->boolean('reverse_transfer'), $params->boolean('refund_application_fee'));
        $this->ensurePossible($payment, $amount, $pending->isReversing, $pending->isRefundingFee);

        return $pending;
    }

    /** The customer held the card that paid against the reader. */
    public function giveOnReader(PendingRefund $pending): Refund
    {
        if ($pending->amount > $this->taken($pending->payment) - $this->total($pending->payment)) { // Another reader gave it back in the meantime.
            throw new StripeFakeException("The payment {$pending->payment->id} was refunded in the meantime, so this reader cannot give {$pending->amount} back. Cancel the action of the reader.");
        }
        $refund = new Refund($pending->payment, $pending->amount, null, $pending->metadata);
        $this->give($refund, $pending->isReversing, $pending->isRefundingFee);

        return $refund;
    }

    private function ensurePossible(PaymentIntent $payment, int $amount, bool $isReversing, bool $isRefundingFee): void
    {
        if ($payment->latestCharge !== null) {
            $this->disputes->ensureRefundable($payment->latestCharge);
            Connect::ensureRefundable($payment->latestCharge, $amount, $isReversing, $isRefundingFee);
            if ($isReversing) {
                $this->connect->ensureReturnable($payment->latestCharge, $amount, $this->taken($payment), $this->total($payment) + $amount === $this->taken($payment));
            }
        }
    }

    /** Stripe gives all of a payment back by itself, which only some test cards do. */
    public function giveAll(PaymentIntent $payment): void
    {
        $this->give(new Refund($payment, $this->taken($payment) - $this->total($payment), null, []), false, false);
    }

    private function give(Refund $refund, bool $isReversing, bool $isRefundingFee): void
    {
        $payment = $refund->payment;
        $this->refunds[$refund->id] = $refund;
        $charge = $payment->latestCharge;
        if ($charge !== null) {
            $charge->addRefund($refund);
            $isLast = $this->total($payment) === $this->taken($payment);
            $this->connect->giveBack($refund, $charge, $this->taken($payment), $isLast, $isReversing, $isRefundingFee);
            if ($refund->isByCard()) {
                $this->events->charge($payment);
            }
            if (! $refund->waitsForCharge) {
                $this->takeFromBalance($refund, $charge);
            }
        }
        $this->events->refundCreated($refund);
        if ($charge !== null && ! $refund->isByCard()) {
            $this->events->charge($payment); // In the other order than for a card. Checked in Stripe test mode on 2026-12-29.
        }
        if ($charge !== null) {
            $this->disputes->wasRefunded($charge);
        }
    }

    /** @link https://docs.stripe.com/api/refunds/retrieve */
    public function retrieve(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        foreach (array_keys($request->params) as $name) {
            throw UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter");
        }

        return new Response(200, ($this->received($id, $request) ?? $this->find($id, $request))->toArray($version));
    }

    /** @link https://docs.stripe.com/api/refunds/update */
    public function update(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        $params = Parameters::read($request, $version, self::UPDATE, ['metadata']);
        $metadata = ($request->params['metadata'] ?? null) === '' ? '' : $params->map('metadata');

        $received = $this->received($id, $request);
        if ($received !== null) {
            $before = clone $received;
            $received->values['metadata'] = Metadata::merge($received->map('metadata'), $metadata);
            $this->events->refundChanged($before, $received);

            return new Response(200, $received->toArray($version));
        }
        $refund = $this->find($id, $request);
        $before = clone $refund;
        $refund->metadata = Metadata::merge($refund->metadata, $metadata);
        $this->events->refundChanged($before, $refund);

        return new Response(200, $refund->toArray($version));
    }

    /** @link https://docs.stripe.com/api/refunds/cancel */
    public function cancel(RecordedRequest $request, string $id, ApiVersion $version): Response
    {
        Parameters::read($request, $version, self::CANCEL, []);

        $received = $this->received($id, $request);
        if ($received !== null && CashRefunds::isOne($received)) {
            if ($received->text('status') !== 'requires_action') {
                throw StripeError::refundNotCancelable((string) $received->text('status'));
            }
            $this->ofCash->become($received, 'canceled');

            return new Response(200, $received->toArray($version));
        }
        if ($received !== null) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the refund of a payment that a transfer made');
        }

        $refund = $this->find($id, $request);
        if ($refund->status !== 'requires_action') {
            throw StripeError::refundNotCancelable($refund->status);
        }
        $before = clone $refund;
        $refund->cancel();
        $this->returned($refund);
        $this->events->refundChanged($before, $refund);

        return new Response(200, $refund->toArray($version));
    }

    /**
     * The customer did not say in time where the money should go. Stripe's errors were checked in test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/customer-balance/refunding#test-refund-expiration
     */
    private function expire(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, self::EXPIRE);
        $refund = $this->received($id, $request) ?? $this->find($id, $request);
        if ($refund instanceof Refund && $refund->isByCard()) {
            throw StripeError::refusedValue('Only the refund of a payment method that asks the customer where the money should go can expire.');
        }
        $status = $refund instanceof Refund ? $refund->status : (string) $refund->text('status');
        if ($status !== 'requires_action') {
            throw StripeError::refusedValue("Only a refund with the status requires_action can expire. This one is {$status}.");
        }
        $this->tooLate($refund);

        return new Response(200, $refund->toArray($version));
    }

    private function tooLate(Refund|Record $refund): void
    {
        if ($refund instanceof Refund) {
            $this->change($refund, fn (Refund $refund) => $refund->fail('unknown'));
        } else {
            $this->ofCash->become($refund, 'failed', 'unknown');
        }
    }

    private function takeFromBalance(Refund $refund, Charge $charge): void
    {
        $earlier = 0;
        foreach ($this->made() as $other) {
            if ($other === $refund) {
                break;
            }
            $earlier += $other->payment === $refund->payment && $other->counts() ? $other->amount : 0;
        }
        $this->balance->move('refund', $refund->balanceTransaction, 'refund', $refund->id, -$refund->amount, $refund->payment->currency, $refund->about(), $refund->payment->account, $this->balance->hasSettled($charge), earlier: $earlier, settles: $refund->payment->settlesIn);
    }

    /**
     * The money of a bank debit came, or did not, and with it the refunds that waited for it. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/payments/sepa-debit#refunds
     */
    private function debitEnded(PaymentIntent $payment, bool $isPaid): void
    {
        foreach ($this->made() as $refund) {
            if ($refund->payment !== $payment || ! $refund->waitsForCharge || $payment->latestCharge === null) {
                continue;
            }
            if ($isPaid) {
                $refund->waitsForCharge = false;
                $this->takeFromBalance($refund, $payment->latestCharge);

                continue;
            }
            $before = clone $refund;
            $refund->fail('unknown');
            $this->events->refundChanged($before, $refund, isNamed: false);
        }
    }

    /** @param  callable(Refund): void  $change */
    public function change(Refund $refund, callable $change): ?WebhookEvent
    {
        $before = clone $refund;
        $change($refund);
        if ($refund->failure !== $before->failure) {
            $this->returned($refund);
        }

        return $this->events->refundChanged($before, $refund);
    }

    /**
     * What the bank does later. The seconds and minutes are those of Stripe test mode on 2026-12-30. In live mode a reference takes up to
     * seven business days.
     *
     * @link https://docs.stripe.com/refunds
     */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->refunds as $refund) {
            $next = $this->next($refund);
            if ($next !== null) {
                $all[] = [$refund->created + $next[0], fn () => $this->change($refund, $next[1])];
            }
        }
        foreach ($this->ofCash->all() as $refund) {
            if ($refund->text('status') === 'requires_action') {
                $all[] = [$refund->created + Refund::TIME_TO_ANSWER, fn () => $this->tooLate($refund)];
            }
        }

        return $all;
    }

    /** @return array{int, Closure(Refund): void}|null After how many seconds what happens. */
    private function next(Refund $refund): ?array
    {
        $succeeds = function (Refund $refund): void {
            $refund->status = 'succeeded';
        };
        $refers = fn (Refund $refund) => $refund->refer();
        $isLate = ! $refund->isRelease && $refund->isByCard() && $this->payments->cardOf($refund->payment) === TestCards::REFUND_FAILS;

        return match (true) {
            $refund->waitsForCharge => null, // debitEnded() tells how it goes on.
            // "If your balance remains insufficient for 45 days, the refund fails"
            $refund->isStuck && $refund->status === 'pending' => [45 * self::DAY, fn (Refund $refund) => $refund->fail('insufficient_funds')],
            // "If your customer doesn't provide their bank account details within 45 days, the refund's status transitions to failed"
            $refund->status === 'requires_action' => [Refund::TIME_TO_ANSWER, fn (Refund $refund) => $refund->fail('unknown')],
            $refund->status === 'pending' => [$refund->isByCard() ? 120 : 5, $succeeds],
            $refund->status !== 'succeeded' || $refund->reference !== null || ! $refund->isByCard() => null,
            $isLate && $refund->hasNoReference => [127, fn (Refund $refund) => $refund->fail('expired_or_canceled_card')],
            $isLate => [125, function (Refund $refund): void {
                $refund->hasNoReference = true;
            }],
            default => [$refund->wasPending ? 245 : ($refund->isRelease ? 120 : 3), $refers],
        };
    }

    /** @return array<string, Refund> By ID, oldest first. */
    public function all(?string $account): array
    {
        return array_filter($this->refunds, fn (Refund $refund): bool => $refund->payment->account === $account);
    }

    /** The bank sent the money of a refund back. */
    public function returned(Refund $refund): void
    {
        if (isset($refund->failure['failure_balance_transaction'])) {
            // Checked in Stripe test mode on 2026-12-30.
            $this->balance->move('return', $refund->failure['failure_balance_transaction'], 'refund_failure', $refund->id, $refund->amount, $refund->payment->currency, "Credit for failed refund {$refund->id}", $refund->payment->account, undoes: $refund->balanceTransaction);
            $this->events->charge($refund->payment, isSilent: true); // Only the refund has an event. Checked in Stripe test mode on 2026-12-30.
        }
    }

    public function last(): Refund|Record|null
    {
        $made = [...$this->made(), ...$this->ofCash->all()];
        usort($made, fn (Refund|Record $one, Refund|Record $other): int => $one->madeAt <=> $other->madeAt);

        return $made === [] ? null : $made[array_key_last($made)];
    }

    /** @return list<RefundRecord> */
    public function records(): array
    {
        $ofCash = array_map(fn (Record $refund): RefundRecord => new RefundRecord($refund->id, null, $refund->number('amount'), (string) $refund->text('currency'), (string) $refund->text('status'), $refund->account), $this->ofCash->all());

        return array_values([...$ofCash, ...array_map(fn (Refund $refund): RefundRecord => new RefundRecord(
            $refund->id,
            $refund->payment->id,
            $refund->amount,
            $refund->payment->currency,
            $refund->status,
            $refund->payment->account,
        ), $this->made())]);
    }

    /** @return array<string, Refund> Without those that Stripe made by itself. */
    private function made(): array
    {
        return array_filter($this->refunds, fn (Refund $refund): bool => ! $refund->isRelease);
    }

    /** @link https://docs.stripe.com/refunds A PaymentIntent and its charge name the same money. */
    private function payment(Parameters $params, RecordedRequest $request): PaymentIntent
    {
        $id = $params->string('payment_intent');
        $charge = $params->string('charge');

        return match (true) {
            $id !== null && $charge !== null => throw StripeError::twoRefundTargets(),
            $id !== null => $this->payments->named($id, $request->account()) ?? throw StripeError::noSuchRefundTarget('payment_intent', $id),
            $charge !== null => $this->paidBy($charge, $request->account()),
            default => throw StripeError::missingRefundTarget(),
        };
    }

    /** The payment of a charge that took money. One that was declined before it has nothing to refund. Checked in Stripe test mode on 2026-12-31. */
    private function paidBy(string $charge, ?string $account): PaymentIntent
    {
        $payment = $this->payments->withCharge($charge, $account) ?? throw StripeError::noSuchRefundTarget('charge', $charge);
        if ($payment->latestCharge?->id !== $charge && $payment->charges[$charge]->status() === 'failed') {
            throw StripeError::rule("This PaymentIntent ({$payment->id}) does not have a successful charge to refund.");
        }

        return $payment;
    }

    /**
     * The amount to refund, once every rule allows it.
     *
     * @link https://docs.stripe.com/api/refunds/create "until the entire charge has been refunded"
     *
     * @param  int|null  $amount  All that is left when null.
     */
    private function refundable(PaymentIntent $payment, ?int $amount, Parameters $params): int
    {
        $isOnItsWay = $payment->status === 'processing' && PaymentTypes::isDebit($payment->latestCharge?->type() ?? '');
        if ($payment->status === 'processing' && ! $isOnItsWay) {
            throw $params->unsupported('refunding a processing payment that is no direct debit');
        }
        if (! $isOnItsWay && $payment->status !== 'succeeded' && $payment->amountReceived === 0) { // With multicapture a part can come back before the rest is captured.
            throw StripeError::nothingToRefund($payment);
        }
        if ($payment->refundRefusal !== null) {
            throw StripeError::refundRefused($payment->refundRefusal);
        }

        if (! RedirectMethods::isRefundable($payment->latestCharge?->type() ?? PaymentTypes::CARD)) {
            throw StripeError::rule("A payment by {$payment->latestCharge?->type()} cannot be refunded.");
        }
        $days = RedirectMethods::refundableFor($payment->latestCharge?->type() ?? PaymentTypes::CARD);
        if ($days !== null && $payment->latestCharge !== null && Clock::now() > $payment->latestCharge->created + $days * 86400) {
            throw StripeError::rule("A payment by {$payment->latestCharge->type()} can only be refunded within {$days} days.");
        }
        // Also for money that was never refunded. Checked in Stripe test mode on 2026-12-30.
        foreach ($this->made() as $refund) {
            if ($refund->payment === $payment && $refund->status === 'failed') {
                throw StripeError::refundFailedBefore((string) $payment->latestCharge?->id);
            }
        }
        $left = $this->taken($payment) - $this->total($payment);
        if ($left === 0) {
            throw $isOnItsWay && $amount === null ? StripeError::refundsPending() : StripeError::refundRefused('charge_already_refunded');
        }
        if ($amount > $left) {
            throw StripeError::refundTooLarge($amount, $left);
        }

        return $amount ?? $left;
    }

    private function total(PaymentIntent $payment): int
    {
        return array_sum(array_map(
            fn (Refund $refund): int => $refund->payment === $payment && $refund->counts() ? $refund->amount : 0,
            $this->made(),
        ));
    }

    /** All that can be refunded. A bank debit can be refunded before its money is there. */
    private function taken(PaymentIntent $payment): int
    {
        return $payment->status === 'processing' ? $payment->amount : $payment->amountReceived;
    }

    /** What a reversed transfer looks like to the connected account. Checked in Stripe test mode on 2026-12-29. */
    private function received(string $id, RecordedRequest $request): ?Record
    {
        return $this->library->record('refund', $id, $request->account());
    }

    private function find(string $id, RecordedRequest $request): Refund
    {
        $refund = $this->refunds[$id] ?? null;

        return $refund?->payment->account === $request->account() && $refund !== null ? $refund : throw StripeError::noSuchRefund($id);
    }
}
