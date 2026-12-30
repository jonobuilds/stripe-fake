<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

/**
 * One glyph on its way from a letter to its place on the line. Only Shaper uses it.
 *
 * @internal
 */
final class Glyph
{
    /** @var array<string, true> The features that change it, besides those that change every glyph. */
    public array $features = [];

    public bool $isChanged = false;

    /** Whether several letters became this one. */
    public bool $isJoined = false;

    /** Whether it is one of several that a letter became. */
    public bool $isSplit = false;

    /** Which part of a joined glyph a mark belongs to, counted from 1, and the number of that glyph. */
    public int $part = 0;

    public int $whole = 0;

    public int $x = 0;

    public int $y = 0;

    public int $wide = 0;

    /** The glyph that this one hangs on, from which x and y count. */
    public ?self $on = null;

    /** The same for a height alone. */
    public ?self $beside = null;

    /**
     * @param  string  $kind  What it is in a syllable, in the signs of tools/build-pdf-syllables.py.
     * @param  int  $place  Where it belongs in a syllable, from 1 for a sign before all others to 14.
     */
    public function __construct(public int $id, public string $kind, public int $place, public int $syllable) {}
}
