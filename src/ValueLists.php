<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Lists of e-mail addresses, countries and so on, which the rules of Radar use.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/radar/lists
 */
final readonly class ValueLists implements Endpoints
{
    private const PATH = '/v1/radar/value_lists';

    private const ITEMS = '/v1/radar/value_list_items';

    /** What a value has to look like. Only the one for email was checked with Stripe. */
    private const PATTERNS = [
        'card_bin' => '/^\d{6,8}$/',
        'country' => '/^[A-Z]{2}$/',
        'customer_id' => '/^cus_\w+$/',
        'email' => '/^[^@\s]+@[^@\s]+\.[^@\s]+$/',
        'ip_address' => '/^[\d.]+$|^[\da-fA-F:]+$/',
    ];

    public function __construct(private Library $library, private Events $events, private DefaultLists $defaults) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return array_map(fn (Closure $route): Closure => function (RecordedRequest $request, ApiVersion $version, string $id = '', string $other = '') use ($route): Response {
            $this->defaults->open($request->account());
            if ($request->method !== 'GET' && $this->library->record('radar.value_list', $id, $request->account())?->text('created_by') === 'Stripe') {
                throw StripeError::rule('This list is one of those that Stripe made for its own rules. Only what is in it can change.', 'list');
            }

            return $route($request, $version, $id, $other);
        }, $this->own());
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    private function own(): array
    {
        return [
            ...(new Resource(
                $this->library, $this->events, 'radar.value_list', self::PATH, 'rsl', 'value_list',
                create: function (array $given, RecordedRequest $request): array {
                    $this->ensureFree($given, null, $request->account());
                    $id = Id::make('rsl');

                    return ['id' => $id, 'created_by' => 'API', 'item_type' => 'string', ...$given, 'list_items' => new Contents(fn (): array => $this->defaults->items($id, $request->account()), self::ITEMS."?value_list={$id}", hasTotal: false)];
                },
                update: function (array $given, Record $list, RecordedRequest $request): array {
                    $this->ensureFree($given, $list, $request->account());

                    return Input::merge($list->values, $given);
                },
                filters: ['alias' => 'alias', 'contains' => ''],
                isListed: fn (array $list, array $given): bool => ! isset($given['contains']) || $this->holds($list, $given['contains']),
                called: 'value list',
            ))->routes(),
            ...(new Resource(
                $this->library, $this->events, 'radar.value_list_item', self::ITEMS, 'rsli', 'item',
                create: fn (array $given, RecordedRequest $request): array => $this->item($given, $request->account()),
                filters: ['value' => '', 'value_list' => 'value_list'],
                without: ['update'],
                // Part of a value is enough.
                isListed: fn (array $item, array $given): bool => ! is_string($given['value'] ?? null) || (is_string($item['value']) && str_contains($item['value'], $given['value'])),
                called: 'value list item',
            ))->routes(),
        ];
    }

    /** @param  array<string, mixed>  $list */
    private function holds(array $list, mixed $value): bool
    {
        foreach ($this->library->all('radar.value_list_item', null) as $item) {
            if ($item instanceof Record && $item->text('value_list') === $list['id'] && $item->text('value') === $value) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $given */
    private function ensureFree(array $given, ?Record $list, ?string $account): void
    {
        if (is_string($given['alias'] ?? null) && DefaultLists::isAlias($given['alias'])) {
            throw StripeError::rule('Stripe has a list of its own with this alias.', 'alias');
        }
        foreach (isset($given['alias']) ? $this->library->records('radar.value_list', $account) : [] as $other) {
            if ($other !== $list && $other->text('alias') === $given['alias']) {
                throw StripeError::rule('Another list has this alias already.', 'alias');
            }
        }
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function item(array $given, ?string $account): array
    {
        $id = is_string($given['value_list'] ?? null) ? $given['value_list'] : '';
        $value = is_string($given['value'] ?? null) ? $given['value'] : '';
        $list = $this->library->record('radar.value_list', $id, $account) ?? throw StripeError::noSuch(400, 'value list', $id, 'value_list');
        $type = (string) $list->text('item_type');
        if (preg_match(self::PATTERNS[$type] ?? '/./', $value) !== 1) {
            throw StripeError::rule("The value does not fit a list of the type {$type}.", 'value');
        }
        foreach ($this->defaults->items($id, $account) as $other) {
            if ($other->text('value') === $value) {
                throw StripeError::rule('The list has this value already.', 'value');
            }
        }

        return [...$given, 'created_by' => 'API'];
    }
}
