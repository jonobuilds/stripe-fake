<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Orders of carbon removal. Stripe changes the prices and what is left, so only what follows from them is compared. */
final class ClimateStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return Version::isBefore('2023-10-16') ? [] : [
            'order carbon removal' => function (Story $story): void {
                $orders = $story->stripe->climate->orders;
                $order = $story->tell('order', fn () => $orders->create(['product' => 'climsku_charm_industrial_2025', 'metric_tons' => '0.010', 'currency' => 'gbp', 'beneficiary' => ['public_name' => 'Jenny Rosen'], 'metadata' => ['cart' => '1']]));
                $story->tell('see it with the product', fn () => $orders->retrieve($order->id, ['expand' => ['product']]));
                $story->tell('change it', fn () => $orders->update($order->id, ['beneficiary' => ['public_name' => 'Jenny'], 'metadata' => ['x' => '2']]));
                $story->tell('cancel', fn () => $orders->cancel($order->id));
                $story->tell('cancel again', fn () => $orders->cancel($order->id));
                $story->tell('change it afterwards', fn () => $orders->update($order->id, ['metadata' => ['x' => '3']]));
            },
            'order carbon removal for an amount' => function (Story $story): void {
                $orders = $story->stripe->climate->orders;
                $order = $story->tell('order', fn () => $orders->create(['product' => 'climsku_charm_industrial_2025', 'amount' => 1030, 'currency' => 'gbp', 'beneficiary' => ['public_name' => 'Jenny Rosen']]));
                $orders->cancel($order->id);
                $story->tell('product', fn () => $story->stripe->climate->products->retrieve('climsku_vaulted_2026'));
                $story->tell('whole tons', fn () => $story->stripe->climate->products->retrieve('climsku_reverion_2027'));
                $story->tell('supplier', fn () => $story->stripe->climate->suppliers->retrieve('climsup_lithos'));
            },
            'order carbon removal with a mistake' => function (Story $story): void {
                $orders = $story->stripe->climate->orders;
                $order = fn (array $params) => fn () => $orders->create($params + ['product' => 'climsku_charm_industrial_2025', 'currency' => 'gbp']);
                $story->tell('nothing', $order([]));
                $story->tell('both', $order(['amount' => 1000, 'metric_tons' => '1']));
                $story->tell('unknown product', $order(['amount' => 1000, 'product' => 'climsku_nope']));
                $story->tell('no product', fn () => $orders->create(['amount' => 1000]));
                $story->tell('too small', $order(['amount' => 1]));
                $story->tell('too much', $order(['metric_tons' => '500', 'product' => 'climsku_reverion_2027']));
                $story->tell('part of a ton', $order(['metric_tons' => '1.5', 'product' => 'climsku_reverion_2027']));
                $story->tell('too exact', $order(['metric_tons' => '0.0001']));
                $story->tell('no tons', $order(['metric_tons' => '0']));
                $story->tell('no number', $order(['metric_tons' => 'abc']));
                $story->tell('unknown order', fn () => $orders->retrieve('climorder_nope'));
                $story->tell('unknown product to see', fn () => $story->stripe->climate->products->retrieve('climsku_nope'));
                $story->tell('unknown supplier', fn () => $story->stripe->climate->suppliers->retrieve('climsup_nope'));
            },
        ];
    }
}
