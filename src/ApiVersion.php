<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The API versions that the supported stripe-php releases send, the oldest first.
 *
 * What differs between them is nearly always a field or a parameter, which Specification reads from Stripe's OpenAPI specification.
 * Where the behaviour differs, the code asks whether a version is before the one in which that began.
 *
 * @internal
 *
 * @link https://docs.stripe.com/changelog
 */
enum ApiVersion: string
{
    case August2023 = '2023-08-16';
    case October2023 = '2023-10-16';
    case April2024 = '2024-04-10';
    case June2024 = '2024-06-20';
    case September2024 = '2024-09-30.acacia';
    case October2024 = '2024-10-28.acacia';
    case November2024 = '2024-11-20.acacia';
    case December2024 = '2024-12-18.acacia';
    case January2025 = '2025-01-27.acacia';
    case February2025 = '2025-02-24.acacia';
    case March2025 = '2025-03-31.basil';
    case April2025 = '2025-04-30.basil';
    case May2025 = '2025-05-28.basil';
    case June2025 = '2025-06-30.basil';
    case July2025 = '2025-07-30.basil';
    case August2025 = '2025-08-27.basil';
    case September2025 = '2025-09-30.clover';
    case October2025 = '2025-10-29.clover';
    case November2025 = '2025-11-17.clover';
    case December2025 = '2025-12-15.clover';
    case January2026 = '2026-01-28.clover';
    case February2026 = '2026-02-25.clover';
    case March2026 = '2026-03-25.dahlia';
    case April2026 = '2026-04-22.dahlia';
    case May2026 = '2026-05-27.dahlia';
    case June2026 = '2026-06-24.dahlia';
    case July2026 = '2026-07-29.dahlia';
    case August2026 = '2026-08-26.dahlia';
    case September2026 = '2026-09-30.endive';
    case October2026 = '2026-10-28.endive';
    case November2026 = '2026-11-18.endive';
    case December2026 = '2026-12-16.endive';

    public static function supported(): string
    {
        return self::August2023->value.' to '.self::December2026->value;
    }

    /** They begin with a date, so they sort by it. */
    public function isBefore(self $other): bool
    {
        return $this->value < $other->value;
    }

    /**
     * What holds in this version, from a list of what holds from each version on.
     *
     * @param  array<string, mixed>  $changes  By the version that brought the change, the oldest first.
     */
    public function pick(array $changes): mixed
    {
        $found = null;
        foreach ($changes as $since => $value) {
            if ($since > $this->value) {
                break;
            }
            $found = $value;
        }

        return $found;
    }

    /**
     * Whether subscriptions have the classic billing mode, unless a request says otherwise. The mode decides how Stripe bills a change.
     *
     * @link https://docs.stripe.com/changelog/clover/2025-09-30/billing-mode-default-flexible
     * @link https://docs.stripe.com/billing/subscriptions/billing-mode
     */
    public function billsClassically(): bool
    {
        return $this->isBefore(self::September2025);
    }

    /**
     * How a subscription, schedule or quote shows that mode.
     *
     * @return array<string, mixed>
     */
    public function billingMode(?int $since = null): array
    {
        return $this->billsClassically()
            ? ['flexible' => null, 'type' => 'classic']
            : ['flexible' => ['proration_discounts' => 'included'], 'type' => 'flexible'] + ($since === null ? [] : ['updated_at' => $since]);
    }

    /** @link https://docs.stripe.com/changelog/2024-04-10/automatic-sync-default-paymentintents */
    public function defaultCaptureMethod(): string
    {
        return $this->isBefore(self::April2024) ? 'automatic' : 'automatic_async';
    }
}
