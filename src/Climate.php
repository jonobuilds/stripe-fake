<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use stdClass;

/**
 * Orders of carbon removal, and the products and suppliers behind them.
 *
 * Checked in Stripe test mode on 2026-12-29, except for what only Stripe does to an order: that follows the documentation.
 * The products are a few of Stripe's, with the prices of that day as examples, because Stripe changes them.
 *
 * @internal
 *
 * @link https://docs.stripe.com/climate/orders
 */
final readonly class Climate implements Endpoints
{
    private const ORDER = 'climate.order';

    private const PRODUCT = 'climate.product';

    private const SUPPLIER = 'climate.supplier';

    private const PATH = '/v1/climate';

    /** Name, method, and the city, region, country, latitude and longitude. */
    private const SUPPLIERS = [
        'charm_industrial' => ['Charm Industrial', 'biomass_carbon_removal_and_storage', ['San Francisco', 'CA', 'US', 37.7480408, -122.4057404]],
        'lithos' => ['Lithos', 'enhanced_weathering', ['San Francisco', 'CA', 'US', 37.7749, -122.4194]],
        'reverion' => ['Reverion', 'biomass_carbon_removal_and_storage', ['Eresing', null, 'Germany', 48.096251, 11.025098]],
        'vaulted' => ['Vaulted Deep', 'biomass_carbon_removal_and_storage', ['Houston', 'TX', 'US', 29.7604, -95.3698]],
    ];

    /** Name, year, when it was made, tons that are left, the smallest part of a ton in thousandths, the price of a ton without and the fees in each currency, and the suppliers. */
    private const PRODUCTS = [
        'charm_industrial_2025' => ['Charm Industrial 2025', 2025, 1785715200, '999996.988', 1, ['eur' => [57820, 1735], 'gbp' => [50507, 1515], 'usd' => [67500, 2025]], ['charm_industrial']],
        'frontier_offtake_portfolio_2027' => ["Frontier's 2027 offtake portfolio", 2027, 1688169600, '3379643.624213', 1, ['eur' => [44960, 1349], 'gbp' => [39275, 1178], 'usd' => [52500, 1575]], ['charm_industrial', 'lithos', 'vaulted']],
        'reverion_2027' => ['Reverion 2027', 2027, 1794611751, '217', 1000, ['eur' => [65100, 1953], 'gbp' => [56870, 1706], 'usd' => [76000, 2280]], ['reverion']],
        'vaulted_2026' => ['Vaulted Deep 2026', 2026, 1716940800, '994985.323832', 1, ['eur' => [38130, 1144], 'gbp' => [33305, 999], 'usd' => [44500, 1335]], ['vaulted']],
    ];

    private const HOURS_TO_CANCEL = 24;

    private Resource $orders;

    public function __construct(private Library $library, private Events $events, private Balance $balance)
    {
        $this->orders = new Resource(
            $library, $events, self::ORDER, self::PATH.'/orders', 'climorder', 'order',
            create: $this->order(...), update: $this->change(...), without: ['create'], called: 'climate order', handled: ['amount'],
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        $routes = [
            ...$this->orders->routes(),
            'POST '.self::PATH.'/orders' => $this->create(...),
            'POST '.self::PATH.'/orders/{id}/cancel' => $this->cancel(...),
        ];
        foreach ([self::PRODUCT => 'product', self::SUPPLIER => 'supplier'] as $kind => $name) {
            $path = self::PATH."/{$name}s";
            $routes["GET {$path}"] = function (RecordedRequest $request, ApiVersion $version) use ($path, $kind): Response {
                $this->stock($request->account());

                return (new Lists($this->library))->list($request, $version, "GET {$path}", $kind, []);
            };
            $routes["GET {$path}/{id}"] = function (RecordedRequest $request, ApiVersion $version, string $id) use ($path, $kind, $name): Response {
                Input::read($request, $version, "GET {$path}/{id}");
                $this->stock($request->account());
                $record = $this->library->record($kind, $id, $request->account()) ?? throw StripeError::noSuch(404, "climate {$name}", $id, $name);

                return new Response(200, $record->toArray($version));
            };
        }

        return $routes;
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::ORDER, $id);
    }

    /**
     * Stripe sells something new.
     *
     * @param  array<string, int>  $prices
     */
    public function addProduct(string $name, int $year, array $prices, string $left): Record
    {
        $this->events->begin();
        $this->stock(null);
        self::micro($left);
        $product = $this->library->add(new Record(self::PRODUCT, 'climsku_'.substr(Id::make(''), 1, 14), null, [
            '_step' => 1,
            'current_prices_per_metric_ton' => self::prices($prices),
            'delivery_year' => $year,
            'metric_tons_available' => $left,
            'name' => $name,
            'suppliers' => [$this->library->onAnyAccount(self::SUPPLIER, 'climsup_charm_industrial')],
        ]));
        $this->events->afterwards(function () use ($product): void {
            $this->events->record(self::PRODUCT.'.created', $product);
        });

        return $product;
    }

    public function setLeft(string $id, string $tons): void
    {
        self::micro($tons);
        $this->productNamed($id)->values['metric_tons_available'] = $tons;
    }

    /** @param  array<string, int>  $prices */
    public function setPrices(string $id, array $prices): void
    {
        $this->events->begin();
        $product = $this->productNamed($id);
        $before = clone $product;
        $product->values['current_prices_per_metric_ton'] = [...$product->map('current_prices_per_metric_ton'), ...self::prices($prices)];
        if ($product->values === $before->values) {
            throw new StripeFakeException("The product {$id} has this price already.");
        }
        $this->events->afterwards(fn () => $this->events->changed(self::PRODUCT.'.pricing_updated', $before, $product));
    }

    public function productNamed(string $id): Record
    {
        if ($this->library->everywhere(self::PRODUCT) === []) {
            $this->stock(null);
        }

        return $this->library->onAnyAccount(self::PRODUCT, $id) ?? throw new StripeFakeException("There is no Climate product {$id} in this fake.");
    }

    /** An order takes its tons from what is left, and a canceled one gives them back. Checked in Stripe test mode on 2026-12-30. */
    private function take(Record $order, int $sign): void
    {
        $product = $this->library->onAnyAccount(self::PRODUCT, (string) $order->text('product'));
        if ($product !== null) {
            $left = max(0, self::micro((string) $product->text('metric_tons_available')) - $sign * self::micro((string) $order->text('metric_tons')));
            $product->values['metric_tons_available'] = self::tons($left, 1_000_000);
        }
    }

    /**
     * The fee is 3% of the price, as for the products that Stripe has.
     *
     * @param  array<string, int>  $prices
     * @return array<string, array{amount_subtotal: int, amount_fees: int, amount_total: int}>
     */
    private static function prices(array $prices): array
    {
        if ($prices === [] || min($prices) < 1) {
            throw new StripeFakeException("A ton of carbon removal has a price in at least one currency, such as ['usd' => 60000].");
        }

        return array_map(fn (int $price): array => self::amounts($price, intdiv($price * 3 + 50, 100), 1000), $prices);
    }

    /** @return array{int, int}|null The price of a ton without its fees, and the fees. */
    private static function price(Record $product, string $currency): ?array
    {
        $price = $product->map('current_prices_per_metric_ton')[$currency] ?? null;

        return is_array($price) && is_int($price['amount_subtotal'] ?? null) && is_int($price['amount_fees'] ?? null) ? [$price['amount_subtotal'], $price['amount_fees']] : null;
    }

    /** Tons in millionths, which are the smallest part that Stripe shows. */
    private static function micro(string $tons): int
    {
        if (preg_match('/^(\d{1,9})(?:\.(\d{1,6}))?$/', $tons, $match) !== 1) {
            throw new StripeFakeException("'{$tons}' is not a number of metric tons. Write it like '12.5', with 6 decimals at most.");
        }

        return (int) $match[1] * 1_000_000 + (int) str_pad($match[2] ?? '', 6, '0');
    }

    private static function tons(int $parts, int $perTon): string
    {
        $shown = sprintf('%d.%0'.(strlen((string) $perTon) - 1).'d', intdiv($parts, $perTon), $parts % $perTon);

        return rtrim(rtrim($shown, '0'), '.');
    }

    /** The product of this name for the account of an order. */
    public function product(string $id, ?string $account): ?Record
    {
        $this->stock($account);

        return $this->library->record(self::PRODUCT, $id, $account);
    }

    /**
     * Something that Stripe does with an order.
     *
     * @param  array<string, mixed>  $values
     */
    public function happen(Record $order, array $values, string $event): WebhookEvent
    {
        $this->events->afterwards(fn () => $this->alter($order, $values, $event));

        return $this->events->last(self::ORDER.".{$event}");
    }

    /** Stripe cancels an order and gives the money back, or the application does. */
    public function end(Record $order, string $reason): void
    {
        $this->alter($order, ['status' => 'canceled', 'canceled_at' => Clock::now(), 'cancellation_reason' => $reason], 'canceled');
        $this->take($order, -1);
        $this->book($order, 'climate_order_refund', $order->number('amount_subtotal'), 0, 'Refund for carbon removal order');
    }

    /** @link https://docs.stripe.com/api/climate/order/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $values = $this->order(Input::read($request, $version, 'POST '.self::PATH.'/orders'), $request);
        $order = $this->library->add(new Record(self::ORDER, Id::make('climorder'), $request->account(), $values));
        $this->take($order, 1);
        $this->events->record(self::ORDER.'.created', $order, new stdClass);
        $order->values = [...$order->values, 'status' => 'confirmed', 'confirmed_at' => Clock::now()]; // Stripe tells about the order as it was before this.
        $this->book($order, 'climate_order_purchase', -$order->number('amount_subtotal'), $order->number('amount_fees'), 'Carbon removal order');

        return new Response(200, $order->toArray($version));
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function order(array $given, RecordedRequest $request): array
    {
        $amount = $given['amount'] ?? null;
        $wanted = $given['metric_tons'] ?? null;
        if ($amount === null && $wanted === null) {
            throw StripeError::missingParameter('amount');
        }
        if ($amount !== null && $wanted !== null) {
            throw StripeError::rule('Send either amount or metric_tons, not both.', 'amount', 'parameters_exclusive');
        }
        $id = is_string($given['product'] ?? null) ? $given['product'] : '';
        $product = $this->product($id, $request->account()) ?? throw StripeError::noSuch(404, 'climate product', $id, 'product');
        $step = $product->number('_step');
        $left = self::micro((string) $product->text('metric_tons_available'));
        $currency = is_string($given['currency'] ?? null) ? strtolower($given['currency']) : 'usd';
        [$price, $fee] = self::price($product, $currency) ?? throw StripeError::rule("The fake has prices for carbon removal in eur, gbp and usd, not in {$currency}.", 'currency');

        $parts = is_int($amount) ? intdiv(intdiv($amount * 1000, $price + $fee), $step) * $step : self::parts($wanted, $step);
        if ($parts < 1) {
            throw StripeError::outsideLimits('amount_too_small', 'The amount has to be at least '.self::share($price, $step).' for this product.', 'amount');
        }
        if ($parts * 1000 > $left) {
            throw StripeError::outsideLimits('amount_too_large', "There are only {$product->text('metric_tons_available')} metric tons of this product.", 'amount');
        }

        return [
            ...self::amounts($price, $fee, $parts),
            'beneficiary' => self::beneficiary($given['beneficiary'] ?? null),
            'currency' => $currency,
            'delivery_details' => [],
            'expected_delivery_year' => $product->values['delivery_year'],
            'metadata' => $given['metadata'] ?? [],
            'metric_tons' => self::tons($parts, 1000),
            'product' => $id,
            'status' => 'open',
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function change(array $given, Record $order): array
    {
        if (array_key_exists('beneficiary', $given)) {
            $given['beneficiary'] = self::beneficiary($given['beneficiary']);
        }

        return Input::merge($order->values, $given);
    }

    /** @link https://docs.stripe.com/api/climate/order/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'/orders/{id}/cancel');
        $order = $this->library->record(self::ORDER, $id, $request->account()) ?? throw StripeError::noSuch(404, 'climate order', $id, 'order');
        if ($order->text('status') !== 'confirmed' || Clock::now() >= $order->number('confirmed_at') + self::HOURS_TO_CANCEL * 3600) {
            throw StripeError::rule('An order can be canceled for '.self::HOURS_TO_CANCEL.' hours after it was confirmed.', 'order');
        }
        $this->end($order, 'requested');

        return new Response(200, $order->toArray($version));
    }

    /** @param  array<string, mixed>  $values */
    private function alter(Record $order, array $values, string $event): void
    {
        $before = clone $order;
        $order->values = [...$order->values, ...$values];
        $this->events->changed(self::ORDER.".{$event}", $before, $order);
    }

    private function book(Record $order, string $type, int $amount, int $fee, string $description): void
    {
        $this->balance->add(Id::make('txn'), $type, null, $amount, (string) $order->text('currency'), "{$description} by Frontier Climate {$order->id}", $order->account, isAvailable: true, fee: $fee, feeType: 'stripe_fee');
    }

    /** @return array{amount_subtotal: int, amount_fees: int, amount_total: int} */
    private static function amounts(int $price, int $fee, int $parts): array
    {
        [$subtotal, $fees] = [self::share($price, $parts), self::share($fee, $parts)];

        return ['amount_subtotal' => $subtotal, 'amount_fees' => $fees, 'amount_total' => $subtotal + $fees];
    }

    /** What some thousandths of a ton cost. */
    private static function share(int $price, int $parts): int
    {
        return intdiv($price * $parts + 500, 1000);
    }

    /** A number of tons in thousandths. */
    private static function parts(mixed $tons, int $step): int
    {
        $most = $step === 1 ? 3 : 0;
        if (! is_scalar($tons) || preg_match('/^(\d{1,9})(?:\.(\d+))?$/', (string) $tons, $match) !== 1) {
            throw StripeError::rule('metric_tons has to be a decimal number.', 'metric_tons');
        }
        $decimals = rtrim($match[2] ?? '', '0');
        if (strlen($decimals) > $most) {
            throw StripeError::rule($most === 0 ? 'This product is only sold in whole metric tons.' : "metric_tons can have {$most} decimals at most.", 'metric_tons');
        }
        $parts = (int) $match[1] * 1000 + (int) str_pad($decimals, 3, '0');

        return $parts > 0 ? $parts : throw StripeError::rule('metric_tons has to be more than zero.', 'metric_tons');
    }

    /**
     * Stripe takes the name of your business when you give none.
     *
     * @return array{public_name: string}
     */
    private static function beneficiary(mixed $given): array
    {
        $name = is_array($given) ? $given['public_name'] ?? null : null;

        return ['public_name' => is_string($name) ? $name : 'Your business'];
    }

    /** What Stripe sells. Every account sees the same. */
    private function stock(?string $account): void
    {
        if ($this->library->records(self::PRODUCT, $account) !== []) {
            return;
        }
        if ($this->library->everywhere(self::PRODUCT) !== []) { // Another account asked first. What is left and the prices are the same for this one.
            foreach ([self::SUPPLIER, self::PRODUCT] as $kind) {
                foreach ($this->library->everywhere($kind) as $record) {
                    $this->library->add(new Record($kind, $record->id, $account, $record->values, $record->created));
                }
            }

            return;
        }
        $suppliers = [];
        foreach (self::SUPPLIERS as $name => [$title, $pathway, $place]) {
            $suppliers[$name] = $this->library->add(new Record(self::SUPPLIER, "climsup_{$name}", $account, [
                'info_url' => 'https://frontierclimate.com/portfolio/'.str_replace('_', '-', $name),
                'locations' => [array_combine(['city', 'region', 'country', 'latitude', 'longitude'], $place)],
                'name' => $title,
                'removal_pathway' => $pathway,
            ]));
        }
        foreach (self::PRODUCTS as $name => [$title, $year, $created, $available, $step, $prices, $from]) {
            $this->library->add(new Record(self::PRODUCT, "climsku_{$name}", $account, [
                '_step' => $step,
                'current_prices_per_metric_ton' => array_map(fn (array $price): array => self::amounts($price[0], $price[1], 1000), $prices),
                'delivery_year' => $year,
                'metric_tons_available' => $available,
                'name' => $title,
                'suppliers' => array_values(array_intersect_key($suppliers, array_flip($from))),
            ], $created));
        }
    }
}
