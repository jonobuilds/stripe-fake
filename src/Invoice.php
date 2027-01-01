<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * An invoice, for a subscription or on its own. It starts as a draft, which can still change.
 *
 * Its amounts and states come from Stripe test mode, checked on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/invoicing/overview
 */
final class Invoice
{
    public readonly string $id;

    public readonly int $created;

    public string $currency;

    /** Without one, Stripe takes the currency of the account. The fake does not know it, so the first item decides. */
    public bool $isCurrencyKnown = true;

    public readonly ?string $account;

    private const HOUR = 60 * 60;

    /** @var 'draft'|'open'|'paid'|'uncollectible'|'void'|'deleted' */
    public string $status = 'draft';

    public ?PaymentIntent $payment = null;

    /** Set when the invoice is finalised. */
    public ?string $number = null;

    /** What a request chose for that. */
    public ?string $chosenNumber = null;

    /** @var list<array{name: string, value: string}>|null */
    public ?array $customFields = null;

    /** @var array{amount_tax_display: string|null, pdf: array{page_size: string}|null, template: string|null, template_version: int|null}|null */
    public ?array $rendering = null;

    /** The date on it, when that is not the one at which it became final. */
    public ?int $effectiveAt = null;

    /** @var list<string>|null The tax IDs of your account. */
    public ?array $accountTaxIds = null;

    /** @var array{type: string, account?: string} */
    public array $issuer = ['type' => 'self'];

    /** What a customer paid too much, which is in the balance of the customer then. */
    public int $overpaid = 0;

    /** When a request wants it to become final, instead of after an hour. */
    public ?int $finalizesAt = null;

    /** @var array{amount_gte: int|null, item_reasons: list<array{line_item_ids: list<string>, usage_gte: int|null}>}|null Why Stripe made it before the period was over. */
    public ?array $thresholdReason = null;

    /** The final invoice that it is to take the place of. */
    public ?self $revises = null;

    /** The one that took its place. */
    public ?string $latestRevision = null;

    public bool $isAttempted = false;

    /** The money for it is on its way from a bank account. */
    public bool $isAwaited = false;

    public int $attemptCount = 0;

    /** Whether Stripe goes on trying to collect the money. */
    public bool $isCollecting = false;

    /** When Stripe tries again by itself. */
    public ?int $nextAttemptAt = null;

    /** Whether it bills what waited when a trial ended without a card. Stripe makes it by itself, and it does not name the subscription. */
    public bool $isApart = false;

    public bool $isDeleted = false;

    public ?string $description = null;

    public ?string $footer = null;

    public ?string $statementDescriptor = null;

    /** @var array<array-key, mixed> */
    public array $metadata = [];

    public ?string $defaultPaymentMethod = null;

    public ?string $defaultSource = null;

    /** @var 'charge_automatically'|'send_invoice' */
    public string $collectionMethod = 'charge_automatically';

    public ?int $dueDate = null;

    /** The due date that passed without a payment, once its subscription knows. */
    public ?int $overdueSince = null;

    /** @var list<Discount> */
    public array $discounts;

    /** @var list<Record> For the lines without tax rates of their own. */
    public array $taxRates;

    /** With what Stripe knew about the place of the customer when the invoice last changed. Null when it is off. */
    public ?AutomaticTax $automaticTax = null;

    /** Why Stripe switched automatic tax off by itself. */
    public ?string $taxStoppedFor = null;

    /** @var array<string, mixed>|null Why it could not become final. */
    public ?array $finalizationError = null;

    /** Paid without Stripe, such as in cash. */
    public bool $isPaidElsewhere = false;

    /** Stripe does not count that as an attempt. */
    public bool $isPaidInCheckout = false;

    /** Whether an older API version made it before the customer paid on the page of Checkout. */
    public bool $isWaitingInCheckout = false;

    /** Whether its subscription had no invoice before, which its payment tells. */
    public readonly bool $isEarliest;

    /** Why Stripe gave it up by itself. */
    public ?string $givenUpFor = null;

    /** What credit notes took off it before it was paid. */
    private int $creditedBefore = 0;

    /** What credit notes gave back after it was paid. */
    public int $creditedAfter = 0;

    /** What its credit notes gave back of the balance that had paid a part of it. */
    private int $returned = 0;

    public int $creditNotes = 0;

    /** How your platform and a connected account share its money, apart from what the subscription says. */
    public ConnectTerms $terms;

    /** The accepted quote that it is for. */
    public ?string $quote = null;

    /** Only a preview has none. */
    public bool $isPreview = false;

    /** Whether the preview has an ID, by which it can be read again. The older endpoint for previews gives none. */
    public bool $isKept = false;

    /** Whether the ID of a preview says that it is one. */
    public bool $isUpcoming = true;

    /** Whether it is a preview of the end of its subscription. */
    public bool $isLast = false;

    /** Whether a preview is about the next period, and not about what a change costs now. */
    public bool $isLater = true;

    private ?int $prorationDate = null;

    /** @var array{start: int, end: int} */
    private array $period;

    /** @var array{starting: int, ending: int, due: int}|null Fixed when it is finalised. Before that they follow the customer. */
    private ?array $settled = null;

    private ?int $finalizedAt = null;

    private readonly string $paymentId;

    private ?int $paidAt = null;

    private ?int $voidedAt = null;

    private ?int $givenUpAt = null;

    /** @var array<string, mixed> The customer as they were when the invoice was finalised. */
    private array $customerThen = [];

