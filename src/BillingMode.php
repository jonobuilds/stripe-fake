<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * How Stripe bills the changes, the trials and the end of a subscription. Each subscription has its own mode, and keeps it whatever the API version.
 *
 * @internal
 *
 * @link https://docs.stripe.com/billing/subscriptions/billing-mode
 * @link https://docs.stripe.com/billing/subscriptions/billing-mode/compare
 */
enum BillingMode: string
{
    case Classic = 'classic';
    case Flexible = 'flexible';

    /**
     * What a request gets that does not name a mode.
     *
     * @link https://docs.stripe.com/changelog/clover/2025-09-30/billing-mode-default-flexible
     */
    public static function usual(ApiVersion $version): self
    {
        return $version->isBefore(ApiVersion::September2025) ? self::Classic : self::Flexible;
    }

    /** The mode that a request names, or the usual one. */
    public static function read(Parameters $params, ApiVersion $version): self
    {
        return $params->has('billing_mode') ? self::named($params) : self::usual($version);
    }

    /** The mode that a request has to name. */
    public static function named(Parameters $params): self
    {
        $given = $params->nested('billing_mode', ['flexible', 'type']);
        $type = $given->required('type');
        $mode = self::tryFrom($type) ?? throw StripeError::refusedValue('billing_mode[type] takes classic or flexible.', $given->name('type'));
        $discounts = $given->nested('flexible', ['proration_discounts'])->string('proration_discounts');
        if ($discounts !== null && $discounts !== 'included') {
            throw $params->unsupported("{$given->name('flexible')}[proration_discounts]={$discounts}");
        }

        return $mode;
    }

    /**
     * The mode of something that shows it, or that was asked for with it.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function shown(array $values): ?self
    {
        $type = is_array($values['billing_mode'] ?? null) ? $values['billing_mode']['type'] ?? null : null;

        return is_string($type) ? self::from($type) : null;
    }

    /**
     * How a subscription, schedule or quote shows it.
     *
     * @param  int|null  $since  When the subscription got it. A quote does not say.
     * @return array<string, mixed>
     */
    public function toArray(?int $since = null): array
    {
        return match ($this) {
            self::Classic => ['flexible' => null, 'type' => 'classic'],
            self::Flexible => ['flexible' => ['proration_discounts' => 'included'], 'type' => 'flexible'] + ($since === null ? [] : ['updated_at' => $since]),
        };
    }
}
