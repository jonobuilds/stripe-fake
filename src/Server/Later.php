<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use Closure;

/**
 * An answer that has to wait for something else, while the server goes on with other requests.
 *
 * @internal
 */
final readonly class Later
{
    /** @param  Closure(): ?Answer  $answer  Null while it has to wait. */
    public function __construct(public Closure $answer) {}
}
