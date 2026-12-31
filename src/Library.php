<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Every object that the fake holds, by what Stripe calls it. Lists, searches and "expand" find them here.
 *
 * @internal
 */
final class Library
{
    /** @var array<string, array<string, Record>> By kind and then by ID, oldest first. */
    private array $records = [];

    /** @var array<string, Closure(?string): array<string, object>> Where the objects are that are no records. */
    private array $shelves = [];

    /** @param  Closure(?string): array<string, object>  $all  What an account has, by ID, oldest first. */
    public function shelve(string $kind, Closure $all): void
    {
        $this->shelves[$kind] = $all;
    }

    public function add(Record $record): Record
    {
        return $this->records[$record->kind][$record->id] = $record;
    }

    public function forget(Record $record): void
    {
        unset($this->records[$record->kind][$record->id]);
    }

    /** The balance settings of an account are made again from what the account says. */
    public function forgetSettings(string $account): void
    {
        $settings = $this->record('balance_settings', 'balance_settings', $account);
        if ($settings !== null) {
            $this->forget($settings);
        }
    }

    /**
     * Changes an account and what belongs to it, or nothing at all when Stripe refuses the change.
     *
     * @param  Closure(): void  $change
     */
    public function whole(Record $account, Closure $change): void
    {
        $values = $account->values;
        $kept = [];
        foreach (['bank_account', 'capability', 'card', 'person'] as $kind) {
            $kept[$kind] = array_map(fn (Record $record): array => [$record, $record->values], $this->records($kind, $account->id));
        }
        try {
            $change();
        } catch (StripeError $refusal) {
            $account->values = $values;
            foreach ($kept as $kind => $records) {
                foreach (array_diff_key($this->records($kind, $account->id), $records) as $new) {
                    $this->forget($new);
                }
                foreach ($records as [$record, $old]) {
                    $record->values = $old;
                    $this->add($record);
                }
            }

            throw $refusal;
        }
    }

    public function record(string $kind, string $id, ?string $account): ?Record
    {
        $record = $this->records[$kind][$id] ?? null;

        return $record?->account === $account ? $record : null;
    }

    /** The record that a test means, whichever account it belongs to. */
    public function onAnyAccount(string $kind, string $id): ?Record
    {
        return $this->records[$kind][$id] ?? null;
    }

    /** @return array<string, Record> Oldest first. */
    public function records(string $kind, ?string $account): array
    {
        return array_filter($this->records[$kind] ?? [], fn (Record $record): bool => $record->account === $account);
    }

    /** @return array<string, Record> Those of every account, oldest first. */
    public function everywhere(string $kind): array
    {
        return $this->records[$kind] ?? [];
    }

    public function find(string $kind, string $id, ?string $account): ?object
    {
        return $this->all($kind, $account)[$id] ?? null;
    }

    /** Whatever has this ID, on one account. */
    public function any(string $id, ?string $account): ?object
    {
        foreach (array_keys($this->records + $this->shelves) as $kind) {
            $found = $this->find($kind, $id, $account);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /** @return array<string, object> Oldest first. */
    public function all(string $kind, ?string $account): array
    {
        return isset($this->shelves[$kind]) ? $this->shelves[$kind]($account) : $this->records($kind, $account);
    }

    /** @return array<string, mixed> */
    public static function show(object $object, ApiVersion $version): array
    {
        $shown = method_exists($object, 'toArray') ? $object->toArray($version) : [];

        return is_array($shown) ? self::named($shown) : [];
    }

    /**
     * An object as JSON in the newest version has it, with an array for everything that is inside.
     *
     * @return array<string, mixed>
     */
    public static function plain(object $object): array
    {
        $plain = json_decode((string) json_encode(self::show($object, ApiVersion::newest())), true);

        return is_array($plain) ? self::named($plain) : [];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, mixed>
     */
    public static function named(array $values): array
    {
        $named = [];
        foreach ($values as $name => $value) {
            $named[(string) $name] = $value;
        }

        return $named;
    }
}
