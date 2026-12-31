<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Money that leaves Stripe for a bank account, on your own account and on connected ones.
 *
 * Creating, changing and paying one was compared with Stripe test mode on 2026-12-28. Cancelling, reversing and failing follow the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/payouts
 */
final readonly class Payouts implements Deadlines, Endpoints
{
    private const PATH = '/v1/payouts';

    /** How many seconds a payout to a test bank account that fails took in Stripe test mode on 2026-12-30, at most. */
    private const REFUSED_AFTER = 10;

    /** Stripe pays these out without their last two digits. https://docs.stripe.com/currencies#special-cases */
    private const HUNDREDS = ['huf', 'twd'];

    private const STATUSES = ['canceled', 'failed', 'in_transit', 'paid', 'pending'];

    public function __construct(private Library $library, private Events $events, private Balance $balance, private Treasury $treasury, private TreasuryFlows $flows) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => $this->list(...),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'POST '.self::PATH.'/{id}/cancel' => $this->cancel(...),
            'POST '.self::PATH.'/{id}/reverse' => $this->reverse(...),
        ];
    }

    /** @link https://docs.stripe.com/api/payouts/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $balance = TopUps::balance($request, 'source_balance');
        $given = Input::read($request->without('source_balance'), $version, 'POST '.self::PATH);
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : 0;
        if ($amount < 1) {
            throw StripeError::notAnInteger('amount');
        }
        if (isset($given['payout_method'])) {
            // The ones that Global Payouts makes belong to a financial account. Checked in Stripe test mode on 2026-12-31.
            throw StripeError::noSuch(400, 'payout_method', is_string($given['payout_method']) ? $given['payout_method'] : '', 'payout_method');
        }
        $account = $request->account();
        $currency = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : '';
        if (in_array($currency, self::HUNDREDS, true) && $amount % 100 !== 0) { // Checked in Stripe test mode on 2026-12-31.
            throw StripeError::rule('Invalid amount. Payout amounts for currency '.strtoupper($currency).' must be evenly divisible by 100. See https://stripe.com/docs/currencies#special-cases for more information.');
        }
        $owner = $account === null ? null : $this->library->onAnyAccount('account', $account);
        if ($owner !== null && ExternalAccounts::all($this->library, $account) === []) {
            $this->bank(null, $currency, $account); // Only an account without any hears of that first. Checked in Stripe test mode on 2026-12-31.
        }
        if (! isset($given['destination']) && $amount > $this->balance->in($currency, 'available', $account, $balance)) {
            throw StripeError::tooLittleBalance(); // Before it looks for a bank account. Checked in Stripe test mode on 2026-12-31.
        }
        $bank = $this->bank(is_string($given['destination'] ?? null) ? $given['destination'] : null, $currency, $account);
        if (($given['method'] ?? null) === 'instant' && ! in_array('instant', $bank->map('available_payout_methods'), true)) {
            throw StripeError::rule('This '.($bank->kind === 'card' ? 'card' : 'bank account').' takes no Instant Payouts.', code: 'instant_payouts_unsupported'); // Checked in Stripe test mode on 2026-12-30.
        }
        $isCard = ($given['source_type'] ?? 'card') === 'card';
        if ($amount > ($isCard ? $this->balance->in($currency, 'available', $account, $balance) : 0)) {
            throw StripeError::tooLittleBalance();
        }
        if ($owner !== null && ! $owner->is('payouts_enabled')) {
            throw StripeError::rule('Payouts have been disabled on this account. Its requirements say why.', code: 'payouts_not_allowed');
        }
        if ($owner !== null && $bank->text('currency') !== $currency) { // Checked in Stripe test mode on 2026-12-31 for the account of a country that takes no such bank.
            throw StripeError::rule("The bank account {$bank->id} is in {$bank->text('currency')}, so it gets no payouts in {$currency}.", 'destination');
        }
        $payout = $this->make($amount, $currency, $bank, $account, [
            ...$given,
            'metadata' => Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []),
            'method' => $given['method'] ?? 'standard',
            'source_type' => $given['source_type'] ?? 'card',
            '_balance' => $balance,
        ]);

        return new Response(200, $payout->toArray($version));
    }

    /** One that Stripe made by itself. It is on its way at once, and names the money that is in it. Checked in Stripe test mode on 2026-12-30. */
    public function payAutomatically(int $amount, string $currency, ?string $account): void
    {
        try {
            $bank = $this->bank(null, $currency, $account);
        } catch (StripeError) {
            return; // The money stays until the account has a bank account for it.
        }
        if ($account !== null && ($bank->text('status') === 'errored' || $this->library->onAnyAccount('account', $account)?->is('payouts_enabled') === false)) {
            return; // "Stripe will not continue to send scheduled payouts until the bank details are updated." You update those of your own account in the Dashboard.
        }
        if ($bank->text('status') === FinancialConnections::ENDED) {
            return; // "This account will need to be reverified to continue using it for money movement."
        }
        $included = array_filter($this->library->records('balance_transaction', $account), fn (Record $one): bool => $one->text('balance_type') === Balance::PAYMENTS && $one->text('currency') === $currency && $one->text('status') === 'available' && $one->text('payout') === null);
        $payout = $this->make($amount, $currency, $bank, $account, ['description' => 'STRIPE PAYOUT', 'metadata' => [], 'method' => 'standard', 'source_type' => 'card'], [
            'arrival_date' => intdiv(Clock::now(), 86400) * 86400, 'automatic' => true, 'reconciliation_status' => 'completed', 'status' => 'in_transit',
        ]);
        foreach ([...$included, $this->library->record('balance_transaction', (string) $payout->text('balance_transaction'), $account)] as $transaction) {
            if ($transaction !== null) {
                $transaction->values['payout'] = $payout->id;
            }
        }
        $this->events->record('payout.reconciliation_completed', $payout);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $own  What is different about an automatic one.
     */
    private function make(int $amount, string $currency, Record $bank, ?string $account, array $values, array $own = []): Record
    {
        $payout = $this->library->add(new Record('payout', Id::make('po'), $account, [
            ...$values,
            'amount' => $amount,
            'arrival_date' => ($values['method'] ?? null) === 'instant' ? Clock::now() : (intdiv(Clock::now(), 86400) + 1) * 86400,
            'automatic' => false,
            'balance_transaction' => Id::make('txn'),
            'currency' => $currency,
            'destination' => $bank->id,
            'reconciliation_status' => 'not_applicable',
            'status' => 'pending',
            'trace_id' => ['status' => 'pending', 'value' => null],
            'type' => $bank->kind,
        ]));
        $payout->values = $own + $payout->values;
        $this->balance->add((string) $payout->text('balance_transaction'), 'payout', $payout->id, -$amount, $currency, $payout->text('description'), $account, $amount > 0, balance: $payout->text('_balance') ?? Balance::PAYMENTS);
        $this->events->record('payout.created', $payout);

        return $payout;
    }

    /** The bank account that a payout goes to: the one it names, or the default one for its currency. */
    private function bank(?string $id, string $currency, ?string $account): Record
    {
        $banks = ExternalAccounts::all($this->library, $account);
        if ($id !== null) {
            return $banks[$id] ?? throw StripeError::noSuch(400, 'external account', $id, 'destination');
        }
        foreach ($banks as $bank) {
            if ($bank->is('default_for_currency') && $bank->text('currency') === $currency) {
                return $bank;
            }
        }
        if ($account !== null && $this->library->onAnyAccount('account', $account) !== null) {
            throw StripeError::rule("Sorry, you don't have any external accounts in that currency ({$currency}).");
        }

        // Your own account got its bank account in the Dashboard, and so did a connected account that the test did not create.
        return $this->library->add(new Record('bank_account', Id::make('ba'), $account, [
            ...ExternalAccounts::testBank(currency: $currency),
            'available_payout_methods' => ['standard', 'instant'],
            'default_for_currency' => true,
        ]));
    }

    /** @return string The ID of the bank account that a financial account is now. */
    public function bankWith(string $financialAccount): string
    {
        $from = $this->treasury->named($financialAccount) ?? throw new StripeFakeException("There is no financial account {$financialAccount} in this test.");
        foreach (ExternalAccounts::all($this->library, $from->account) as $other) {
            if ($other->text('currency') === 'usd') {
                $other->values['default_for_currency'] = false;
            }
        }

        return $this->library->add(new Record('bank_account', Id::make('ba'), $from->account, [
            ...$this->treasury->asBank($from),
            'available_payout_methods' => ['standard', 'instant'],
            'default_for_currency' => true,
        ]))->id;
    }

    /** @link https://docs.stripe.com/api/payouts/list */
    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $destination = $request->params['destination'] ?? null;
        if (is_string($destination) && ExternalAccounts::one($this->library, $destination, $request->account()) === null) {
            throw StripeError::noSuch(400, 'external account', $destination, 'destination');
        }

        return (new Lists($this->library))->list(
            $request, $version, 'GET '.self::PATH, 'payout', ['arrival_date' => '', 'destination' => 'destination', 'status' => ''],
            fn (array $payout, array $given): bool => Lists::isWithin($given['arrival_date'] ?? null, $payout['arrival_date'])
                // Stripe ignores a status that does not exist. Checked in Stripe test mode on 2026-12-28.
                && (! in_array($given['status'] ?? null, self::STATUSES, true) || $payout['status'] === $given['status']),
        );
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payouts/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $payout = $this->find($id, $request);
        $this->change($payout, 'payout.updated', Input::merge($payout->values, $given));

        return new Response(200, $payout->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payouts/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/cancel');
        $payout = $this->find($id, $request);
        if ($payout->text('status') !== 'pending') {
            throw StripeError::rule("Only a pending payout can be canceled, and the status of {$id} is {$payout->text('status')}.");
        }
        $this->bringBack($payout, 'payout_cancel');
        $payout->values['status'] = 'canceled';
        $this->events->record('payout.canceled', $payout);

        return new Response(200, $payout->toArray($version));
    }

    /** @link https://docs.stripe.com/api/payouts/reverse "you can only reverse payouts for connected accounts to US and Canadian bank accounts" */
    private function reverse(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/reverse');
        $payout = $this->find($id, $request);
        $bank = ExternalAccounts::one($this->library, (string) $payout->text('destination'), $payout->account);
        if ($payout->account === null) {
            throw StripeError::rule('Only the payouts of connected accounts can be reversed.'); // Checked in Stripe test mode on 2026-12-28.
        }
        if ($bank === null || $bank->kind === 'card' || ! in_array($bank->text('country'), ['US', 'CA'], true)) {
            throw StripeError::rule('Only a payout to a bank account in the United States or Canada can be reversed.');
        }
        if ($payout->text('status') !== 'paid' || $payout->text('reversed_by') !== null) {
            throw StripeError::rule($payout->text('reversed_by') !== null ? "The payout {$id} was reversed already." : "Only a payout that has arrived can be reversed, and the status of {$id} is {$payout->text('status')}.");
        }
        $reversing = $this->make(-$payout->number('amount'), (string) $payout->text('currency'), $bank, $payout->account, [
            'metadata' => Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []),
            'method' => 'standard',
            'original_payout' => $payout->id,
            'source_type' => $payout->text('source_type'),
        ]);
        $this->change($payout, 'payout.updated', ['reversed_by' => $reversing->id] + $payout->values);

        return new Response(200, $reversing->toArray($version));
    }

    /** The money is in the bank account. Compared with Stripe test mode on 2026-12-28. */
    public function arrive(string $id): void
    {
        $payout = $this->waiting($id, 'pending', 'in_transit');
        $target = $this->target($payout);
        if ($target !== null && ! $this->treasury->isReachable($target)) {
            $this->fail($id, 'account_closed', BankFailures::message('account_closed'));

            return;
        }
        $bank = ExternalAccounts::one($this->library, (string) $payout->text('destination'), $payout->account);
        $failure = $bank?->text('_failure');
        if ($failure !== null) { // A test card that always fails.
            $this->fail($id, $failure, BankFailures::message($failure));

            return;
        }
        if ($bank?->text('status') === FinancialConnections::ENDED) {
            $this->fail($id, 'invalid_account_number', BankFailures::message('invalid_account_number'));

            return;
        }
        // "Reverses a payout by debiting the destination bank account."
        if ($target !== null && $payout->number('amount') < 0 && $this->treasury->forwarding($target) === null && $this->treasury->cash($target) < -$payout->number('amount')) {
            $this->fail($id, 'insufficient_funds', BankFailures::message('insufficient_funds'));

            return;
        }
        if ($payout->is('automatic')) {
            $payout->values['status'] = 'paid'; // Its payout.updated does not say that this changed. Checked in Stripe test mode on 2026-12-30.
        }
        $this->change($payout, 'payout.updated', [
            'status' => 'paid',
            'trace_id' => ['status' => 'supported', 'value' => strtoupper(substr(hash('sha256', $payout->id), 0, 24))],
        ] + $payout->values);
        $this->events->record('payout.paid', $payout);
        if ($target !== null) {
            $payout->number('amount') < 0 ? $this->flows->returnPayout($target, $payout) : $this->flows->takePayout($target, $payout);
        }
    }

    /** The financial account that a payout goes to, when the account banks with Treasury. */
    private function target(Record $payout): ?Record
    {
        $bank = ExternalAccounts::one($this->library, (string) $payout->text('destination'), $payout->account);

        return $bank === null ? null : $this->treasury->behind($bank);
    }

    /** @link https://docs.stripe.com/payouts#payout-failures A payout can still fail after it was paid. The bank account gets no more payouts. */
    public function fail(string $id, string $code, string $message): void
    {
        $payout = $this->waiting($id, 'pending', 'in_transit', 'paid');
        if ($payout->text('status') === 'paid' && $this->target($payout) !== null) {
            throw new StripeFakeException("The payout {$id} is in its financial account already, so it cannot fail any more.");
        }
        if ($payout->text('status') !== 'paid') {
            $this->change($payout, 'payout.updated', ['trace_id' => ['status' => 'unsupported', 'value' => null]] + $payout->values); // Checked in Stripe test mode on 2026-12-30.
        }
        $this->bringBack($payout, 'payout_failure');
        $payout->values = ['status' => 'failed', 'failure_code' => $code, 'failure_message' => $message] + $payout->values;
        $this->events->record('payout.failed', $payout);
        $bank = ExternalAccounts::one($this->library, (string) $payout->text('destination'), $payout->account);
        if ($bank !== null) {
            $before = clone $bank;
            $bank->values['status'] = 'errored';
            if ($payout->account !== null) {
                $this->events->changed('account.external_account.updated', $before, $bank);
            }
        }
    }

    private function bringBack(Record $payout, string $type): void
    {
        $payout->values['failure_balance_transaction'] = Id::make('txn');
        $description = $payout->text('description');
        $this->balance->add((string) $payout->text('failure_balance_transaction'), $type, $payout->id, $payout->number('amount'), (string) $payout->text('currency'), 'REFUND FOR PAYOUT'.($description === null ? '' : " ({$description})"), $payout->account, true, balance: $payout->text('_balance') ?? Balance::PAYMENTS);
    }

    /** @param  array<string, mixed>  $values */
    private function change(Record $payout, string $event, array $values): void
    {
        $before = clone $payout;
        $payout->values = $values;
        $this->events->changed($event, $before, $payout);
    }

    private function waiting(string $id, string ...$expected): Record
    {
        $payout = $this->library->onAnyAccount('payout', $id) ?? throw new StripeFakeException("There is no payout with the ID {$id} in this test.");

        return in_array($payout->text('status'), $expected, true)
            ? $payout
            : throw new StripeFakeException("The status of the payout {$id} is {$payout->text('status')}. It would have to be ".implode(' or ', $expected).'.');
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('payout', $id, $request->account()) ?? throw StripeError::noSuch(404, 'payout', $id, 'payout');
    }

    /** The money arrives on the day that Stripe expects. That of an automatic payout takes six minutes in test mode, and some days in live mode. */
    public function deadlines(): array
    {
        $isRefused = fn (Record $payout): bool => ExternalAccounts::one($this->library, (string) $payout->text('destination'), $payout->account)?->text('_failure') !== null;

        return array_values(array_map(
            fn (Record $payout): array => [$payout->is('automatic') ? $payout->created + 360 : ($isRefused($payout) ? $payout->created + self::REFUSED_AFTER : $payout->number('arrival_date')), fn () => $this->arrive($payout->id)],
            array_filter($this->library->everywhere('payout'), fn (Record $payout): bool => in_array($payout->text('status'), ['pending', 'in_transit'], true)),
        ));
    }
}
