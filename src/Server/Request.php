<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

use JonoBuilds\StripeFake\Form;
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
        [$first, $headers] = self::head(substr($buffer, 0, $end));
        [$method, $target] = explode(' ', $first) + ['', '/'];
        $length = max(0, (int) ($headers['content-length'] ?? 0));
        // Before anything is copied, because a large file arrives in many pieces.
        if (strlen($buffer) - $end - 4 < $length) {
            return null;
        }

        $rest = substr($buffer, $end + 4);
        if (strcasecmp($headers['transfer-encoding'] ?? '', 'chunked') === 0) {
            $body = self::takeChunks($rest);
            if ($body === null) {
                return null;
            }
        } else {
            $body = substr($rest, 0, $length);
            $rest = substr($rest, $length);
        }
        $buffer = $rest;

        return new self($method, $target, $headers, $body);
    }

    /** Whether the program waits for a word from the server before it sends the rest, as curl does with a large file. */
    public static function waits(string $buffer): bool
    {
        $end = strpos($buffer, "\r\n\r\n");

        return $end !== false && strcasecmp(self::head(substr($buffer, 0, $end))[1]['expect'] ?? '', '100-continue') === 0;
    }

    /** @return array{string, array<string, string>} The first line, and the headers by lowercase name. */
    private static function head(string $head): array
    {
        $lines = explode("\r\n", $head);
        $first = array_shift($lines);
        $headers = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + ['', ''];
            $headers[strtolower($name)] = trim($value);
        }

        return [$first, $headers];
    }

    private static function takeChunks(string &$rest): ?string
    {
        $body = '';
        $left = $rest;
        // A size with more digits than this would not fit in a number.
        while (preg_match('/^0*([0-9a-f]{1,15})(?![0-9a-f])[^\r\n]*\r\n/i', $left, $line) === 1) {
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

    /**
     * Whether the program asked for this computer by a name that nobody can register on the internet. A website can let its own name lead
     * to this computer, and its pages could then use the server as if it were theirs. Browsers always say which name they asked for.
     *
     * @link https://en.wikipedia.org/wiki/DNS_rebinding
     */
    public function isForThisComputer(): bool
    {
        $host = strtolower($this->headers['host'] ?? '');
        if ($host === '' || preg_match('/^\[[0-9a-f:.]+\](:\d+)?$/', $host) === 1) {
            return true;
        }
        $name = (string) preg_replace('/\.?(:\d+)?$/', '', $host, 1);

        // A name without a dot is that of a container, for example. The endings are reserved for use like this.
        return filter_var($name, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false || preg_match('/^([a-z0-9_-]+|.+\.(localhost|test|internal))$/', $name) === 1;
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
            return $this->parts();
        }
        if (str_starts_with($type, 'application/json')) {
            return get_object_vars((object) json_decode($this->body, flags: JSON_THROW_ON_ERROR));
        }

        return Form::parse($this->body);
    }

    /**
     * https://datatracker.ietf.org/doc/html/rfc7578
     *
     * @return array<array-key, mixed>
     */
    private function parts(): array
    {
        if (preg_match('/;\s*boundary=(?:"([^"]+)"|([^\s;]+))/i', $this->headers['content-type'] ?? '', $match) !== 1) {
            return [];
        }
        $fields = [];
        $uploads = [];
        // The text before the first boundary and after the last one belongs to no part.
        foreach (array_slice(explode("\r\n--".($match[2] ?? $match[1]), "\r\n{$this->body}"), 1, -1) as $part) {
            [$head, $content] = explode("\r\n\r\n", $part, 2) + ['', ''];
            $about = self::head($head)[1]['content-disposition'] ?? ''; // Its first line is what follows the boundary, which is nothing.
            $name = self::named('name', $about);
            $file = self::named('filename', $about);
            if ($name !== null && $file !== null) {
                $uploads[$name] = new Upload(basename($file), strlen($content), $content);
            } elseif ($name !== null) {
                $fields[] = rawurlencode($name).'='.rawurlencode($content);
            }
        }

        return $uploads + Form::parse(implode('&', $fields));
    }

    /** Some programs write a quote in a name as \", and others as %22. */
    private static function named(string $what, string $disposition): ?string
    {
        return preg_match('/;\s*'.$what.'=(?:"((?:\\\\.|[^"\\\\])*)"|([^\s;"]+))/i', $disposition, $match) === 1
            ? strtr($match[2] ?? $match[1], ['\\"' => '"', '\\\\' => '\\', '%22' => '"'])
            : null;
    }

    /**
     * Whether the library sends a request once more when the connection closes, even when the application turned its retries off.
     * The application should see the failure that its test asked for, as it does when the connection times out.
     *
     * @link https://github.com/stripe/stripe-node/issues/1040
     */
    public function comesAgain(): bool
    {
        return str_contains($this->headers['x-stripe-client-user-agent'] ?? '', '"httplib":"node"');
    }

    public function fingerprint(): string
    {
        return md5("{$this->method} {$this->target}\n".($this->headers['idempotency-key'] ?? '')."\n{$this->body}");
    }

    /**
     * Go sends a request again when a connection that it used before closes without a single byte, so this one gets the start of an answer.
     *
     * @link https://pkg.go.dev/net/http#Transport
     */
    public function isFromGo(): bool
    {
        return str_contains($this->headers['user-agent'] ?? '', 'GoBindings') || str_starts_with($this->headers['user-agent'] ?? '', 'Go-http-client');
    }

    public function closes(): bool
    {
        return strcasecmp($this->headers['connection'] ?? '', 'close') === 0;
    }
}
