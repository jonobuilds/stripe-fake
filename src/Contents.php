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

    /** Lists that Stripe cuts off inside another object. The items of a subscription are always all there. Checked in Stripe test mode on 2026-12-31. */
    private const CUT_OFF = '#^/v1/(?:invoices/[^/]+/lines|credit_notes/[^/]+/lines|(?:checkout/sessions|payment_links|quotes)/[^/]+/[a-z_]*line_items|charges/[^/]+/refunds|customers/[^/]+/subscriptions)#';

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

    /**
     * An answer or an event as Stripe sends it, with the first ten of every list inside it. The rest comes from the address of the list.
     *
     * @param  array<array-key, mixed>  $body
     * @return array<array-key, mixed>
     */
    public static function cutOff(array $body): array
    {
        foreach ($body as $name => $value) {
            if (! is_array($value)) {
                continue;
            }
            $data = $value['data'] ?? null;
            if (is_array($data) && count($data) > self::MOST && ($value['object'] ?? null) === 'list' && is_string($value['url'] ?? null) && preg_match(self::CUT_OFF, $value['url']) === 1) {
                $value['data'] = array_slice($data, 0, self::MOST);
                $value['has_more'] = true;
            }
            $body[$name] = self::cutOff($value);
        }

        return $body;
    }
}
