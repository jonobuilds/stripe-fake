<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What changed the balance of an account, with everything that a financial report of Stripe can say about it.
 *
 * Which object fills which column was read in real reports of Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/reports/report-types
 */
final class ReportRows
{
    private const BRANDS = ['amex' => 'American Express', 'cartes_bancaires' => 'Cartes Bancaires', 'diners' => 'Diners Club', 'discover' => 'Discover', 'eftpos_au' => 'EFTPOS Australia', 'jcb' => 'JCB', 'mastercard' => 'MasterCard', 'unionpay' => 'UnionPay', 'visa' => 'Visa'];

    private const ADDRESS = ['city', 'country', 'line1', 'line2', 'postal_code', 'state'];

    /** @var array<string, array<string, mixed>|null> What was read already. */
    private array $read = [];

    /** @var array<string, array<string, string>> The invoice of each payment, for each account. */
    private array $invoices = [];

    /** @param  list<string|null>  $accounts  The accounts that the report is about, with null for your own. */
    public function __construct(private readonly Library $library, private readonly array $accounts) {}

    /** @return list<Record> The balance transactions, oldest first. */
    public function transactions(): array
    {
        $all = [];
        foreach ($this->accounts as $account) {
            $all = [...$all, ...array_values(array_filter($this->library->records('balance_transaction', $account), fn (Record $one): bool => $one->text('balance_type') === Balance::PAYMENTS))];
        }
        usort($all, fn (Record $one, Record $other): int => [$one->created, $one->id] <=> [$other->created, $other->id]);

        return $all;
    }

    /** "If payouts are automatic, when the payout was made available, and otherwise when it was created." */
    public function effectiveAt(Record $transaction): int
    {
        return $transaction->text('reporting_category') === 'payout' && $this->isAutomatic($transaction) ? $transaction->number('available_on') : $transaction->created;
    }

    private function isAutomatic(Record $transaction): bool
    {
        return ($this->find('payout', (string) $transaction->text('source'), $transaction->account)['automatic'] ?? null) === true;
    }

    /** When the automatic payout left that a transaction is in, or null when it is in none. */
    public function paidOutAt(Record $transaction): ?int
    {
        $payout = $transaction->text('payout');
        $own = $payout === null ? null : $this->library->record('balance_transaction', (string) $this->library->record('payout', $payout, $transaction->account)?->text('balance_transaction'), $transaction->account);

        return $own?->number('available_on');
    }

