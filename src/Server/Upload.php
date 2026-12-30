<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

/**
 * A file that arrived with a request.
 *
 * @internal
 */
final readonly class Upload
{
    public function __construct(public string $name, public int $size, public string $content = '') {}
}
