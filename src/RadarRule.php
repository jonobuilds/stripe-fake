<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * A rule in the language of Radar, such as "Block if :card_country: = 'FR'".
 *
 * @internal
 *
 * @link https://docs.stripe.com/radar/rules/reference
 *
 * @phpstan-type Fact string|float|bool|null
 * @phpstan-type Condition Closure(Closure(string): (string|float|bool|null), Closure(string): list<string>): (bool|null)
 */
final class RadarRule
{
    /** What Stripe calls each action. @link https://docs.stripe.com/api/charges/object#charge_object-outcome-rule-action */
    private const ACTIONS = ['allow' => 'allow', 'block' => 'block', 'review' => 'review'];

    /** What the bank says about a card, so that Radar only knows it afterwards. */
    private const AFTER_BANK = [':address_line1_check:', ':address_zip_check:', ':cvc_check:'];

    private const WORDS = ['AND' => '&&', 'OR' => '||', 'NOT' => '!', '==' => '='];

    /** @var array<string, string>|null The kind of each attribute. */
    private static ?array $kinds = null;

    public readonly string $id;

    public readonly string $action;

    public readonly string $predicate;

    /** Whether the bank has to answer first. */
    public readonly bool $isAfterBank;

    /** @var Condition */
    private readonly Closure $condition;

    /** @var list<string> */
    private array $tokens = [];

    private int $place = 0;

    public function __construct(private readonly string $rule)
    {
        if (preg_match('/^\s*(request 3ds|request 3d secure|allow|block|review)\s+if\s+(.+)$/isD', $rule, $parts) !== 1) {
            throw $this->unreadable("It starts with 'Request 3D Secure if', 'Allow if', 'Block if' or 'Review if', and then says when.");
        }
        $this->id = Id::make('rule');
        $this->action = self::ACTIONS[strtolower($parts[1])] ?? 'request_3ds';
        $this->predicate = trim($parts[2]);
        $this->tokens = $this->split($this->predicate);
        $this->isAfterBank = array_intersect(self::AFTER_BANK, $this->tokens) !== [];
        $this->condition = $this->either();
        if (isset($this->tokens[$this->place])) {
            throw $this->unreadable("'{$this->tokens[$this->place]}' is one word too many. Join conditions with AND or OR.");
        }
    }

    /**
     * Whether a payment is one that the rule means.
     *
     * @param  Closure(string): (string|float|bool|null)  $facts  What Radar knows about it, by attribute. Null when it is missing.
     * @param  Closure(string): list<string>  $lists  What is in a list, by alias.
     */
    public function matches(Closure $facts, Closure $lists): bool
    {
        return ($this->condition)($facts, $lists) === true;
    }

    /** What an attribute holds: numbers, booleans, countries, states, exact or texts. Null when Radar has no such one. */
    public static function kind(string $attribute): ?string
    {
        if (self::$kinds === null) {
            /** @var array<string, string> $names */
            $names = require __DIR__.'/radar-attributes.php';
            self::$kinds = [];
            foreach ($names as $kind => $list) {
                foreach (explode(' ', $list) as $name) {
                    self::$kinds[$kind === 'currencies' ? "amount_in_{$name}" : $name] = $kind === 'currencies' ? 'numbers' : $kind;
                }
            }
        }

        return self::$kinds[$attribute] ?? null;
    }

    /** @return list<string> */
    private function split(string $predicate): array
    {
        $pattern = '/\G\s*(::[^:]+(?::[^:]+)?::|:\w+:|@\w+|\'[^\']*\'|"[^"]*"|-?\d+(?:\.\d+)?|<=|>=|!=|==|&&|\|\||[=<>!(),]|[a-z_]+)/iA';
        $tokens = [];
        for ($at = 0; trim(substr($predicate, $at)) !== ''; $at += strlen($found[0])) {
            if (preg_match($pattern, $predicate, $found, 0, $at) !== 1) {
                throw $this->unreadable("It is not clear at '".trim(substr($predicate, $at))."'.");
            }
            $token = $found[1];
            $tokens[] = self::WORDS[strtoupper($token)] ?? (ctype_alpha(str_replace('_', '', $token)) ? strtoupper($token) : $token);
        }

        return $tokens;
    }

