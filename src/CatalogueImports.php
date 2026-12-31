<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Files with products, prices, stock or promotions that you upload to Stripe. A test gives the file to the fake, or says what Stripe finds in it.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/commerce/product-catalog-imports
 */
final class CatalogueImports implements Endpoints
{
    private const KIND = 'v2.commerce.product_catalog_import';

    private const PATH = '/v2/commerce/product_catalog/imports';

    /** How long an address to upload to or download from works, in seconds. */
    private const LASTS = 300;

    private const FILES = 'https://stripeusercontent.com/files/us-west-2/';

    /** @var array<string, string> The rows that Stripe did not take, by the ID of the import. */
    private array $errorFiles = [];

    /** @var array<string, array<string, array<string, string>>> The products, by account and ID. */
    private array $products = [];

    public function __construct(private readonly MoneyObjects $objects, private readonly ThinEvents $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => $this->objects->list(
                self::KIND, 'GET '.self::PATH, $request, $version,
                fn (Record $one, array $given): bool => in_array($given['status'] ?? null, [null, $one->text('status')], true) && in_array($given['feed_type'] ?? null, [null, $one->text('feed_type')], true),
            ),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                JsonInput::read($request, $version, 'GET '.self::PATH.'/{id}');

                return new Response(200, $this->withAddress($this->objects->find(self::KIND, $id, $request->account()))->toArray($version));
            },
            'POST '.self::PATH => $this->create(...),
        ];
    }

    /** @link https://docs.stripe.com/api/v2/commerce/product-catalog-imports/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        if (($given['mode'] ?? null) === 'replace' && ($given['feed_type'] ?? null) !== 'product') {
            throw StripeError::invalidFields(['mode' => 'Replace mode is only supported when `feed_type` is `product`.']);
        }
        $import = $this->objects->add(self::KIND, 'pcimprt', $request->account(), [
            'feed_type' => $given['feed_type'] ?? null, 'mode' => $given['mode'] ?? null, 'metadata' => MoneyObjects::metadata($given), 'status' => 'awaiting_upload',
            'status_details' => ['awaiting_upload' => ['upload_url' => $this->address('upload')]],
        ]);

        return new Response(200, $import->toArray($version));
    }

    /** @return array{expires_at: string, url: string} */
    private function address(string $use): array
    {
        return ['expires_at' => JsonInput::moment(Clock::now() + self::LASTS), 'url' => self::FILES."{$use}/".Id::make('wksp').'/'.Id::make('file')];
    }

    /** @param  array<array-key, mixed>  $address */
    private static function isOver(array $address): bool
    {
        return is_string($address['expires_at'] ?? null) && strtotime($address['expires_at']) <= Clock::now();
    }

    /** With a new address of the file with errors, as Stripe gives one each time. */
    private function withAddress(Record $import): Record
    {
        $details = Tree::map($import->values, 'status_details.succeeded_with_errors');
        if ($details !== []) {
            $details['error_file'] = ['download_url' => $this->address('download')] + Tree::map($details, 'error_file');
            $import->values = ['status_details' => ['succeeded_with_errors' => $details]] + $import->values;
        }

        return $import;
    }

    /** Takes a file as Stripe does, and tells what it found. */
    public function upload(Record $import, string $contents): void
    {
        if ($import->text('status') !== 'awaiting_upload') {
            throw new StripeFakeException("The product catalogue import {$import->id} is {$import->text('status')}, and takes no other file. Create a new import for it.");
        }
        if (self::isOver(Tree::map($import->values, 'status_details.awaiting_upload.upload_url'))) {
            throw new StripeFakeException("The address to upload the file of {$import->id} to has expired. It works for 5 minutes, so create a new import.");
        }
        $feed = (string) $import->text('feed_type');
        $isAboutProducts = $feed !== 'promotion';
        $account = (string) $import->account;
        $file = new CatalogueFile($contents, $feed, $isAboutProducts ? $this->products[$account] ?? [] : []);
        $this->turn($import, 'processing', ['error_count' => '0', 'success_count' => '0']);
        if ($file->failure !== null) {
            $this->turn($import, 'failed', ['code' => null, 'failure_message' => $file->failure, 'type' => 'cannot_proceed']);

            return;
        }
        if ($isAboutProducts) {
            $this->products[$account] = $file->change($import->text('mode') === 'replace');
        }
        $file->errorCount() === 0
            ? $this->turn($import, 'succeeded', ['success_count' => (string) $file->successCount()])
            : $this->turnWithErrors($import, $file->errorCount(), $file->successCount(), $file->samples(), $file->errorFile());
    }

    /** @param  list<array{error_message: string, field: string, id: string, row: string}>  $samples */
    public function turnWithErrors(Record $import, int $errors, int $records, array $samples, string $file): void
    {
        $this->turn($import, 'succeeded_with_errors', [
            'error_count' => (string) $errors, 'success_count' => (string) $records,
            'error_file' => ['content_type' => 'text/csv', 'size' => (string) strlen($file), 'download_url' => $this->address('download')],
            'samples' => $samples,
        ]);
        $this->errorFiles[$import->id] = $file;
    }

    /** The rows that Stripe did not take, as the file that you can download. */
    public function errorFile(string $id): string
    {
        return $this->errorFiles[$id] ?? throw new StripeFakeException("The product catalogue import {$id} is {$this->named($id)->text('status')}, so there is no file with errors.");
    }

    /** @return array<string, array<string, string>> */
    public function products(?string $account): array
    {
        return $this->products[(string) $account] ?? [];
    }

    /**
     * What the local server does at the address of a file. Stripe answers an upload with nothing.
     *
     * @return array{int, string}|null The status and the body, or null when nobody has this address.
     */
    public function at(string $path, string $method, string $body): ?array
    {
        foreach ($this->objects->library->everywhere(self::KIND) as $import) {
            foreach (['awaiting_upload' => 'upload_url', 'succeeded_with_errors' => 'error_file.download_url'] as $status => $place) {
                $address = Tree::map($import->values, "status_details.{$status}.{$place}");
                if (! is_string($address['url'] ?? null) || parse_url($address['url'], PHP_URL_PATH) !== $path) {
                    continue;
                }
                if (self::isOver($address) || $method !== ($status === 'awaiting_upload' ? 'PUT' : 'GET')) {
                    return [403, ''];
                }
                if ($status === 'awaiting_upload') {
                    $this->upload($import, $body);
                }

                return [200, $status === 'awaiting_upload' ? '' : $this->errorFile($import->id)];
            }
        }

        return null;
    }

    /** The one that a test names. */
    public function named(string $id): Record
    {
        return $this->objects->library->onAnyAccount(self::KIND, $id) ?? throw new StripeFakeException("There is no product catalogue import {$id}.");
    }

    /**
     * @param  'processing'|'succeeded'|'succeeded_with_errors'|'failed'  $status
     * @param  array<string, mixed>  $details
     */
    public function turn(Record $import, string $status, array $details): void
    {
        if (! in_array($import->text('status'), $status === 'processing' ? ['awaiting_upload'] : ['awaiting_upload', 'processing'], true)) {
            throw new StripeFakeException("The product catalogue import {$import->id} is {$import->text('status')}, and cannot become {$status}.");
        }
        $import->values = ['status' => $status, 'status_details' => [$status => $details]] + $import->values;
        $this->events->record("v2.commerce.product_catalog.imports.{$status}", ['id' => $import->id, 'type' => self::KIND, 'url' => self::PATH."/{$import->id}"], $import->account, isAsked: false);
    }
}
