<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Exceptions;

use LogicException;

/**
 * A mistake in the test or a gap in the fake, never something Stripe would say.
 *
 * It deliberately does not extend stripe-php's exceptions, so that application code
 * catching ApiErrorException does not swallow it.
 */
class StripeFakeException extends LogicException {}
