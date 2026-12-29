<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Where a webhook goes: an http:// address on this computer or in its private network. A test never sends anything to the internet,
 * even when an application registers the address that it has in production.
 *
 * @internal
 */
final readonly class Address
{
    private function __construct(
        /** The Host header. */
        public string $host,
        /** The path with the query string. */
        public string $target,
        /** @var non-empty-list<string> What to connect to, in the order to try. */
        public array $sockets,
    ) {}

    public static function of(string $url): self
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1 || $host === '' || strtolower($parts['scheme'] ?? '') !== 'http') {
            throw new StripeFakeException("The server sends webhooks to http:// addresses only, and not to '{$url}'.");
        }
        $port = $parts['port'] ?? 80;

        return new self(
            isset($parts['port']) ? "{$host}:{$port}" : $host,
            ($parts['path'] ?? '/').(isset($parts['query']) ? "?{$parts['query']}" : ''),
            array_map(fn (string $ip): string => "tcp://{$ip}:{$port}", self::resolve($host)),
        );
    }

    /** @return non-empty-list<string> */
    private static function resolve(string $host): array
    {
        if ($host === 'localhost' || str_ends_with($host, '.localhost')) {
            return ['127.0.0.1', '[::1]']; // Some servers, such as those of Node.js, listen on one of them only.
        }
        if ($host === '[::1]') {
            return [$host];
        }
        $found = gethostbynamel($host);
        if ($found === false || $found === []) {
            throw new StripeFakeException("The server cannot find {$host}.");
        }
        $near = array_values(array_filter($found, fn (string $ip): bool => preg_match('/^(127|10|192\.168|172\.(1[6-9]|2\d|3[01]))\./', $ip) === 1));
        if ($near === []) {
            throw new StripeFakeException("The server sends webhooks to this computer and its private network only, and not to {$host}.");
        }

        return $near;
    }
}