    /** @var array<array-key, mixed> */
    private readonly array $subscriptionMetadata;

    /** @var list<string>|null */
    public ?array $paymentMethodTypes;

    /** @var array<string, mixed>|null The bank transfer that can pay it. */
    public ?array $bankTransfer = null;

    /** @var array<string, array<string, mixed>> How it wants to be paid with other types. */
    public array $billingOptions = [];

    /** @var array<string, mixed>|null What payment_settings says about the card, such as when to ask for 3D Secure. */
    public ?array $cardOptions = null;

    public ?string $defaultMandate = null;

    /** Whether a payment by acss_debit was tried without the ID of its mandate. */
    public bool $missedMandate = false;

    /** Whether Stripe refused to debit a bank account that it has as a source. */
    public bool $hadLegacyDebit = false;

    /** @param  list<InvoiceLine>  $lines  As Stripe shows them: the newest invoice item first, and the periods of a subscription last. */
    private function __construct(
        public readonly ?Subscription $subscription,
        public readonly Customer $customer,
        public string $reason,
        string $currency,
        private array $lines,
        ?int $periodStart = null,
        ?int $created = null,
    ) {
        $this->terms = $subscription === null ? new ConnectTerms : $subscription->shared->terms();
        $this->issuer = $subscription->issuer ?? ['type' => 'self'];
        $this->id = Id::make('in');
        $this->paymentId = Id::make('inpay');
        $this->created = $created ?? $subscription?->now() ?? $customer->now();
        $this->currency = $currency;
        $this->period = ['start' => $periodStart ?? $this->created, 'end' => $this->created];
        $this->account = $customer->account;
        $this->subscriptionMetadata = $subscription->metadata ?? [];
        $this->paymentMethodTypes = $subscription?->paymentMethodTypes;
        $this->bankTransfer = $subscription?->bankTransfer;
        $this->billingOptions = $subscription->billingOptions ?? [];
        $this->cardOptions = $subscription?->cardOptions;
        $this->isEarliest = $subscription !== null && $subscription->latestInvoice === null;
        $this->taxRates = $subscription->taxRates ?? [];
        $this->automaticTax = $subscription?->automaticTax;
        $this->locate();
        $settings = $subscription->invoiceSettings ?? [];
        $this->customFields = $settings['custom_fields'] ?? null ?: ($customer->invoiceSettings['custom_fields'] ?: null);
        $this->footer = $settings['footer'] ?? $customer->invoiceSettings['footer'];
        $this->description = $settings['description'] ?? null;
        $this->accountTaxIds = $settings['account_tax_ids'] ?? null;
        $this->issuer = $subscription->issuer ?? ['type' => 'self'];
        $options = $customer->invoiceSettings['rendering_options'];
        $this->rendering = $options === null && $reason !== 'manual' ? null : ['amount_tax_display' => $options['amount_tax_display'] ?? null, 'pdf' => $reason === 'manual' ? ['page_size' => 'auto'] : null, 'template' => $options['template'] ?? null, 'template_version' => null];
        $discounts = $subscription === null || $subscription->discounts === [] ? $customer->discounts() : $subscription->discounts;
        $this->discounts = array_values(array_filter($discounts, fn (Discount $discount): bool => $discount->appliesAt($this->created)));
        foreach ($lines as $line) {
            $this->take($line);
        }
    }

    /** @var list<array<string, mixed>> The tax IDs of the customer when the invoice became final. */
    private array $taxIdsThen = [];

    /** @return list<Discount> With those of its lines, each once. */
    public function allDiscounts(): array
    {
        $all = [];
        foreach ([$this->discounts, ...array_map(fn (InvoiceLine $line): array => $line->discounts(), $this->lines)] as $discounts) {
            foreach ($discounts as $discount) {
                $all[$discount->id] = $discount;
            }
        }

        return array_values($all);
    }

    /** @return list<array<string, mixed>> */
    private function taxIdsNow(): array
    {
        return array_map(fn (Record $id): array => ['type' => $id->text('type'), 'value' => $id->text('value')], $this->customer->taxIds === null ? [] : ($this->customer->taxIds)());
    }

    /** A copy keeps the balance that its customer had. */
    private bool $countsBalance = true;

    /** @var array<string, list<array{grant: Record, amount: int, transaction: string|null}>>|null The billing credits of each line, fixed when it is finalised. Before that they follow the customer. */
    private ?array $credited = null;

    public function __clone()
    {
        $this->credited ??= $this->credits() === null ? null : $this->sums()->credits; // A copy says how it was, also when the credits are used after it.
        $this->customer = clone $this->customer;
    }

    /** @return (Closure(InvoiceLine, int): list<array{grant: Record, amount: int, transaction: string|null}>)|null */
    private function credits(): ?Closure
    {
        $known = $this->credited;

        return $known === null
            ? $this->customer->credits?->sharing($this)
            : fn (InvoiceLine $line): array => $known[$line->id] ?? [];
    }

    /** @return array{start: int, end: int} */
    public function period(): array
    {
        return $this->period;
    }

    /**
     * The invoice for a period that has just begun.
     *
     * @param  list<InvoiceLine>  $lines
     */
    public static function ofPeriod(Subscription $subscription, Customer $customer, array $lines): self
    {
        $invoice = $subscription->hasBegun
            ? new self($subscription, $customer, 'subscription_cycle', $subscription->currency, $lines, $subscription->previousStart(), $subscription->periodStart)
            : new self($subscription, $customer, 'subscription_create', $subscription->currency, $lines, $subscription->periodStart, $subscription->created);
        $invoice->collectAs($subscription);

        return $invoice;
    }

