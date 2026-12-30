<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Stripe\Exception\ApiConnectionException;

/**
 * Builds the exception that stripe-php's own curl client throws when the connection fails.
 *
 * @internal
 */
final class LostConnection
{
    /** Stripe did the work, and the wait for its answer timed out. */
    public static function after(RecordedRequest $request): ApiConnectionException
    {
        return self::exception($request, 'the response was lost', CURLE_OPERATION_TIMEOUTED, 'Operation timed out. stripe-fake planned this, after Stripe had done the work.');
    }

    /** The request never reached Stripe. */
    public static function before(RecordedRequest $request): ApiConnectionException
    {
        return self::exception($request, 'the request was never sent', CURLE_COULDNT_CONNECT, 'Failed to connect. stripe-fake planned this, before Stripe had received anything.');
    }

    private static function exception(RecordedRequest $request, string $what, int $errno, string $details): ApiConnectionException
    {
        $message = "Could not connect to Stripe ({$request->method} {$request->path}): {$what}.\n\n(Network error [errno {$errno}]: {$details})";

        $exception = new ApiConnectionException($message);

        // @phpstan-ignore function.alreadyNarrowedType (stripe-php 12 does not have it)
        if (method_exists($exception, 'setTimeout')) {
            $exception->setTimeout($errno === CURLE_OPERATION_TIMEOUTED);
        }
        // @phpstan-ignore function.alreadyNarrowedType (stripe-php 12 does not have it)
        if (method_exists($exception, 'setRetryCount')) {
            $exception->setRetryCount(0);
        }

        return $exception;
    }

    /** With what stripe-php says when it tried more than once. */
    public static function retried(ApiConnectionException $lost, int $retries): ApiConnectionException
    {
        if ($retries === 0) {
            return $lost;
        }
        $exception = new ApiConnectionException($lost->getMessage()."\n\nRequest was retried {$retries} times.");
        // @phpstan-ignore function.alreadyNarrowedType, function.alreadyNarrowedType (stripe-php 12 does not have them)
        if (method_exists($exception, 'setTimeout') && method_exists($lost, 'isTimeout')) {
            $exception->setTimeout($lost->isTimeout());
        }
        // @phpstan-ignore function.alreadyNarrowedType (stripe-php 12 does not have it)
        if (method_exists($exception, 'setRetryCount')) {
            $exception->setRetryCount($retries);
        }

        return $exception;
    }
}
