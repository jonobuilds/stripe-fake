<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * A list inside another object, such as the reversals of a transfer. It always shows what there is now, the newest first.
 *
 * @internal
 */
final readonly class Contents
{
    private const MOST = 10;

    /** @param  Closure(): array<array-key, Record>  $records  Oldest first. */
    public function __construct(private Closure $records, private string $url, private bool $hasTotal = true) {}

    /** @return array<string, mixed> */
    public function toArray(ApiVersion $version): array
    {
        $records = array_reverse(array_values(($this->records)()));

        return [
            'object' => 'list',
            'data' => array_map(fn (Record $record): array => $record->toArray($version), array_slice($records, 0, self::MOST)),
            'has_more' => count($records) > self::MOST,
            ...($this->hasTotal ? ['total_count' => count($records)] : []),
            'url' => $this->url,
        ];
    }
}
