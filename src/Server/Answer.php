<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

/** @internal */
final readonly class Answer
{
    /** @param  array<string, string>  $headers */
    public function __construct(public int $status, public string $body, public array $headers = ['Content-Type' => 'application/json']) {}

    public static function json(int $status, mixed $body): self
    {
        return new self($status, json_encode($body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public static function error(int $status, string $type, string $message): self
    {
        return self::json($status, ['error' => ['type' => $type, 'message' => $message]]);
    }

    public function toHttp(): string
    {
        $head = "HTTP/1.1 {$this->status} Status\r\nContent-Length: ".strlen($this->body)."\r\n";
        foreach ($this->headers as $name => $value) {
            $head .= "{$name}: {$value}\r\n";
        }

        return "{$head}\r\n{$this->body}";
    }
}
