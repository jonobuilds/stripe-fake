<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * One page of a list, newest first.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/pagination
 */
final class Page
{
    private const DEFAULT_LIMIT = 10;

    private const LARGEST_LIMIT = 100;

    /** The parameters that every list takes. */
    public const PARAMETERS = ['ending_before', 'limit', 'starting_after'];

    /**
     * @template T of Product|Price|PaymentMethod|Subscription|Invoice
     *
     * @param  array<string, T>  $all  Everything that the account has, by ID, oldest first.
     * @param  callable(T): bool  $isWanted
     * @param  callable(string, string): StripeError  $missing  The error for an unknown ID, given that ID and the parameter.
     */
    public static function of(array $all, callable $isWanted, Parameters $params, string $url, callable $missing, ApiVersion $version): Response
    {
        $limit = self::limit($params);
        $after = $params->string('starting_after');
        $before = $params->string('ending_before');
        if ($after !== null && $before !== null) {
            throw StripeError::refusedValue('A list takes starting_after or ending_before, not both.');
        }
        foreach (['starting_after' => $after, 'ending_before' => $before] as $name => $id) {
            if ($id !== null && ! isset($all[$id])) {
                throw $missing($id, $name);
            }
        }

        $newestFirst = array_reverse($all);
        $position = array_search($after ?? $before, array_keys($newestFirst), true);
        $range = match (true) {
            $after !== null => array_slice($newestFirst, (int) $position + 1),
            $before !== null => array_slice($newestFirst, 0, (int) $position),
            default => $newestFirst,
        };
        $found = array_values(array_filter($range, $isWanted));

        // Going back, the page is the one next to where you were.
        $page = $before === null ? array_slice($found, 0, $limit) : array_slice($found, -$limit);

        return new Response(200, [
            'object' => 'list',
            'data' => array_map(fn (Product|Price|PaymentMethod|Subscription|Invoice $object): array => $object->toArray($version), $page),
            'has_more' => count($found) > $limit,
            'url' => $url,
        ]);
    }

    /** "Limit can range between 1 and 100." Stripe test mode uses the nearest of the two for anything else, checked on 2026-12-28. */
    private static function limit(Parameters $params): int
    {
        $limit = $params->string('limit') ?? (string) self::DEFAULT_LIMIT;

        return preg_match('/^-?[0-9]{1,9}$/', $limit) === 1
            ? max(1, min(self::LARGEST_LIMIT, (int) $limit))
            : throw StripeError::notAnInteger('limit');
    }
}
