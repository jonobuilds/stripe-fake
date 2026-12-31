<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * Remembers the first answer given for each idempotency key.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/idempotent_requests
 * @link https://docs.stripe.com/error-low-level#idempotency
 */
final class IdempotencyKeys
{
    /** @var array<string, array{request: string, response: Response, isCertain: bool, at: int}> */
    private array $answers = [];

    /** Stripe forgets a key when it is at least this many seconds old, and then does the work again. */
    private const KEPT = 86400;

    /** @param  callable(): Response  $execute */
    public function answer(string $key, RecordedRequest $request, callable $execute): Response
    {
        if (strlen($key) > 255) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'an idempotency key longer than the documented 255 characters');
        }

        // A key identifies one operation within an account: https://docs.stripe.com/error-low-level#idempotency
        $slot = $request->account().' '.$key;
        $fingerprint = $this->fingerprint($request);
        $first = $this->answers[$slot] ?? null;
        $first = $first === null || Clock::now() - $first['at'] >= self::KEPT ? null : $first;

        if ($first !== null && $first['isCertain']) {
            return $first['request'] === $fingerprint ? $first['response']->replayed() : throw StripeError::reusedIdempotencyKey();
        }

        try {
            $response = $execute();
            $isCertain = true;
        } catch (StripeError $error) {
            $response = $error->toResponse();
            $isCertain = $error->storage === ErrorStorage::Saved;
            if ($error->storage === ErrorStorage::NotSaved) {
                return $response;
            }
        }

        if ($first !== null && self::withoutLog($first['response']) !== self::withoutLog($response)) {
            throw UnsupportedRequest::undocumentedReplay($request->method, $request->path, $key);
        }

        $this->answers[$slot] = ['request' => $fingerprint, 'response' => $response, 'isCertain' => $isCertain, 'at' => $first['at'] ?? Clock::now()];

        return $response;
    }

    /**
     * Below /v2, a repeated request that made something shows it as it is now, and any other is done again. A request that failed is not
     * remembered. Checked in Stripe test mode on 2026-12-29.
     *
     * @link https://docs.stripe.com/api-v2-overview#idempotency
     *
     * @param  callable(): Response  $execute
     * @param  callable(string): (Response|null)  $show  Reads what has this ID, where Stripe has an endpoint for that.
     */
    public function answerBelowV2(string $key, RecordedRequest $request, callable $execute, callable $show): Response
    {
        // "They use the same idempotency key for the same API"
        $slot = "v2 {$request->account()} {$request->method} {$request->path} {$key}";
        $fingerprint = $this->fingerprint($request);
        $first = $this->answers[$slot] ?? null;
        if ($first !== null && $first['request'] !== $fingerprint) {
            throw StripeError::reusedKeyBelowV2($key);
        }
        $id = $first['response']->body['id'] ?? null;
        if ($first !== null && is_string($id) && ! str_contains($request->path, $id)) {
            return $show($id) ?? $first['response'];
        }
        $response = $execute();
        $this->answers[$slot] = ['request' => $fingerprint, 'response' => $response, 'isCertain' => true, 'at' => Clock::now()];

        return $response;
    }

    /** Every request has its own entry in the log, so that says nothing about whether the answers are the same. */
    private static function withoutLog(Response $response): string
    {
        $body = $response->body;
        if (is_array($body['error'] ?? null)) {
            unset($body['error']['request_log_url']);
        }

        return (string) json_encode($body);
    }

    private function fingerprint(RecordedRequest $request): string
    {
        $params = $request->params;
        $this->sort($params);

        return $request->path.' '.json_encode($params, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /** @param  array<array-key, mixed>  $params */
    private function sort(array &$params): void
    {
        foreach ($params as &$value) {
            if (is_array($value)) {
                $this->sort($value);
            }
        }
        ksort($params);
    }
}
