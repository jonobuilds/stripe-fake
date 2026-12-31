<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use stdClass;

/**
 * Money that you add to your Stripe balance from a bank account.
 *
 * Compared with Stripe test mode on 2026-12-30, except for a top-up that fails and for the days until the money comes.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/topups
 */
final readonly class TopUps implements Deadlines, Endpoints
{
    private const PATH = '/v1/topups';

    public function __construct(private Library $library, private Events $events, private Balance $balance, private Treasury $treasury, private TreasuryFlows $flows, private Vault $vault) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH, 'topup', ['amount' => '', 'status' => 'status'],
                fn (array $topUp, array $given): bool => Lists::isWithin($given['amount'] ?? null, $topUp['amount']),
            ),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'POST '.self::PATH.'/{id}/cancel' => $this->cancel(...),
        ];
    }

    /** @link https://docs.stripe.com/api/topups/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $balance = self::balance($request, 'destination_balance');
        $given = Input::read($request->without('destination_balance'), $version, 'POST '.self::PATH);
        if (isset($given['source'], $given['payment_method'])) {
            throw StripeError::refusedValue('A top-up takes a source or a payment_method, not both.');
        }
        if (! is_int($given['amount'] ?? null) || $given['amount'] < 1) {
            throw StripeError::notAnInteger('amount');
        }
        if (is_string($given['statement_descriptor'] ?? null) && strlen($given['statement_descriptor']) > 15) {
            throw StripeError::rule('The statement descriptor of a top-up can have 15 characters.', 'statement_descriptor');
        }
        $method = isset($given['payment_method']) ? $this->method($request) : null;
        $source = is_string($given['source'] ?? null) ? self::bankAccount($given['source']) : null;
        $method ??= $this->vault->find('pm_usBankAccount_success', $request->account(), Parameters::ofPage($request)); // The bank account in the Dashboard.
        $topUp = $this->library->add(new Record('topup', Id::make('tu'), $request->account(), [
            ...$given,
            'currency' => strtolower((string) (is_string($given['currency'] ?? null) ? $given['currency'] : '')),
            'expected_availability_date' => (intdiv(Clock::now(), 86400) + 5) * 86400,
            'initiated_by' => 'user',
            'metadata' => Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []),
            'payment_method' => $source === null ? $method->id : null,
            'payment_method_options' => $source === null ? ['us_bank_account' => ['network' => 'ach']] : null,
            'source' => $source,
            'status' => 'pending',
            '_balance' => $balance,
        ]));
        if ($source !== null) { // Checked in Stripe test mode on 2026-12-31.
            $this->events->record('source.chargeable', new Record('source', $source['id'], $request->account(), $source));
        }
        $this->events->record('topup.created', $topUp);

        return new Response(200, $topUp->toArray($version));
    }

    /** A bank account that nobody has to verify any more. Checked in Stripe test mode on 2026-12-31. */
    private function method(RecordedRequest $request): PaymentMethod
    {
        $params = Parameters::ofPage($request);
        $method = $this->vault->find($params->required('payment_method'), $request->account(), $params);

        return $method->type() === PaymentTypes::BANK_ACCOUNT && ! $method->isUnverified() && ! $method->isDetached
            ? $method
            : throw StripeError::noSuch(400, 'verified bank account', $method->id, 'payment_method');
    }

    /**
     * The bank account that an application names with a token. Checked in Stripe test mode on 2026-12-30.
     *
     * @return array{id: string, ...<string, mixed>}
     */
    private static function bankAccount(string $token): array
    {
        if ($token === 'btok_us') {
            throw StripeError::rule('The bank account of a top-up has to be verified, and that of btok_us is not.', null, 'bank_account_declined');
        }
        if ($token !== 'btok_us_verified') {
            throw StripeError::noSuch(400, 'source', $token, 'source');
        }
        $bank = ExternalAccounts::testBank();

        return [
            'id' => Id::make('src'),
            'object' => 'source',
            'ach_debit' => array_intersect_key($bank, ['bank_name' => 1, 'country' => 1, 'fingerprint' => 1, 'last4' => 1, 'routing_number' => 1]) + ['type' => $bank['account_holder_type']],
            'allow_redisplay' => 'unspecified',
            'amount' => null,
            'client_secret' => Id::make('src_client_secret'),
            'code_verification' => ['attempts_remaining' => 3, 'status' => 'succeeded'],
            'created' => Clock::now(),
            'currency' => $bank['currency'],
            'flow' => 'code_verification',
            'livemode' => false,
            'metadata' => new stdClass,
            'owner' => [
                'address' => ['city' => null, 'country' => $bank['country'], 'line1' => null, 'line2' => null, 'postal_code' => null, 'state' => null],
                'email' => null, 'name' => $bank['account_holder_name'], 'phone' => null, 'verified_address' => null, 'verified_email' => null, 'verified_name' => null, 'verified_phone' => null,
            ],
            'statement_descriptor' => null,
            'status' => 'chargeable',
            'type' => 'ach_debit',
            'usage' => 'reusable',
        ];
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/topups/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $topUp = $this->find($id, $request);
        $topUp->values = Input::merge($topUp->values, $given);

        return new Response(200, $topUp->toArray($version));
    }

    /** @link https://docs.stripe.com/api/topups/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/{id}/cancel');
        $topUp = $this->find($id, $request);
        if ($topUp->text('status') !== 'pending') {
            throw StripeError::rule("Only a pending top-up can be canceled, and the status of {$id} is {$topUp->text('status')}.");
        }
        $topUp->values['status'] = 'canceled';
        $this->events->record('topup.canceled', $topUp);

        return new Response(200, $topUp->toArray($version));
    }

    /**
     * Stripe's OpenAPI specification does not have this parameter, and its test mode only knows it for accounts with Issuing.
     *
     * @link https://docs.stripe.com/issuing/funding/balance#top-up-from-the-api
     */
    public static function balance(RecordedRequest $request, string $param): string
    {
        $balance = $request->params[$param] ?? null;

        return $balance === null ? Balance::PAYMENTS : ($balance === Balance::ISSUING ? $balance : throw StripeError::refusedValue("The {$param} can only be issuing.", $param));
    }

    /** The financial account that the money comes from, when the account banks with Treasury. */
    private function source(Record $topUp): ?Record
    {
        foreach ($this->library->records('bank_account', $topUp->account) as $bank) {
            if ($bank->is('default_for_currency') && $bank->text('currency') === $topUp->text('currency')) {
                return $this->treasury->behind($bank);
            }
        }

        return null;
    }

    private function isCovered(Record $topUp): bool
    {
        $source = $this->source($topUp);

        return $source === null || $this->treasury->forwarding($source) !== null || $topUp->number('amount') <= $this->treasury->cash($source);
    }

    /** The money has come, and your platform can use it. */
    public function succeed(string $id): void
    {
        $topUp = $this->ofStatus($id, 'pending');
        if (! $this->isCovered($topUp)) {
            throw new StripeFakeException("The financial account that the top-up {$id} comes from does not have this much money.");
        }
        $source = $this->source($topUp);
        if ($source !== null) {
            $this->flows->payTopUp($source, $topUp);
        }
        $topUp->values['status'] = 'succeeded';
        $topUp->values['balance_transaction'] = Id::make('txn');
        $this->balance->add((string) $topUp->text('balance_transaction'), 'topup', $id, $topUp->number('amount'), (string) $topUp->text('currency'), $topUp->text('description'), $topUp->account, true, balance: (string) $topUp->text('_balance'));
        $this->events->record('topup.succeeded', $topUp);
    }

    /**
     * The money goes back to the bank account that it came from.
     *
     * @link https://docs.stripe.com/api/events/types#event_types-topup.reversed
     */
    public function reverse(string $id): void
    {
        $topUp = $this->ofStatus($id, 'succeeded');
        $topUp->values['status'] = 'reversed';
        $this->balance->add(Id::make('txn'), 'topup_reversal', $id, -$topUp->number('amount'), (string) $topUp->text('currency'), $topUp->text('description'), $topUp->account, true, balance: (string) $topUp->text('_balance'));
        $this->events->record('topup.reversed', $topUp);
    }

    public function fail(string $id, string $code, string $message): void
    {
        $topUp = $this->ofStatus($id, 'pending');
        $topUp->values = ['status' => 'failed', 'failure_code' => $code, 'failure_message' => $message] + $topUp->values;
        $this->events->record('topup.failed', $topUp);
    }

    private function ofStatus(string $id, string $status): Record
    {
        $topUp = $this->library->onAnyAccount('topup', $id) ?? throw new StripeFakeException("There is no top-up with the ID {$id} in this test.");

        return $topUp->text('status') === $status
            ? $topUp
            : throw new StripeFakeException("The status of the top-up {$id} is {$topUp->text('status')}. It would have to be {$status}.");
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('topup', $id, $request->account()) ?? throw StripeError::noSuch(404, 'topup', $id, 'topup');
    }

    /** The money comes on the day that Stripe expects. */
    public function deadlines(): array
    {
        return array_values(array_map(
            fn (Record $topUp): array => [$topUp->number('expected_availability_date'), fn () => $this->isCovered($topUp) ? $this->succeed($topUp->id) : $this->fail($topUp->id, 'insufficient_funds', 'The bank account does not have enough money for this top-up.')],
            array_filter($this->library->everywhere('topup'), fn (Record $topUp): bool => $topUp->text('status') === 'pending'),
        ));
    }
}
