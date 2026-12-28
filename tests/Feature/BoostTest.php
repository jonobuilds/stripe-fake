<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

/*
 * Laravel Boost gives these files to AI assistants, so a wrong name there turns into wrong code elsewhere.
 * https://laravel.com/docs/boost#third-party-package-ai-guidelines
 */

dataset('boost files', [
    'guideline' => ['guidelines/core.blade.php'],
    'skill' => ['skills/stripe-fake-testing/SKILL.md'],
]);

function boostFile(string $path): string
{
    return (string) file_get_contents(dirname(__DIR__, 2).'/resources/boost/'.$path);
}

it('names only methods that exist', function (string $path) {
    preg_match_all('/\$stripe->(\w+)\([^()]*\)(?:->(\w+)\()?/', boostFile($path), $calls, PREG_SET_ORDER);
    expect($calls)->not->toBeEmpty();

    foreach ($calls as $call) {
        $method = new ReflectionMethod(StripeFake::class, $call[1]);
        expect($method->isPublic())->toBeTrue();
        if (isset($call[2])) {
            expect(method_exists((string) $method->getReturnType(), $call[2]))->toBeTrue("{$call[0]} does not exist");
        }
    }
})->with('boost files');

it('names only expectations that exist', function (string $path) {
    preg_match_all('/toHave\w+/', boostFile($path), $names);
    $fake = StripeFake::install();

    foreach (array_unique($names[0]) as $name) {
        expect(expect($fake)->hasExtend($name))->toBeTrue("{$name} does not exist");
    }
})->with('boost files');

it('has the front matter that Boost needs', function () {
    expect(boostFile('skills/stripe-fake-testing/SKILL.md'))->toMatch('/\A---\nname: stripe-fake-testing\ndescription: .+\n---\n/');
});
