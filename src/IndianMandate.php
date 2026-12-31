<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * What a customer with a card from India agrees to, before anybody may charge it without them. Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/india-recurring-payments
 */
final class IndianMandate
{
    private const NAMES = ['amount', 'amount_type', 'description', 'end_date', 'interval', 'interval_count', 'reference', 'start_date', 'supported_types'];

    private const LONGEST_REFERENCE = 80;

    private const DAY = 24 * 60 * 60;

    /** India is five and a half hours ahead of UTC all year. */
    private const AHEAD = 19800;

    /** Whether a card can only be charged without the customer once they agreed to it. */
    public static function isNeededFor(?PaymentMethod $card): bool
    {
        return $card?->type() === PaymentTypes::CARD && TestCards::isIndian($card->testCard);
    }

    /**
     * payment_method_options[card][mandate_options] of a payment, or of a setup, which also names the currency. Stripe takes it for every card.
     *
     * @return array<string, mixed>|null
     */
    public static function read(Parameters $card): ?array
    {
        if ($card->isEmpty('mandate_options')) {
            throw StripeError::emptyParameter($card->name('mandate_options'));
        }
        if (! $card->has('mandate_options')) {
            return null;
        }
        $given = $card->nested('mandate_options', null);
        $given->ensureOnly([...self::NAMES, 'currency']);
        $amount = self::number($given, 'amount', 1);
        $type = $given->choice('amount_type', ['fixed', 'maximum']) ?? throw StripeError::missingParameter($given->name('amount_type'));
        $interval = $given->choice('interval', ['day', 'month', 'sporadic', 'week', 'year']) ?? throw StripeError::missingParameter($given->name('interval'));
        $reference = $given->required('reference');
        if (strlen($reference) > self::LONGEST_REFERENCE) {
            throw StripeError::refusedValue("{$given->name('reference')} has at most ".self::LONGEST_REFERENCE.' characters.', $given->name('reference'));
        }
        $start = self::number($given, 'start_date');
        $end = $given->has('end_date') ? self::number($given, 'end_date') : null;
        $count = $given->has('interval_count') ? self::number($given, 'interval_count', 1) : null;
        if ($count === null && $interval !== 'sporadic') {
            throw StripeError::missingParameter('interval_count');
        }
        if (! $given->has('supported_types')) {
            throw StripeError::missingParameter($given->name('supported_types'));
        }
        $types = $given->strings('supported_types');
        foreach ($types as $place => $one) {
            if ($one !== 'india') {
                throw StripeError::refusedValue('A card has mandates for india only.', "{$given->name('supported_types')}[{$place}]");
            }
        }
        if ($end !== null && $end < $start) {
            throw StripeError::rule('A mandate cannot end before it starts.');
        }
        $yesterday = intdiv(Clock::now() + self::AHEAD, self::DAY) * self::DAY - self::AHEAD - self::DAY;
        if ($start < $yesterday) {
            throw StripeError::rule('A mandate cannot start before yesterday in India.');
        }

        return [
            'amount' => $amount, 'amount_type' => $type, ...($given->has('currency') ? ['currency' => self::currency($given)] : []), 'description' => $given->string('description'), 'end_date' => $end,
            'interval' => $interval, 'interval_count' => $count, 'reference' => $reference, 'start_date' => $start, 'supported_types' => $types,
        ];
    }

    /** The reference of what a request asks the customer to agree to. */
    public static function referenceIn(Parameters $params): ?string
    {
        $options = $params->has('payment_method_options') ? $params->nested('payment_method_options', null) : null;
        $card = $options !== null && $options->has(PaymentTypes::CARD) && ! $options->isEmpty(PaymentTypes::CARD) ? $options->nested(PaymentTypes::CARD, null) : null;

        return $card !== null && $card->has('mandate_options') && ! $card->isEmpty('mandate_options') ? $card->nested('mandate_options', null)->string('reference') : null;
    }

    /**
     * payment_settings[payment_method_options][card][mandate_options] of a subscription.
     *
     * @return array{amount: int|null, amount_type: string|null, description: string|null}|null
     */
    public static function ofSubscription(Parameters $card): ?array
    {
        if (! $card->has('mandate_options')) {
            return null;
        }
        $given = $card->nested('mandate_options', null);
        $given->ensureOnly(['amount', 'amount_type', 'description']);
        if (mb_strlen($given->string('description') ?? '') > 200) {
            throw StripeError::refusedValue('A description has at most 200 characters.', $given->name('description')); // Checked in Stripe test mode on 2026-12-30.
        }

        return ['amount' => $given->has('amount') ? self::number($given, 'amount', 1) : null, 'amount_type' => $given->choice('amount_type', ['fixed', 'maximum']), 'description' => $given->string('description')];
    }

    /** Stripe fills in what the subscription costs and is for. */
    public static function complete(Subscription $subscription, string $product): void
    {
        $given = $subscription->cardOptions['mandate_options'] ?? null;
        $given = is_array($given) ? $given : [];
        $more = count($subscription->items) - 1;
        $subscription->cardOptions = [
            'mandate_options' => [
                'amount' => max(($given['amount_type'] ?? null) === 'fixed' ? 0 : $given['amount'] ?? 0, array_sum(array_map(fn (SubscriptionItem $item): int => $item->costs(), $subscription->items))),
                'amount_type' => $given['amount_type'] ?? 'maximum',
                'description' => $given['description'] ?? $product.($more === 0 ? '' : " and {$more} more product".($more === 1 ? '' : 's')),
            ],
        ] + ($subscription->cardOptions ?? []) + ['request_three_d_secure' => 'automatic'];
    }

    /**
     * How the payment or the setup of a subscription shows it, which only a card from India has.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public static function options(array $options, ?Subscription $subscription, ?PaymentMethod $card, bool $isSetup = false): array
    {
        $agreed = $options['mandate_options'] ?? null;
        unset($options['mandate_options']);
        if ($subscription === null || ! is_array($agreed) || ! self::isNeededFor($card)) {
            return $options;
        }
        $recurring = Subscription::shortestOf($subscription->items)->price->recurring ?? [];

        return ['mandate_options' => $agreed + ($isSetup ? ['currency' => $subscription->currency] : []) + [
            'end_date' => $subscription->cancelAt,
            'interval' => $recurring['interval'] ?? 'month',
            'interval_count' => $recurring['interval_count'] ?? 1,
            'reference' => "{$subscription->id} - {$subscription->created}",
            'start_date' => $subscription->created,
            'supported_types' => ['india'],
        ]] + $options;
    }

    private static function currency(Parameters $given): string
    {
        $currency = strtolower($given->required('currency'));

        return ChargeLimits::isCurrency($currency) ? $currency : throw StripeError::refusedValue("The currency '{$currency}' is unknown. Stripe takes three-letter codes, such as inr.", $given->name('currency'));
    }

    private static function number(Parameters $given, string $name, ?int $least = null): int
    {
        $value = $given->required($name);

        return preg_match('/^-?\d{1,15}$/', $value) === 1 && ($least === null || (int) $value >= $least) ? (int) $value : throw StripeError::notAnInteger($given->name($name));
    }
}
