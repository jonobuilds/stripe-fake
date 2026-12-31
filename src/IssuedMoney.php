<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The money that issued cards spend: the Issuing balance of the account, or the financial account of the card.
 *
 * A test that never gave the Issuing balance any money has all it needs, and sees no balance transactions. Once there was any, a purchase
 * without enough of it is declined. A financial account always counts.
 *
 * What a card does to its financial account is compared in tests/Contract. The Issuing balance follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/issuing/funding/balance
 * @link https://docs.stripe.com/issuing/purchases/transactions
 */
final readonly class IssuedMoney implements Endpoints
{
    private const INSTRUCTIONS = 'POST /v1/issuing/funding_instructions';

    private const FUND = 'POST /v1/test_helpers/issuing/fund_balance';

    /** The bank accounts of the documentation, by currency. */
    private const BANKS = [
        'eur' => ['country' => 'DE', 'type' => 'eu_bank_transfer', 'financial_addresses' => [[
            'iban' => ['account_holder_name' => 'Stripe Technology Europe Limited', 'bic' => 'SXPYDEHH', 'country' => 'DE', 'iban' => 'DE00000000000000000001'],
            'supported_networks' => ['sepa'],
            'type' => 'iban',
        ]]],
        'gbp' => ['country' => 'GB', 'type' => 'gb_bank_transfer', 'financial_addresses' => [[
            'sort_code' => ['account_holder_name' => 'Stripe Payments UK Limited', 'sort_code' => '000000', 'account_number' => '00000000'],
            'supported_networks' => ['bacs', 'fps'],
            'type' => 'sort_code',
        ]]],
    ];

    public function __construct(private Library $library, private Balance $balance, private Treasury $treasury, private TreasuryFlows $flows) {}

    /**
     * Stripe's OpenAPI specification does not have these two, so the fake reads their parameters by itself.
     *
     * @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response>
     */
    public function routes(): array
    {
        return [
            self::INSTRUCTIONS => function (RecordedRequest $request, ApiVersion $version): Response {
                $given = self::read($request, ['bank_transfer', 'currency', 'funding_type']);
                $bank = $given['bank_transfer'] ?? throw StripeError::missingParameter('bank_transfer');
                if (($given['funding_type'] ?? throw StripeError::missingParameter('funding_type')) !== 'bank_transfer') {
                    throw StripeError::refusedValue('The funding_type can only be bank_transfer.', 'funding_type');
                }
                $currency = self::currency($given, $request);
                if (! is_array($bank) || ($bank['type'] ?? null) !== self::BANKS[$currency]['type']) {
                    throw StripeError::refusedValue("The type of bank transfer for {$currency} is ".self::BANKS[$currency]['type'].'.', 'bank_transfer[type]');
                }

                return self::instructions($currency);
            },
            self::FUND => function (RecordedRequest $request, ApiVersion $version): Response {
                $given = self::read($request, ['amount', 'currency']);
                $amount = $given['amount'] ?? throw StripeError::missingParameter('amount');
                if (! is_string($amount) || preg_match('/^[1-9][0-9]{0,17}$/', $amount) !== 1) {
                    throw StripeError::notAnInteger('amount');
                }
                $currency = self::currency($given, $request);
                $this->balance->add(Id::make('txn'), 'topup', null, (int) $amount, $currency, null, $request->account(), true, balance: Balance::ISSUING);

                return self::instructions($currency);
            },
        ];
    }

    /** Whether a card can spend this much more. */
    public function has(Record $card, int $amount): bool
    {
        $account = $this->accountOf($card);
        if ($account !== null) {
            return $amount <= $this->treasury->cash($account);
        }

        return ! $this->balance->isKept(Balance::ISSUING, $card->account) || $amount <= $this->balance->in((string) $card->text('currency'), 'available', $card->account, Balance::ISSUING);
    }

    /** The financial account that a card spends from, or null when it spends from the Issuing balance. */
    public function accountOf(Record $card): ?Record
    {
        $id = $card->text('financial_account');

        return $id === null ? null : $this->treasury->account($id, $card->account);
    }

    /**
     * Holds money for a purchase, or lets it go again.
     *
     * @param  int  $amount  What is held more. Less than zero lets it go.
     */
    public function hold(Record $authorization, int $amount): void
    {
        $card = $authorization->values['card'];
        $held = $authorization->values['_held'] ?? 0;
        $held = is_int($held) ? $held : 0;
        $amount = max($amount, -$held); // It cannot let go of more than it held.
        if (! $card instanceof Record || $amount === 0) {
            return;
        }
        $authorization->values['_held'] = $held + $amount;
        $what = $amount > 0 ? 'issuing_authorization_hold' : 'issuing_authorization_release';
        $account = $this->accountOf($card);
        if ($account === null) {
            if ($this->balance->isKept(Balance::ISSUING, $card->account)) {
                $authorization->values['balance_transactions'] = [...$authorization->map('balance_transactions'), $this->enter($what, $authorization, -$amount)];
            }

            return;
        }
        $impact = ['cash' => -$amount, 'outbound_pending' => $amount];
        $treasury = $authorization->map('treasury');
        $transaction = $treasury['transaction'] ?? null;
        if (! is_string($transaction)) {
            $transaction = $this->treasury->begin($account, 'issuing_authorization', $authorization->id, -$amount, self::describe($card, 'Authorization', $authorization), 'open', $impact, $what);
            $this->treasury->attach($transaction, $authorization);
        } elseif ($held + $amount === 0) { // "Transactions transition to void when the amount is zero"
            $this->treasury->adjust($transaction, -$amount);
            $this->treasury->end($transaction, $what, 'void', $impact, $account);
        } else {
            $this->treasury->adjust($transaction, -$amount);
            $this->treasury->enter($transaction, $account, $what, $impact);
        }
        $authorization->values['treasury'] = ['received_credits' => [], 'received_debits' => [], ...$treasury, 'transaction' => $transaction];
    }

    /** The money of a purchase or a refund moves. */
    public function move(Record $transaction, Record $card, ?Record $authorization): void
    {
        $amount = $transaction->number('amount');
        $account = $this->accountOf($card);
        if ($account === null) {
            if ($this->balance->isKept(Balance::ISSUING, $card->account)) {
                $transaction->values['balance_transaction'] = $this->enter('issuing_transaction', $transaction, $amount)->id;
            }

            return;
        }
        $isDebit = $transaction->text('type') === 'capture';
        $details = ['billing_details' => ['address' => TreasuryFlows::NO_ADDRESS, 'email' => null, 'name' => null], 'issuing_card' => $card->id, 'type' => 'issuing_card'];
        $linked = ['issuing_authorization' => $authorization?->id, 'issuing_transaction' => $transaction->id];
        $flow = $isDebit
            ? $this->flows->debit($account, -$amount, self::seller($transaction), 'card', $details, $linked, says: self::describe($card, 'Purchase', $transaction))
            : $this->flows->credit($account, $amount, self::seller($transaction), 'card', $details, $linked, says: self::describe($card, 'Refund', $transaction));
        $transaction->values['treasury'] = ['received_credit' => $isDebit ? null : $flow->id, 'received_debit' => $isDebit ? $flow->id : null];
        if ($authorization !== null) {
            $treasury = $authorization->map('treasury') + ['received_credits' => [], 'received_debits' => [], 'transaction' => null];
            $list = $isDebit ? 'received_debits' : 'received_credits';
            $treasury[$list] = [...(is_array($treasury[$list]) ? $treasury[$list] : []), $flow->id];
            $authorization->values['treasury'] = $treasury;
        }
    }

    /** An application disputes a purchase. Its financial account shows that at once. Checked in Stripe test mode on 2026-12-31. */
    public function askBack(Record $dispute, Record $card): void
    {
        $treasury = $dispute->map('treasury');
        $debit = is_string($treasury['received_debit'] ?? null) ? $this->library->record('treasury.received_debit', $treasury['received_debit'], $dispute->account) : null;
        if ($debit !== null && $this->accountOf($card) !== null) {
            $dispute->values['treasury'] = [...$treasury, 'debit_reversal' => $this->flows->disputes($debit, $dispute)->id];
        }
    }

    /** The card network decided about a dispute. */
    public function giveBack(Record $dispute, Record $card, bool $isWon): void
    {
        $reversal = $this->library->record('treasury.debit_reversal', is_string($id = $dispute->map('treasury')['debit_reversal'] ?? null) ? $id : '', $dispute->account);
        if ($reversal !== null) {
            $purchase = $this->library->record('issuing.transaction', $dispute->text('transaction') ?? '', $dispute->account);
            $this->flows->decides($reversal, $isWon, $purchase === null ? '' : self::describe($card, 'Dispute', $purchase));
        } elseif ($isWon && $this->accountOf($card) === null && $this->balance->isKept(Balance::ISSUING, $card->account)) {
            $dispute->values['balance_transactions'] = [$this->enter('issuing_dispute', $dispute, $dispute->number('amount'))];
        }
    }

    private function enter(string $type, Record $source, int $amount): Record
    {
        return $this->balance->add(Id::make('txn'), $type, $source->id, $amount, (string) $source->text('currency'), null, $source->account, true, balance: Balance::ISSUING);
    }

    /** Such as "Jenny Rosen (4242) | Purchase | Rocket Rides | Bakeries". Checked in Stripe test mode on 2026-12-31. */
    private static function describe(Record $card, string $what, Record $of): string
    {
        $seller = $of->map('merchant_data');
        $holder = $card->values['cardholder'];

        return ($holder instanceof Record ? $holder->text('name') : '')." ({$card->text('last4')}) | {$what} | ".(is_string($seller['name'] ?? null) ? $seller['name'] : '').' | '.(self::category($seller['category'] ?? null)[1] ?? '');
    }

    private static function seller(Record $of): string
    {
        $name = $of->map('merchant_data')['name'] ?? null;

        return is_string($name) ? $name : 'Card purchase';
    }

    /** @return array{string, string}|null The code of a category of sellers, and its name. */
    public static function category(mixed $category): ?array
    {
        /** @var array<string, array{string, string}> $all */
        $all = require __DIR__.'/merchant-categories.php';

        return is_string($category) ? $all[$category] ?? null : null;
    }

    /**
     * @param  list<string>  $known
     * @return array<string, mixed>
     */
    private static function read(RecordedRequest $request, array $known): array
    {
        foreach (array_keys($request->params) as $name) {
            if (! in_array($name, $known, true)) {
                throw StripeError::unknownParameter((string) $name);
            }
        }

        return Library::named($request->params);
    }

    /** @param  array<string, mixed>  $given */
    private static function currency(array $given, RecordedRequest $request): string
    {
        $currency = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : throw StripeError::missingParameter('currency');

        return isset(self::BANKS[$currency]) ? $currency : throw StripeError::refusedValue('Stripe takes bank transfers to an Issuing balance in eur and gbp only. Use a top-up for another currency.', 'currency');
    }

    private static function instructions(string $currency): Response
    {
        return new Response(200, ['object' => 'funding_instructions', 'bank_transfer' => self::BANKS[$currency], 'currency' => $currency, 'funding_type' => 'bank_transfer', 'livemode' => false]);
    }
}
