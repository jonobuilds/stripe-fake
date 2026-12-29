<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What Stripe does with the file of a product catalogue import after you uploaded it. Stripe sends an event of /v2 for each step.
 *
 * @link https://docs.stripe.com/api/v2/commerce/product-catalog-imports
 */
final readonly class CatalogueImportTimes
{
    /** @internal */
    public function __construct(private CatalogueImports $imports, public string $id) {}

    /** The file is there, and Stripe reads it. */
    public function starts(): void
    {
        $this->imports->turn($this->imports->named($this->id), 'processing', ['error_count' => '0', 'success_count' => '0']);
    }

    /** @param  int  $records  How many there are in the file. */
    public function succeeds(int $records = 1): void
    {
        $this->imports->turn($this->imports->named($this->id), 'succeeded', ['success_count' => (string) $records]);
    }

    /**
     * Stripe could not use some of the records.
     *
     * @param  list<array{row: int, id: string, field: string, message: string}>  $errors
     */
    public function succeedsWithErrors(array $errors, int $records = 1): void
    {
        if ($errors === []) {
            throw new StripeFakeException('succeedsWithErrors() needs at least one error. Call succeeds() for an import without any.');
        }
        $this->imports->turn($this->imports->named($this->id), 'succeeded_with_errors', [
            'error_count' => (string) count($errors), 'success_count' => (string) $records,
            'error_file' => [
                'content_type' => 'text/csv', 'size' => (string) strlen((string) json_encode($errors)),
                'download_url' => ['expires_at' => JsonInput::moment(Clock::now() + 3600), 'url' => 'https://stripeusercontent.com/files/us-west-2/download/'.Id::make('wksp')],
            ],
            'samples' => array_map(fn (array $error): array => ['error_message' => $error['message'], 'field' => $error['field'], 'id' => $error['id'], 'row' => (string) $error['row']], $errors),
        ]);
    }

    /** @param  string  $code  file_not_found, internal_error or invalid_file. */
    public function fails(string $code = 'invalid_file', string $message = 'The file is invalid.'): void
    {
        if (! in_array($code, ['file_not_found', 'internal_error', 'invalid_file'], true)) {
            throw new StripeFakeException("Stripe has no code {$code} for this. It has file_not_found, internal_error and invalid_file.");
        }
        $this->imports->turn($this->imports->named($this->id), 'failed', ['code' => $code, 'failure_message' => $message, 'type' => $code === 'internal_error' ? 'transient_failure' : 'cannot_proceed']);
    }
}
