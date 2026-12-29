<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;

/**
 * A preview as it was made. It does not follow what changes after it.
 *
 * Checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/invoices/create_preview
 */
final readonly class KeptPreview
{
    /** @param  array<string, mixed>  $body */
    public function __construct(public string $id, public ?string $account, private array $body, private ApiVersion $version) {}

    /** @return array<string, mixed> */
    public function body(RecordedRequest $request, ApiVersion $version): array
    {
        return $version === $this->version ? $this->body : throw UnsupportedRequest::detail($request->method, $request->path, 'reading a preview on another API version than the one that made it');
    }

    /** @return array<string, object> By ID, in the order of the preview. */
    public function lines(RecordedRequest $request, ApiVersion $version): array
    {
        return self::linesOf($this->body($request, $version));
    }

    /**
     * @param  array<mixed>  $body  A preview.
     * @return array<string, object>
     */
    public static function linesOf(array $body): array
    {
        $lines = $body['lines'] ?? [];
        $shown = [];
        foreach (is_array($lines) && is_array($lines['data'] ?? null) ? $lines['data'] : [] as $line) {
            if (is_array($line)) {
                $shown[is_string($line['id'] ?? null) ? $line['id'] : ''] = (object) $line;
            }
        }

        return $shown;
    }

    /** @param  array<string, object>  $lines */
    public static function page(array $lines, Parameters $params, string $path): Response
    {
        return Page::inOrder(
            $lines, fn (): bool => true, fn (object $line): array => Library::named((array) $line),
            $params, $path, fn (string $id, string $name): StripeError => StripeError::refusedValue("The invoice has no line '{$id}'.", $name),
        );
    }
}
