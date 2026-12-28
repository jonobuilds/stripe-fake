<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Stripe\Exception\ApiConnectionException;

/**
 * Builds the exception that stripe-php's own curl client throws after a timeout.
 *
 * @internal
 */
final class LostConnection
{
    public static function after(RecordedRequest $request): ApiConnectionException
    {
        $message = "Could not connect to Stripe ({$request->method} {$request->path}): the response was lost.\n\n"
            .'(Network error [errno '.CURLE_OPERATION_TIMEOUTED.']: Operation timed out. stripe-fake planned this, after Stripe had done the work.)';

        if ($request->configuredRetries > 0) {
            $message .= "\n\nstripe-php is set to retry up to {$request->configuredRetries} times. The fake makes one attempt, so this test says nothing about retries.";
        }

        $exception = new ApiConnectionException($message);

        // @phpstan-ignore function.alreadyNarrowedType (stripe-php 12 does not have it)
        if (method_exists($exception, 'setTimeout')) {
            $exception->setTimeout(true);
        }
        // @phpstan-ignore function.alreadyNarrowedType (stripe-php 12 does not have it)
        if (method_exists($exception, 'setRetryCount')) {
            $exception->setRetryCount(0);
        }

        return $exception;
    }
}