    /**
     * The invoice for a change, or for the end, of a subscription.
     *
     * @param  string  $reason  Its billing_reason.
     * @param  list<InvoiceLine>  $lines
     * @param  int|null  $periodStart  That of the current period when null.
     */
    public static function ofChange(Subscription $subscription, Customer $customer, string $reason, array $lines, ?int $periodStart = null): self
    {
        $invoice = new self($subscription, $customer, $reason, $subscription->currency, $lines, $periodStart ?? $subscription->periodStart);
        $invoice->collectAs($subscription);

        return $invoice;
    }

    /** Stripe charges a card for it, or sends it to the customer. */
    private function collectAs(Subscription $subscription): void
    {
        $this->collectionMethod = $subscription->collectionMethod;
        $this->dueDate = $subscription->daysUntilDue === null ? null : $this->created + $subscription->daysUntilDue * 24 * self::HOUR;
    }

    /**
     * What it says about the payment. The percentages of a subscription count for each of its invoices, also for one that the application
     * makes, and what the invoice itself says comes first. Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/connect/subscriptions#calculate-fee-percent
     */
    public function connectTerms(): ConnectTerms
    {
        $shared = $this->subscription?->shared;
        $due = max(0, $this->amountDue());
        $fee = $this->terms->fee ?? SharedRevenue::part($due, $shared?->feePercent);

        return new ConnectTerms(
            $fee === null ? null : min($fee, $due),
            $this->terms->onBehalfOf,
            $this->terms->destination,
            $this->terms->amount ?? ($this->terms->fee === null ? SharedRevenue::part($due, $shared?->amountPercent) : null),
        );
    }

    public function isSent(): bool
    {
        return $this->collectionMethod === 'send_invoice';
    }

    /**
     * An invoice that the application makes itself.
     *
     * @param  list<InvoiceLine>  $lines
     */
    public static function manual(Customer $customer, string $currency, array $lines, ?Subscription $subscription, ?Subscription $next = null): self
    {
        $invoice = new self($subscription, $customer, 'manual', $currency, $lines, $subscription?->periodStart);
        if ($subscription === null && $next !== null) {
            $invoice->period = ['start' => $next->periodStart, 'end' => $next->periodEnd];
        }
        // Items of a subscription bring its period with them.
        foreach ($lines as $line) {
            $of = $line->item instanceof InvoiceItem ? $line->item->subscription : null;
            if ($of !== null) {
                $invoice->period = ['start' => $of->periodStart, 'end' => max($line->period()['end'], $invoice->period['end'])];
            }
        }

        return $invoice;
    }

    /**
     * A copy of a final invoice, which takes its place once it is final itself. Its items are new ones.
     *
     * Checked in Stripe test mode on 2026-12-30.
     *
     * @link https://docs.stripe.com/invoicing/invoice-edits
     *
     * @param  list<InvoiceLine>  $lines
     */
    public static function revisionOf(self $original, array $lines, ApiVersion $version): self
    {
        $invoice = new self($original->subscription, $original->customer, 'manual', $original->currency, $lines);
        foreach (['accountTaxIds', 'automaticTax', 'collectionMethod', 'customFields', 'defaultPaymentMethod', 'description', 'discounts', 'effectiveAt', 'footer', 'issuer', 'metadata', 'paymentMethodTypes', 'period', 'rendering', 'shippingCost', 'shippingDetails', 'shippingRate', 'statementDescriptor', 'taxRates', 'terms'] as $name) {
            $invoice->{$name} = $original->{$name};
        }
        $invoice->effectiveAt ??= $version->isBefore(ApiVersion::September2026) ? null : $original->finalizedAt; // Checked in Stripe test mode on 2026-12-30, on 13 API versions.
        $invoice->revises = $original;

        return $invoice;
    }

    /** When Stripe makes the draft final by itself. */
    public function finalizesAt(): ?int
    {
        return $this->isDraft() ? $this->finalizesAt ?? $this->nextAttemptAt : null;
    }

    /** The time has come that a request chose, or the hour is over. */
    public function reachFinalizing(): void
    {
        $this->nextAttemptAt = $this->finalizesAt();
        $this->finalizesAt = null;
    }

    /**
     * What the next invoice would be.
     *
     * @param  list<InvoiceLine>  $lines
     * @param  array{start: int, end: int}  $period
     */
    public static function preview(Subscription $subscription, Customer $customer, string $reason, array $lines, array $period, bool $isLater, ?int $from = null): self
    {
        $preview = new self($subscription, clone $customer, $reason, $subscription->currency, [], $period['start'], $period['end']);
        $preview->lines = $lines; // Without telling the items, which stay free for the real one.
        $preview->isPreview = $preview->isCollecting = true;
        $preview->isLater = $isLater;
        $preview->prorationDate = $from;
        $preview->nextAttemptAt = $isLater ? $period['end'] + self::HOUR : null;

        return $preview;
    }

    /**
     * What an invoice for the items that wait would be, for a customer without a subscription.
     *
     * @param  list<InvoiceLine>  $lines
     */
    public static function previewOfWaiting(Customer $customer, string $currency, array $lines): self
    {
        $preview = new self(null, clone $customer, 'upcoming', $currency, []);
        $preview->lines = $lines;
        $preview->isPreview = $preview->isCollecting = true;
        $preview->isLater = false;

        return $preview;
    }

