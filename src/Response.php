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
     */
    public function __construct(
        public int $status,
        public array $body,
        public bool $isLost = false,
        public bool $isReplay = false,
    ) {}

    public function replayed(): self
    {
        return new self($this->status, $this->body, isReplay: true);
    }
}
