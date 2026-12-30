<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/** @internal */
final readonly class Response
{
    /**
     * @param  array<array-key, mixed>  $body
     * @param  bool  $isLost  Stripe did the work, but the answer never reached the application.
     * @param  bool  $isReplay  The saved answer to an earlier request with the same idempotency key.
     * @param  array<string, string>  $headers  On top of those that every response has.
     * @param  string|null  $file  What it has instead of JSON.
     */
    public function __construct(
        public int $status,
        public array $body,
        public bool $isLost = false,
        public bool $isReplay = false,
        public array $headers = [],
        public ?string $file = null,
    ) {}

    /** @param  array<array-key, mixed>  $body */
    public function withBody(array $body): self
    {
        return new self($this->status, $body, $this->isLost, $this->isReplay, $this->headers, $this->file);
    }

    public function replayed(): self
    {
        return new self($this->status, $this->body, isReplay: true);
    }
}
