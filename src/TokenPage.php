<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * One page of a list below /v2, which goes on with the address of the next one. Checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api-v2-overview#list-pagination
 */
final class TokenPage
{
    private const DEFAULT_LIMIT = 10;

    /** The largest limit of a list, and what Stripe says about a larger one. The others have none. Checked in Stripe test mode on 2026-12-30. */
    private const LARGEST = [
        '#/v2/core/accounts$#' => [20, 'Limit cannot be greater than 20'],
        '#/v2/core/accounts/[^/]+/persons$#' => [20, 'Limit must be greater than 0, and cannot be greater than 20'],
        '#/financial_accounts$#' => [20, 'limit must be between 1 and 20'],
        '#/financial_addresses$#' => [50, 'Limit must be between 1 and 50'],
        '#/(transactions|transaction_entries)$#' => [100, 'limit must be between 1 and 100'],
        '#/(received_credits|inbound_transfers)$#' => [100, 'Limit must be between 1 and 100'],
        '#/(outbound_payments|payout_intents)$#' => [100, 'limit must be less than or equal to 100'],
        '#/product_catalog/imports$#' => [100, 'Value must be less than or equal to 100'],
        '#/(payout_methods|us_bank_accounts|gb_bank_accounts)$#' => [1000, 'Value must be less than or equal to 1000'],
    ];

    /**
     * @param  array<string, array<string, mixed>>  $all  By ID, in the order of the list.
     * @param  array<string, mixed>  $given  The parameters, as JsonInput reads them.
     */
    public static function of(array $all, RecordedRequest $request, array $given): Response
    {
        $limit = is_int($given['limit'] ?? null) ? $given['limit'] : self::DEFAULT_LIMIT;
        if ($limit < 1) {
            throw StripeError::invalidFields(['limit' => 'Value must be greater than 0']);
        }
        foreach (self::LARGEST as $path => [$most, $why]) {
            if ($limit > $most && preg_match($path, $request->path) === 1) {
                throw StripeError::invalidFields(['limit' => $why]);
            }
        }
        $filters = array_diff_key($request->params, ['limit' => 1, 'page' => 1]);
        $ids = array_keys($all);
        $start = 0;
        if (isset($given['page'])) {
            [$isBack, $id, $of, $left] = self::read($given['page']) ?? throw StripeError::invalidFields(['page' => 'Invalid value for page token parameter.']);
            if ($of !== self::sign($request, $filters)) {
                throw StripeError::invalidFields(['page' => 'Invalid query parameter filter provided.']);
            }
            // A token names the object at the edge, so that what came later does not move the page.
            $position = array_search($id, $ids, true);
            // When that object is gone, the page goes on with the one after it.
            $position = $position === false ? max(0, count($ids) - $left + 1) : $position;
            $start = $isBack ? max(0, $position - $limit) : $position;
        }
        $url = fn (bool $isBack, int $at): string => $request->path.'?'.http_build_query(['page' => self::token($isBack, $ids[$at], self::sign($request, $filters), count($ids) - $at), ...$filters, 'limit' => $limit]);

        return new Response(200, [
            'data' => array_values(array_slice($all, $start, $limit)),
            'next_page_url' => isset($ids[$start + $limit]) ? $url(false, $start + $limit) : null,
            'previous_page_url' => $start > 0 && isset($ids[$start]) ? $url(true, $start) : null,
        ]);
    }

    /** @param  array<array-key, mixed>  $filters */
    private static function sign(RecordedRequest $request, array $filters): string
    {
        return substr(hash('sha256', $request->account().$request->path.json_encode($filters, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 16);
    }

    /** @param  int  $left  How many objects there are from this one on. */
    private static function token(bool $isBack, string $id, string $of, int $left): string
    {
        return 'page_'.bin2hex(($isBack ? '<' : '>')."{$of}{$left}:{$id}");
    }

    /** @return array{bool, string, string, int}|null */
    private static function read(mixed $token): ?array
    {
        if (! is_string($token) || preg_match('/^page_(?:3c|3e)((?:[0-9a-f]{2}){17,})$/D', $token, $parts) !== 1) {
            return null;
        }
        $text = (string) hex2bin($parts[1]);

        [$left, $id] = explode(':', substr($text, 16), 2) + [1 => ''];

        return ctype_digit($left) ? [str_starts_with($token, 'page_3c'), $id, substr($text, 0, 16), (int) $left] : null;
    }
}
