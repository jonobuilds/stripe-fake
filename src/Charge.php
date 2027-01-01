<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use stdClass;

/**
 * One attempt to take money, as a payment shows it when "latest_charge" is expanded.
 *
 * It keeps what the payment and the card were like at that moment, and follows what happens to the money.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/charges/object
 */
final class Charge
{
    /**
     * What the bank advises after each of Stripe's test cards that decline: advice_code, network_advice_code and
     * network_decline_code. Checked in Stripe test mode on 2026-12-28. For other declines they stay null.
     */
    private const ADVICE = [
        'card_velocity_exceeded' => ['try_again_later', '02', '61'],
        'expired_card' => ['confirm_card_data', '03', '54'],
        'generic_decline' => ['try_again_later', null, '01'],
        'incorrect_cvc' => ['confirm_card_data', '03', 'N7'],
        'insufficient_funds' => ['try_again_later', '02', '51'],
        'lost_card' => ['do_not_try_again', '01', '41'],
        'processing_error' => ['try_again_later', null, '06'],
        'stolen_card' => ['do_not_try_again', '01', '43'],
    ];

    /** @link https://docs.stripe.com/payments/place-a-hold-on-a-payment-method Some cards allow less. */
    public const TIME_TO_CAPTURE = 7 * 24 * 60 * 60;

    public readonly string $id;

    public readonly int $created;

    public readonly string $balanceTransaction;

    /** What takes the money of a bank debit back when it did not come. */
    public ?string $failureBalanceTransaction = null;

    /** Whether Stripe has added what it adds later to a payment with automatic_async. */
    public bool $isSettled = false;

    /** Whether the transfer and the fee are missing until then too. */
    public bool $settlesLater = false;

    private int $amount;

    /** What Radar said before the bank did. */
    public readonly ?Assessment $assessment;

    /** What the bank held, when more than that was captured. */
    private ?int $held = null;

    private readonly PaymentMethod $card;

    public readonly string $mandate;

    /** The mandate from an earlier setup, when the request named it. */
    public readonly ?string $savedMandate;

    /** @var array<string, mixed>|null How the customer agreed to it. */
    public readonly ?array $acceptance;

    /** Whether they agreed to this payment only. */
    public readonly bool $isAgreedOnce;

    /** Whether the application may still raise what the bank holds. @link https://docs.stripe.com/payments/incremental-authorization */
    public readonly bool $mayIncrease;

    /**
     * Whether the application may capture several times. It was not compared with Stripe test mode, which needs an account with other prices.
     *
     * @link https://docs.stripe.com/payments/multicapture
     */
    public readonly bool $mayCaptureAgain;

    private readonly bool $showsMulticapture;

    /** Whether the bank holds the money for longer than usual. @link https://docs.stripe.com/payments/extended-authorization */
    private readonly bool $isExtended;

    /** @link https://docs.stripe.com/payments/overcapture#availability */
    private readonly bool $mayTakeMore;

    public ?string $customer;

    private readonly ?string $invoice;

    public ?string $description;

    /** @var array<array-key, mixed> */
    public array $metadata;

    private ?string $statementDescriptorSuffix;

    private ?string $statementDescriptor;

    private ?string $transferGroup;

    /** What your platform keeps of it, or of the first of several captures. */
    public ?Record $fee = null;

    /** @var list<Record> What your platform keeps of each capture. */
    public array $fees = [];

    /** @var list<Record> What each capture passed on. */
    public array $transfers = [];

    /** What passed its money on to a connected account. */
    public ?Record $transfer = null;

    public bool $isDisputed = false;

    /** Whether what its test card does after a payment has happened. */
    public bool $isFollowed = false;

    /** Whether Stripe lets the account use the money at once, as with one of its test cards. */
    public readonly bool $isAvailable;

    /** Why the saved card was used without the customer. Null for every other payment. */
    private readonly ?string $credentialUsage;

    /** Whether the network hears that the customer is not there. */
    private readonly bool $isOffSession;

    /** How the application will use the card that it saves. */
    private readonly mixed $setupUsage;

