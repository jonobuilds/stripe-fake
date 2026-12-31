<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * A file with products, stock, prices or promotions, and what Stripe finds in it. Checked with about 30 files in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/agentic-commerce/product-catalog
 */
final class CatalogueFile
{
    private const TWICE = 'Duplicate SKU ignored. Only the last occurrence of this SKU in the file is processed.';

    /** How files of other kinds begin. */
    private const OTHERS = ["\x89PNG" => 'image/png', "\xFF\xD8\xFF" => 'image/jpeg', 'GIF8' => 'image/gif', '%PDF' => 'application/pdf', "PK\x03\x04" => 'application/zip'];

    /** Why Stripe cannot read any of it. */
    public readonly ?string $failure;

    /** @var list<string> */
    private array $columns = [];

    /** @var array<int, array<string, string>> By the number of the row in the file, where the first has the names of the columns. */
    private array $rows = [];

    /** @var array<int, string> What is wrong, by row. */
    private array $errors = [];

    /** @var array<int, list<array{string, string, bool}>> The column, what is wrong, and whether it has no value. */
    private array $problems = [];

    /** @param  array<string, array<string, string>>  $known  The products of the account so far. */
    public function __construct(string $contents, private readonly string $feed, private readonly array $known)
    {
        $this->failure = $this->read(str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);
        foreach ($this->failure === null ? $this->rows : [] as $number => $row) {
            $this->check($number, $row);
        }
    }

    private function read(string $contents): ?string
    {
        if (trim($contents) === '') {
            return 'The uploaded file is empty. Please upload a file with data.';
        }
        $first = (string) strtok($contents, "\r\n");
        $type = str_contains($first, "\t") && ! str_contains($first, ',') ? 'text/tab-separated-values' : null;
        foreach (self::OTHERS as $start => $other) {
            $type = str_starts_with($contents, $start) ? $other : $type;
        }
        if ($type !== null) {
            return "MIME_TYPE_MISMATCH: Uploaded file had a detected MIME type of {$type}, but a file of MIME type text/csv, text/plain was expected";
        }
        if (substr_count($contents, '"') % 2 === 1) {
            return 'Invalid format, not a valid CSV';
        }
        $lines = $this->lines($contents);
        $this->columns = array_map(fn (string $name): string => strtolower(trim($name)), array_shift($lines) ?? []);
        $missing = array_values(array_diff(CatalogueChecks::MANDATORY[$this->feed], $this->columns));
        if ($missing !== []) {
            return "Missing required headers - [{$missing[0]}]";
        }
        foreach ($lines as $place => $cells) {
            if ($cells !== []) {
                $cells = array_slice(array_pad($cells, count($this->columns), ''), 0, count($this->columns));
                $this->rows[$place + 2] = array_combine($this->columns, array_map(trim(...), $cells));
            }
        }

        return null;
    }

    /** @return list<list<string>> An empty line has no cells. */
    private function lines(string $contents): array
    {
        $file = fopen('php://memory', 'r+');
        if ($file === false) {
            return [];
        }
        fwrite($file, $contents);
        rewind($file);
        $lines = [];
        while (($cells = fgetcsv($file, escape: '')) !== false) {
            $lines[] = $cells === [null] ? [] : array_map(strval(...), $cells);
        }
        fclose($file);

        return $lines;
    }

    private function key(): string
    {
        return $this->feed === 'promotion' ? 'promotion_id' : 'id';
    }

    /** @param  array<string, string>  $row */
    private static function isDeleted(array $row): bool
    {
        return strtolower($row['delete'] ?? '') === 'true';
    }

    /** @param  array<string, string>  $row */
    private function check(int $number, array $row): void
    {
        $empty = array_values(array_filter(CatalogueChecks::MANDATORY[$this->feed], fn (string $name): bool => $row[$name] === ''));
        if ($empty !== []) {
            $why = fn (string $name): string => "Sample file column '{$name}' mapped with Mandatory column '{$name}' found Empty.";
            $this->errors[$number] = implode('; ', array_map($why, $empty));
            $this->problems[$number] = array_map(fn (string $name): array => [$name, $name === 'id' ? "The 'id' column is required and cannot be empty." : $why($name), true], $empty);

            return;
        }
        $id = $row[$this->key()];
        $later = array_filter($this->rows, fn (array $other, int $at): bool => $at > $number && $other[$this->key()] === $id, ARRAY_FILTER_USE_BOTH);
        $problems = match (true) {
            in_array($this->feed, ['inventory', 'pricing'], true) && ! isset($this->known[$id]) => [['id', 'Product not found with the given SKU']],
            $this->feed === 'product' && $later !== [] => [['id', self::TWICE]],
            self::isDeleted($row) => [],
            default => CatalogueChecks::of($this->feed, $row),
        };
        if ($problems !== []) {
            $this->errors[$number] = implode('; ', array_map(fn (array $problem): string => "{$problem[0]}: {$problem[1]}", $problems));
            $this->problems[$number] = array_map(fn (array $problem): array => [...$problem, false], $problems);
        }
    }

    public function errorCount(): int
    {
        return count($this->errors);
    }

    public function successCount(): int
    {
        return count($this->rows) - count($this->errors);
    }

    /** @return list<array{error_message: string, field: string, id: string, row: string}> Those of the first ten rows with errors, each once. Rows without a value they need come first. */
    public function samples(): array
    {
        $problems = [];
        foreach ([true, false] as $isEmpty) {
            foreach ($this->problems as $number => $of) {
                if ($of[0][2] === $isEmpty) {
                    $problems[$number] = $of;
                }
            }
        }
        $samples = [];
        foreach (array_slice($problems, 0, 10, true) as $number => $of) {
            foreach ($of as [$name, $why, $isEmpty]) {
                $samples[$isEmpty ? "{$number} {$name}" : "{$name} {$why}"] ??= ['error_message' => $why, 'field' => $name, 'id' => $isEmpty ? '' : Id::make('co'), 'row' => (string) $number];
            }
        }

        return array_slice(array_values($samples), 0, 10);
    }

    /** The rows that Stripe did not take, with why. */
    public function errorFile(): string
    {
        $lines = [['row', 'stripe_error_message', ...$this->columns]];
        foreach ($this->errors as $number => $why) {
            $lines[] = [(string) $number, $why, ...array_values($this->rows[$number])];
        }
        $quoted = fn (string $cell): string => strpbrk($cell, "\",\r\n") === false ? $cell : '"'.str_replace('"', '""', $cell).'"';

        return implode('', array_map(fn (array $cells): string => implode(',', array_map($quoted, $cells))."\r\n", $lines));
    }

    /**
     * What the account has afterwards.
     *
     * @param  bool  $isWhole  Whether the file holds all products, so that others go.
     * @return array<string, array<string, string>>
     */
    public function change(bool $isWhole): array
    {
        $all = $isWhole ? [] : $this->known;
        foreach (array_diff_key($this->rows, $this->errors) as $row) {
            $id = $row[$this->key()];
            if (self::isDeleted($row)) {
                unset($all[$id]);
            } else {
                $all[$id] = array_diff_key($row, ['delete' => '']) + ($this->known[$id] ?? []);
            }
        }

        return $all;
    }
}
