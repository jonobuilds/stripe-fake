<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What your platform keeps of the payments of connected accounts, and gives back.
 *
 * Follows Stripe's documentation. It was not compared with Stripe test mode, which needs an account that is signed up for Connect.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/application_fees
 */
final readonly class ApplicationFees implements Endpoints
{
    private const PATH = '/v1/application_fees';

    public function __construct(private Library $library, private Events $events, private Balance $balance) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH, 'application_fee', ['charge' => 'charge']),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}/refund' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->createRefund($request, $version, $id, 'POST '.self::PATH.'/{id}/refund'),
            'POST '.self::PATH.'/{id}/refunds' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => $this->createRefund($request, $version, $id, 'POST '.self::PATH.'/{id}/refunds'),
            'GET '.self::PATH.'/{id}/refunds' => fn (RecordedRequest $request, ApiVersion $version, string $id): Response => (new Lists($this->library))->list(
                $request, $version, 'GET '.self::PATH.'/{id}/refunds', 'fee_refund', [], fn (array $refund): bool => $refund['fee'] === $this->find($id, $request)->id,
            ),
            'GET '.self::PATH.'/{id}/refunds/{id}' => fn (RecordedRequest $request, ApiVersion $version, string $id, string $refund): Response => new Response(200, $this->refund($id, $refund, $request)->toArray($version)),
            'POST '.self::PATH.'/{id}/refunds/{id}' => $this->updateRefund(...),
        ];
    }

    /**
     * @param  string  $charge  Of the connected account.
     * @param  string|null  $original  The charge of your platform, when it passed the money on.
     */
    public function take(int $amount, string $currency, string $account, string $charge, ?string $original, bool $isAvailable): Record
    {
        $fee = new Record('application_fee', Id::make('fee'), null);
        $fee->values = [
            'account' => $account,
            'amount' => $amount,
            'amount_refunded' => 0,
            'application' => Accounts::APPLICATION,
            'balance_transaction' => Id::make('txn'),
            'charge' => $charge,
            'currency' => $currency,
            'fee_source' => ['charge' => $charge, 'type' => 'charge'],
            'originating_transaction' => $original,
            'refunded' => false,
            'refunds' => new Contents(
                fn (): array => array_filter($this->library->records('fee_refund', null), fn (Record $refund): bool => $refund->text('fee') === $fee->id),
                self::PATH."/{$fee->id}/refunds",
                hasTotal: false,
            ),
        ];
        $this->library->add($fee);
        $this->balance->add((string) $fee->text('balance_transaction'), 'application_fee', $fee->id, $amount, $currency, null, null, $isAvailable);
        $this->events->record('application_fee.created', $fee);

        return $fee;
    }

    public function ofCharge(string $charge): ?Record
    {
        foreach ($this->library->records('application_fee', null) as $fee) {
            if ($fee->text('charge') === $charge) {
                return $fee;
            }
        }

        return null;
    }

    /**
     * "a proportional amount of the application fee is refunded". Stripe does not document how it rounds, so the fake
     * rounds to the nearest unit, and the parts always add up to the whole fee.
     *
     * @link https://docs.stripe.com/connect/direct-charges#issue-refunds
     *
     * @param  int  $part  How much of the payment is given back.
     * @param  bool  $isLast  Whether nothing of the payment is left after that.
     */
    public function refundPart(Record $fee, int $part, int $total, bool $isLast): void
    {
        $amount = self::share($fee->number('amount'), $fee->number('amount_refunded'), $part, $total, $isLast);
        if ($amount > 0) {
            $this->giveBack($fee, $amount);
        }
    }

    /** The part of an amount that goes back with a part of a payment. */
    public static function share(int $amount, int $gone, int $part, int $total, bool $isLast): int
    {
        return $isLast ? $amount - $gone : min($amount - $gone, Rounding::nearest($amount * $part / $total));
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, $this->find($id, $request)->toArray($version));
    }

    /** @link https://docs.stripe.com/api/fee_refunds/create */
    private function createRefund(RecordedRequest $request, ApiVersion $version, string $id, string $endpoint): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $fee = $this->find($id, $request);
        $left = $fee->number('amount') - $fee->number('amount_refunded');
        $amount = is_int($given['amount'] ?? null) ? $given['amount'] : $left;
        if ($left === 0 || $amount > $left) {
            throw StripeError::rule($left === 0 ? "The application fee {$id} was refunded already." : "Only {$left} of the application fee {$id} is left to refund.", $left === 0 ? null : 'amount');
        }
        if ($amount < 1) {
            throw StripeError::notAnInteger('amount');
        }
        $refund = $this->giveBack($fee, $amount, is_array($given['metadata'] ?? null) ? $given['metadata'] : []);

        return new Response(200, (str_ends_with($endpoint, '/refund') ? $fee : $refund)->toArray($version));
    }

    /** @param  array<array-key, mixed>  $metadata */
    private function giveBack(Record $fee, int $amount, array $metadata = []): Record
    {
        $currency = (string) $fee->text('currency');
        $refund = $this->library->add(new Record('fee_refund', Id::make('fr'), null, [
            'amount' => $amount,
            'balance_transaction' => Id::make('txn'),
            'currency' => $currency,
            'fee' => $fee->id,
            'metadata' => Metadata::merge([], $metadata),
        ]));
        $previous = ['amount_refunded' => $fee->number('amount_refunded')];
        $fee->values['amount_refunded'] = $fee->number('amount_refunded') + $amount;
        $fee->values['refunded'] = $fee->values['amount_refunded'] === $fee->number('amount');
        $this->balance->add((string) $refund->text('balance_transaction'), 'application_fee_refund', $refund->id, -$amount, $currency, null, null, true);
        $this->balance->add(Id::make('txn'), 'application_fee_refund', $refund->id, $amount, $currency, null, $fee->text('account'), true);
        $this->events->record('application_fee.refunded', $fee, [...$previous, ...($fee->is('refunded') ? ['refunded' => false] : [])]);

        return $refund;
    }

    private function updateRefund(RecordedRequest $request, ApiVersion $version, string $id, string $refundId): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}/refunds/{id}');
        $refund = $this->refund($id, $refundId, $request);
        $before = clone $refund;
        $refund->values = Input::merge($refund->values, $given);
        $this->events->changed('application_fee.refund.updated', $before, $refund);

        return new Response(200, $refund->toArray($version));
    }

    private function find(string $id, RecordedRequest $request): Record
    {
        return $this->library->record('application_fee', $id, $request->account()) ?? throw StripeError::noSuch(404, 'application fee', $id, 'id');
    }

    private function refund(string $fee, string $id, RecordedRequest $request): Record
    {
        $refund = $this->library->record('fee_refund', $id, $request->account());

        return $refund !== null && $refund->text('fee') === $this->find($fee, $request)->id ? $refund : throw StripeError::noSuch(404, 'fee refund', $id, 'id');
    }
}