    /** @var array<string, mixed>|null What the bank of the customer said about them, when it asked. */
    private readonly ?array $authentication;

    /** @var array<string, mixed> What payment_method_options said about the card. */
    private readonly array $options;

    /** Follows the payment until the application changes it here. */
    public ?string $receiptEmail;

    /** @var array<array-key, mixed> */
    public array $fraudDetails = [];

    /** @var array<array-key, mixed>|null */
    public ?array $shipping = null;

    /** @var array<array-key, mixed>|null What its last event said. Null before the first one. */
    public ?array $announced = null;

    /** @var array<string, array<array-key, mixed>> The same for webhook endpoints with another version, by that. */
    public array $announcedElsewhere = [];

    /** @var list<Refund> */
    private array $refunds = [];

    /** What Stripe made for the money that was held but never taken. */
    public ?Refund $release = null;

    /**
     * @param  array<string, string|null>|null  $failure  The error, when the bank turned it down.
     * @param  bool  $isDelayed  The money takes days to arrive.
     */
    public function __construct(
        public readonly PaymentIntent $payment,
        PaymentMethod $card,
        private ?array $failure = null,
        private readonly bool $isDelayed = false,
    ) {
        $this->id = Id::make(PaymentTypes::isCard($card->type()) || $card->type() === 'mobilepay' ? 'ch' : 'py');
        $this->savedMandate = $payment->mandate;
        $this->mandate = $payment->mandate ?? Id::make('mandate');
        $this->acceptance = $payment->acceptance;
        $this->isAgreedOnce = $payment->acceptance !== null && $payment->usageFor($card->type()) === null;
        $this->created = Clock::now();
        $this->balanceTransaction = Id::make('txn');
        $this->amount = $payment->amount;
        $this->card = clone $card;
        $this->assessment = $card->type() === PaymentTypes::CARD ? $payment->assessment : null;
        $this->customer = $payment->customer;
        $this->invoice = $payment->invoice?->id;
        $options = $payment->types->wantedFor(PaymentTypes::CARD);
        $this->setupUsage = $payment->types->usage($card->type(), $payment->setupFutureUsage) === null ? null : $options['setup_credential_usage'] ?? null;
        $this->credentialUsage = match (true) {
            is_string($options['stored_credential_usage'] ?? null) => $options['stored_credential_usage'],
            ! $payment->isUnattended => null,
            $payment->invoice?->subscription === null => 'unscheduled',
            default => 'recurring',
        };
        $this->isOffSession = ! $payment->isInEurope && (($payment->isOffSession && $payment->invoice === null) || $this->credentialUsage === 'recurring');
        $elsewhere = $payment->types->authenticatedElsewhere();
        $authentication = match (true) {
            $card->type() !== PaymentTypes::CARD => null,
            $elsewhere !== null => ThreeDSecure::brought($elsewhere),
            default => $payment->isAuthenticated ? ThreeDSecure::of($card->testCard) : ($payment->isOffSession ? null : ThreeDSecure::unasked($card->testCard)),
        };
        $this->authentication = $authentication === null ? null : [...$authentication, 'exemption_indicator' => null];
        $this->options = $card->type() === PaymentTypes::CARD ? $payment->types->wantedFor(PaymentTypes::CARD) : [];
        $this->description = $payment->description;
        $this->receiptEmail = $payment->receiptEmail;
        $this->metadata = $payment->metadata;
        $this->statementDescriptorSuffix = $payment->statementDescriptorSuffix;
        $this->statementDescriptor = $payment->statementDescriptor;
        $this->transferGroup = $payment->transferGroup;
        if ($payment->terms->destination !== null) {
            $this->group(); // Also when the bank declines it. Checked in Stripe test mode on 2026-12-29.
        }
        $this->shipping = $payment->shipping;
        $isHeld = $payment->captureFor($card->type()) === 'manual' && $failure === null;
        $this->isExtended = $isHeld && ($this->options['request_extended_authorization'] ?? null) === 'if_available' && TestCards::mayExtend($card);
        $this->mayIncrease = $isHeld && ($card->type() === PaymentTypes::PRESENT
            ? $payment->types->mayIncreaseOnReader()
            : $payment->types->mayIncrease() && TestCards::mayIncrease($card));
        $this->showsMulticapture = $payment->types->mayCaptureAgain() && $failure === null && $card->type() === PaymentTypes::CARD && $card->testCard !== TestCards::ONLY_ONE_CAPTURE && ! $payment->isCapturedOnce;
        $this->mayCaptureAgain = $this->showsMulticapture && $isHeld; // Otherwise "you can't perform multiple captures because the PaymentIntent is automatically captured in full"
        $this->mayTakeMore = $payment->types->mayOvercapture() && $isHeld && TestCards::mayOvercapture($card);
        $this->isAvailable = $card->testCard === 'pm_card_bypassPending' || $card->testCard === 'pm_card_bypassPendingInternational';
    }