    /**
     * What a request adds to a preview comes before what waits, and that before the periods. Checked in Stripe test mode on 2026-12-30.
     *
     * @param  list<InvoiceItem>  $new
     * @param  array<string, InvoiceItem>  $changed  By the ID of the item that each takes the place of.
     */
    public function addToPreview(array $new, array $changed): void
    {
        $lines = array_map(fn (InvoiceLine $line): InvoiceLine => $line->item instanceof InvoiceItem && isset($changed[$line->item->id]) ? InvoiceLine::ofItem($changed[$line->item->id]) : $line, $this->lines);
        $isNext = fn (InvoiceLine $line): bool => ! $line->item instanceof InvoiceItem || ! $line->item->isProration;
        $place = count($lines);
        foreach ($lines as $position => $line) {
            if ($isNext($line)) {
                $place = $position;
                break;
            }
        }
        array_splice($lines, $place, 0, array_map(InvoiceLine::ofItem(...), $this->subscription?->isClassic() ? array_reverse($new) : $new));
        $this->lines = $lines;
    }

    public function shownId(): string
    {
        return ($this->isPreview && $this->isUpcoming ? 'upcoming_' : '').$this->id;
    }

    /**
     * The last invoice of a subscription that would end now. It does not say what would be left of the balance.
     *
     * @param  list<InvoiceLine>  $lines
     */
    public static function previewOfEnd(Subscription $subscription, Customer $customer, array $lines): self
    {
        $preview = self::preview($subscription, $customer, 'upcoming', $lines, ['start' => $subscription->periodStart, 'end' => $subscription->now()], isLater: false);
        $preview->isLast = true;
        $preview->nextAttemptAt = $subscription->now() + self::HOUR; // Checked in Stripe test mode on 2026-12-30.

        return $preview;
    }

    public function isFirst(): bool
    {
        return $this->reason === 'subscription_create';
    }

    /** @return list<InvoiceLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function add(InvoiceItem $item): void
    {
        $line = InvoiceLine::ofItem($item);
        array_unshift($this->lines, $line);
        $this->take($line);
    }

    public function remove(InvoiceItem $item): void
    {
        $this->lines = array_values(array_filter($this->lines, fn (InvoiceLine $line): bool => $line->item !== $item));
        $item->invoice = null;
    }

    /** Frees its items, because it was never kept. */
    public function letGo(): void
    {
        foreach ($this->lines as $line) {
            if ($line->item instanceof InvoiceItem) {
                $line->item->invoice = null;
            }
        }
    }

    /** When it stopped being a draft. */
    public function finalizedAt(): ?int
    {
        return $this->finalizedAt;
    }

    private function take(InvoiceLine $line): void
    {
        if ($line->item instanceof InvoiceItem) {
            $line->item->takenBy($this);
        }
    }

    /** @var array<array-key, mixed>|null What sending it costs, when it was bought in Checkout. */
    public ?array $shippingCost = null;

    /** The shipping rate of that. */
    public ?Record $shippingRate = null;

    /** @var array<array-key, mixed>|null */
    public ?array $shippingDetails = null;

    public function total(): int
    {
        return $this->sums()->total + $this->shipping();
    }

    /**
     * With what automatic tax adds to it. Checked in Stripe test mode on 2026-12-31.
     *
     * @return array<array-key, mixed>|null
     */
    public function shippingWithTax(): ?array
    {
        $taxes = $this->shippingCost === null ? [] : $this->sums()->taxes[Sums::SHIPPING] ?? [];
        if ($this->shippingCost === null || $taxes === []) {
            return $this->shippingCost;
        }
        $added = array_sum(array_map(fn (array $tax): int => $tax['rate']->is('inclusive') ? 0 : $tax['amount'], $taxes));

        return array_replace($this->shippingCost, ['amount_tax' => array_sum(array_column($taxes, 'amount')), 'amount_total' => $this->shipping() + $added]);
    }

    private function shipping(): int
    {
        $amount = $this->shippingCost['amount_subtotal'] ?? 0;

        return is_int($amount) ? $amount : 0;
    }

    /** With the discounts and taxes of every line. */
    public function sums(): Sums
    {
        return Sums::of($this->lines, $this->discounts, $this->taxRates, automatic: $this->automaticTax, shipping: $this->shippingRate === null ? null : ['rate' => $this->shippingRate, 'amount' => $this->shipping()], credit: $this->credits(), isPreview: $this->isPreview && $this->subscription?->isClassic() === false);
    }

    /**
     * Stripe looks up where the customer is when the invoice changes and when it becomes final, and not when only the customer changes.
     *
     * Checked in Stripe test mode on 2026-12-29.
     */
    public function locate(): void
    {
        $this->automaticTax = $this->automaticTax?->at($this->customer, $this->defaultPaymentMethod ?? $this->subscription?->defaultPaymentMethod);
    }

    /** Whether it is a preview of what a subscription costs every time. It leaves the balance of the customer alone. */
    public bool $isRecurring = false;

    /** What the customer has to pay, after the balance that they had. */
    public function amountDue(): int
    {
        if ($this->isRecurring) {
            return max(0, $this->total());
        }

        return $this->settled === null ? max(0, $this->total() + $this->startingBalance()) : $this->settled['due'] - $this->creditedBefore + $this->returned;
    }

    /** What credit notes can still be for, also when the balance of the customer paid a part. Checked in Stripe test mode on 2026-12-31. */
    public function creditable(): int
    {
        return $this->total() - $this->creditedBefore - $this->creditedAfter;
    }

