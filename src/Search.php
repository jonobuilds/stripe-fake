<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Finds objects with Stripe's search query language. The fake finds an object at once, and Stripe after up to a minute.
 *
 * @internal
 *
 * @link https://docs.stripe.com/search#search-query-language
 */
final readonly class Search implements Endpoints
{
    private const DEFAULT_LIMIT = 10;

    /** "You can combine up to 10 clauses." */
    private const MOST_CLAUSES = 10;

    /**
     * What each kind can be searched by: a word is compared whole, an address also in part, a text also by its words, and a number with < and >.
     *
     * @link https://docs.stripe.com/search#supported-query-fields-for-each-resource
     */
    public const FIELDS = [
        'charge' => ['amount' => 'number', 'billing_details.address.postal_code' => 'word', 'created' => 'number', 'currency' => 'word', 'customer' => 'word', 'disputed' => 'word', 'metadata' => 'word', 'payment_method_details.card.brand' => 'word', 'payment_method_details.card.exp_month' => 'word', 'payment_method_details.card.exp_year' => 'word', 'payment_method_details.card.fingerprint' => 'word', 'payment_method_details.card.last4' => 'word', 'payment_method_details.card_present.brand' => 'word', 'payment_method_details.card_present.exp_month' => 'word', 'payment_method_details.card_present.exp_year' => 'word', 'payment_method_details.card_present.fingerprint' => 'word', 'payment_method_details.card_present.last4' => 'word', 'refunded' => 'word', 'status' => 'word'],
        'customer' => ['created' => 'number', 'email' => 'address', 'metadata' => 'word', 'name' => 'text', 'phone' => 'text'],
        'invoice' => ['created' => 'number', 'currency' => 'word', 'customer' => 'word', 'last_finalization_error_code' => 'word', 'last_finalization_error_type' => 'word', 'metadata' => 'word', 'number' => 'word', 'receipt_number' => 'word', 'status' => 'word', 'subscription' => 'word', 'total' => 'number'],
        'payment_intent' => ['amount' => 'number', 'created' => 'number', 'currency' => 'word', 'customer' => 'word', 'metadata' => 'word', 'status' => 'word'],
        'price' => ['active' => 'word', 'currency' => 'word', 'lookup_key' => 'word', 'metadata' => 'word', 'product' => 'word', 'type' => 'word'],
        'product' => ['active' => 'word', 'description' => 'text', 'metadata' => 'word', 'name' => 'text', 'shippable' => 'word', 'url' => 'text'],
        'subscription' => ['canceled_at' => 'number', 'created' => 'number', 'metadata' => 'word', 'status' => 'word'],
    ];

    /** One clause, such as -metadata["order"]:"7". */
    private const CLAUSE = '/\G\s*(-?)([a-z0-9_.]+)(?:\[(?:"([^"]*)"|\'([^\']*)\')\])?\s*(:|~|<=|>=|<|>|=)\s*(?:"((?:[^"\\\\]|\\\\.)*)"|\'((?:[^\'\\\\]|\\\\.)*)\'|((?i:null)|-?[0-9.]+))\s*/';

    public function __construct(private Library $library, private SearchIndex $index) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [];
        foreach (array_keys(self::FIELDS) as $kind) {
            $endpoint = "GET /v1/{$kind}s/search";
            $routes[$endpoint] = fn (RecordedRequest $request, ApiVersion $version): Response => $this->search($request, $version, $endpoint, $kind);
        }

        return $routes;
    }

    /** @link https://docs.stripe.com/api/pagination/search */
    private function search(RecordedRequest $request, ApiVersion $version, string $endpoint, string $kind): Response
    {
        $given = Input::read($request, $version, $endpoint);
        $query = is_string($given['query'] ?? null) ? $given['query'] : '';
        [$clauses, $isEither] = $this->clauses($query, $kind);
        $found = [];
        foreach (array_reverse($this->library->all($kind, $request->account())) as $object) {
            $shown = self::read($object, $version);
            $known = isset($shown['deleted']) ? null : $this->index->find($kind, $shown);
            if ($known === null) {
                continue;
            }
            $matches = array_map(fn (callable $clause): bool => $clause($known), $clauses);
            if ($isEither ? in_array(true, $matches, true) : ! in_array(false, $matches, true)) {
                $found[] = Library::show($object, $version);
            }
        }
        $limit = is_int($given['limit'] ?? null) ? max(1, min(100, $given['limit'])) : self::DEFAULT_LIMIT;
        $page = $given['page'] ?? null;
        $start = is_string($page) ? base64_decode($page, true) : '0';
        if ($start === false || ! ctype_digit($start)) {
            throw StripeError::refusedValue('`'.(is_string($page) ? $page : '').'` is not the next_page of an earlier search.', 'page'); // Checked in Stripe test mode on 2026-12-31.
        }
        $hasMore = count($found) > (int) $start + $limit;

        return new Response(200, [
            'object' => 'search_result',
            'data' => array_slice($found, (int) $start, $limit),
            'has_more' => $hasMore,
            'next_page' => $hasMore ? base64_encode((string) ((int) $start + $limit)) : null,
            'url' => $request->path,
        ]);
    }

    /** @return array<string, mixed> */
    public static function read(object $object, ApiVersion $version): array
    {
        $shown = json_decode(json_encode(Library::show($object, $version), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true);

        return is_array($shown) ? Library::named($shown) : [];
    }

    /** @return array{list<Closure(array<array-key, mixed>): bool>, bool} What every object is asked, and whether one yes is enough. */
    private function clauses(string $query, string $kind): array
    {
        $clauses = $words = [];
        $isOpen = false;
        $position = 0;
        while (preg_match(self::CLAUSE, $query, $match, PREG_UNMATCHED_AS_NULL, $position) === 1) {
            $position += strlen((string) $match[0]);
            $clauses[] = $this->clause($match, $kind);
            if ($position === strlen($query)) {
                break;
            }
            $isWord = preg_match('/\G(AND|OR)(?:\s+|$)/i', $query, $word, 0, $position) === 1;
            $words[$isWord ? strtoupper($word[1]) : 'AND'] = true; // Nothing between two of them means AND.
            $position += $isWord ? strlen($word[0]) : 0;
            $isOpen = $position === strlen($query);
        }
        if ($clauses === [] || $isOpen || $position < strlen($query)) {
            throw preg_match('/\G\s*-?([a-z0-9_.]+)\s*:\s*([a-z_]+)\b/i', $query, $bare, 0, $position) === 1
                ? StripeError::refusedValue('Ensure you have properly quoted values while searching. Try updating your query to `'."{$bare[1]}:\"{$bare[2]}\"".'`.')
                : StripeError::refusedValue('We were unable to parse your search query. Try using the format `metadata["key"]:"value"` to query for metadata or key:"value" to query for other fields.');
        }
        if (count($words) > 1) {
            throw StripeError::refusedValue('A search query combines its clauses with AND or with OR, not with both.');
        }
        if (count($clauses) > self::MOST_CLAUSES) {
            throw StripeError::refusedValue('A search query has at most '.self::MOST_CLAUSES.' clauses.');
        }

        return [$clauses, isset($words['OR'])];
    }

    /**
     * @param  array<array-key, string|null>  $match
     * @return Closure(array<array-key, mixed>): bool
     */
    private function clause(array $match, string $kind): Closure
    {
        $field = (string) $match[2];
        $key = $match[3] ?? $match[4] ?? null;
        $sign = (string) $match[5];
        $quoted = $match[6] ?? $match[7] ?? null;
        $plain = $match[8] ?? null;
        $type = self::FIELDS[$kind][$field] ?? throw StripeError::refusedValue("Field `{$field}` is an unsupported search field for resource `{$kind}s`. See http://stripe.com/docs/search#query-fields-for-".str_replace('_', '', $kind).'s for a list of supported fields.');
        if (($field === 'metadata') !== ($key !== null)) {
            throw StripeError::refusedValue('Name one key of the metadata, such as metadata["order"].');
        }
        $isNull = strtolower((string) $plain) === 'null' && $sign === ':';
        $isAllowed = match (true) {
            $isNull => true,
            $type === 'number' => $sign !== '~' && is_numeric($quoted ?? $plain),
            $sign === '~' => $quoted !== null && in_array($type, ['address', 'text'], true),
            default => $sign === ':',
        };
        if (! $isAllowed) {
            throw StripeError::refusedValue("The operator `{$sign}` is not a supported search operator for field `{$field}` in resource `{$kind}s`.");
        }
        $wanted = stripslashes($quoted ?? (string) $plain);
        $test = function (array $object) use ($field, $key, $sign, $type, $isNull, $wanted): bool {
            $value = $object;
            foreach ($key === null ? explode('.', str_replace('last_finalization_error_', 'last_finalization_error.', $field)) : ['metadata', $key] as $step) {
                $value = is_array($value) ? $value[$step] ?? null : null;
            }
            if ($isNull || $value === null) {
                return $isNull && $value === null;
            }
            $value = is_bool($value) ? ($value ? 'true' : 'false') : (is_scalar($value) ? (string) $value : '');

            return match (true) {
                $type === 'number' => match ($sign) {
                    '<' => $value < $wanted,
                    '<=' => $value <= $wanted,
                    '>' => $value > $wanted,
                    '>=' => $value >= $wanted,
                    default => $value === $wanted,
                },
                $sign === '~' => mb_strlen($wanted) >= 3 && mb_stripos($value, $wanted) !== false, // It finds nothing by less.
                // Whole words of a text are enough. Checked in Stripe test mode on 2026-12-28.
                $type === 'text' => preg_match('/(?<![\pL\pN])'.preg_quote($wanted, '/').'(?![\pL\pN])/iu', $value) === 1,
                default => mb_strtolower($value) === mb_strtolower($wanted),
            };
        };

        return $match[1] === '-' ? fn (array $object): bool => ! $test($object) : $test;
    }
}