    /**
     * What ties a charge to its transfers. Stripe makes one up when the payment has none.
     *
     * @link https://docs.stripe.com/connect/separate-charges-and-transfers#transfer-availability
     */
    public function group(): string
    {
        return $this->transferGroup ??= "group_{$this->payment->id}";
    }

    /** The group that a transfer from this charge names. */
    public function joins(string $group): void
    {
        $this->transferGroup ??= $group;
    }

    /** What a change of the payment also changes here. The rest stays as it was at the attempt. Checked in Stripe test mode on 2026-12-30. */
    public function follow(Parameters $changed): void
    {
        if ($changed->has('customer')) {
            $this->customer = $this->payment->customer;
        }
        if ($changed->has('receipt_email')) {
            $this->receiptEmail = $this->payment->receiptEmail;
        }
        if ($changed->has('shipping')) {
            $this->shipping = $this->payment->shipping;
        }
        if ($changed->has('transfer_group')) {
            $this->transferGroup = $this->payment->transferGroup;
        }
    }

    /** The statement of the customer shows what the payment says when the money is taken. Checked in Stripe test mode on 2026-12-30. */
    public function wasCaptured(): void
    {
        $this->statementDescriptorSuffix = $this->payment->statementDescriptorSuffix;
        $this->statementDescriptor = $this->payment->statementDescriptor;
    }

    public function method(): PaymentMethod
    {
        return $this->card;
    }

    public function testCard(): string
    {
        return $this->card->testCard;
    }

    /** One of the types in PaymentTypes. */
    public function type(): string
    {
        return $this->card->type();
    }

    /** Whether the money comes from a bank by itself, and is not taken at once. */
    private function isDelivered(): bool
    {
        return PaymentTypes::isDebit($this->type()) || in_array($this->type(), [PaymentTypes::CASH, 'payto'], true);
    }

    /** The money of a bank payment is on its way until it is there, or until the payment is canceled. */
    public function status(): string
    {
        return match (true) {
            $this->failure !== null => 'failed',
            ! $this->isDelivered() || $this->isCaptured() => 'succeeded',
            default => $this->payment->status === 'canceled' ? 'failed' : 'pending',
        };
    }

    public function amount(): int
    {
        return $this->amount;
    }

    public function raise(int $amount): void
    {
        $this->amount = $amount;
    }

    /** @link https://docs.stripe.com/payments/overcapture */
    public function mostCapturable(): int
    {
        $held = $this->held ?? $this->amount;

        return $this->mayTakeMore ? ChargeLimits::withOvercapture($held) : $held;
    }

    /** More than what the bank holds was captured. The documentation shows it for the payment, and "amount_authorized" stays. */
    public function overcapture(int $amount): void
    {
        $this->held = $this->amount;
        $this->amount = $amount;
    }

    /**
     * The money of a bank debit did not come.
     *
     * @param  array<string, string|null>|null  $failure
     */
    public function fail(?array $failure): void
    {
        $this->failure = $failure;
    }

    public function brand(): string
    {
        return TestCards::details($this->card->testCard)[0];
    }

