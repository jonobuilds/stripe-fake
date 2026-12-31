<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What one event has in one API version and not in another.
 *
 * @internal
 *
 * @phpstan-type Lost array{path: string, value: mixed, nowIn: list<string>, since: string|null}
 * @phpstan-type Changed array{path: string, before: mixed, after: mixed}
 */
final class EventDifference
{
    /** @var list<Lost> */
    public array $lost = [];

    /** @var list<Changed> */
    public array $changed = [];

    /** What the object of the event is, such as invoice. */
    public readonly string $kind;

    /** @var list<array{path: string, value: mixed, isNew: bool}> Everything in the other version. */
    private array $there = [];

    /** @var list<array{path: string, value: mixed, kind: string|null, inside: list<string>}> */
    private array $gone = [];

    public function __construct(WebhookEvent $before, WebhookEvent $after, private readonly string $from, private readonly string $to)
    {
        [$old, $other] = [self::read($before), self::read($after)];
        $object = is_array($old['data'] ?? null) ? $old['data']['object'] ?? null : null;
        $this->kind = is_array($object) && is_string($object['object'] ?? null) ? $object['object'] : '';
        // These two say which version it is.
        unset($old['api_version'], $other['api_version'], $old['type'], $other['type']);
        $this->compare($old, $other, '', null, []);

        foreach ($this->gone as $gone) {
            $this->lost[] = ['path' => self::general($gone['path']), 'value' => $gone['value'], 'nowIn' => $this->placesOf($gone['path'], $gone['value']), 'since' => $this->goneSince($gone['kind'], $gone['inside'])];
        }
    }

    /** Whether there is nothing in it that an application could have used. */
    public static function isEmpty(mixed $value): bool
    {
        if (is_array($value)) {
            return ($value['object'] ?? null) === 'list' ? ($value['data'] ?? []) === [] : array_filter($value, fn (mixed $one): bool => ! self::isEmpty($one)) === [];
        }

        return $value === null || $value === '';
    }

    /**
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $other
     * @param  string|null  $kind  The object that this is a part of.
     * @param  list<string>  $inside  Where in that object.
     */
    private function compare(array $old, array $other, string $path, ?string $kind, array $inside): void
    {
        if (is_string($old['object'] ?? null)) {
            [$kind, $inside] = [$old['object'], []];
        }
        foreach ($old as $name => $value) {
            $at = $path === '' ? (string) $name : "{$path}.{$name}";
            $in = is_int($name) ? $inside : [...$inside, $name];
            if ($at === 'data.previous_attributes') {
                [$kind, $in] = [$this->kind, []];
            }
            if (! array_key_exists($name, $other)) {
                $this->gone[] = ['path' => $at, 'value' => $value, 'kind' => $kind, 'inside' => $in];

                continue;
            }
            if (is_array($value) && is_array($other[$name]) && (! self::isFilledList($value) && ! self::isFilledList($other[$name]) || count($value) === count($other[$name]))) {
                $this->there[] = ['path' => $at, 'value' => $other[$name], 'isNew' => false];
                $this->compare($value, $other[$name], $at, $kind, $in);

                continue;
            }
            $this->find($at, $other[$name], false);
            if ($value !== $other[$name]) {
                $this->changed[] = ['path' => self::general($at), 'before' => $value, 'after' => $other[$name]];
            }
        }
        foreach (array_diff_key($other, $old) as $name => $value) {
            $this->find($path === '' ? (string) $name : "{$path}.{$name}", $value, true);
        }
    }

    private function find(string $path, mixed $value, bool $isNew): void
    {
        $this->there[] = ['path' => $path, 'value' => $value, 'isNew' => $isNew];
        foreach (is_array($value) ? $value : [] as $name => $inside) {
            $this->find("{$path}.{$name}", $inside, $isNew);
        }
    }

    /**
     * Where the other version has the same: the ID of the same object, or something new with the same name and value. The nearest first.
     *
     * @return list<string>
     */
    private function placesOf(string $path, mixed $value): array
    {
        if (self::isEmpty($value)) {
            return [];
        }
        $id = self::idOf($value) ?? '';
        $names = explode('.', $path);
        $found = [];
        foreach ($this->there as ['path' => $place, 'value' => $there, 'isNew' => $isNew]) {
            $others = explode('.', $place);
            $shared = 0;
            while (isset($names[$shared], $others[$shared]) && $names[$shared] === $others[$shared]) {
                $shared++;
            }
            $isOtherEntry = ctype_digit($names[$shared] ?? '') && ctype_digit($others[$shared] ?? '');
            $isNamedAlike = end($names) === end($others);
            $isSame = $id === '' ? $isNew && $isNamedAlike && $value === $there : $id === (is_array($there) && is_array($value) ? $there['id'] ?? null : $there);
            // What changed and what the object is now are different things.
            if ($isSame && ! $isOtherEntry && ($names[1] ?? null) === ($others[1] ?? null)) {
                $found[] = [[-$shared, count($others), $isNew ? 0 : 1, $isNamedAlike ? 0 : 1], self::general($place)];
            }
        }
        usort($found, fn (array $one, array $two): int => $one[0] <=> $two[0]);

        return array_values(array_unique(array_column($found, 1)));
    }

    /** That of an object, or a text that is one, such as cus_123. */
    private static function idOf(mixed $value): ?string
    {
        $id = is_array($value) ? $value['id'] ?? null : $value;

        // Your application can choose the ID of a coupon or a price.
        return is_string($id) && (is_array($value) || preg_match('/^[a-z]+_\w{8,}$/', $id) === 1) ? $id : null;
    }

    /** @param  list<string>  $inside */
    private function goneSince(?string $kind, array $inside): ?string
    {
        if ($kind === null || $inside === []) {
            return null;
        }
        $had = false;
        foreach (ApiVersion::cases() as $version) {
            if ($version->value < $this->from || $version->value > $this->to) {
                continue;
            }
            $has = Specification::hasInside($kind, $inside, $version);
            if ($had && ! $has) {
                return $version->value;
            }
            $had = $has;
        }

        return null;
    }

    private static function general(string $path): string
    {
        return (string) preg_replace('/\.\d+(?=\.|$)/', '[]', $path);
    }

    /** @param  array<array-key, mixed>  $value */
    private static function isFilledList(array $value): bool
    {
        return $value !== [] && array_is_list($value);
    }

    /** @return array<array-key, mixed> */
    private static function read(WebhookEvent $event): array
    {
        $read = json_decode($event->payload, true, flags: JSON_THROW_ON_ERROR);

        return is_array($read) ? $read : [];
    }
}