    /**
     * How much of a credit note is about money that nobody paid yet: what is left to pay, and then what the balance of the customer had paid.
     *
     * Checked in Stripe test mode on 2026-12-31.
     */
    public function creditedFirst(int $amount): int
    {
        $applied = $this->settled === null || $this->settled['starting'] >= 0 ? 0 : max(0, $this->total() - $this->settled['due'] - $this->returned);

        return $this->status === 'paid' ? 0 : min($amount, $this->rest() + $applied);
    }

    /**
     * @link https://docs.stripe.com/invoicing/integration/programmatic-credit-notes
     *
     * @return int What goes back to the balance of the customer.
     */
    public function credit(int $amount): int
    {
        if ($this->status === 'paid') {
            $this->creditedAfter += $amount;

            return 0;
        }
        // What was paid already goes back, and only the rest is no longer due. Checked in Stripe test mode on 2026-12-30.
        $before = $this->creditedFirst($amount);
        $returned = max(0, $before - $this->rest());
        $this->creditedBefore += $before;
        $this->returned += $returned;
        $this->creditedAfter += $amount - $before;
        // A payment that is no longer needed keeps its amount, also when the rest is too small to charge. Checked in Stripe test mode on 2026-12-29.
        $this->askForRest();

        return $returned;
    }

    /** Its own payment is only for what is left. */
    public function askForRest(): void
    {
        if ($this->payment !== null && $this->rest() > 0 && ! ChargeLimits::isTooSmall($this->rest(), $this->currency)) {
            $this->payment->amount = $this->rest();
        }
    }

    /** What the next invoice bills because this one is too small to charge. */
    public function carriedOver(): int
    {
        return max(0, $this->settled['ending'] ?? 0);
    }

    /** Whether the sum is something, but too small to charge. */
    public function isTooSmall(): bool
    {
        $sum = $this->total() + $this->startingBalance();

        return $sum > 0 && ChargeLimits::isTooSmall($sum, $this->currency);
    }

    /** What is left after a credit note or a payment of a part is too small to charge, so nobody has to pay it. */
    public function leaveIfTooSmall(bool $isPartPaid = false): int
    {
        $rest = $this->rest();
        if ($this->settled === null || ! ChargeLimits::isTooSmall($rest, $this->currency)) {
            return 0;
        }
        $this->settled['due'] -= $rest;
        $this->settled['ending'] += $isPartPaid ? $rest : 0; // A credit note leaves it as it was. Checked in Stripe test mode on 2026-12-30.

        return $rest;
    }

    /** Whether nothing was left to pay after its credit notes. */
    public function isCredited(): bool
    {
        return $this->creditedBefore > 0 && $this->rest() === 0;
    }

    /** How finalising it changes the balance of the customer. */
    public function balanceChange(): int
    {
        return $this->settled === null ? 0 : $this->settled['ending'] - $this->settled['starting'];
    }

    /** What the balance of the customer comes to is only stored when an invoice is finalised, and events compare what is stored. Checked in Stripe test mode on 2026-12-28. */
    public function withoutBalance(): self
    {
        $stored = clone $this;
        $stored->countsBalance = false;

        return $stored;
    }

    /** A credit only counts against something that costs money. */
    private function startingBalance(): int
    {
        return ! $this->countsBalance ? 0 : $this->settled['starting'] ?? ($this->isPreview && $this->total() <= 0 ? 0 : $this->customer->balanceIn($this->currency));
    }

    /**
     * The address that the customer gave for this invoice only.
     *
     * @param  array<array-key, mixed>|null  $address
     */
    public function billTo(?array $address): void
    {
        $this->customerThen['customer_address'] = $address;
    }

    /** The time for this invoice, which is that of its subscription. */
    public function now(): int
    {
        return $this->subscription?->now() ?? $this->customer->now();
    }

    /** @link https://docs.stripe.com/billing/invoices/subscription "Stripe waits one hour" before it finalises the invoice of a renewal. */
    public function collectLater(): void
    {
        $this->isCollecting = true;
        $this->nextAttemptAt = $this->now() + self::HOUR;
    }

    /**
     * The number and the amounts are now fixed. Too small an amount is not charged, but added to the balance.
     *
     * @link https://docs.stripe.com/invoicing/integration/workflow-transitions
     * @link https://docs.stripe.com/billing/customer/balance
     */
    public function finalize(): void
    {
        $this->locate();
        if ($this->automaticTax?->isLocated() === false) {
            throw new StripeFakeException("The invoice {$this->id} has automatic tax, and nobody knows where the customer {$this->customer->id} is. stripe-fake does not support that here. Give the customer an address.");
        }
        $this->finalizationError = null;
        $finalizedAt = $this->reason === 'manual' && ! $this->isApart ? $this->now() : $this->nextAttemptAt ?? $this->now();
        $this->credited = $this->customer->credits?->apply($this, $finalizedAt);
        $sum = $this->total() + $this->startingBalance();
        if (ChargeLimits::isTooLarge($sum)) {
            throw new StripeFakeException("The invoice {$this->id} comes to {$sum}, which is more than Stripe charges. What Stripe does with it here is not documented, so stripe-fake does not support it.");
        }
        $this->taxIdsThen = $this->taxIdsNow();
        $due = ChargeLimits::isTooSmall($sum, $this->currency) ? 0 : $sum;
        $this->settled = ['starting' => $this->startingBalance(), 'ending' => $sum - $due, 'due' => $due];
        $this->customerThen = $this->customerNow();
        $this->status = 'open';
        $this->number = $this->chosenNumber ?? $this->customer->nextInvoiceNumber(); // One that was chosen leaves the sequence alone.
        $this->finalizedAt = $finalizedAt;
        if (($this->rendering['pdf']['page_size'] ?? null) === 'auto') {
            $this->rendering['pdf'] = ['page_size' => 'letter']; // Whatever the country of the customer. Checked in Stripe test mode on 2026-12-30.
        }
        if ($this->revises?->dueDate !== null) {
            $this->dueDate = $finalizedAt + $this->revises->dueDate - $this->revises->created;
        }
        if ($this->reason !== 'manual' || $this->isApart) {
            $this->nextAttemptAt = null;
        }
        $this->subscription?->moveTo($this->finalizedAt);
    }

