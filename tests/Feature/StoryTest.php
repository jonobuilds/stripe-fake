<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Contract\Story;
use JonoBuilds\StripeFake\Tests\Time;
use Stripe\Util\ApiVersion;

// The contract tests compare these stories with Stripe. Here the fake has to repeat the answers that matched, without the network.
// A fixture has a fingerprint of each answer. After a change that Stripe confirms, run the tests with UPDATE_STORIES=1.

afterEach(function () {
    Time::$frozenAt = null;
});

function storyFixture(): string
{
    return dirname(__DIR__).'/Fixtures/stories/'.ApiVersion::CURRENT.'.json';
}

/** @return array<string, array<string, string>> */
function storyAnswers(): array
{
    static $answers = null;

    return $answers ??= is_file(storyFixture()) ? json_decode((string) file_get_contents(storyFixture()), true, flags: JSON_THROW_ON_ERROR) : [];
}

it('still tells the story that Stripe told', function (string $name) {
    Time::$frozenAt = gmmktime(17, 0, 0, 12, 28, 2026);
    $told = Story::of($name, stripe(), StripeFake::install());

    expect(array_map(fn (mixed $answer): string => hash('crc32b', json_encode($answer, JSON_THROW_ON_ERROR)), $told))->toBe(storyAnswers()[$name] ?? []);
})->with(array_keys(Story::all()))
    ->skip(getenv('UPDATE_STORIES') !== false)
    ->skip(fn () => ! is_file(storyFixture()), 'This API version was not compared with Stripe.');

it('has the stories of every API version whose specification it has', function () {
    $names = fn (string $folder): array => array_map(basename(...), glob(dirname(__DIR__)."/Fixtures/{$folder}/*.json"));

    expect($names('stories'))->toBe($names('openapi'));
})->skip(fn () => ! is_file(storyFixture()), 'A copy for another release.');

it('writes the stories', function () {
    $stories = [];
    foreach (array_keys(Story::all()) as $name) {
        Time::$frozenAt = gmmktime(17, 0, 0, 12, 28, 2026);
        $told = Story::of($name, stripe(), StripeFake::install());
        StripeFake::finish();
        $stories[] = json_encode($name).': '.json_encode(array_map(fn (mixed $answer): string => hash('crc32b', json_encode($answer, JSON_THROW_ON_ERROR)), $told));
    }
    file_put_contents(storyFixture(), "{\n".implode(",\n", $stories)."\n}\n");

    expect($stories)->not->toBeEmpty();
})->skip(getenv('UPDATE_STORIES') === false);