    /** The network that took the payment. In euros it is Cartes Bancaires where a card has it, unless the customer or the application chose another. Checked in Stripe test mode on 2026-12-30. */
    private function network(): string
    {
        $wanted = $this->options['network'] ?? $this->card->preferredNetwork;

        return match (true) {
            is_string($wanted) => $wanted,
            $this->payment->currency === 'eur' => TestCards::networks($this->card->testCard)[0],
            default => $this->brand(),
        };
    }

    /** Whether the application has to capture it, or had to. */
    private function isHeld(): bool
    {
        return $this->failure === null && $this->payment->captureFor($this->type()) === 'manual';
    }

    /** For a card on a reader it is less than for one that is typed in. Checked in Stripe test mode on 2026-12-30. */
    public function capturesBefore(): int
    {
        if ($this->isExtended) { // "The exact extended authorization window for Visa is 29 days and 18 hours"
            return $this->created + 30 * 24 * 60 * 60 - ($this->brand() === 'visa' ? 6 * 60 * 60 : 0);
        }
        $days = $this->brand() === 'visa' ? 5 : 2;

        return $this->created + ($this->type() === PaymentTypes::PRESENT ? $days * 24 * 60 * 60 : self::TIME_TO_CAPTURE);
    }

    public function amountRefunded(): int
    {
        return array_sum(array_map(fn (Refund $refund): int => $refund->counts() ? $refund->amount : 0, $this->refunds));
    }

    public function hasFailed(): bool
    {
        return $this->failure !== null;
    }

    public function isCaptured(): bool
    {
        return $this->hasMoney() && $this->payment->status !== 'requires_capture';
    }

    /** With multicapture some of it can be taken while the rest is still on hold. */
    private function hasMoney(): bool
    {
        return ! $this->hasFailed() && $this->payment->amountReceived > 0;
    }

    /** @return list<Refund> Oldest first. */
    public function refunds(): array
    {
        return $this->release === null ? $this->refunds : [$this->release, ...$this->refunds];
    }

    public function addRefund(Refund $refund): void
    {
        $this->refunds[] = $refund;
    }

    /** What Stripe shows while the money of a card is on its way was never compared with Stripe test mode, which has no such card. */
    public function isKnown(): bool
    {
        return ! $this->isDelayed || ! PaymentTypes::isCard($this->type()) || $this->payment->status === 'succeeded';
    }

    /** Whether Radar stopped it. */
    public function isBlocked(): bool
    {
        return $this->failure !== null && $this->assessment?->isBlocked() === true;
    }

    private function isInBlocklist(): bool
    {
        return $this->assessment?->rule === Assessment::BLOCKLIST;
    }

