<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * The program that started the server, which has the other end of its input.
 *
 * @internal
 */
final readonly class Starter
{
    /** What the second program is started with. Nobody else has a use for it. */
    public const WAIT = '--wait-for-stdin';

    private function __construct(
        /** @var resource What closes when that program ends. The server listens to it together with its connections. */
        public mixed $input,
        /** @var resource|null The second program. Kept, because PHP waits for a program to end when it forgets about it. */
        public mixed $waiting = null,
    ) {}

    public static function find(): self
    {
        $input = self::input();
        if (PHP_OS_FAMILY !== 'Windows') {
            return new self($input);
        }
        // Windows can only wait for sockets. So a second program waits for the input, and has a socket to the server that closes when it ends.
        $packed = function_exists('micro_get_self_filename') ? micro_get_self_filename() : null;
        $script = $_SERVER['SCRIPT_FILENAME'] ?? null;
        $self = is_string($packed) ? [$packed] : [PHP_BINARY, is_string($script) ? $script : ''];
        $program = proc_open([...$self, self::WAIT], [0 => $input, 1 => ['socket']], $pipes);
        if ($program === false) {
            throw new StripeFakeException('The server cannot wait for its input to close.');
        }

        return new self($pipes[1], $program);
    }

    /** What the second program does. */
    public static function wait(): void
    {
        $input = self::input();
        while (! feof($input)) {
            fread($input, 1024);
        }
    }

    /** @return resource */
    private static function input()
    {
        $input = fopen('php://stdin', 'r');

        return $input !== false ? $input : throw new StripeFakeException('The server cannot read its input.');
    }
}
