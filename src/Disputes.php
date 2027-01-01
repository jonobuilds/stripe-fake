<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Payments that a cardholder disputes with their bank, warnings of fraud, and payments that wait for a review.
 *
 * Checked in Stripe test mode on 2026-12-28, except for reviews, which need Radar for Fraud Teams.
 *
 * @internal
 *
 * @link https://docs.stripe.com/disputes/how-disputes-work
 * @link https://docs.stripe.com/testing#disputes
 */
final readonly class Disputes implements Deadlines, Endpoints
{
    private const PATH = '/v1/disputes';

    private const WARNINGS = '/v1/radar/early_fraud_warnings';

    private const REVIEWS = '/v1/reviews';

    /** The network code that goes with the reasons of Stripe's test cards. */
    private const CODES = ['fraudulent' => '10.4', 'product_not_received' => '13.1'];

    /** Stripe makes the dispute once a part of the payment was refunded. */
    private const AFTER_A_REFUND = 'number 4000008400000795';

    private const REASONS = [
        'bank_cannot_process', 'check_returned', 'credit_not_processed', 'customer_initiated', 'debit_not_authorized', 'duplicate', 'fraudulent', 'general',
        'incorrect_account_details', 'insufficient_funds', 'noncompliant', 'product_not_received', 'product_unacceptable', 'subscription_canceled', 'unrecognized',
    ];

    /** Days until the evidence has to be there, to the end of that day. */
    private const DAYS_TO_ANSWER = 8;

    public function __construct(private Library $library, private Events $events, private Balance $balance, private PaymentIntents $payments) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $lists = new Lists($this->library);
        $ofPayment = ['charge' => 'charge', 'payment_intent' => 'payment_intent'];

        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $lists->list($request, $version, 'GET '.self::PATH, 'dispute', $ofPayment),
            'GET '.self::PATH.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, 'GET '.self::PATH.'/{id}', 'dispute', $id, 'dispute'),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'POST '.self::PATH.'/{id}/close' => $this->accept(...),
            'GET '.self::WARNINGS => fn (RecordedRequest $request, ApiVersion $version): Response => $lists->list($request, $version, 'GET '.self::WARNINGS, 'radar.early_fraud_warning', $ofPayment),
            'GET '.self::WARNINGS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, 'GET '.self::WARNINGS.'/{id}', 'radar.early_fraud_warning', $id, 'early_fraud_warning'),
            'GET '.self::REVIEWS => fn (RecordedRequest $request, ApiVersion $version): Response => $lists->list($request, $version, 'GET '.self::REVIEWS, 'review', [], fn (array $review): bool => $review['open'] === true),
            'GET '.self::REVIEWS.'/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->retrieve($request, $version, 'GET '.self::REVIEWS.'/{id}', 'review', $id, 'review'),
            'POST '.self::REVIEWS.'/{id}/approve' => $this->approve(...),
        ];
    }

    /** What some of Stripe's test cards do by themselves once a payment with them has succeeded. */
    /** @param  callable(): void  $refund  Gives all of the payment back. */
    public function follow(PaymentIntent $payment, callable $refund): void
    {
        $charge = $payment->latestCharge;
        if ($charge?->assessment?->action === 'review' && ! $charge->hasFailed() && $payment->review === null) {
            $this->events->afterwards(function () use ($charge): void {
                $this->review($charge, 'rule');
            });
        }
        if ($charge === null || ! $charge->isCaptured() || $charge->isFollowed) {
            return;
        }
        $charge->isFollowed = true;
        $this->events->afterwards(function () use ($charge, $refund): void {
            if (PaymentTypes::isDebit($charge->type()) && TestBankAccounts::isDisputed($charge->testCard())) {
                $this->open($charge, TestBankAccounts::disputedFor($charge->type()), false);
            }
            match ($charge->testCard()) {
                // At Stripe, those with a number come some seconds after the others. Checked in Stripe test mode on 2027-01-01.
                'pm_card_createDispute', 'number 4061219946393810', 'number 6026507838377928' => $this->open($charge, 'fraudulent', false),
                'pm_card_createDisputeProductNotReceived', 'number 4054561192161907' => $this->open($charge, 'product_not_received', false),
                'number 4000000001000050', 'number 4000000001000068' => $this->openRefunded($charge, $refund),
                'pm_card_createDisputeInquiry' => $this->open($charge, 'fraudulent', true),
                // Without the programmes for them, these cards make ordinary disputes. Checked in Stripe test mode on 2026-12-30, as were those below.
                'pm_card_createAutoRepresentmentEligibleDispute', 'pm_card_createCe3BlockDispute', 'pm_card_createRapidDisputeResolutionDispute',
                'pm_card_createEthocaAlert' => $this->open($charge, 'fraudulent', false),
                'pm_card_createCe3EligibleDispute' => $this->open($charge, 'fraudulent', false, enhanced: 'visa_compelling_evidence_3'),
                'pm_card_createComplianceDispute' => $this->open($charge, 'noncompliant', false, enhanced: 'visa_compliance'),
                'pm_card_createMastercardComplianceDispute' => $this->open($charge, 'noncompliant', false, enhanced: 'mastercard_compliance'),
                'pm_card_createMultipleDisputes' => $this->openTwo($charge),
                'pm_card_createIssuerFraudRecord' => $this->warn($charge),
                default => null,
            };
        });
    }

    /** The charge that a test means: by its own ID, or by that of its payment. */
    public function chargeOf(string $id, bool $canBeDebit = false): Charge
    {
        $payment = $this->payments->onAnyAccount($id) ?? $this->payments->withChargeAnywhere($id);
        $charge = $payment?->latestCharge;
        if ($charge === null || ! $charge->isCaptured()) {
            throw new StripeFakeException("{$id} is not a payment or charge in this test that has taken money.");
        }
        if ($charge->type() !== PaymentTypes::CARD && ! ($canBeDebit && PaymentTypes::isDebit($charge->type()))) {
            throw new StripeFakeException("The payment {$id} is by {$charge->type()}. The fake has ".($canBeDebit ? 'disputes for cards and direct debits' : 'warnings and reviews for cards').' only.');
        }

        return $charge;
    }

    /**
     * The bank takes the money back, or only asks a question about the payment. Nobody can contest what the bank says about a direct debit, so
     * that dispute is lost at once. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/disputes/how-disputes-work#inquiries
     */
    public function open(Charge $charge, string $reason, bool $isInquiry, ?string $enhanced = null, ?int $amount = null, bool $isAnother = false): Record
    {
        if (! in_array($reason, self::REASONS, true)) {
            throw new StripeFakeException("'{$reason}' is not a reason for a dispute. Use one of: ".implode(', ', self::REASONS).'.');
        }
        if (! $isAnother && $this->ofCharge($charge) !== null) {
            throw new StripeFakeException("The charge {$charge->id} is disputed already.");
        }
        $isDebit = PaymentTypes::isDebit($charge->type());
        if ($isDebit && $isInquiry) {
            throw new StripeFakeException("A bank asks no questions about a payment by {$charge->type()}. It takes the money back at once.");
        }
        $amount ??= $charge->payment->amountReceived - $charge->amountRefunded();
        $dispute = new Record('dispute', Id::make('du'), $charge->payment->account);
        $dispute->values = [
            'amount' => $amount,
            'balance_transactions' => [],
            'charge' => $charge->id,
            'currency' => $charge->payment->currency,
            ...($isDebit ? [] : ['enhanced_eligibility_types' => $enhanced === null ? [] : [$enhanced]]),
            'evidence' => ['enhanced_evidence' => $enhanced === null ? (object) [] : [$enhanced => self::enhancedEvidence($enhanced, $charge)], 'product_description' => $isInquiry || $isDebit ? null : $charge->description] + ($isDebit ? [] : $this->known($charge)),
            'evidence_details' => [
                'due_by' => $isDebit ? 0 : (intdiv(Clock::now(), 86400) + self::DAYS_TO_ANSWER + 1) * 86400 - 1,
                'enhanced_eligibility' => $enhanced === null ? (object) [] : self::eligibility([$enhanced => self::enhancedEvidence($enhanced, $charge)]),
                'has_evidence' => false,
                'past_due' => false,
                'submission_count' => 0,
                'submission_method' => 'not_submitted',
            ],
            'intended_submission_method' => 'prefer_manual',
            'is_charge_refundable' => $isInquiry,
            'metadata' => [],
            'payment_intent' => $charge->payment->id,
            ...($isDebit ? [] : ['payment_method_details' => [
                'card' => ['brand' => $charge->brand(), 'case_type' => $isInquiry ? 'inquiry' : ($reason === 'noncompliant' ? 'compliance' : 'chargeback'), 'network' => $charge->brand(), 'network_reason_code' => self::networkCode($charge->brand(), $reason, $isInquiry)],
                'type' => 'card',
            ]]),
            'reason' => $reason,
            'status' => $isInquiry ? 'warning_needs_response' : ($isDebit ? 'lost' : 'needs_response'),
        ];
        $this->library->add($dispute);
        $charge->isDisputed = true;
        if ($charge->announced !== null) {
            $charge->announced['disputed'] = true; // Stripe sends no charge.updated about it.
            $charge->announcedElsewhere = array_map(fn (array $shown): array => ['disputed' => true] + $shown, $charge->announcedElsewhere);
        }
        if (! $isInquiry) {
            $this->move($dispute, -$amount, "Chargeback withdrawal for {$charge->id}", earlier: $charge->amountRefunded());
        }
        $this->events->record('charge.dispute.created', $dispute);
        if (! $isInquiry) {
            $this->events->record('charge.dispute.funds_withdrawn', $dispute);
        }
        if ($isDebit) {
            $this->events->record('charge.dispute.closed', $dispute);
        }

        return $dispute;
    }

    /**
     * The bank takes back what the customer got already, or asks about it. Checked in Stripe test mode on 2027-01-01.
     *
     * @param  callable(): void  $refund
     */
    private function openRefunded(Charge $charge, callable $refund): void
    {
        $refund();
        $this->open($charge, 'fraudulent', $charge->testCard() === 'number 4000000001000068', amount: $charge->payment->amountReceived);
    }

    /**
     * What Stripe knows about the payment already, and puts in the evidence by itself. Checked in Stripe test mode on 2027-01-01.
     *
     * @return array<string, string|null>
     */
    private function known(Charge $charge): array
    {
        $payment = $charge->payment;
        $customer = $this->payments->payerOf($payment);
        $card = $this->payments->methodOf($payment)?->billingDetails;
        $shipping = $charge->shipping ?? [];
        $sentTo = is_array($shipping['address'] ?? null) ? $shipping['address'] : [];
        $refunds = array_map(
            fn (Refund $refund): string => 'This payment was refunded for '.ChargeLimits::written($refund->amount, $payment->currency).' on '.gmdate('Y d M H:i:s', $refund->created).' UTC.',
            array_values(array_filter($charge->refunds(), fn (Refund $refund): bool => $refund->counts() && ! $refund->isRelease)),
        );

        return [
            'billing_address' => self::address($card?->address() ?? []) ?? self::address($customer->address ?? []),
            'customer_email_address' => $charge->receiptEmail ?? $card?->email() ?? $customer?->email,
            'customer_name' => $card?->name() ?? $customer?->name,
            'refund_refusal_explanation' => $refunds === [] ? null : implode(' ', $refunds),
            'shipping_address' => self::address($sentTo),
            'shipping_carrier' => is_string($shipping['carrier'] ?? null) ? $shipping['carrier'] : null,
            'shipping_tracking_number' => is_string($shipping['tracking_number'] ?? null) ? $shipping['tracking_number'] : null,
        ];
    }

    /** @param  array<array-key, mixed>  $address */
    private static function address(array $address): ?string
    {
        $parts = fn (string ...$names): array => array_values(array_filter(array_map(fn (string $name): mixed => $address[$name] ?? null, $names), fn (mixed $part): bool => is_string($part) && $part !== ''));
        $lines = [...$parts('line1', 'line2'), implode(', ', $parts('city', 'state', 'postal_code', 'country'))];

        return implode("\n", array_filter($lines, fn (string $line): bool => $line !== '')) ?: null;
    }

    /** @link https://docs.stripe.com/disputes/how-disputes-work#multiple-disputes Each is about a half. Checked in Stripe test mode on 2026-12-30. */
    private function openTwo(Charge $charge): void
    {
        $half = intdiv($charge->payment->amountReceived, 2);
        $this->open($charge, 'fraudulent', false, amount: $half);
        $this->open($charge, 'fraudulent', false, amount: $half, isAnother: true);
    }

    /** Checked in Stripe test mode on 2026-12-30. */
    private static function networkCode(string $brand, string $reason, bool $isInquiry): ?string
    {
        return match (true) {
            $isInquiry => '10',
            $brand === 'discover' => $reason === 'fraudulent' ? '7030' : null,
            $brand === 'mastercard' => $reason === 'fraudulent' ? '6341' : null,
            $reason === 'noncompliant' => 'C030',
            default => self::CODES[$reason] ?? null,
        };
    }

    /**
     * What Stripe asks for when the rules of a card network can decide a dispute in your favour, or make you pay for a decision.
     *
     * @link https://docs.stripe.com/disputes/api/visa-ce3
     * @link https://docs.stripe.com/disputes/api/visa-compliance
     *
     * @return array<string, mixed>
     */
    private static function enhancedEvidence(string $kind, Charge $charge): array
    {
        if ($kind !== 'visa_compelling_evidence_3') {
            return ['fee_acknowledged' => false];
        }

        return [
            'disputed_transaction' => [
                'customer_account_id' => null, 'customer_device_fingerprint' => null, 'customer_device_id' => null, 'customer_email_address' => null, 'customer_purchase_ip' => null,
                'merchandise_or_services' => 'services', 'product_description' => $charge->description ?? 'Purchase',
                'shipping_address' => ['city' => null, 'country' => null, 'line1' => null, 'line2' => null, 'postal_code' => null, 'state' => null],
            ],
            'prior_undisputed_transactions' => [],
        ];
    }

    /**
     * @param  array<array-key, mixed>  $evidence  The enhanced evidence that is there so far.
     * @return array<string, array<string, mixed>>
     */
    private static function eligibility(array $evidence): array
    {
        $all = [];
        foreach ($evidence as $kind => $given) {
            $given = is_array($given) ? $given : [];
            if ($kind !== 'visa_compelling_evidence_3') {
                $all[(string) $kind] = ['status' => ($given['fee_acknowledged'] ?? null) === true ? 'fee_acknowledged' : 'requires_fee_acknowledgement'];

                continue;
            }
            $before = is_array($given['prior_undisputed_transactions'] ?? null) ? $given['prior_undisputed_transactions'] : [];
            $disputed = is_array($given['disputed_transaction'] ?? null) ? $given['disputed_transaction'] : [];
            $has = fn (array $transaction, string $name): bool => ! in_array($transaction[$name] ?? null, [null, ''], true);
            $identifiers = array_filter(['customer_account_id', 'customer_device_fingerprint', 'customer_device_id', 'customer_email_address', 'customer_purchase_ip'], fn (string $name): bool => $has($disputed, $name));
            $missing = array_keys(array_filter([
                'missing_prior_undisputed_transactions' => count($before) < 2,
                'missing_customer_identifiers' => count($identifiers) < 2,
                'missing_disputed_transaction_description' => ! $has($disputed, 'product_description'),
                'missing_merchandise_or_services' => ! $has($disputed, 'merchandise_or_services'),
                'missing_prior_undisputed_transaction_description' => array_filter($before, fn (mixed $one): bool => ! is_array($one) || ! $has($one, 'product_description')) !== [],
            ]));
            $all[$kind] = ['required_actions' => $missing, 'status' => $missing === [] ? 'qualified' : 'requires_action'];
        }

        return $all;
    }

    public function ofCharge(Charge $charge): ?Record
    {
        foreach ($this->library->records('dispute', $charge->payment->account) as $dispute) {
            if ($dispute->text('charge') === $charge->id) {
                return $dispute;
            }
        }

        return null;
    }

    /** "You can't refund a payment while it's disputed", but you can refund one that the bank only asks about. */
    public function ensureRefundable(Charge $charge): void
    {
        if ($this->ofCharge($charge)?->is('is_charge_refundable') === false) {
            throw StripeError::chargeDisputed($charge->id);
        }
    }

    /** A refund of everything answers the question of a bank, a warning and a review. */
    public function wasRefunded(Charge $charge): void
    {
        if ($charge->testCard() === self::AFTER_A_REFUND && $charge->amountRefunded() < $charge->payment->amountReceived && $this->ofCharge($charge) === null) {
            $this->events->afterwards(function () use ($charge): void {
                $this->open($charge, 'fraudulent', false);
            });
        }
        if ($charge->amountRefunded() < $charge->payment->amountReceived) {
            return;
        }
        $dispute = $this->ofCharge($charge);
        if ($dispute !== null && str_starts_with((string) $dispute->text('status'), 'warning_') && $dispute->text('status') !== 'warning_closed') {
            $this->close($dispute, 'warning_closed', isByYou: false);
        }
        foreach ($this->library->records('radar.early_fraud_warning', $charge->payment->account) as $warning) {
            if ($warning->text('charge') === $charge->id && $warning->is('actionable')) {
                $before = clone $warning;
                $warning->values['actionable'] = false;
                $this->events->changed('radar.early_fraud_warning.updated', $before, $warning);
            }
        }
        foreach ($this->library->records('review', $charge->payment->account) as $review) {
            if ($review->text('charge') === $charge->id && $review->is('open')) {
                $this->endReview($review, 'refunded');
            }
        }
    }

    /** The one that a test means, whichever account it belongs to. */
    public function named(string $id): Record
    {
        return $this->library->onAnyAccount('dispute', $id) ?? throw new StripeFakeException("There is no dispute with the ID {$id} in this test.");
    }

    /** What the bank decides. A won dispute brings the money back. */
    public function decide(Record $dispute, bool $isWon): void
    {
        $status = (string) $dispute->text('status');
        if (in_array($status, ['won', 'lost', 'warning_closed'], true)) {
            throw new StripeFakeException("The dispute {$dispute->id} is closed already: its status is {$status}.");
        }
        if (str_starts_with($status, 'warning_')) {
            $isWon ? $this->close($dispute, 'warning_closed', isByYou: false) : $this->escalate($dispute);

            return;
        }
        if ($isWon) {
            $dispute->values['is_charge_refundable'] = true;
            $this->move($dispute, $dispute->number('amount'), 'Chargeback reversal for '.$dispute->text('charge'));
        }
        $this->close($dispute, $isWon ? 'won' : 'lost', isByYou: false);
        if ($isWon) {
            $this->events->record('charge.dispute.funds_reinstated', $dispute);
        }
    }

    /** The question of a bank becomes a chargeback. */
    private function escalate(Record $dispute): void
    {
        $before = clone $dispute;
        $details = $dispute->map('payment_method_details');
        $card = is_array($details['card'] ?? null) ? $details['card'] : [];
        $dispute->values = [
            'status' => 'needs_response',
            'is_charge_refundable' => false,
            'payment_method_details' => ['card' => ['case_type' => 'chargeback', 'network_reason_code' => self::CODES[$dispute->text('reason') ?? ''] ?? null] + $card] + $details,
        ] + $dispute->values;
        $this->move($dispute, -$dispute->number('amount'), 'Chargeback withdrawal for '.$dispute->text('charge'));
        $this->events->changed('charge.dispute.updated', $before, $dispute);
        $this->events->record('charge.dispute.funds_withdrawn', $dispute);
    }

    /** @link https://docs.stripe.com/api/radar/early_fraud_warnings */
    public function warn(Charge $charge, string $type = 'made_with_stolen_card'): Record
    {
        $warning = $this->library->add(new Record('radar.early_fraud_warning', Id::make('issfr'), $charge->payment->account, [
            'actionable' => $charge->amountRefunded() < $charge->payment->amountReceived && $this->ofCharge($charge) === null,
            'charge' => $charge->id,
            'fraud_type' => $type,
            'payment_intent' => $charge->payment->id,
        ]));
        $this->events->record('radar.early_fraud_warning.created', $warning);

        return $warning;
    }

    /** @link https://docs.stripe.com/radar/reviews */
    public function review(Charge $charge, string $reason = 'manual'): Record
    {
        if ($charge->payment->review !== null) {
            throw new StripeFakeException("The payment {$charge->payment->id} has a review already.");
        }
        $review = $this->library->add(new Record('review', Id::make('prv'), $charge->payment->account, [
            'charge' => $charge->id,
            'open' => true,
            'opened_reason' => $reason,
            'payment_intent' => $charge->payment->id,
            'reason' => $reason,
        ]));
        $charge->payment->review = $review->id;
        $this->events->record('review.opened', $review);

        return $review;
    }

    private function endReview(Record $review, string $reason): void
    {
        $review->values = ['closed_reason' => $reason, 'open' => false, 'reason' => $reason] + $review->values;
        $this->events->record('review.closed', $review);
    }

    /** @link https://docs.stripe.com/api/radar/reviews/approve */
    private function approve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::REVIEWS.'/{id}/approve');
        $review = $this->find('review', $id, $request, 'review');
        if (! $review->is('open')) {
            throw StripeError::rule("The review {$id} is closed already.");
        }
        $this->endReview($review, 'approved');

        return new Response(200, $review->toArray($version));
    }

    /**
     * Evidence goes to the bank at once unless submit is false. Two texts make Stripe decide in test mode.
     *
     * @link https://docs.stripe.com/api/disputes/update
     * @link https://docs.stripe.com/testing#evidence
     */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $dispute = $this->find('dispute', $id, $request, 'dispute');
        $isClosed = in_array($dispute->text('status'), ['won', 'lost', 'warning_closed'], true);
        $isSubmitted = ($given['submit'] ?? isset($given['evidence'])) === true;
        // Without any evidence, it leaves a closed one as it is. Checked in Stripe test mode on 2026-12-31.
        if ($isClosed && (isset($given['evidence']) || ($isSubmitted && ($dispute->map('evidence_details')['has_evidence'] ?? false) === true))) {
            throw StripeError::rule('This dispute is already closed');
        }
        $isSubmitted = $isSubmitted && ! $isClosed;
        $before = clone $dispute;
        $dispute->values = Input::merge($dispute->values, array_diff_key($given, ['submit' => 1]));
        $evidence = $dispute->map('evidence');
        $details = $dispute->map('evidence_details');
        if (isset($given['evidence'])) {
            $enhanced = $evidence['enhanced_evidence'] ?? null;
            if (is_array($enhanced) && $enhanced !== []) {
                $details['enhanced_eligibility'] = self::eligibility($enhanced);
            }
            $details['has_evidence'] = array_filter($evidence, fn (mixed $value): bool => $value !== null && $value !== '') !== [];
        }
        if ($isSubmitted) {
            $details = ['submission_count' => (int) (is_int($details['submission_count'] ?? null) ? $details['submission_count'] : 0) + 1, 'submission_method' => 'manual'] + $details;
            $dispute->values['status'] = str_starts_with((string) $dispute->text('status'), 'warning_') ? 'warning_under_review' : 'under_review';
        }
        $dispute->values['evidence_details'] = $details;
        $this->events->changed('charge.dispute.updated', $before, $dispute);
        $response = new Response(200, $dispute->toArray($version));
        $text = $evidence['uncategorized_text'] ?? null;
        if ($isSubmitted && in_array($text, ['winning_evidence', 'losing_evidence'], true)) {
            $this->events->afterwards(fn () => $this->decide($dispute, $text === 'winning_evidence'));
        }

        return $response;
    }

    /** You accept that the dispute is lost. @link https://docs.stripe.com/api/disputes/close */
    private function accept(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/close');
        $dispute = $this->find('dispute', $id, $request, 'dispute');
        if (in_array($dispute->text('status'), ['won', 'lost', 'warning_closed'], true)) {
            throw StripeError::rule("The dispute {$id} is closed already.");
        }
        $this->close($dispute, str_starts_with((string) $dispute->text('status'), 'warning_') ? 'warning_closed' : 'lost', isByYou: true);

        return new Response(200, $dispute->toArray($version));
    }

    /** The event only names what changed when your application closed it. Checked in Stripe test mode on 2026-12-28. */
    private function close(Record $dispute, string $status, bool $isByYou): void
    {
        $before = clone $dispute;
        $dispute->values['status'] = $status;
        $isByYou ? $this->events->changed('charge.dispute.closed', $before, $dispute) : $this->events->record('charge.dispute.closed', $dispute);
    }

    /** @param  int  $earlier  What was refunded before. */
    private function move(Record $dispute, int $amount, string $description, int $earlier = 0): void
    {
        $id = Id::make('txn');
        $first = $dispute->map('balance_transactions')[0] ?? null;
        $isBack = $amount > 0 && $first instanceof Record;
        $charge = $this->library->find('charge', (string) $dispute->text('charge'), $dispute->account);
        $this->balance->move($isBack ? 'return' : 'dispute', $id, 'adjustment', $dispute->id, $amount, (string) $dispute->text('currency'), $description, $dispute->account, $amount < 0 && $charge instanceof Charge && $this->balance->hasSettled($charge), reported: $amount < 0 ? 'dispute' : 'dispute_reversal', earlier: $earlier, undoes: $isBack ? $first->id : null, settles: $charge instanceof Charge ? $charge->payment->settlesIn : null);
        $transaction = $this->library->record('balance_transaction', $id, $dispute->account);
        $dispute->values['balance_transactions'] = [...$dispute->map('balance_transactions'), $transaction];
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind, string $id, string $param): Response
    {
        Input::read($request, $version, $endpoint);

        return new Response(200, $this->find($kind, $id, $request, $param)->toArray($version));
    }

    private function find(string $kind, string $id, RecordedRequest $request, string $param): Record
    {
        return $this->library->record($kind, $id, $request->account()) ?? throw StripeError::noSuch(404, str_replace('_', ' ', $param), $id, $param);
    }

    /**
     * "If no response is sent by the deadline, you automatically lose the dispute". A question of a bank stays open.
     *
     * @link https://docs.stripe.com/disputes/responding
     */
    public function deadlines(): array
    {
        $all = [];
        foreach ($this->library->everywhere('dispute') as $dispute) {
            $end = $dispute->map('evidence_details')['due_by'] ?? null;
            if ($dispute->text('status') === 'needs_response' && is_int($end)) {
                $all[] = [$end + 1, fn () => $this->decide($dispute, isWon: false)];
            }
        }

        return $all;
    }
}