    public function planNextAttempt(Retries $retries): void
    {
        $this->nextAttemptAt = $this->payment?->isLegacyDebit === true ? null : $this->now() + $retries->gapAfter($this->attemptCount);
    }

    public function stopCollecting(): void
    {
        $this->isCollecting = false;
        $this->nextAttemptAt = $this->finalizesAt = null;
    }

    /**
     * How attempts are counted comes from Stripe test mode, checked on 2026-12-28. The first one counts, and what the customer does after it does not.
     *
     * @param  bool  $isApart  Whether a payment that was made apart from it paid what was left.
     */
    public function pay(bool $isApart = false): void
    {
        $this->status = 'paid';
        $this->isAwaited = false;
        if (! $this->isPaidElsewhere && ! $isApart) {
            $this->isAttempted = true;
            $this->attemptCount = $this->rest() === 0 || $this->isPaidInCheckout ? 0 : max(1, $this->attemptCount);
        }
        $this->stopCollecting();
        $this->paidAt = $this->now();
    }

    /** A bank debit has begun. That counts as the attempt, and nothing else happens until the bank answers. Checked in Stripe test mode on 2026-12-29. */
    public function await(): void
    {
        $this->isAwaited = true;
        $this->nextAttemptAt = null;
        if ($this->isPaidInCheckout) { // Stripe says so only after the page is complete, and does not count it.
            return;
        }
        $this->isAttempted = true;
        if ($this->payment?->processingSince === null) { // That of a saved blik, Pix or UPI only counts once it is paid. Checked in Stripe test mode on 2026-12-30.
            $this->attemptCount = max(1, $this->attemptCount);
        }
    }

    public function fail(): void
    {
        $this->isAwaited = false;
        $this->isAttempted = true;
        if ($this->payment?->isLegacyDebit === true) {
            $this->hadLegacyDebit = true; // Which does not count as an attempt.
        } else {
            $this->attemptCount = max(1, $this->attemptCount);
        }
    }

    /** @link https://docs.stripe.com/api/invoices/void */
    public function void(): void
    {
        $this->status = 'void';
        $this->stopCollecting();
        $this->voidedAt = $this->now();
    }

    /** @link https://docs.stripe.com/api/invoices/mark_uncollectible */
    public function giveUp(): void
    {
        $this->status = 'uncollectible';
        $this->stopCollecting();
        $this->givenUpAt = $this->now();
    }

    /**
     * Newer API versions show this only when a request asks for it with expand.
     *
     * @link https://docs.stripe.com/api/invoice-payment/object
     *
     * @return array<string, mixed>
     */
    public function payments(ApiVersion $version): array
    {
        return ['object' => 'list', 'data' => array_map(fn (Record $payment): array => $payment->toArray($version), $this->paidWith()), 'has_more' => false, 'url' => '/v1/invoices/payments'];
    }

    /** @return list<Record> The newest first. */
    public function paidWith(): array
    {
        $all = array_values(array_filter([...array_map(fn (InvoiceAttachment $one): Record => $one->toRecord($this), array_reverse($this->attachments)), $this->ownPayment()]));
        usort($all, fn (Record $one, Record $other): int => $other->created <=> $one->created);

        return $all;
    }

    /** @var list<InvoiceAttachment> Payments that were made apart from it, oldest first. */
    private array $attachments = [];

    /** @return list<InvoiceAttachment> */
    public function attachments(): array
    {
        return $this->attachments;
    }

    public function attach(InvoiceAttachment $attachment): void
    {
        $this->attachments[] = $attachment;
    }

    /** What happened to one of them since. */
    public function changeAttachment(InvoiceAttachment $changed): void
    {
        $this->attachments = array_map(fn (InvoiceAttachment $one): InvoiceAttachment => $one->id === $changed->id ? $changed : $one, $this->attachments);
    }

    /** What payments that were made apart from it paid so far. */
    public function paidApart(): int
    {
        return array_sum(array_map(fn (InvoiceAttachment $one): int => $one->status === 'paid' ? $one->amount : 0, $this->attachments));
    }

    /** What payment records paid of it. Their money did not go through Stripe. */
    public function paidWithoutStripe(): int
    {
        return array_sum(array_map(fn (InvoiceAttachment $one): int => $one->paidElsewhere(), $this->attachments));
    }

    /** What its own payment is for: what others have not paid. */
    public function rest(): int
    {
        return max(0, $this->amountDue() - $this->paidApart());
    }

    /** Whether others paid all of it, so that nobody needs its own payment any more. */
    public function isPaidApart(): bool
    {
        return $this->isPaidElsewhere || ($this->paidApart() > 0 && $this->rest() === 0);
    }

