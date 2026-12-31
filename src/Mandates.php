<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use stdClass;

/**
 * What customers agreed to, found by the payment, the setup or the payment method that names it.
 *
 * Checked in Stripe test mode on 2026-12-30 with bank accounts, PayPal, Klarna, Revolut Pay and Amazon Pay.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/mandates
 */
final readonly class Mandates implements Endpoints
{
    private const RETRIEVE = 'GET /v1/mandates/{id}';

    public function __construct(private Vault $vault, private PaymentIntents $payments, private SetupIntents $setups) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [self::RETRIEVE => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
            Input::read($request, $version, self::RETRIEVE);

            return new Response(200, ($this->all($request->account())[$id] ?? throw StripeError::noSuch(404, 'mandate', $id, 'mandate'))->toArray($version));
        }];
    }

    public function onAnyAccount(string $id): ?Record
    {
        foreach ($this->vault->accounts() as $account) {
            $found = $this->all($account)[$id] ?? null;
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array<string, Record> By ID. */
    public function all(?string $account): array
    {
        $all = [];
        foreach ($this->vault->cards($account) as $method) {
            if ($method->mandate !== null) {
                $all[$method->mandate] = $this->show($method->mandate, $method, null, []);
            }
        }
        foreach ($this->payments->charges($account) as $charge) {
            $saved = $charge->method()->mandate;
            if ($charge->type() === 'payto' && $saved === null) { // The customer agreed to this payment only. Checked in Stripe test mode on 2026-12-30.
                $all[$charge->mandate] = $this->show($charge->mandate, $charge->method(), $charge->acceptance, [], $charge);
            } elseif ($saved !== null && $charge->acceptance !== null && RedirectMethods::isKnown($charge->type()) && RedirectMethods::accountOf($charge->type()) === null) {
                $all[$saved] = $this->show($saved, $charge->method(), $charge->acceptance, $charge->payment->types->wantedFor($charge->type()), isOver: $charge->hasFailed());
            }
            if (PaymentTypes::isDebit($charge->type()) && $charge->mandate !== $charge->savedMandate) {
                $all[$charge->mandate] = $this->show($charge->mandate, $charge->method(), $charge->acceptance, $charge->payment->types->wantedFor($charge->type()), $charge->isAgreedOnce ? $charge : null);
            }
        }
        foreach ($this->setups->all($account) as $setup) {
            $isRefused = $setup->status === 'requires_payment_method' && $setup->refusedMethod !== null;
            $method = $this->vault->card($isRefused ? $setup->refusedMethod : $setup->paymentMethod);
            if ($setup->mandate !== null && $method !== null) {
                $isPending = ! $isRefused && $setup->status !== 'succeeded' && RedirectMethods::isKnown($method->type());
                $all[$setup->mandate] = $this->show($setup->mandate, $method, $setup->acceptance, $setup->types->wantedFor($method->type()), isPending: $isPending, isOver: $isRefused, singleUse: $setup->singleUse);
            }
        }

        return $all;
    }

    /**
     * @param  array<string, mixed>|null  $acceptance
     * @param  array<string, mixed>  $wanted  The payment_method_options of its type.
     * @param  Charge|null  $charge  When the customer agreed to this payment only.
     * @param  array{amount: int, currency: string}|null  $singleUse  The only payment that a setup is for.
     */
    private function show(string $id, PaymentMethod $method, ?array $acceptance, array $wanted, ?Charge $charge = null, bool $isPending = false, bool $isOver = false, ?array $singleUse = null): Record
    {
        $type = $method->type();
        $now = $this->vault->card($method->id);
        $isOver = $isOver || $now?->isDetached === true || in_array($id, $now->revokedMandates ?? [], true) || ($charge !== null && in_array($type, [PaymentTypes::SEPA, 'payto'], true));
        if ($charge !== null && $type === 'payto') {
            $wanted = ['mandate_options' => ['amount' => $charge->payment->amount, 'amount_type' => 'fixed', 'payments_per_period' => 1]];
        }

        $singleUse ??= $charge === null ? null : ['amount' => $charge->payment->amount, 'currency' => $charge->payment->currency];

        return new Record('mandate', $id, $method->account, [
            'customer_acceptance' => $acceptance ?? Mandate::accepted($charge->created ?? $method->created),
            'payment_method' => $method->id,
            'payment_method_details' => [$type => $this->details($id, $method, $acceptance === null, $wanted), 'type' => $type],
            'status' => $isPending || $type === PaymentTypes::CARD ? 'pending' : ($isOver ? 'inactive' : 'active'),
            ...($singleUse === null
                ? ['multi_use' => new stdClass, 'type' => 'multi_use']
                : ['single_use' => $singleUse, 'type' => 'single_use']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $wanted
     * @return array<string, mixed>|stdClass
     */
    private function details(string $id, PaymentMethod $method, bool $isOfTestAccount, array $wanted): array|stdClass
    {
        $reference = strtoupper(substr(hash('sha256', $id), 0, 16));
        // A reserved domain that can never resolve: https://www.rfc-editor.org/rfc/rfc2606#section-2
        $url = "https://stripe-fake.invalid/mandates/{$id}";
        $options = is_array($wanted['mandate_options'] ?? null) ? $wanted['mandate_options'] : [];

        return match ($method->type()) {
            PaymentTypes::SEPA => ['reference' => $isOfTestAccount ? "Test payment method from {$method->testCard}" : $reference, 'url' => $url],
            PaymentTypes::BACS => ['display_name' => null, 'network_status' => 'accepted', 'reference' => $reference, 'revocation_reason' => null, 'service_user_number' => null, 'url' => $url],
            PaymentTypes::AU_BECS => ['url' => $url],
            PaymentTypes::ACSS => isset($options['default_for']) ? [
                'default_for' => $options['default_for'],
                'interval_description' => 'when issued invoices become due | quand les factures émises arrivent à échéance',
                'payment_schedule' => 'combined',
                'transaction_type' => $options['transaction_type'] ?? null,
            ] : ['interval_description' => $options['interval_description'] ?? null, 'payment_schedule' => $options['payment_schedule'] ?? null, 'transaction_type' => $options['transaction_type'] ?? null],
            'paypal' => ['billing_agreement_id' => $method->isApproved ? 'B-'.$reference : null, 'payer_id' => null],
            'payto' => [
                'amount' => $options['amount'] ?? RedirectMethods::PAYTO_LIMIT,
                'amount_type' => $options['amount_type'] ?? 'maximum',
                'end_date' => $options['end_date'] ?? null,
                'payment_schedule' => $options['payment_schedule'] ?? 'adhoc',
                'payments_per_period' => $options['payments_per_period'] ?? (($options['payment_schedule'] ?? 'adhoc') === 'adhoc' ? null : 1),
                'purpose' => $options['purpose'] ?? 'other',
                'start_date' => $options['start_date'] ?? null,
            ],
            'pix' => array_intersect_key($options, array_flip(['amount_includes_iof', 'amount_type', 'end_date', 'payment_schedule', 'reference', 'start_date'])) ?: new stdClass,
            'upi' => ['amount' => $options['amount'] ?? null, 'amount_type' => $options['amount_type'] ?? null, 'description' => $options['description'] ?? null, 'end_date' => $options['end_date'] ?? null],
            PaymentTypes::CARD => ['india' => ['inactive_reason' => null]],
            'blik' => ['expires_at' => null, 'type' => 'off_session'],
            default => new stdClass,
        };
    }
}