    private function isStoppedAfterBank(): bool
    {
        return $this->assessment !== null && $this->assessment->isAfterBank;
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        $isCaptured = $this->isCaptured();
        $captured = $this->hasMoney() ? $this->payment->amountReceived : 0;
        $isByBank = $this->isDelivered() || ($this->hasFailed() && RedirectMethods::isKnown($this->type()) && $this->payment->captureFor($this->type()) !== 'manual');
        $isPaid = $this->status() === 'succeeded';
        // The code of an error of the request itself is only in the payment. Checked in Stripe test mode on 2026-12-30.
        $hasCode = ($this->refusal()['error']['type'] ?? null) !== 'invalid_request_error';
        $returned = $this->amountRefunded();
        $released = $this->released($version);

        $shown = Specification::only('charge', [
            'id' => $this->id,
            'object' => 'charge',
            'amount' => $this->amount,
            'amount_captured' => $isByBank ? $this->amount : $captured, // Also before the money comes, and when it does not. Checked in Stripe test mode on 2026-12-28.
            'amount_refunded' => $returned + $released,
            'application' => $this->payment->application(),
            'application_fee' => $this->settlesLater && $this->waitsForBalance() ? null : $this->fee?->id,
            'application_fee_amount' => $this->payment->terms->fee,
            'balance_transaction' => $this->failureBalanceTransaction !== null || ($this->hasMoney() && ! $this->waitsForBalance()) ? $this->balanceTransaction : null,
            'billing_details' => $this->card->billing($version),
            // The real one starts with the name of your business.
            'calculated_statement_descriptor' => ! PaymentTypes::isCard($this->type()) ? null : substr($this->statementDescriptorSuffix === null ? $this->statementDescriptor ?? 'STRIPE-FAKE' : "STRIPE-FAKE* {$this->statementDescriptorSuffix}", 0, 22),
            'captured' => $isCaptured || $isByBank,
            'created' => $this->created,
            'currency' => $this->payment->currency,
            'customer' => $this->customer,
            'description' => $this->description,
            'disputed' => $this->isDisputed,
            'failure_balance_transaction' => $this->failureBalanceTransaction,
            'failure_code' => $hasCode ? $this->failure['code'] ?? null : null,
            'failure_message' => $this->failure['message'] ?? null,
            'fraud_details' => (object) ($this->fraudDetails + ($this->assessment?->isByScore === true && $this->isBlocked() ? ['stripe_report' => 'fraudulent'] : [])),
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'on_behalf_of' => $this->payment->terms->onBehalfOf,
            'outcome' => $this->outcome(),
            'paid' => $isPaid,
            'payment_intent' => $this->payment->id,
            'payment_method' => $this->card->id,
            'payment_method_details' => [
                $this->type() => match (true) {
                    $this->card->presented !== null => $this->card->presented->charge(
                        $this->card,
                        $this->failure === null ? $this->amount : null,
                        captureBefore: $this->isHeld() ? $this->capturesBefore() : null,
                        mayIncrease: $this->mayIncrease,
                    ),
                    PaymentTypes::isDebit($this->type()) => TestBankAccounts::charge($this->card, $this->mandate, $this->created, isRefused: $this->hasFailed() && $this->refusal() !== null, isOver: $isCaptured || $this->failureBalanceTransaction !== null),
                    $this->type() === PaymentTypes::CASH => new stdClass,
                    RedirectMethods::isKnown($this->type()) => RedirectMethods::charge($this->card, substr(hash('sha256', $this->id), 0, 32), ! $this->hasFailed(), $isCaptured, $this->mandate),
                    default => $this->cardDetails(),
                },
                'type' => $this->type(),
            ],
            ...($this->type() === 'mobilepay' ? [] : ['radar_options' => new stdClass]), // Checked in Stripe test mode on 2026-12-30.
            'receipt_email' => $this->receiptEmail,
            'receipt_number' => null,
            'receipt_url' => $isPaid ? "https://pay.stripe.com/receipts/payment/{$this->id}" : null,
            'refunded' => ($isCaptured && $returned === $captured) || ($this->isDelayed && ! $this->hasFailed() && $returned === $this->amount) || $released === $this->amount,
            'review' => $this->payment->review,
            'shipping' => $this->shipping,
            'source_transfer' => null,
            'statement_descriptor' => $this->statementDescriptor,
            'statement_descriptor_suffix' => $this->statementDescriptorSuffix,
            'status' => $this->status(),
            ...($this->transfer === null ? [] : ['transfer' => $this->settlesLater && $this->waitsForBalance() ? null : $this->transfer->id]),
            'transfer_data' => $this->payment->terms->destination === null ? null : ['amount' => $this->payment->terms->amount, 'destination' => $this->payment->terms->destination],
            'transfer_group' => $this->transferGroup,
            'invoice' => $this->invoice,
        ], $version);
        if ($this->card->sharedToken !== null && is_array($shown['payment_method_details'])) {
            $shown['payment_method_details']['shared_payment_granted_token'] = $this->card->sharedToken;
        }

        return $shown;
    }

