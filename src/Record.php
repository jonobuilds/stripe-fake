<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * An object that Stripe mostly gives back as it was sent.
 *
 * @internal
 */
final class Record
{
    public readonly string $id;

    public readonly int $created;

    /** Tells which of two in the same second came first. */
    public readonly int $madeAt;

    public bool $isDeleted = false;

    /**
     * @param  string  $kind  What Stripe calls it in "object".
     * @param  array<string, mixed>  $values  Its fields. A value can be another object of the fake.
     */
    public function __construct(
        public readonly string $kind,
        string $id,
        public readonly ?string $account,
        public array $values = [],
        ?int $created = null,
    ) {
        $this->id = $id;
        $this->created = $created ?? Clock::now();
        $this->madeAt = hrtime(true);
    }

    public function text(string $field): ?string
    {
        $value = $this->values[$field] ?? null;

        return is_string($value) ? $value : null;
    }

    public function number(string $field): int
    {
        $value = $this->values[$field] ?? null;

        return is_numeric($value) ? (int) $value : 0;
    }

    public function is(string $field): bool
    {
        return ($this->values[$field] ?? null) === true;
    }

    /** @return array<array-key, mixed> */
    public function map(string $field): array
    {
        $value = $this->values[$field] ?? null;

        return is_array($value) ? $value : [];
    }

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        if ($this->isDeleted) {
            // Checked in Stripe test mode on 2026-12-30.
            $currency = in_array($this->kind, ['bank_account', 'card'], true) ? ['currency' => $this->text('currency')] : [];

            return ['id' => $this->id, 'object' => $this->kind] + $currency + ['deleted' => true];
        }
        $shown = Specification::complete($this->kind, $this->values + ['id' => $this->id, 'object' => $this->kind, 'created' => $this->created], $version);
        if ($this->kind === 'issuing.authorization' && $this->text('status') === 'expired' && $version->isBefore(ApiVersion::March2025)) {
            $shown['status'] = 'reversed'; // https://docs.stripe.com/issuing/purchases/authorizations#authorization-updates
        }
        if ($this->kind === 'issuing.authorization' && $version->isBefore(ApiVersion::June2024) && is_array($shown['request_history'] ?? null)) { // Without these reasons. Checked in Stripe test mode on 2026-12-31.
            $names = ['card_canceled' => 'card_inactive', 'insecure_authorization_method' => 'not_allowed'];
            $shown['request_history'] = array_map(fn (mixed $one): mixed => is_array($one) && is_string($one['reason'] ?? null) ? array_replace($one, ['reason' => $names[$one['reason']] ?? $one['reason']]) : $one, $shown['request_history']);
        }
        if ($this->kind === FinancialConnections::ACCOUNT && is_array($shown['account_numbers'] ?? null) && $version->isBefore(ApiVersion::September2026)) {
            $shown['account_numbers'] = array_map(fn (mixed $number): mixed => is_array($number) ? array_replace($number, match ($number['status'] ?? null) { // https://docs.stripe.com/financial-connections/tokenized-account-numbers#handle-pending-tans
                'pending' => ['status' => 'transactable'],
                'expired' => ['status' => 'deactivated'],
                default => [],
            }) : $number, $shown['account_numbers']);
        }
        if ($this->kind === 'account' && $version->isBefore(ApiVersion::September2026) && is_array($settings = $shown['settings'] ?? null) && isset($settings['sepa_debit_payments'])) {
            $shown['settings'] = array_replace($settings, ['sepa_debit_payments' => (object) []]); // Without the creditor_id. Checked in Stripe test mode on 2026-12-31.
        }
        if (($shown['metadata'] ?? null) === []) {
            $shown['metadata'] = (object) [];
        }

        return array_replace(array_intersect_key(['id' => $this->id, 'object' => $this->kind], $shown), $shown);
    }
}
