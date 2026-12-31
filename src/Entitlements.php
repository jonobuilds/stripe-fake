<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * The features of products, and which of them a customer has through a subscription. Newer API versions have them.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/entitlements
 */
final class Entitlements implements Endpoints
{
    private const FEATURES = '/v1/entitlements/features';

    private const ACTIVE = '/v1/entitlements/active_entitlements';

    private const OF_PRODUCT = '/v1/products/{id}/features';

    /** The states in which a customer can use what they subscribed to. */
    private const ENTITLING = ['active', 'past_due', 'trialing'];

    /** @var array<string, array{period: int, products: list<string>, features: list<string>}> What each subscription gives, by its ID. */
    private array $given = [];

    public function __construct(private readonly Library $library, private readonly Events $events, private readonly Catalogue $catalogue, private readonly Billing $billing) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...(new Resource(
                $this->library, $this->events, 'entitlements.feature', self::FEATURES, 'feat_test', 'id',
                create: function (array $given, RecordedRequest $request): array {
                    foreach ($this->library->records('entitlements.feature', $request->account()) as $feature) {
                        if ($feature->is('active') && $feature->text('lookup_key') === ($given['lookup_key'] ?? null)) { // The key of an archived one is free. Checked in Stripe test mode on 2026-12-31.
                            throw StripeError::rule("The feature {$feature->id} has this lookup_key already.");
                        }
                    }

                    return ['active' => true, 'metadata' => [], ...$given];
                },
                filters: ['archived' => '', 'lookup_key' => 'lookup_key'],
                isListed: fn (array $feature, array $given): bool => ! is_bool($given['archived'] ?? null) || $feature['active'] !== $given['archived'],
                called: 'feature',
            ))->routes(),
            'POST '.self::OF_PRODUCT => $this->attach(...),
            'GET '.self::OF_PRODUCT => function (RecordedRequest $request, ApiVersion $version, string $product): Response {
                $this->product($product, $request);

                return $this->list($request, $version, 'GET '.self::OF_PRODUCT, $this->featuresOf($product, $request->account()));
            },
            'GET '.self::OF_PRODUCT.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $product, string $id): Response {
                Input::read($request, $version, 'GET '.self::OF_PRODUCT.'/{id}');

                return new Response(200, $this->attached($product, $id, $request)->toArray($version));
            },
            'DELETE '.self::OF_PRODUCT.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $product, string $id): Response {
                Input::read($request, $version, 'DELETE '.self::OF_PRODUCT.'/{id}');
                $attached = $this->attached($product, $id, $request);
                $this->library->forget($attached);
                $attached->isDeleted = true;

                return new Response(200, $attached->toArray($version));
            },
            'GET '.self::ACTIVE => function (RecordedRequest $request, ApiVersion $version): Response {
                $given = Input::read($request, $version, 'GET '.self::ACTIVE);
                $customer = is_string($given['customer'] ?? null) ? $given['customer'] : '';
                if ($this->library->find('customer', $customer, $request->account()) === null) {
                    throw StripeError::noSuchCustomer($customer, 400, 'customer');
                }

                return $this->list($request, $version, 'GET '.self::ACTIVE, $this->activeFor($customer, $request->account()));
            },
            'GET '.self::ACTIVE.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::ACTIVE.'/{id}');
                $found = $this->library->record('entitlements.active_entitlement', $id, $request->account()) ?? throw StripeError::noSuch(404, 'active entitlement', $id, 'id');

                return new Response(200, $found->toArray($version));
            },
        ];
    }

    /**
     * A subscription began, changed or ended. Features that a product got later come with the next period.
     *
     * @link https://docs.stripe.com/billing/entitlements#attach-features
     */
    public function follow(Subscription $subscription): void
    {
        if (! isset($this->given[$subscription->id]) && $this->library->records('product_feature', $subscription->account) === []) {
            return;
        }
        $before = $this->activeFor($subscription->customer, $subscription->account);
        $products = array_map(fn (SubscriptionItem $item): string => $item->price->product, $subscription->items);
        $now = $this->given[$subscription->id] ?? null;
        if (! in_array($subscription->status, self::ENTITLING, true)) {
            unset($this->given[$subscription->id]);
        } elseif ($now === null || $now['period'] !== $subscription->periodStart || $now['products'] !== $products) {
            $this->given[$subscription->id] = ['period' => $subscription->periodStart, 'products' => $products, 'features' => $this->featuresIn($products, $subscription->account)];
        }
        $this->tell($subscription, $before);
    }

    /** @param  list<Record>  $before */
    private function tell(Subscription $subscription, array $before): void
    {
        $customer = $subscription->customer;
        $wanted = array_unique(array_merge(...array_map(
            fn (Subscription $other): array => $this->given[$other->id]['features'] ?? [],
            array_values(array_filter([...$this->billing->subscriptions($subscription->account), $subscription], fn (Subscription $other): bool => $other->customer === $customer)),
        )));
        $had = array_map(fn (Record $entitlement): ?string => $entitlement->text('feature'), $before);
        foreach ($before as $entitlement) {
            if (! in_array($entitlement->text('feature'), $wanted, true)) {
                $this->library->forget($entitlement);
            }
        }
        foreach (array_diff($wanted, $had) as $feature) {
            $this->library->add(new Record('entitlements.active_entitlement', Id::make('ent_test'), $subscription->account, [
                'customer' => $customer,
                'feature' => $feature,
                'lookup_key' => $this->library->record('entitlements.feature', $feature, $subscription->account)?->text('lookup_key'),
            ]));
        }
        $now = $this->activeFor($customer, $subscription->account);
        if (array_column($now, 'id') !== array_column($before, 'id')) {
            $summary = $this->summary($customer, $now);
            $this->events->afterwards(fn () => $this->events->describe('entitlements.active_entitlement_summary.updated', $summary, ['entitlements' => $this->summary($customer, $before)['entitlements']], $subscription->account));
        }
    }

    /**
     * @param  list<Record>  $entitlements
     * @return array<string, mixed>
     */
    private function summary(string $customer, array $entitlements): array
    {
        return [
            'object' => 'entitlements.active_entitlement_summary',
            'customer' => $customer,
            'entitlements' => [
                'object' => 'list',
                'data' => array_map(fn (Record $one): array => $one->toArray($this->events->version()), $entitlements),
                'has_more' => false,
                'url' => "/v1/customer/{$customer}/entitlements",
            ],
            'livemode' => false,
        ];
    }

    /** @link https://docs.stripe.com/api/product-feature/attach */
    private function attach(RecordedRequest $request, ApiVersion $version, string $product): Response
    {
        $given = Input::read($request, $version, 'POST '.self::OF_PRODUCT);
        $this->product($product, $request);
        $id = is_string($given['entitlement_feature'] ?? null) ? $given['entitlement_feature'] : '';
        $feature = $this->library->record('entitlements.feature', $id, $request->account()) ?? throw StripeError::noSuch(400, 'feature', $id, 'entitlement_feature');
        if (! $feature->is('active')) {
            throw StripeError::rule("You can only attach active=true features to a product. Feature entitlement_feature={$id} is inactive.", 'entitlement_feature');
        }
        foreach ($this->featuresOf($product, $request->account()) as $other) {
            if ($other->values['entitlement_feature'] === $feature) {
                throw StripeError::rule("The product {$product} has the feature {$id} already.", 'entitlement_feature');
            }
        }
        $attached = $this->library->add(new Record('product_feature', Id::make('prodft'), $request->account(), ['entitlement_feature' => $feature, 'product' => $product]));

        return new Response(200, $attached->toArray($version));
    }

    /**
     * @param  list<string>  $products
     * @return list<string>
     */
    private function featuresIn(array $products, ?string $account): array
    {
        $features = [];
        foreach ($products as $product) {
            foreach ($this->featuresOf($product, $account) as $attached) {
                $feature = $attached->values['entitlement_feature'];
                if ($feature instanceof Record) { // An archived one too, as long as the product has it. Checked in Stripe test mode on 2026-12-31.
                    $features[$feature->id] = $feature->id;
                }
            }
        }

        return array_values($features);
    }

    /** @return list<Record> */
    private function featuresOf(string $product, ?string $account): array
    {
        return array_values(array_filter($this->library->records('product_feature', $account), fn (Record $attached): bool => $attached->text('product') === $product));
    }

    /** @return list<Record> */
    private function activeFor(string $customer, ?string $account): array
    {
        return array_values(array_filter($this->library->records('entitlements.active_entitlement', $account), fn (Record $one): bool => $one->text('customer') === $customer));
    }

    /** @param  list<Record>  $all */
    private function list(RecordedRequest $request, ApiVersion $version, string $endpoint, array $all): Response
    {
        Input::read($request, $version, $endpoint);

        return Page::inOrder(
            array_reverse(array_combine(array_column($all, 'id'), $all)), fn (): bool => true, fn (Record $one): array => $one->toArray($version),
            Parameters::ofPage($request), $request->path, fn (string $id, string $name): StripeError => StripeError::noSuch(400, 'feature', $id, $name),
        );
    }

    private function product(string $id, RecordedRequest $request): void
    {
        if ($this->catalogue->product($id, $request->account()) === null) {
            throw StripeError::noSuch(404, 'product', $id, 'product');
        }
    }

    private function attached(string $product, string $id, RecordedRequest $request): Record
    {
        $found = $this->library->record('product_feature', $id, $request->account());

        return $found?->text('product') === $product ? $found : throw StripeError::noSuch(404, 'product feature', $id, 'id');
    }
}