    /**
     * Money that was held but never taken counts as refunded before 2025-03-31.basil. Checked in Stripe test mode on 2026-12-28 with 2023-08-16,
     * and for Alma and Cash App on 2026-12-30. The money that MobilePay held does not count.
     *
     * @link https://docs.stripe.com/changelog/basil/2025-03-31/remove-refund-from-partial-capture-and-payment-cancellation-flow
     */
    public function released(ApiVersion $version): int
    {
        if ($this->hasFailed() || (! PaymentTypes::isCard($this->type()) && ! in_array($this->type(), ['alma', 'cashapp'], true))) {
            return 0;
        }
        $isOver = in_array($this->payment->status, ['succeeded', 'canceled'], true);

        return $version->isBefore(ApiVersion::March2025) && $this->failure === null && $isOver ? $this->amount - $this->payment->amountReceived : 0;
    }

    /**
     * With automatic_async Stripe adds the balance transaction some time after the payment. In Stripe test mode it
     * was still missing after two seconds, and there after a refund. Checked on 2026-12-28.
     *
     * @link https://docs.stripe.com/payments/payment-intents/asynchronous-capture
     */
    private function waitsForBalance(): bool
    {
        return ! PaymentTypes::isDebit($this->type()) && $this->payment->captureFor($this->type()) === 'automatic_async' && $this->refunds === [] && ! $this->isSettled;
    }

    public function isUnsettled(): bool
    {
        return $this->hasMoney() && $this->failureBalanceTransaction === null && $this->waitsForBalance();
    }

    /** @return array{error: array<string, string>, outcome: array<string, int|string>}|null */
    private function refusal(): ?array
    {
        return PaymentTypes::isDebit($this->type()) ? TestBankAccounts::refusal($this->card->testCard) : null;
    }

    /**
     * @link https://docs.stripe.com/api/charges/object#charge_object-outcome
     *
     * @return array<string, mixed>|null
     */
    private function outcome(): ?array
    {
        if ($this->type() === 'payto' && $this->status() === 'pending') { // Checked in Stripe test mode on 2026-12-30.
            return null;
        }
        $reason = $this->failure === null ? null : $this->failure['decline_code'] ?? $this->failure['code'];
        if ($reason === 'payment_intent_payment_attempt_expired') { // Of a voucher. Checked in Stripe test mode on 2026-12-30.
            $reason = 'generic_decline';
        }
        $refusal = $this->failure === null ? null : $this->refusal();
        if ($refusal !== null) {
            return ['network_status' => 'not_sent_to_network', ...$refusal['outcome'], 'advice_code' => null, 'network_advice_code' => null, 'network_decline_code' => null];
        }
        $risk = TestCards::risk($this->card->testCard);
        if ($this->isBlocked()) { // Checked in Stripe test mode on 2026-12-30.
            return [
                'network_status' => $this->isStoppedAfterBank() ? 'reversed_after_approval' : 'not_sent_to_network',
                'reason' => $this->isInBlocklist() ? 'blocklist' : 'rule',
                'risk_level' => $this->assessment->level ?? $risk,
                'risk_score' => $this->assessment->score ?? ['highest' => 80, 'elevated' => 70][$risk] ?? 20,
                'rule' => $this->assessment->rule ?? null,
                'seller_message' => $this->isInBlocklist() ? 'The payment matched one or more of the values in your block lists.' : 'One of your rules blocked this payment.',
                'type' => 'blocked',
                'advice_code' => null,
                'network_advice_code' => null,
                'network_decline_code' => null,
            ];
        }
        [$advice, $networkAdvice, $networkDecline] = match (true) {
            $this->card->presented?->networkCode() !== null => ['try_again_later', null, $this->card->presented->networkCode()],
            PaymentTypes::isCard($this->type()) => self::ADVICE[$reason ?? ''] ?? [null, null, null],
            // Checked in Stripe test mode on 2026-12-29.
            RedirectMethods::isKnown($this->type()) => [null, null, $reason === null ? null : ''],
            default => [null, null, $this->failure['network_decline_code'] ?? null],
        };

        $reason = $reason === 'payment_method_not_available' ? 'generic_decline' : $reason; // Checked in Stripe test mode on 2026-12-30.

        $assessment = $reason === null ? $this->assessment : null;
        $rule = $assessment?->rule;
        $isInReview = $assessment?->action === 'review';

        return [
            'network_status' => $reason === null ? 'approved_by_network' : 'declined_by_network',
            'reason' => $assessment?->isOverriding === true || $isInReview ? 'rule' : $reason, // https://docs.stripe.com/api/charges/object#charge_object-outcome-reason
            'risk_level' => $this->card->presented === null ? $this->assessment->level ?? $risk : 'not_assessed',
            ...(in_array($this->type(), [PaymentTypes::CARD, PaymentTypes::BANK_ACCOUNT, PaymentTypes::SEPA], true) ? ['risk_score' => $this->assessment->score ?? ['highest' => 80, 'elevated' => 70][$risk] ?? 20] : []),
            ...($rule === null ? [] : ['rule' => $rule]),
            // Checked in Stripe test mode on 2026-12-28.
            'seller_message' => match ($reason) {
                null => match (true) {
                    $isInReview => 'One of your rules placed this payment in review.',
                    $assessment?->isOverriding === true => "One of your rules allowed this payment, overriding Stripe's risk evaluation and any address or CVC checks.",
                    default => 'Payment complete.',
                },
                'generic_decline' => 'The bank did not return any further details with this decline.',
                default => "The bank returned the decline code `{$reason}`.",
            },
            'type' => $isInReview ? 'manual_review' : ($reason === null ? 'authorized' : 'issuer_declined'),
            'advice_code' => $advice,
            'network_advice_code' => $networkAdvice,
            'network_decline_code' => $networkDecline,
        ];
    }

