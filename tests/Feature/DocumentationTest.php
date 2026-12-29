<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\StripeClient;

/* VitePress shows a whole file, without an error, when the part that a page asks for is missing. */

it('shows only code and text that exists', function () {
    $docs = dirname(__DIR__, 2).'/docs';
    $pages = [...(array) glob($docs.'/*.md'), ...(array) glob($docs.'/*/*.md')];
    $found = 0;

    foreach ($pages as $page) {
        preg_match_all('/(?:^<<< |@include: )([^\s#]+)#([\w-]*\w)/m', (string) file_get_contents((string) $page), $parts, PREG_SET_ORDER);
        foreach ($parts as [, $file, $region]) {
            $source = (string) file_get_contents(dirname((string) $page).'/'.$file);
            expect(preg_match_all("/#region {$region}\\b(?!-)/", $source))->toBe(1, "{$file}#{$region} in {$page}")
                ->and(preg_match_all("/#endregion {$region}\\b(?!-)/", $source))->toBe(1, "{$file}#{$region} in {$page}");
            $found++;
        }
    }

    expect($found)->toBeGreaterThan(40);
});

it('shows every example that is tested', function () {
    $pages = implode('', array_map(fn ($page) => (string) file_get_contents((string) $page), (array) glob(dirname(__DIR__, 2).'/docs/*/*.md')));

    foreach ((array) glob(dirname(__DIR__).'/Examples/*.php') as $file) {
        preg_match_all('/#region ([\w-]+)/', (string) file_get_contents((string) $file), $regions);
        foreach ($regions[1] as $region) {
            expect($pages)->toContain(basename((string) $file).'#'.$region);
        }
    }
});

it('calls only methods that exist, with arguments that they take', function () {
    $root = dirname(__DIR__, 2);
    $pages = [$root.'/README.md', ...(array) glob($root.'/docs/*/*.md'), ...(array) glob($root.'/docs/*/*/*.md')];
    $found = 0;

    foreach ($pages as $page) {
        // Such as $stripe->browser($id)->pays('klarna'), where no argument has brackets of its own.
        preg_match_all('/\$stripe->(\w+)\(([^()]*)\)(?:->(\w+)\(([^()]*)\))?/', (string) file_get_contents((string) $page), $calls, PREG_SET_ORDER);
        foreach ($calls as $call) {
            if (method_exists(StripeClient::class, $call[1])) {
                continue; // Some examples name Stripe's own client $stripe.
            }
            $method = new ReflectionMethod(StripeFake::class, $call[1]);
            $methods = [[$method, $call[2]]];
            $returned = (string) $method->getReturnType();
            if (isset($call[3])) {
                expect(method_exists($returned, $call[3]))->toBeTrue("{$call[0]} in {$page} does not exist");
                $methods[] = [new ReflectionMethod($returned, $call[3]), $call[4]];
            }
            foreach ($methods as [$one, $arguments]) {
                expect($one->isPublic())->toBeTrue()
                    ->and(trim($arguments) !== '' || $one->getNumberOfRequiredParameters() === 0)->toBeTrue("{$call[0]} in {$page} needs an argument");
                preg_match_all('/(?:^|, )(\w+): /', $arguments, $names);
                expect(array_diff($names[1], array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $one->getParameters())))->toBe([], "{$call[0]} in {$page}");
            }
            $found++;
        }
    }

    expect($found)->toBeGreaterThan(200);
});
