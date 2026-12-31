<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Nothing has this name now, but something can have it later, such as a container that has not started yet.
 *
 * @internal
 */
final class UnknownHost extends StripeFakeException {}
