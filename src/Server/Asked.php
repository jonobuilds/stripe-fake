<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Server;

/**
 * A request of the application and its answer, for the control panel.
 *
 * @internal
 */
final readonly class Asked
{
    /** How many are kept for a key. */
    public const MOST = 200;

    /** How much of an answer is kept. */
    private const MOST_BYTES = 100_000;

    public string $answer;

    /**
     * @param  array<array-key, mixed>  $params
     * @param  int|null  $status  Null when the application was made to lose the answer.
     */
    public function __construct(public int $number, public int $time, public string $method, public string $path, public array $params, public ?int $status, string $answer, public string $id = '')
    {
        $this->answer = strlen($answer) > self::MOST_BYTES ? mb_strcut($answer, 0, self::MOST_BYTES, 'UTF-8').'…' : $answer;
    }

    /** @return list<string> The parameters as an application writes them in a form, such as "items[0][price]: price_123". */
    public function lines(): array
    {
        return self::written($this->params, '');
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function written(array $values, string $inside): array
    {
        $lines = [];
        foreach ($values as $name => $value) {
            $full = $inside === '' ? (string) $name : "{$inside}[{$name}]";
            $value = $value instanceof Upload ? "the file {$value->name}" : (is_object($value) ? get_object_vars($value) : $value);
            array_push($lines, ...is_array($value) && $value !== [] ? self::written($value, $full) : ["{$full}: ".(is_string($value) ? $value : json_encode($value))]);
        }

        return $lines;
    }
}
