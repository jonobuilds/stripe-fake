<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\RenewalScenarios;
use JonoBuilds\StripeFake\Tests\Contract\Scenarios;
use JonoBuilds\StripeFake\Tests\Contract\Story;
use JonoBuilds\StripeFake\Tests\OpenApi;

// Keeps the contract tests runnable: every scenario must be one that the fake can answer.
it('can answer every contract scenario', function (string $name) {
    StripeFake::install();

    expect(Scenarios::all()[$name](stripe()))->not->toBe([])
        ->and(StripeFake::finish())->toBe([]);
})->with(fn () => array_keys(Scenarios::all()));

it('can run every contract scenario for events', function (string $name) {
    $stripe = StripeFake::install();

    expect(Scenarios::events()[$name](stripe()))->not->toBe([])
        ->and($stripe->events())->not->toBe([])
        ->and(StripeFake::finish())->toBe([]);
})->with(fn () => array_keys(Scenarios::events()));

it('can answer every contract scenario in which time passes', function (string $name) {
    $fake = StripeFake::install();

    expect(RenewalScenarios::all()[$name](stripe(), $fake))->not->toBe([])
        ->and(StripeFake::finish())->toBe([]);
})->with(fn () => array_keys(RenewalScenarios::all()));

it('can tell every contract story, in the shape that the OpenAPI specification gives', function (string $name) {
    $fake = StripeFake::install();

    expect(Story::of($name, stripe(), $fake))->not->toBe([])
        ->and(StripeFake::finish())->toBe([]);
    foreach (Story::$answers as [$step, $answer]) {
        expect([$step => OpenApi::faults($answer)])->toBe([$step => []]);
    }
})->with(fn () => array_keys(Story::all()));
