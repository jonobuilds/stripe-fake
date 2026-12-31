<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;

/** The path of the imports. */
const FILES_BELOW_V2 = '/v2/commerce/product_catalog/imports';

/** What a row needs to be a product. */
const SHIRT = [
    'id' => 'shirt', 'title' => 'Shirt', 'description' => 'A shirt', 'link' => 'https://example.com/shirt', 'mpn' => 'S1', 'image_link' => 'https://example.com/shirt.jpg',
    'google_product_category' => '2271', 'availability' => 'in_stock', 'inventory_not_tracked' => 'false', 'inventory_quantity' => '5', 'price' => '15.00 USD',
];

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** @param  list<array<string, string>>  $rows */
function catalogueCsv(array $rows): string
{
    $lines = array_map(fn (array $row): string => implode(',', array_map(fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"', $row)), [array_keys($rows[0]), ...$rows]);

    return implode("\r\n", $lines);
}

function fileImport(string $feed = 'product', string $mode = 'upsert'): string
{
    return belowV2('post', FILES_BELOW_V2, ['feed_type' => $feed, 'mode' => $mode, 'metadata' => []])['id'];
}

/** Writes out what the fixture has in short, such as {x*151}. */
function writtenOut(string $text): string
{
    return (string) preg_replace_callback('/\{(.)\*(\d+)\}/', fn (array $match): string => str_repeat($match[1], (int) $match[2]), str_replace('{89}PNG', "\x89PNG", $text));
}

dataset('files at Stripe', function () {
    foreach (json_decode((string) file_get_contents(__DIR__.'/../Fixtures/product-catalogue.json'), true) as $one) {
        yield $one['name'] => [$one];
    }
});

describe('files of product catalogue imports', function () {
    beforeEach(fn () => onlySince('2026-06-24'));

    it('finds what Stripe finds', function (array $one) {
        $known = match ($one['name']) {
            'stock', 'prices' => array_map(fn (int $number): string => "K{$number}", range(0, 11)),
            default => ['SKU1'],
        };
        $isAfterReplacing = str_contains($one['name'], 'after the products went');
        $this->fake->catalogueImport(fileImport())->uploads(catalogueCsv(array_map(fn (string $id): array => ['id' => $id] + SHIRT, $isAfterReplacing ? ['ONLY'] : $known)));

        $id = fileImport($one['feed'], $one['mode']);
        $this->fake->catalogueImport($id)->uploads(writtenOut($one['file']));
        $import = belowV2('get', FILES_BELOW_V2."/{$id}");
        $details = $import['status_details'][$import['status']];
        $errors = [];
        if ($import['status'] === 'succeeded_with_errors') {
            foreach (array_slice(explode("\r\n", trim($this->fake->catalogueImport($id)->errorFile())), 1) as $line) {
                [$row, $why] = str_getcsv($line, escape: '');
                $errors[$row] = $why;
            }
        }
        $samples = array_map(fn (array $sample): array => [$sample['row'], $sample['field'], $sample['error_message']], $details['samples'] ?? []);
        $theirs = array_map(fn (array $sample): array => [$sample['row'], $sample['field'], writtenOut($sample['error_message'])], $one['details']['samples'] ?? []);
        sort($samples);
        sort($theirs);

        expect($import['status'])->toBe($one['status'])
            ->and($errors)->toBe(array_map(writtenOut(...), $one['errors']))
            ->and(array_diff_key($details, ['samples' => '', 'error_file' => '']))->toEqual(array_diff_key($one['details'], ['samples' => '']))
            ->and($theirs === [] ? [] : $samples)->toBe($theirs);
    })->with('files at Stripe');

    it('keeps the products', function () {
        $this->fake->catalogueImport(fileImport())->uploads(catalogueCsv([SHIRT, ['id' => 'hat', 'title' => 'Hat'] + SHIRT, ['id' => 'sock', 'title' => ''] + SHIRT]));
        $this->fake->catalogueImport(fileImport('pricing'))->uploads("id,price\nshirt,12.00 USD\n");
        $this->fake->catalogueImport(fileImport('inventory'))->uploads("id,availability,inventory_quantity\nhat,out_of_stock,0\n");

        expect(array_keys($this->fake->catalogueProducts()))->toBe(['shirt', 'hat'])
            ->and($this->fake->catalogueProducts()['shirt'])->toMatchArray(['title' => 'Shirt', 'price' => '12.00 USD', 'inventory_quantity' => '5'])
            ->and($this->fake->catalogueProducts()['hat'])->toMatchArray(['price' => '15.00 USD', 'availability' => 'out_of_stock', 'inventory_quantity' => '0']);

        $this->fake->catalogueImport(fileImport())->uploads("id,delete\nhat,true\n");
        expect(array_keys($this->fake->catalogueProducts()))->toBe(['shirt']);

        $this->fake->catalogueImport(fileImport('product', 'replace'))->uploads(catalogueCsv([['id' => 'belt'] + SHIRT]));
        expect(array_keys($this->fake->catalogueProducts()))->toBe(['belt']);
    });

    it('sends the events of an upload', function () {
        $id = fileImport();
        $this->fake->catalogueImport($id)->uploads(catalogueCsv([SHIRT]));

        expect(array_column(array_filter(thinEvents()['data'], fn (array $event): bool => ($event['related_object']['id'] ?? null) === $id), 'type'))
            ->toEqualCanonicalizing(['v2.commerce.product_catalog.imports.processing', 'v2.commerce.product_catalog.imports.succeeded']);
    });

    it('has addresses that work for 5 minutes', function () {
        $id = fileImport();
        $this->fake->timePasses('5 minutes');

        expect(fn () => $this->fake->catalogueImport($id)->uploads(catalogueCsv([SHIRT])))->toThrow(StripeFakeException::class, 'It works for 5 minutes');

        $bad = fileImport();
        $this->fake->catalogueImport($bad)->uploads(catalogueCsv([['title' => ''] + SHIRT]));
        $first = belowV2('get', FILES_BELOW_V2."/{$bad}")['status_details']['succeeded_with_errors']['error_file'];
        $this->fake->timePasses('1 hour');
        $second = belowV2('get', FILES_BELOW_V2."/{$bad}")['status_details']['succeeded_with_errors']['error_file'];

        expect($second['download_url']['url'])->not->toBe($first['download_url']['url'])
            ->and(strtotime($second['download_url']['expires_at']) - strtotime($first['download_url']['expires_at']))->toBeGreaterThanOrEqual(3600)
            ->and($second['size'])->toBe((string) strlen($this->fake->catalogueImport($bad)->errorFile()));
    });

    it('takes one file, and replaces products only', function () {
        $id = fileImport();
        $this->fake->catalogueImport($id)->uploads(catalogueCsv([SHIRT]));

        expect(fn () => $this->fake->catalogueImport($id)->uploads(catalogueCsv([SHIRT])))->toThrow(StripeFakeException::class, 'takes no other file')
            ->and(fn () => $this->fake->catalogueImport($id)->errorFile())->toThrow(StripeFakeException::class, 'there is no file with errors')
            ->and(errorBelowV2(fn () => fileImport('pricing', 'replace')))->toBe([400, 'invalid_fields', "Some fields in the request were invalid: 'mode: Replace mode is only supported when `feed_type` is `product`.'"]);
    });
});