    /** @return Condition */
    private function either(): Closure
    {
        $left = $this->both();
        while ($this->takes('||')) {
            $right = $this->both();
            $first = $left;
            $left = static function (Closure $facts, Closure $lists) use ($first, $right): ?bool {
                $results = [$first($facts, $lists), $right($facts, $lists)];

                return in_array(true, $results, true) ? true : (in_array(null, $results, true) ? null : false);
            };
        }

        return $left;
    }

    /** @return Condition */
    private function both(): Closure
    {
        $left = $this->one();
        while ($this->takes('&&')) {
            $right = $this->one();
            $first = $left;
            $left = static function (Closure $facts, Closure $lists) use ($first, $right): ?bool {
                $results = [$first($facts, $lists), $right($facts, $lists)];

                return in_array(false, $results, true) ? false : (in_array(null, $results, true) ? null : true);
            };
        }

        return $left;
    }

    /**
     * What is missing makes a condition neither true nor false, so that NOT does not turn it around.
     *
     * @link https://docs.stripe.com/radar/rules/reference#missing-attributes
     *
     * @return Condition
     */
    private function one(): Closure
    {
        if ($this->takes('!')) {
            $inner = $this->one();

            return static function (Closure $facts, Closure $lists) use ($inner): ?bool {
                $result = $inner($facts, $lists);

                return $result === null ? null : ! $result;
            };
        }
        if ($this->takes('(')) {
            $inner = $this->either();
            $this->expect(')');

            return $inner;
        }
        if ($this->takes('IS_MISSING')) {
            $this->expect('(');
            $name = $this->attribute();
            $this->expect(')');

            return static fn (Closure $facts): bool => self::ask($facts, $name) === null;
        }

        return $this->comparison($this->attribute());
    }

    /** @return Condition */
    private function comparison(string $name): Closure
    {
        $kind = $this->kindOf($name);
        if ($kind === 'booleans') {
            if (in_array($this->next(), ['=', '!=', '<', '>', '<=', '>=', 'IN', 'LIKE', 'INCLUDES'], true)) {
                throw $this->unreadable("{$name} is true or false by itself, so it takes no operator.");
            }

            return static fn (Closure $facts): bool => self::ask($facts, $name) === true;
        }
        $operator = $this->next();
        $allowed = match ($kind) {
            'numbers' => ['=', '!=', '<', '>', '<=', '>=', 'IN'],
            'metadata' => ['=', '!=', '<', '>', '<=', '>=', 'IN', 'INCLUDES', 'LIKE'],
            default => ['=', '!=', 'IN', 'INCLUDES', 'LIKE'],
        };
        if (! in_array($operator, $allowed, true)) {
            throw $this->unreadable("After {$name} comes one of ".implode(', ', $allowed).'.');
        }
        $this->place++;
        if ($operator === 'IN') {
            return $this->group($name, $kind);
        }
        $value = $this->value($name, $kind);

        return static function (Closure $facts) use ($name, $kind, $operator, $value): ?bool {
            $is = self::ask($facts, $name);
            $other = $value instanceof Closure ? $value($facts) : $value;

            return $is === null || $other === null ? null : self::compare($is, $operator, $other, $kind);
        };
    }

    /** @return Condition */
    private function group(string $name, string $kind): Closure
    {
        $list = $this->next();
        if (str_starts_with($list, '@')) {
            $this->place++;

            return static function (Closure $facts, Closure $lists) use ($name, $kind, $list): ?bool {
                /** @var list<string> $values */
                $values = $lists(substr($list, 1));
                $is = self::ask($facts, $name);

                return $is === null ? null : self::isOneOf($is, $values, $kind);
            };
        }
        $this->expect('(');
        $values = [];
        do {
            $value = $this->value($name, $kind);
            if ($value instanceof Closure) {
                throw $this->unreadable('A list in a rule has values, not attributes.');
            }
            $values[] = $value;
        } while ($this->takes(','));
        $this->expect(')');

        return static function (Closure $facts) use ($name, $kind, $values): ?bool {
            $is = self::ask($facts, $name);

            return $is === null ? null : self::isOneOf($is, $values, $kind);
        };
    }

