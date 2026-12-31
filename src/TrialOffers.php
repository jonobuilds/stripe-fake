<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Trial offers: a lower price for the first periods of an item, and the price that it has after them.
 *
 * The errors come from Stripe test mode, checked on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/product_catalog/trial_offers
 */
final readonly class TrialOffers implements Endpoints
{
    private const PATH = '/v1/product_catalog/trial_offers';

    public const KIND = 'product_catalog.trial_offer';

    public function __construct(private Library $library, private Catalogue $catalogue, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return (new Resource(
            $this->library, $this->events, self::KIND, self::PATH, 'to', 'id',
            create: fn (array $given, RecordedRequest $request): array => $this->ensureFits($given, $request) + ['active' => true, 'nickname' => null],
            filters: ['active' => 'active', 'prices' => ''],
            isListed: fn (array $offer, array $given): bool => ! is_array($given['prices'] ?? null) || in_array($offer['price'] ?? null, $given['prices'], true),
            called: 'trial offer',
        ))->routes();
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function ensureFits(array $given, RecordedRequest $request): array
    {
        $duration = is_array($given['duration'] ?? null) ? $given['duration'] : [];
        $relative = is_array($duration['relative'] ?? null) ? $duration['relative'] : throw StripeError::refusedValue('A trial offer needs duration[relative].', 'duration[relative]');
        $periods = $relative['iterations'] ?? null;
        if (! is_int($periods) || $periods < 1) {
            throw StripeError::notAnInteger('duration[relative][iterations]');
        }
        $transition = is_array($given['end_behavior'] ?? null) && is_array($given['end_behavior']['transition'] ?? null) ? $given['end_behavior']['transition'] : [];
        $price = $this->price($given['price'] ?? null, 'price', $request);
        $next = $this->price($transition['price'] ?? null, 'end_behavior[transition][price]', $request);
        if ($price->currency !== $next->currency) {
            throw StripeError::billingRule("The trial is in {$price->currency}, and what follows it in {$next->currency}.");
        }

        return ['duration' => ['relative' => ['iterations' => $periods], 'type' => 'relative'], 'end_behavior' => ['transition' => ['price' => $next->id], 'type' => 'transition']] + $given;
    }

    private function price(mixed $id, string $param, RecordedRequest $request): Price
    {
        $id = is_string($id) ? $id : throw StripeError::missingParameter($param);
        $price = $this->catalogue->price($id, $request->account()) ?? throw StripeError::noSuchPrice($id, $param);

        return $price->recurring !== null ? $price : throw StripeError::billingRule("The price {$id} is for one payment. A trial offer takes recurring prices.");
    }
}
