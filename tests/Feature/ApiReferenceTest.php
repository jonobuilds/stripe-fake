<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\BankFailures;
use JonoBuilds\StripeFake\CardDecline;
use JonoBuilds\StripeFake\Disputes;
use JonoBuilds\StripeFake\InboundTransfers;
use JonoBuilds\StripeFake\LastRefund;
use JonoBuilds\StripeFake\MoneyAccounts;
use JonoBuilds\StripeFake\NextRefund;
use JonoBuilds\StripeFake\OutboundPayments;
use JonoBuilds\StripeFake\Pest\Expectations;
use JonoBuilds\StripeFake\Signals;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\SubscriptionTimes;

/* The API reference in docs/reference/api is written by hand. These tests fail when it and the code differ. */

function apiPage(string $name): string
{
    return (string) file_get_contents(dirname(__DIR__, 2)."/docs/reference/{$name}.md");
}

/** @return list<string> Every page of the API reference. */
function apiPages(): array
{
    return array_map(fn (mixed $file): string => (string) file_get_contents((string) $file), (array) glob(dirname(__DIR__, 2).'/docs/reference/api/*.md'));
}

/** @return list<ReflectionClass<object>> The classes that a test gets from the fake, without what is marked as internal. */
function publicClasses(): array
{
    $classes = [];
    foreach ((array) glob(dirname(__DIR__, 2).'/src/*.php') as $file) {
        $name = 'JonoBuilds\\StripeFake\\'.basename((string) $file, '.php');
        // The other files return arrays.
        if (ctype_upper(basename((string) $file)[0]) && class_exists($name) && ! str_contains((string) (new ReflectionClass($name))->getDocComment(), '@internal')) {
            $classes[] = new ReflectionClass($name);
        }
    }

    return $classes;
}

/** As the reference writes it, with short class names. */
function signatureOf(ReflectionMethod $method): string
{
    $type = fn (?ReflectionType $type): string => (string) preg_replace('/[\w\\\\]+\\\\/', '', str_replace('self', 'StripeFake', (string) $type));
    $value = fn (mixed $value): string => match (true) {
        $value === null => 'null',
        is_array($value) && array_is_list($value) => '['.implode(', ', array_map(fn (mixed $one): string => var_export($one, true), $value)).']',
        is_array($value) => '['.implode(', ', array_map(fn (mixed $one, int|string $key): string => var_export($key, true).' => '.var_export($one, true), $value, array_keys($value))).']',
        default => var_export($value, true),
    };
    $parameters = array_map(
        fn (ReflectionParameter $one): string => $type($one->getType()).($one->isVariadic() ? ' ...$' : ' $').$one->getName().($one->isDefaultValueAvailable() ? ' = '.$value($one->getDefaultValue()) : ''),
        $method->getParameters(),
    );

    return 'public '.($method->isStatic() ? 'static ' : '')."function {$method->getName()}(".implode(', ', $parameters).'): '.$type($method->getReturnType());
}

it('has the signature of every public method, and no other', function () {
    $expected = [];
    foreach (publicClasses() as $class) {
        foreach ($class->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (! $method->isConstructor() && ! str_contains((string) $method->getDocComment(), '@internal')) {
                $expected[] = signatureOf($method);
            }
        }
    }
    preg_match_all('/^public .*function .*$/m', implode("\n", apiPages()), $written);

    // Sorted lists, because two classes can have a method with the same signature.
    sort($expected);
    sort($written[0]);
    expect(count($expected))->toBeGreaterThan(100)
        ->and($written[0])->toBe($expected);
});

it('names every public property', function () {
    foreach (publicClasses() as $class) {
        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            expect(implode('', apiPages()))->toContain("`\${$property->getName()}`");
        }
    }
});

it('links to every method of the fake from its first page', function () {
    foreach ((new ReflectionClass(StripeFake::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
        if (! str_contains((string) $method->getDocComment(), '@internal')) {
            expect(apiPage('api/index'))->toContain($method->getName().'()`](');
        }
    }
});

it('has the signature of every expectation, and no other', function () {
    $code = (string) file_get_contents((string) (new ReflectionClass(Expectations::class))->getFileName());
    preg_match_all("/extend\('(\w+)', function (\(.*?\)): Expectation/", $code, $expected, PREG_SET_ORDER);
    preg_match_all('/^expect\(\$stripe\)->(\w+)(\(.*\))$/m', apiPage('expectations'), $written, PREG_SET_ORDER);

    expect($expected)->not->toBeEmpty();
    $signature = fn (array $match): string => $match[1].$match[2];
    expect(array_map($signature, $written))->toEqualCanonicalizing(array_map($signature, $expected));
});

it('names every code that a method takes', function (string $page, string $class, string $constant) {
    $values = (new ReflectionClassConstant($class, $constant))->getValue();
    assert(is_array($values));

    foreach (array_is_list($values) ? $values : array_keys($values) as $value) {
        expect(apiPage("api/{$page}"))->toContain("`{$value}`");
    }
})->with([
    'declines' => ['planned-outcomes', CardDecline::class, 'CARD_DECLINED'],
    'declines with a code of their own' => ['planned-outcomes', CardDecline::class, 'OWN_CODE'],
    'refused refunds' => ['planned-outcomes', NextRefund::class, 'REJECTIONS'],
    'failed refunds' => ['later', LastRefund::class, 'REASONS'],
    'disputes' => ['later', Disputes::class, 'REASONS'],
    'failed payouts' => ['later', BankFailures::class, 'MESSAGES'],
    'after the last retry' => ['subscriptions', SubscriptionTimes::class, 'AFTER_RETRIES'],
    'currencies of a financial account' => ['v2', MoneyAccounts::class, 'ADDRESSES'],
    'failed outbound payments' => ['v2', OutboundPayments::class, 'FAILURES'],
    'returned outbound payments' => ['v2', OutboundPayments::class, 'RETURNS'],
    'inbound transfers' => ['v2', InboundTransfers::class, 'REASONS'],
    'signals' => ['v2', Signals::class, 'NUMBERS'],
    'risks' => ['v2', Signals::class, 'RISKS'],
]);

it('marks nothing as newer than the version in the menu', function () {
    $config = (string) file_get_contents(dirname(__DIR__, 2).'/docs/.vitepress/config.mts');
    preg_match("/^const version = '(\d+\.\d+\.\d+)'$/m", $config, $current);
    preg_match_all('/<Badge type="info" text="Since ([^"]*)" \/>/', implode('', apiPages()).apiPage('expectations'), $marks);

    expect($marks[1])->not->toBeEmpty();
    foreach ($marks[1] as $since) {
        expect($since)->toMatch('/^\d+\.\d+\.\d+$/')
            ->and(version_compare($since, $current[1] ?? '0', '<='))->toBeTrue("{$since} is newer than the version of the site.");
    }
});
