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
    /** @var array<string, array{request: string, response: Response, isCertain: bool}> */
    private array $answers = [];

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

        if ($first !== null && json_encode($first['response']->body) !== json_encode($response->body)) {
            throw UnsupportedRequest::undocumentedReplay($request->method, $request->path, $key);
        }

        $this->answers[$slot] = ['request' => $fingerprint, 'response' => $response, 'isCertain' => $isCertain];

        return $response;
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
