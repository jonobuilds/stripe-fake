<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Whether Stripe saves an error under the request's idempotency key.
 *
 * @internal
 *
 * @link https://docs.stripe.com/error-low-level#content-errors
 */
enum ErrorStorage
{
    /** The request failed while being carried out, like a declined card or a payment in the wrong state. */
    case Saved;

    /** The request failed validation, so it was never carried out. */
    case NotSaved;

    /** Neither the documentation nor a check in Stripe test mode has settled it for this error. */
    case Undocumented;
}
