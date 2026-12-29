<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use SensitiveParameter;

/** @internal */
final readonly class Request
{
    /** @param  array<string, string>  $headers  By lowercase name. */
    public function __construct(
        public string $method,
        public string $target,
        #[SensitiveParameter] public array $headers = [],
        public string $body = '',
    ) {}

    /** Takes the first whole request from what a connection has sent, or nothing when it has not all arrived. */
    public static function take(string &$buffer): ?self
    {
        $end = strpos($buffer, "\r\n\r\n");
        if ($end === false) {
            return null;
        }
        $lines = explode("\r\n", substr($buffer, 0, $end));
        [$method, $target] = explode(' ', array_shift($lines)) + ['', '/'];
        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $headers[strtolower($name)] = trim($value);
        }

        $rest = substr($buffer, $end + 4);
        if (strcasecmp($headers['transfer-encoding'] ?? '', 'chunked') === 0) {
            $body = self::takeChunks($rest);
            if ($body === null) {
                return null;
            }
        } else {
            $length = (int) ($headers['content-length'] ?? 0);
            if (strlen($rest) < $length) {
                return null;
            }
            $body = substr($rest, 0, $length);
            $rest = substr($rest, $length);
        }
        $buffer = $rest;

        return new self($method, $target, $headers, $body);
    }

    private static function takeChunks(string &$rest): ?string
    {
        $body = '';
        $left = $rest;
        while (preg_match('/^([0-9a-f]+)[^\r\n]*\r\n/i', $left, $line) === 1) {
            $size = (int) hexdec($line[1]);
            $start = strlen($line[0]);
            if (strlen($left) < $start + $size + 2) {
                return null;
            }
            $body .= substr($left, $start, $size);
            $left = substr($left, $start + $size + 2);
            if ($size === 0) {
                $rest = $left;

                return $body;
            }
        }

        return null;
    }

    public function key(): string
    {
        $authorization = $this->headers['authorization'] ?? '';

        return match (true) {
            preg_match('/^Bearer (.+)$/i', $authorization, $match) === 1 => $match[1],
            preg_match('/^Basic (.+)$/i', $authorization, $match) === 1 => explode(':', (string) base64_decode($match[1], true))[0],
            default => '',
        };
    }

    /** @return array<array-key, mixed> */
    public function params(): array
    {
        $type = strtolower($this->headers['content-type'] ?? '');
        if ($this->body === '') {
            return [];
        }
        if (str_starts_with($type, 'multipart/')) {
            throw new StripeFakeException('The server does not take file uploads yet.');
        }
        if (str_starts_with($type, 'application/json')) {
            return get_object_vars((object) json_decode($this->body, flags: JSON_THROW_ON_ERROR));
        }
        parse_str($this->body, $params);

        return $params;
    }

    public function closes(): bool
    {
        return strcasecmp($this->headers['connection'] ?? '', 'close') === 0;
    }
}