    /** How its payment pays for it. @link https://docs.stripe.com/api/invoice-payment/object */
    private function ownPayment(): ?Record
    {
        $isReplaced = $this->isPaidApart();

        return $this->payment === null ? null : new Record('invoice_payment', $this->paymentId, $this->account, [
            'amount_paid' => $this->status === 'paid' && ! $isReplaced ? $this->rest() : null,
            'amount_requested' => $isReplaced ? $this->payment->amount : $this->rest(),
            'currency' => $this->currency,
            'invoice' => $this->id,
            'is_default' => ! $isReplaced,
            'livemode' => false,
            'payment' => ['payment_intent' => $this->payment->id, 'type' => 'payment_intent'],
            'status' => $isReplaced ? 'canceled' : (['paid' => 'paid', 'void' => 'canceled'][$this->status] ?? 'open'),
            'status_transitions' => $isReplaced ? ['canceled_at' => $this->paidAt, 'paid_at' => null] : ['canceled_at' => $this->voidedAt, 'paid_at' => $this->paidAt],
        ], $this->finalizedAt);
    }

    /** The payment of its own that paid for it, for the event about that. */
    public function ownPaid(): ?Record
    {
        $payment = $this->ownPayment();

        return $payment?->text('status') === 'paid' ? $payment : null;
    }

    /**
     * What the browser needs to pay. Shown only when a request asks for it with expand.
     *
     * @link https://docs.stripe.com/api/invoices/object#invoice_object-confirmation_secret
     *
     * @return array<string, string>|null
     */
    public function confirmationSecret(): ?array
    {
        return $this->payment === null ? null : ['client_secret' => $this->payment->clientSecret(), 'type' => 'payment_intent'];
    }

    /** @return array<string, mixed> */
    private function customerNow(): array
    {
        return [
            'customer' => $this->customer->id,
            'customer_address' => $this->customer->address,
            'customer_email' => $this->customer->email,
            'customer_name' => $this->customer->name,
            'customer_phone' => $this->customer->phone,
            'customer_shipping' => $this->customer->shipping,
            'customer_tax_exempt' => $this->customer->taxExempt,
        ];
    }

    /** Only one that never had a number can be deleted. */
    public function isDraft(): bool
    {
        return $this->status === 'draft';
    }

