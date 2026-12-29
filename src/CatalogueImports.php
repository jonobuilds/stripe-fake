<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * Files with products, prices, stock or promotions that you upload to Stripe. The fake does not read a file: a test says what Stripe finds in it.
 *
 * It follows the documentation. The error for an unknown ID was checked in Stripe test mode on 2026-12-29.
 *
 * @internal
 *
 * @link https://docs.stripe.com/api/v2/commerce/product-catalog-imports
 */
final readonly class CatalogueImports implements Endpoints
{
    private const KIND = 'v2.commerce.product_catalog_import';

    private const PATH = '/v2/commerce/product_catalog/imports';

    public function __construct(private MoneyObjects $objects, private ThinEvents $events) {}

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

                return new Response(200, $this->objects->find(self::KIND, $id, $request->account())->toArray($version));
            },
            'POST '.self::PATH => $this->create(...),
        ];
    }

    /** @link https://docs.stripe.com/api/v2/commerce/product-catalog-imports/create */
    private function create(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = JsonInput::read($request, $version, 'POST '.self::PATH);
        $import = $this->objects->add(self::KIND, 'pcimprt', $request->account(), [
            'feed_type' => $given['feed_type'] ?? null, 'mode' => $given['mode'] ?? null, 'metadata' => MoneyObjects::metadata($given), 'status' => 'awaiting_upload',
            // An hour, as in the example of the documentation.
            'status_details' => ['awaiting_upload' => ['upload_url' => ['expires_at' => JsonInput::moment(Clock::now() + 3600), 'url' => 'https://stripeusercontent.com/files/us-west-2/upload/'.Id::make('wksp')]]],
        ]);

        return new Response(200, $import->toArray($version));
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
