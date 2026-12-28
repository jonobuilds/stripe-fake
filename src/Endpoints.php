<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Some of Stripe's endpoints.
 *
 * @internal
 */
interface Endpoints
{
    /**
     * What answers each of them. An ID in a path is written as {id}.
     *
     * @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response>
     */
    public function routes(): array;
}