    /**
     * @link https://docs.stripe.com/api/invoices/object
     *
     * @return array<string, mixed>
     */
    public function toArray(ApiVersion $version): array
    {
        if ($this->isDeleted) {
            return ['id' => $this->id, 'object' => 'invoice', 'deleted' => true];
        }
        $isOlder = $version->isBefore(ApiVersion::March2025);
        $isNameless = $this->isPreview && ! $this->isKept;
        $isDraft = $this->status === 'draft';
        $terms = $this->connectTerms();
        $due = $this->amountDue();
        // The older API version does not count what was paid elsewhere. Checked in Stripe test mode on 2026-12-28.
        $paid = ($this->status === 'paid' ? $due : $this->paidApart()) - ($isOlder ? $this->paidWithoutStripe() : 0);
        $sums = $this->sums();
        $total = $this->total();
        $discounts = array_map(fn (array $one): array => ['amount' => $one['amount'], 'discount' => $one['discount']->id], $sums->totalDiscounts());
        $taxes = $sums->totalTaxes();
        $credits = array_merge(...array_values(array_map(Credits::show(...), $sums->credits)));

        $invoice = Specification::only('invoice', [
            'id' => $this->shownId(),
            'object' => 'invoice',
            'account_country' => null, // The country and name of your business.
            'account_name' => null,
            'account_tax_ids' => $this->accountTaxIds,
            'amount_due' => $due,
            'amount_paid' => $paid,
            'amount_remaining' => $due - $paid,
            'amount_shipping' => $this->shipping(),
            'application' => $this->account === null ? null : Accounts::APPLICATION,
            'attempt_count' => $this->attemptCount,
            'attempted' => $this->isAttempted,
            'auto_advance' => $this->isCollecting && ($this->isLater || $this->isLast),
            'automatic_tax' => AutomaticTax::show($this->automaticTax, $this->taxStoppedFor, $this->lines === []),
            'billing_reason' => $this->reason,
            'collection_method' => $this->collectionMethod,
            'created' => $this->created,
            'currency' => $this->currency,
            'custom_fields' => $this->customFields,
            ...($isDraft || $this->customerThen === [] ? $this->customerNow() : $this->customerThen),
            'customer_tax_ids' => $isDraft ? $this->taxIdsNow() : $this->taxIdsThen,
            'default_payment_method' => $this->defaultPaymentMethod,
            'default_source' => $this->defaultSource,
            'default_tax_rates' => TaxRates::show($this->taxRates, $version),
            'description' => $this->description,
            'discounts' => array_column($this->discounts, 'id'),
            'due_date' => $this->dueDate,
            'effective_at' => $this->effectiveAt ?? $this->finalizedAt,
            'ending_balance' => $this->isLast ? null : ($this->isPreview ? min(0, ($this->isRecurring ? 0 : $total) + $this->startingBalance()) : $this->settled['ending'] ?? null),
            'footer' => $this->footer,
            'from_invoice' => $this->revises === null ? null : ['action' => 'revision', 'invoice' => $this->revises->id],
            ...($isNameless ? [] : [
                'hosted_invoice_url' => $isDraft ? null : "https://invoice.stripe.com/i/{$this->id}",
                'invoice_pdf' => $isDraft ? null : "https://pay.stripe.com/invoice/{$this->id}/pdf",
            ]),
            'last_finalization_error' => $this->finalizationError === null ? null : StripeError::explained($this->finalizationError),
            'latest_revision' => $this->latestRevision,
            'lines' => [
                'object' => 'list',
                'data' => array_map(fn (InvoiceLine $line): array => $line->toArray($this, $version, $sums), $this->lines),
                'has_more' => false,
                'total_count' => count($this->lines), // Its specification does not have it. Checked in Stripe test mode on 2026-12-31.
                'url' => "/v1/invoices/{$this->shownId()}/lines",
            ],
            'livemode' => false,
            'metadata' => (object) $this->metadata,
            'next_payment_attempt' => $this->isSent() ? null : $this->nextAttemptAt,
            'number' => $this->number ?? $this->chosenNumber,
            'on_behalf_of' => $this->terms->onBehalfOf,
            'payment_settings' => ['default_mandate' => $this->defaultMandate, 'payment_method_options' => BillingOptions::show($this->billingOptions, PaymentTypes::optionsOfInvoice($this->bankTransfer, $this->cardOptions)), 'payment_method_types' => $this->paymentMethodTypes],
            'period_end' => $this->period['end'],
            'period_start' => $this->period['start'],
            'post_payment_credit_notes_amount' => $this->creditedAfter,
            'pre_payment_credit_notes_amount' => $this->creditedBefore,
            'receipt_number' => null,
            'rendering' => $this->rendering,
            'shipping_cost' => $this->shippingWithTax(),
            'shipping_details' => $this->shippingDetails,
            'starting_balance' => $this->startingBalance(),
            'statement_descriptor' => $this->statementDescriptor,
            'status' => $this->status,
            'status_transitions' => ['finalized_at' => $this->finalizedAt, 'marked_uncollectible_at' => $this->givenUpAt, 'paid_at' => $this->paidAt, 'voided_at' => $this->voidedAt],
            'subtotal' => $sums->subtotal,
            'subtotal_excluding_tax' => $sums->subtotal - $sums->itemized - $sums->inside(),
            'test_clock' => $this->customer->clock?->id,
            'total' => $total,
            'total_discount_amounts' => $discounts,
            'total_excluding_tax' => $total - $sums->tax(),
            'webhooks_delivered_at' => $this->isPreview ? null : $this->created,
            // A percentage counts once the invoice is final, and what was asked for also when it is more than the total. Checked in Stripe test mode on 2026-12-31.
            'application_fee_amount' => $this->terms->fee ?? ($isDraft && ! $this->isPreview ? null : $terms->fee),
            'charge' => $this->isPaidElsewhere ? null : $this->payment?->latestCharge?->id,
            'discount' => count($this->discounts) === 1 ? $this->discounts[0]->toArray($version) : null, // Null with several. Checked in Stripe test mode on 2026-12-29.
            // https://docs.stripe.com/api/invoices/object?api-version=2024-06-20#invoice_object-subscription_proration_date
            ...($this->isPreview && $this->prorationDate !== null ? ['subscription_proration_date' => $this->prorationDate] : []),
            'paid' => $this->status === 'paid',
            'paid_out_of_band' => $this->isPaidElsewhere,
            'payment_intent' => $this->isPaidElsewhere || $this->isCredited() ? null : $this->payment?->id,
            'quote' => $this->quote,
            'subscription' => $this->isApart ? null : $this->subscription?->id,
            'subscription_details' => ['metadata' => $this->subscription === null || $this->isApart ? null : (object) $this->subscriptionMetadata],
            'tax' => $taxes === [] ? null : $sums->tax(),
            'total_tax_amounts' => InvoiceLine::taxAmounts($taxes),
            'transfer_data' => $terms->destination === null ? null : ['amount' => $isDraft && ! $this->isPreview ? $this->terms->amount : $terms->amount, 'destination' => $terms->destination],
            'amount_overpaid' => $this->overpaid,
            ...($this->givenUpFor === null || $this->status !== 'uncollectible' ? [] : ['status_details' => ['uncollectible' => ['reason' => $this->givenUpFor]]]),
            'automatically_finalizes_at' => $this->isPreview ? null : $this->finalizesAt(),
            'customer_account' => null,
            'issuer' => $this->issuer,
            ...($this->thresholdReason === null ? [] : ['threshold_reason' => $this->thresholdReason]),
            'parent' => $this->quote !== null ? ['quote_details' => ['quote' => $this->quote], 'subscription_details' => null, 'type' => 'quote_details'] : ($this->subscription === null || $this->isApart ? null : [
                'quote_details' => null,
                'subscription_details' => ['metadata' => (object) $this->subscriptionMetadata, 'subscription' => $this->subscription->id, ...($this->prorationDate !== null ? ['subscription_proration_date' => $this->prorationDate] : [])],
                'type' => 'subscription_details',
            ]),
            'total_pretax_credit_amounts' => [...array_map(fn (array $one): array => $one + ['type' => 'discount'], $discounts), ...$credits],
            'total_taxes' => InvoiceLine::taxes($taxes),
        ], $version);

        // An invoice that does not exist yet has none of these. Checked in Stripe test mode on 2026-12-29.
        return $isNameless ? array_diff_key($invoice, ['id' => 1, 'auto_advance' => 1, 'hosted_invoice_url' => 1, 'invoice_pdf' => 1]) : $invoice;
    }
}
