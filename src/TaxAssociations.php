<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Records the tax of a payment that names a tax calculation in hooks[inputs][tax], and takes it back when the payment is refunded.
 *
 * It follows the documentation, because Stripe's sandboxes only calculate a few taxes a day.
 *
 * @internal
 *
 * @link https://docs.stripe.com/tax/payment-intent/simplified
 */
final readonly class TaxAssociations implements Endpoints
{
    private const KIND = 'tax.association';

    private const FIND = 'GET /v1/tax/associations/find';

    private const TRANSACTIONS = '/v1/tax/transactions';

    public function __construct(private Library $library, private Inside $inside, private Tax $tax) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [self::FIND => $this->find(...)];
    }

    /** @link https://docs.stripe.com/api/tax/associations/find */
    private function find(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, self::FIND);
        $payment = is_string($given['payment_intent'] ?? null) ? $given['payment_intent'] : '';
        $known = $this->library->find('payment_intent', $payment, $request->account());
        if (! $known instanceof PaymentIntent || $known->taxCalculation === null) {
            throw StripeError::noSuch(400, 'payment_intent', $payment, 'payment_intent');
        }

        return new Response(200, $this->of($known)->toArray($version));
    }

    /** "Creates a tax transaction from the calculation after the PaymentIntent transitions to a succeeded state" */
    public function follow(PaymentIntent $payment): void
    {
        if ($payment->status !== 'succeeded' || $payment->taxCalculation === null) {
            return;
        }
        $association = $this->of($payment);
        if (in_array($payment->id, array_column($association->map('tax_transaction_attempts'), 'source'), true)) {
            return;
        }
        $calculation = $this->library->record('tax.calculation', $payment->taxCalculation, $payment->account);
        $problem = match (true) {
            $calculation === null, $calculation->number('expires_at') <= Clock::now() => 'calculation_expired',
            $calculation->text('currency') !== $payment->currency => 'currency_mismatch',
            $this->isUsed($payment->taxCalculation, $payment->account) => 'another_payment_associated_with_calculation',
            $this->isReferenced($payment->id, $payment->account) => 'unique_reference_violation',
            default => null,
        };
        $this->add($association, $payment->id, $problem ?? $this->record('create_from_calculation', ['calculation' => $payment->taxCalculation, 'reference' => $payment->id], $payment->account));
    }

    /** "Performs a flat amount tax reversal", and "a tax reversal for a reversal, if a refund has failed" */
    public function followRefund(Refund $refund): void
    {
        $association = $refund->payment->taxCalculation === null || $refund->isRelease ? null : $this->of($refund->payment);
        $original = $association === null ? null : $this->attempt($association, $refund->payment->id);
        if ($association === null || $original === null) {
            return;
        }
        $made = $this->attempt($association, $refund->id);
        if ($refund->counts() && $made === null) {
            $taken = $this->library->record('tax.transaction', $original, $refund->payment->account);
            $left = $taken === null ? 0 : $this->tax->rest($taken);
            $this->add($association, $refund->id, $left === 0 ? 'original_transaction_voided' : $this->record('create_reversal', [
                'flat_amount' => -min($left, $refund->amount), 'mode' => 'partial', 'original_transaction' => $original, 'reference' => $refund->id,
            ], $refund->payment->account));
        } elseif (! $refund->counts() && $made !== null && ! $this->isReferenced("{$refund->id}_failed", $refund->payment->account)) {
            // Stripe does not document the reference.
            $this->add($association, $refund->id, $this->record('create_reversal', ['mode' => 'full', 'original_transaction' => $made, 'reference' => "{$refund->id}_failed"], $refund->payment->account));
        }
    }

    private function of(PaymentIntent $payment): Record
    {
        foreach ($this->library->records(self::KIND, $payment->account) as $association) {
            if ($association->text('payment_intent') === $payment->id) {
                $association->values['calculation'] = $payment->taxCalculation;

                return $association;
            }
        }

        return $this->library->add(new Record(self::KIND, Id::make('taxa'), $payment->account, ['calculation' => $payment->taxCalculation, 'payment_intent' => $payment->id, 'tax_transaction_attempts' => []]));
    }

    /** What a payment or a refund made. Null when there is nothing. */
    private function attempt(Record $association, string $source): ?string
    {
        foreach ($association->map('tax_transaction_attempts') as $attempt) {
            if (is_array($attempt) && $attempt['source'] === $source) {
                $committed = $attempt['committed'] ?? null;

                return is_array($committed) && is_string($committed['transaction'] ?? null) ? $committed['transaction'] : null;
            }
        }

        return null;
    }

    /** @param  string  $result  The transaction, or why there is none. */
    private function add(Record $association, string $source, string $result): void
    {
        $association->values['tax_transaction_attempts'] = [...$association->map('tax_transaction_attempts'), str_starts_with($result, 'tax_')
            ? ['committed' => ['transaction' => $result], 'source' => $source, 'status' => 'committed']
            : ['errored' => ['reason' => $result], 'source' => $source, 'status' => 'errored']];
    }

    /** @param  array<string, mixed>  $params */
    private function record(string $how, array $params, ?string $account): string
    {
        return $this->inside->make('POST '.self::TRANSACTIONS."/{$how}", $params, $account, ApiVersion::newest());
    }

    private function isUsed(string $calculation, ?string $account): bool
    {
        return array_filter($this->library->records('tax.transaction', $account), fn (Record $transaction): bool => $transaction->text('_calculation') === $calculation) !== [];
    }

    private function isReferenced(string $reference, ?string $account): bool
    {
        return array_filter($this->library->records('tax.transaction', $account), fn (Record $transaction): bool => $transaction->text('reference') === $reference) !== [];
    }
}