    /** @param  list<string|float>  $values */
    private static function isOneOf(string|float|bool $is, array $values, string $kind): bool
    {
        foreach ($values as $value) {
            if (self::compare($is, '=', $value, $kind)) {
                return true;
            }
        }

        return false;
    }

    private static function compare(string|float|bool $is, string $operator, string|float|bool $value, string $kind): bool
    {
        if (is_numeric($is) && is_numeric($value) && ($kind === 'numbers' || is_float($value))) {
            return match ($operator) {
                '=' => (float) $is === (float) $value,
                '!=' => (float) $is !== (float) $value,
                '<' => (float) $is < (float) $value,
                '>' => (float) $is > (float) $value,
                '<=' => (float) $is <= (float) $value,
                default => (float) $is >= (float) $value,
            };
        }
        [$is, $value] = [(string) $is, (string) $value];
        if (! in_array($kind, ['exact', 'metadata'], true)) {
            [$is, $value] = [mb_strtolower($is), mb_strtolower($value)];
        }

        return match ($operator) {
            '=' => $is === $value,
            '!=' => $is !== $value,
            'INCLUDES' => str_contains($is, $value),
            'LIKE' => preg_match('/^'.str_replace('%', '.*', preg_quote($value, '/')).'$/suD', $is) === 1,
            default => false, // Metadata that is no number.
        };
    }

    /** @return string|float|Closure(Closure(string): (string|float|bool|null)): (string|float|bool|null) */
    private function value(string $of, string $kind): string|float|Closure
    {
        $token = $this->next();
        if (str_starts_with($token, ':')) {
            $name = $this->attribute();
            $this->kindOf($name);

            return static fn (Closure $facts): string|float|bool|null => self::ask($facts, $name);
        }
        $this->place++;
        if (is_numeric($token)) {
            return (float) $token;
        }
        if (preg_match('/^([\'"])(.*)\1$/sD', $token, $quoted) !== 1) {
            throw $this->unreadable("A value is missing after {$of}. Write text in quotes.");
        }

        return match (true) {
            $kind === 'numbers' => throw $this->unreadable("{$of} is a number, and '{$quoted[2]}' is not."),
            $kind === 'countries' && preg_match('/^[a-z]{2}$/iD', $quoted[2]) !== 1 => throw $this->unreadable("{$of} is a code of two letters, such as 'GB'."),
            default => $quoted[2],
        };
    }

    /** @param  Closure(string): (string|float|bool|null)  $facts */
    private static function ask(Closure $facts, string $name): string|float|bool|null
    {
        return $facts($name);
    }

    private function attribute(): string
    {
        $token = $this->next();
        if (! str_starts_with($token, ':')) {
            throw $this->unreadable($token === '' ? 'It ends too early.' : "'{$token}' is not an attribute, such as :card_country:.");
        }
        $this->place++;

        return $token;
    }

    private function kindOf(string $name): string
    {
        return str_starts_with($name, '::') ? 'metadata' : self::kind(trim($name, ':'))
            ?? throw $this->unreadable("Radar has no attribute {$name}. See https://docs.stripe.com/radar/rules/supported-attributes.");
    }

    private function next(): string
    {
        return $this->tokens[$this->place] ?? '';
    }

    private function takes(string $token): bool
    {
        if ($this->next() !== $token) {
            return false;
        }
        $this->place++;

        return true;
    }

    private function expect(string $token): void
    {
        if (! $this->takes($token)) {
            throw $this->unreadable("A {$token} is missing.");
        }
    }

    private function unreadable(string $why): StripeFakeException
    {
        return new StripeFakeException("The fake cannot read the Radar rule \"{$this->rule}\". {$why}");
    }
}
