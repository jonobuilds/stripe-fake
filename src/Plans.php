<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Plans are the older name of recurring prices. Every one is both: a plan and a price with the same ID.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/plans
 */
final readonly class Plans implements Endpoints
{
    private const PATH = '/v1/plans';

    public function __construct(private Catalogue $catalogue, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->create(...),
            'GET '.self::PATH => $this->list(...),
            'GET '.self::PATH.'/{id}' => $this->retrieve(...),
            'POST '.self::PATH.'/{id}' => $this->update(...),
            'DELETE '.self::PATH.'/{id}' => $this->delete(...),
        ];
    }

    /** What a recurring price is as a plan. */
    public static function of(Price $price): Record
    {
        return new Record('plan', $price->id, $price->account, [
            'active' => $price->isActive,
            'aggregate_usage' => $price->aggregateUsage,
            'amount' => str_contains($price->amount, '.') ? null : (int) $price->amount,
            'amount_decimal' => $price->amount,
            'billing_scheme' => 'per_unit',
            'currency' => $price->currency,
            'interval' => $price->recurring['interval'] ?? 'month',
            'interval_count' => $price->recurring['interval_count'] ?? 1,
            'metadata' => $price->metadata,
            'meter' => $price->meter,
            'nickname' => $price->nickname,
            'product' => $price->product,
            'trial_period_days' => $price->trialDays,
            'usage_type' => $price->usageType,
        ], $price->created);
    }

    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        foreach (['billing_scheme' => 'per_unit', 'tiers' => null, 'tiers_mode' => null, 'transform_usage' => null] as $name => $only) {
            if (isset($given[$name]) && $given[$name] !== $only) {
                throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, "the {$name} parameter with that value");
            }
        }
        $product = $given['product'] ?? throw StripeError::missingParameter('product');
        $id = is_string($given['id'] ?? null) ? $given['id'] : null;
        if ($id !== null && $this->catalogue->price($id, $request->account()) !== null) {
            throw StripeError::rule("There is a plan {$id} already.", code: 'resource_already_exists');
        }
        $new = is_array($product) ? $this->product($product, $request) : null;
        $productId = $new->id ?? (is_string($product) ? $product : '');
        if ($new === null && $this->catalogue->product($productId, $request->account()) === null) {
            throw StripeError::noSuchProduct($productId, 'product');
        }
        $sent = $request->params;
        $price = $this->catalogue->newPrice(Parameters::of($request, [
            'currency' => $sent['currency'],
            'recurring' => array_intersect_key($sent, ['interval' => 1, 'interval_count' => 1, 'usage_type' => 1, 'meter' => 1, 'aggregate_usage' => 1]),
            ...(isset($sent['amount']) ? ['unit_amount' => $sent['amount']] : []),
            ...(isset($sent['amount_decimal']) ? ['unit_amount_decimal' => $sent['amount_decimal']] : []),
        ]), $productId, $request->account(), $id ?? Id::make('plan'));
        $price->isActive = ($given['active'] ?? true) === true;
        $price->nickname = is_string($given['nickname'] ?? null) ? $given['nickname'] : null;
        $price->metadata = Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []);
        $price->trialDays = is_int($given['trial_period_days'] ?? null) ? $given['trial_period_days'] : null;
        if ($new !== null) {
            $this->catalogue->add($new);
            $this->events->record('product.created', $new);
        }
        $this->catalogue->add($price);
        $this->events->record('price.created', $price);

        return new Response(200, self::of($price)->toArray($version));
    }

    /** @param  array<array-key, mixed>  $given */
    private function product(array $given, RecordedRequest $request): Product
    {
        $name = $given['name'] ?? throw StripeError::missingParameter('product[name]');
        $product = new Product(is_string($given['id'] ?? null) ? $given['id'] : Id::make('prod'), is_string($name) ? $name : '', $request->account());
        foreach (array_keys(array_diff_key($given, ['id' => 1, 'name' => 1, 'active' => 1, 'metadata' => 1])) as $other) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, "the product[{$other}] parameter");
        }
        $product->isActive = ($given['active'] ?? 'true') === 'true';
        $product->metadata = Metadata::merge([], is_array($given['metadata'] ?? null) ? $given['metadata'] : []);

        return $product;
    }

    private function list(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'GET '.self::PATH);

        return Page::inOrder(
            array_reverse($this->catalogue->prices($request->account())),
            fn (Price $price): bool => $price->recurring !== null
                && ($given['active'] ?? $price->isActive) === $price->isActive
                && ($given['product'] ?? $price->product) === $price->product
                && Lists::isWithin($given['created'] ?? null, $price->created),
            fn (Price $price): array => self::of($price)->toArray($version),
            Parameters::ofPage($request),
            $request->path,
            fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'plan', $id, $name),
        );
    }

    private function retrieve(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'GET '.self::PATH.'/{id}');

        return new Response(200, self::of($this->find($id, $request))->toArray($version));
    }

    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'/{id}');
        $price = $this->find($id, $request);
        if (isset($given['product'])) {
            throw Exceptions\UnsupportedRequest::detail($request->method, $request->path, 'the product parameter');
        }
        $before = clone $price;
        $price->isActive = ($given['active'] ?? $price->isActive) === true;
        $price->nickname = array_key_exists('nickname', $given) ? (is_string($given['nickname']) ? $given['nickname'] : null) : $price->nickname;
        $price->trialDays = is_int($given['trial_period_days'] ?? null) ? $given['trial_period_days'] : $price->trialDays;
        if (array_key_exists('metadata', $given)) {
            $price->metadata = Metadata::merge($price->metadata, is_array($given['metadata']) ? $given['metadata'] : '');
        }
        $this->events->changed('price.updated', $before, $price);

        return new Response(200, self::of($price)->toArray($version));
    }

    /** Subscriptions that have the plan go on. */
    private function delete(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'DELETE '.self::PATH.'/{id}');
        $price = $this->find($id, $request);
        $this->events->record('price.deleted', $price);
        $this->catalogue->deletePrice($price);
        $plan = self::of($price);
        $plan->isDeleted = true;

        return new Response(200, $plan->toArray($version));
    }

    private function find(string $id, RecordedRequest $request): Price
    {
        $price = $this->catalogue->price($id, $request->account());

        return $price?->recurring === null ? throw StripeError::noSuch(404, 'plan', $id, 'plan') : $price;
    }
}