    /**
     * @link https://docs.stripe.com/api/charges/object#charge_object-payment_method_details-card
     *
     * @return array<string, mixed>
     */
    private function cardDetails(): array
    {
        [$brand, $last4, $funding, $country] = TestCards::details($this->card->testCard);

        return [
            'amount_authorized' => $this->failure === null ? $this->held ?? $this->amount : null,
            'brand' => $brand,
            'checks' => $this->isBlocked() && ! $this->isStoppedAfterBank() ? $this->card->checks('unavailable', 'unavailable') : $this->card->checks('pass', 'pass'),
            'country' => $country,
            'exp_month' => $this->card->expiryMonth,
            'exp_year' => $this->card->expiryYear,
            'extended_authorization' => ['status' => $this->isExtended ? 'enabled' : 'disabled'],
            'fingerprint' => $this->card->fingerprint(),
            'funding' => $funding,
            'incremental_authorization' => ['status' => $this->mayIncrease ? 'available' : 'unavailable'],
            'installments' => is_array($this->options['installments'] ?? null) && isset($this->options['installments']['plan']) ? ['plan' => $this->options['installments']['plan']] : null,
            'last4' => $this->card->renewedAs ?? $last4,
            'mandate' => $this->payment->setupFutureUsage !== null && isset($this->payment->types->wantedFor(PaymentTypes::CARD)['mandate_options']) ? $this->card->mandate : null,
            'multicapture' => ['status' => $this->showsMulticapture ? 'available' : 'unavailable'],
            'network' => $this->network(),
            'network_token' => ['used' => false],
            'overcapture' => ['maximum_amount_capturable' => $this->mostCapturable(), 'status' => $this->mayTakeMore ? 'available' : 'unavailable'],
            'three_d_secure' => $this->authentication,
            'wallet' => $this->card->inWallet(),
            'authorization_code' => $this->failure === null ? '123456' : null,
            'electronic_commerce_indicator' => ThreeDSecure::indicator($brand, $this->authentication, $this->isOffSession),
            'network_transaction_id' => '123456789012345',
            'regulated_status' => 'unregulated',
            'transaction_link_id' => null,
            // Only for invoices, and for a payment that the application confirms itself when it says so. Checked in Stripe test mode on 2026-12-30.
            ...($this->credentialUsage === null ? [] : ['stored_credential_usage' => $this->credentialUsage]),
            ...($this->setupUsage === null ? [] : ['setup_credential_usage' => $this->setupUsage]),
            // Seven days in Stripe test mode, checked on 2026-12-28.
            ...($this->isHeld() ? ['capture_before' => $this->capturesBefore()] : []),
        ];
    }
}
