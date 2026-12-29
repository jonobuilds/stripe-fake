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
            return ['id' => $this->id, 'object' => $this->kind, 'deleted' => true];
        }
        $shown = Specification::complete($this->kind, $this->values + ['id' => $this->id, 'object' => $this->kind, 'created' => $this->created], $version);
        if ($this->kind === 'issuing.authorization' && $this->text('status') === 'expired' && $version->isBefore(ApiVersion::March2025)) {
            $shown['status'] = 'reversed'; // https://docs.stripe.com/issuing/purchases/authorizations#authorization-updates
        }
        if (($shown['metadata'] ?? null) === []) {
            $shown['metadata'] = (object) [];
        }

        return array_intersect_key(['id' => $this->id, 'object' => $this->kind], $shown) + $shown;
    }
}
