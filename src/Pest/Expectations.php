<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pest;

use JonoBuilds\StripeFake\Capture;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\RecordedRequest;
use JonoBuilds\StripeFake\RefundRecord;
use JonoBuilds\StripeFake\StripeFake;
use Pest\Expectation;
use PHPUnit\Framework\Assert;

/** @internal */
final class Expectations
{
    public static function register(): void
    {
        expect()->extend('toHaveCaptured', function (int $amount, string $currency, ?string $account = null): Expectation {
            /** @var Expectation<mixed> $this */
            Expectations::haveCaptured($this->value, $amount, $currency, $account);

            return $this;
        });

        expect()->extend('toHaveCapturedTimes', function (int $times, ?string $account = null): Expectation {
            /** @var Expectation<mixed> $this */
            Expectations::haveCapturedTimes($this->value, $times, $account);

            return $this;
        });

        expect()->extend('toHaveCapturedOnce', function (?string $account = null): Expectation {
            /** @var Expectation<mixed> $this */
            Expectations::haveCapturedTimes($this->value, 1, $account);

            return $this;
        });

        expect()->extend('toHaveRefunded', function (int $amount, string $currency, ?string $account = null): Expectation {
            /** @var Expectation<mixed> $this */
            Expectations::haveRefunded($this->value, $amount, $currency, $account);

            return $this;
        });

        expect()->extend('toHaveRefundedTimes', function (int $times, ?string $account = null): Expectation {
            /** @var Expectation<mixed> $this */
            Expectations::haveRefundedTimes($this->value, $times, $account);

            return $this;
        });

        expect()->extend('toHaveSentNothing', function (): Expectation {
            /** @var Expectation<mixed> $this */
            Expectations::haveSentNothing($this->value);

            return $this;
        });
    }

    public static function haveCaptured(mixed $value, int $amount, string $currency, ?string $account = null): void
    {
        $fake = self::fake($value);

        Assert::assertSame(
            $amount,
            $fake->captured($currency, $account),
            "Expected exactly {$amount} {$currency} to be captured in total".self::on($account).".\n".self::describeCaptures($fake),
        );
    }

    public static function haveCapturedTimes(mixed $value, int $times, ?string $account = null): void
    {
        $fake = self::fake($value);

        Assert::assertSame(
            $times,
            $fake->timesCaptured($account),
            "Expected {$times} ".($times === 1 ? 'capture' : 'captures').self::on($account).".\n".self::describeCaptures($fake),
        );
    }

    public static function haveRefunded(mixed $value, int $amount, string $currency, ?string $account = null): void
    {
        $fake = self::fake($value);

        Assert::assertSame(
            $amount,
            $fake->refunded($currency, $account),
            "Expected exactly {$amount} {$currency} to be refunded in total".self::on($account).".\n".self::describeRefunds($fake),
        );
    }

    public static function haveRefundedTimes(mixed $value, int $times, ?string $account = null): void
    {
        $fake = self::fake($value);

        Assert::assertSame(
            $times,
            $fake->timesRefunded($account),
            "Expected {$times} ".($times === 1 ? 'refund' : 'refunds').self::on($account).".\n".self::describeRefunds($fake),
        );
    }

    public static function haveSentNothing(mixed $value): void
    {
        $sent = array_map(
            fn (RecordedRequest $request): string => "{$request->method} {$request->path}",
            self::fake($value)->requestsOfAllAccounts(),
        );

        Assert::assertSame([], $sent, 'Expected no requests to Stripe, but these were made: '.implode(', ', $sent));
    }

    /** Not an assertion, because a negated expectation would then pass for a value that is not the fake. */
    private static function fake(mixed $value): StripeFake
    {
        return $value instanceof StripeFake ? $value : throw new StripeFakeException(
            'This expectation needs the object that StripeFake::install() returns, not '.get_debug_type($value).'.'
        );
    }

    private static function on(?string $account): string
    {
        return $account === null ? '' : " on {$account}";
    }

    private static function describeCaptures(StripeFake $fake): string
    {
        $captures = array_map(
            fn (Capture $capture): string => "  {$capture->paymentIntent}: {$capture->amount} {$capture->currency}".self::on($capture->account),
            $fake->captures(),
        );

        return $captures === [] ? 'Nothing was captured.' : "Captured:\n".implode("\n", $captures);
    }

    private static function describeRefunds(StripeFake $fake): string
    {
        $refunds = array_map(
            fn (RefundRecord $refund): string => "  {$refund->paymentIntent}: {$refund->amount} {$refund->currency}".self::on($refund->account).", {$refund->status}",
            $fake->refunds(),
        );

        return $refunds === [] ? 'Nothing was refunded.' : "Refunds:\n".implode("\n", $refunds);
    }
}