    /**
     * Every column about one transaction. Those with a date have a Unix timestamp still, and those with money an amount in the smallest unit.
     *
     * @return array<string, mixed>
     */
    public function about(Record $transaction): array
    {
        $account = $transaction->account;
        $source = (string) $transaction->text('source');
        $category = (string) $transaction->text('reporting_category');
        $currency = (string) $transaction->text('currency');
        $refund = str_starts_with($source, 're_') || str_starts_with($source, 'pyr_') ? $this->find('refund', $source, $account) : [];
        $dispute = $this->find('dispute', $source, $account);
        $transfer = $this->find('transfer', $source, $account);
        $fee = $this->find('application_fee', $source, $account);
        $payout = $this->find('payout', $source, $account);
        $charge = $this->find('charge', self::text($refund, 'charge') ?? self::text($dispute, 'charge') ?? self::text($transfer, 'source_transaction') ?? self::text($fee, 'originating_transaction') ?? $source, $account);
        $details = Tree::map($charge, 'payment_method_details');
        $type = self::text($details, 'type');
        $card = $type === null || ! str_starts_with($type, 'card') ? [] : Tree::map($details, $type);
        $payment = self::text($charge, 'payment_intent');
        $customer = $this->find('customer', self::text($charge, 'customer') ?? '', $account);
        $invoice = $this->find('invoice', $this->invoiceOf($payment, $account) ?? '', $account);
        $isPaid = in_array($category, ['charge', 'dispute', 'partial_capture_reversal', 'refund'], true) && $charge !== [];
        $paidOutAt = $this->paidOutAt($transaction);
        $paidOut = $this->find('payout', $transaction->text('payout') ?? '', $account);
        $connected = self::text($transfer, 'destination') ?? self::text($fee, 'account') ?? self::text($payout, 'destination');
        $other = $connected === null ? null : $this->library->onAnyAccount('account', $connected);

        return [
            'automatic_payout_effective_at' => $paidOutAt,
            'automatic_payout_id' => $transaction->text('payout'),
            'available_on' => $transaction->number('available_on'),
            'balance_transaction_id' => $transaction->id,
            'balance_type' => $transaction->text('balance_type'),
            'card_brand' => self::BRANDS[self::text($card, 'brand') ?? ''] ?? null,
            'card_country' => self::text($card, 'country'),
            'card_funding' => self::text($card, 'funding'),
            'card_network' => self::text($card, 'network'),
            'charge_created' => $charge['created'] ?? null,
            'charge_id' => self::text($charge, 'id'),
            'connected_account' => $account,
            'connected_account_country' => $other?->text('country'),
            'connected_account_direct_charge_id' => self::text($fee, 'charge'),
            'connected_account_id' => $connected,
            'connected_account_name' => $other === null ? null : self::text(Tree::map($other->values, 'business_profile'), 'name'),
            'country' => self::text($card, 'country'),
            'created' => $transaction->created,
            'currency' => $currency,
            'customer_description' => self::text($customer, 'description'),
            'customer_email' => self::text($customer, 'email'),
            'customer_facing_amount' => $isPaid ? $transaction->number('amount') : null,
            'customer_facing_currency' => $isPaid || in_array($category, ['charge_failure', 'dispute_reversal', 'refund_failure'], true) ? $currency : null,
            'customer_id' => self::text($charge, 'customer'),
            'customer_name' => self::text($customer, 'name'),
            'description' => $transaction->text('description'),
            'destination_payment_id' => self::text($transfer, 'destination_payment'),
            'dispute_reason' => self::text($dispute, 'reason'),
            'fee' => $transaction->number('fee'),
            'fee_net_of_withheld_tax' => $transaction->number('fee'),
            'gross' => $transaction->number('amount'),
            'invoice_id' => self::text($invoice, 'id'),
            'invoice_number' => self::text($invoice, 'number'),
            'is_link' => $charge === [] && $payout === [] ? null : ($card !== [] && Tree::map($card, 'wallet') !== [] && self::text(Tree::map($card, 'wallet'), 'type') === 'link') || $type === 'link',
            'is_managed_payments' => false,
            'net' => $transaction->number('net'),
            'payment_intent_id' => $payment,
            'payment_method_type' => $type,
            'reporting_category' => $category,
            'source_id' => $transaction->text('source'),
            'statement_descriptor' => self::text($charge, 'calculated_statement_descriptor'),
            'subscription_id' => self::text(Tree::map($invoice, 'parent.subscription_details'), 'subscription'),
            'trace_id' => $paidOut === [] ? null : self::text(Tree::map($paidOut, 'trace_id'), 'value'),
            'trace_id_status' => $paidOut === [] ? null : self::text(Tree::map($paidOut, 'trace_id'), 'status'),
            'withheld_tax' => 0,
            ...self::address('card_address', Tree::map($charge, 'billing_details.address')),
            ...self::address('customer_address', Tree::map($customer, 'address')),
            ...self::address('customer_shipping_address', Tree::map($customer, 'shipping.address')),
            ...self::address('shipping_address', Tree::map($charge, 'shipping.address')),
            '_payment_metadata' => Tree::map($charge, 'metadata'),
            '_refund_metadata' => Tree::map($refund, 'metadata'),
            '_transfer_metadata' => Tree::map($transfer, 'metadata'),
        ];
    }

    /**
     * An object as Stripe shows it in its newest version, or nothing.
     *
     * @return array<string, mixed>
     */
    public function find(string $kind, string $id, ?string $account): array
    {
        if ($id === '') {
            return [];
        }
        $found = $this->library->find($kind, $id, $account);

        return $this->read["{$kind} {$id}"] ??= $found === null ? [] : Library::show($found, ApiVersion::newest());
    }

    private function invoiceOf(?string $payment, ?string $account): ?string
    {
        if (! isset($this->invoices[(string) $account])) {
            $this->invoices[(string) $account] = [];
            foreach ($this->library->all('invoice_payment', $account) as $paid) {
                $paid = Library::show($paid, ApiVersion::newest());
                $by = self::text(Tree::map($paid, 'payment'), 'payment_intent');
                $invoice = self::text($paid, 'invoice');
                if ($by !== null && $invoice !== null) {
                    $this->invoices[(string) $account][$by] = $invoice;
                }
            }
        }

        return $payment === null ? null : $this->invoices[(string) $account][$payment] ?? null;
    }

    /**
     * @param  array<array-key, mixed>  $address
     * @return array<string, mixed>
     */
    private static function address(string $name, array $address): array
    {
        $columns = [];
        foreach (self::ADDRESS as $part) {
            $columns["{$name}_{$part}"] = $address[$part] ?? null;
        }

        return $columns;
    }

    /** @param  array<array-key, mixed>  $values */
    private static function text(array $values, string $name): ?string
    {
        return is_string($values[$name] ?? null) ? $values[$name] : null;
    }
}
