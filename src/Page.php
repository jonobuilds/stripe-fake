<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * One page of a list.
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
     * The newest first, as most lists are.
     *
     * @template T of Product|Price|PaymentMethod|Subscription|Invoice|InvoiceItem|CustomerBalanceTransaction
     *
     * @param  array<string, T>  $all  Everything that the account has, by ID, oldest first.
     * @param  callable(T): bool  $isWanted
     * @param  callable(string, string): StripeError  $missing  The error for an unknown ID, given that ID and the parameter.
     */
    public static function of(array $all, callable $isWanted, Parameters $params, string $url, callable $missing, ApiVersion $version): Response
    {
        return self::inOrder(
            array_reverse($all),
            $isWanted,
            fn (Product|Price|PaymentMethod|Subscription|Invoice|InvoiceItem|CustomerBalanceTransaction $object): array => $object->toArray($version),
            $params,
            $url,
            $missing,
        );
    }

    /**
     * @template T of object
     *
     * @param  array<string, T>  $all  By ID, in the order of the list.
     * @param  callable(T): bool  $isWanted
     * @param  callable(T): array<string, mixed>  $show
     * @param  callable(string, string): StripeError  $missing
     */
    public static function inOrder(array $all, callable $isWanted, callable $show, Parameters $params, string $url, callable $missing, int $most = self::DEFAULT_LIMIT): Response
    {
        $limit = self::limit($params, $most);
        $after = $params->string('starting_after');
        $before = $params->string('ending_before');
        if ($after !== null && $before !== null) {
            throw StripeError::refusedValue('A list takes starting_after or ending_before, not both.');
        }
        foreach (['starting_after' => $after, 'ending_before' => $before] as $name => $id) {
            if ($id === '') { // Checked in Stripe test mode on 2027-01-01.
                throw StripeError::emptyParameter($name);
            }
            if ($id !== null && ! isset($all[$id])) {
                throw $missing($id, $name);
            }
        }

        $position = array_search($after ?? $before, array_keys($all), true);
        $range = match (true) {
            $after !== null => array_slice($all, (int) $position + 1),
            $before !== null => array_slice($all, 0, (int) $position),
            default => $all,
        };
        $found = array_values(array_filter($range, $isWanted));

        // Going back, the page is the one next to where you were.
        $page = $before === null ? array_slice($found, 0, $limit) : array_slice($found, -$limit);

        return new Response(200, [
            'object' => 'list',
            'data' => array_map($show, $page),
            'has_more' => count($found) > $limit,
            'url' => $url,
        ]);
    }

    /** "Limit can range between 1 and 100." Stripe test mode uses the nearest of the two for anything else, checked on 2026-12-28. Nothing counts as no limit, checked on 2027-01-01. */
    private static function limit(Parameters $params, int $default = self::DEFAULT_LIMIT): int
    {
        $limit = $params->string('limit') ?? '';
        if ($limit === '') {
            return $default;
        }

        return preg_match('/^-?[0-9]+$/', $limit) === 1
            ? max(1, min(self::LARGEST_LIMIT, (int) $limit))
            : throw StripeError::notAnInteger('limit', $limit);
    }
}
