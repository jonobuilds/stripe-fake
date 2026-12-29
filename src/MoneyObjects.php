<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * What the objects below /v2/money_management and beside it have in common. Those of an account are only found with its ID in Stripe-Context.
 *
 * The error for an unknown ID was checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/context
 */
final readonly class MoneyObjects
{
    public const MONEY = 'v2.money_management.';

    public function __construct(public Library $library, private ThinEvents $events) {}

    /** @param  array<string, mixed>  $values */
    public function add(string $kind, string $prefix, ?string $account, array $values): Record
    {
        return $this->library->add(new Record($kind, Id::make($prefix.'_test'), $account, ['created' => JsonInput::moment(Clock::now())] + $values));
    }

    public function find(string $kind, string $id, ?string $account): Record
    {
        return $this->library->record($kind, $id, $account) ?? throw StripeError::unknownIdBelowV2();
    }

    /**
     * One page, the newest first.
     *
     * @param  Closure(Record, array<string, mixed>): bool|null  $isWanted
     * @param  Closure(Record): array<string, mixed>|null  $show
     */
    public function list(string $kind, string $endpoint, RecordedRequest $request, ApiVersion $version, ?Closure $isWanted = null, ?Closure $show = null): Response
    {
        $given = JsonInput::read($request, $version, $endpoint);
        // Imports take created_gte, and the others created[gte].
        $asked = Tree::map($given, 'created') + array_filter(['gt' => $given['created_gt'] ?? null, 'gte' => $given['created_gte'] ?? null, 'lt' => $given['created_lt'] ?? null, 'lte' => $given['created_lte'] ?? null]);
        if (is_string($given['created'] ?? null)) {
            $asked += ['gte' => $given['created'], 'lte' => $given['created']];
        }
        $created = array_map(fn (mixed $moment): int => is_string($moment) ? (int) strtotime($moment) : 0, $asked);
        $found = array_filter(array_reverse($this->library->records($kind, $request->account())), fn (Record $one): bool => Lists::isWithin($created, $one->created) && ($isWanted === null || $isWanted($one, $given)));

        return TokenPage::of(array_map($show ?? fn (Record $one): array => $one->toArray($version), $found), $request, $given);
    }

    /**
     * @param  string  $what  What happened, as at the end of the type of the event.
     * @param  array<string, mixed>  $data
     */
    public function tell(Record $about, string $what, string $path, array $data = [], bool $isAsked = true): void
    {
        $this->events->record("{$about->kind}.{$what}", ['id' => $about->id, 'type' => $about->kind, 'url' => "{$path}/{$about->id}"], $about->account, $data, null, $isAsked);
    }

    /** @return array{value: int, currency: string} */
    public static function amount(int $value, string $currency): array
    {
        return ['value' => $value, 'currency' => $currency];
    }

    /**
     * Metadata after a change, where null takes a key away.
     *
     * @link https://docs.stripe.com/api-v2-overview
     *
     * @param  array<string, mixed>  $given
     * @return array<array-key, mixed>
     */
    public static function metadata(array $given, ?Record $before = null): array
    {
        return array_filter(Tree::map($given, 'metadata') + ($before?->map('metadata') ?? []), fn (mixed $value): bool => $value !== null);
    }
}
