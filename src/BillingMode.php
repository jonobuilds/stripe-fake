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

    /** The flexible one, with proration_discounts=itemized. A request and an answer call it flexible too. */
    case Itemized = 'itemized';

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

    /** The mode that a request has to name. Its mistakes were checked in Stripe test mode on 2026-12-29. */
    public static function named(Parameters $params): self
    {
        if ($params->isEmpty('billing_mode')) {
            throw StripeError::emptyParameter($params->name('billing_mode'));
        }
        if ($params->has('billing_mode') && $params->isPlain('billing_mode')) {
            throw StripeError::notAnObject($params->name('billing_mode'));
        }
        $given = $params->nested('billing_mode', null);
        $given->ensureOnly(['flexible', 'type']);
        if ($given->isEmpty('type')) {
            throw StripeError::emptyParameter($given->name('type'));
        }
        $type = $given->required('type');
        $mode = ($type === self::Itemized->value ? null : self::tryFrom($type)) ?? throw StripeError::refusedValue('billing_mode[type] takes classic or flexible.', $given->name('type'));
        if ($mode === self::Classic && $given->has('flexible')) {
            throw StripeError::refusedValue('Only the flexible billing mode has these settings.', $given->name('flexible'));
        }
        $discounts = $given->nested('flexible', ['proration_discounts'])->string('proration_discounts');
        if (! in_array($discounts, [null, 'included', 'itemized'], true)) {
            throw StripeError::refusedValue('proration_discounts takes included or itemized.', "{$given->name('flexible')}[proration_discounts]");
        }

        return $discounts === 'itemized' ? self::Itemized : $mode;
    }

    /**
     * The mode of something that shows it, or that was asked for with it.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function shown(array $values): ?self
    {
        $mode = is_array($values['billing_mode'] ?? null) ? $values['billing_mode'] : [];
        $type = $mode['type'] ?? null;
        $discounts = is_array($mode['flexible'] ?? null) ? $mode['flexible']['proration_discounts'] ?? null : null;

        return is_string($type) ? self::from($discounts === self::Itemized->value ? $discounts : $type) : null;
    }

    /**
     * How a subscription or a schedule shows it.
     *
     * @param  int  $since  When it got it.
     * @return array<string, mixed>
     */
    public function toArray(int $since): array
    {
        return $this === self::Classic ? ['flexible' => null, 'type' => 'classic'] : [...$this->inQuote(), 'updated_at' => $since];
    }

    /**
     * How a quote shows it. Checked in Stripe test mode on 2026-12-29.
     *
     * @return array<string, mixed>
     */
    public function inQuote(): array
    {
        return $this === self::Classic ? ['type' => 'classic'] : ['flexible' => ['proration_discounts' => $this === self::Itemized ? 'itemized' : 'included'], 'type' => 'flexible'];
    }
}
