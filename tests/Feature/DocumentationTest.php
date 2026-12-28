<?php

declare(strict_types=1);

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
