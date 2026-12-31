<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Your own reasons for customers who cancel.
 *
 * The errors come from Stripe test mode, checked on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/billing/feedback_options
 */
final readonly class FeedbackOptions implements Endpoints
{
    private const PATH = '/v1/billing/feedback_options';

    public const KIND = 'billing.feedback_option';

    private const LONGEST = 100;

    public function __construct(private Library $library, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...(new Resource(
                $this->library, $this->events, self::KIND, self::PATH, 'fo', 'id',
                create: fn (array $given): array => self::ensureShort($given) + ['status' => 'active', 'status_transitions' => ['deactivated_at' => null]],
                update: fn (array $given, Record $option): array => Input::merge(self::active($option)->values, self::ensureShort($given)),
                filters: ['status' => 'status'],
                called: 'feedback option',
            ))->routes(),
            'POST '.self::PATH.'/{id}/deactivate' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'POST '.self::PATH.'/{id}/deactivate');
                $option = self::active($this->library->record(self::KIND, $id, $request->account()) ?? throw StripeError::noSuch(404, 'feedback option', $id, 'id'));
                $option->values = ['status' => 'inactive', 'status_transitions' => ['deactivated_at' => Clock::now()]] + $option->values;

                return new Response(200, $option->toArray($version));
            },
        ];
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private static function ensureShort(array $given): array
    {
        if (array_key_exists('description', $given) && in_array($given['description'], ['', null], true)) {
            throw StripeError::emptyParameter('description');
        }

        return is_string($given['description'] ?? null) && mb_strlen($given['description']) > self::LONGEST
            ? throw StripeError::refusedValue('A feedback option has at most '.self::LONGEST.' characters.', 'description')
            : $given;
    }

    private static function active(Record $option): Record
    {
        return $option->text('status') === 'active' ? $option : throw StripeError::belowV2(400, 'bad_request', 'This feedback option is not active any more.');
    }
}
