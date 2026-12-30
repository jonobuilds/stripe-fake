<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * Reads the version of an Android app out of its file, an APK.
 *
 * That is a ZIP file, and its AndroidManifest.xml is in a binary form of XML: a list of texts, a list of the attributes that Android knows by
 * number, and then the elements.
 *
 * @internal
 *
 * @link https://developer.android.com/guide/topics/manifest/manifest-element
 */
final readonly class AndroidApp
{
    private const VERSION_CODE = 0x0101021B;

    private const VERSION_NAME = 0x0101021C;

    private const TEXTS = 0x0001;

    private const ATTRIBUTES = 0x0180;

    private const ELEMENT = 0x0102;

    private const IS_TEXT = 0x03;

    private const IN_UTF8 = 0x100;

    private function __construct(public ?int $versionCode, public ?string $versionName) {}

    /** Without an answer when the file is something else, such as the empty one of a test. */
    public static function read(string $file): self
    {
        $manifest = self::unzip($file, 'AndroidManifest.xml') ?? '';
        $texts = $names = [];
        $at = 8;
        while (($type = self::short($manifest, $at)) !== null && ($size = self::long($manifest, $at + 4)) !== null && $size >= 8) {
            if ($type === self::TEXTS) {
                $texts = self::texts(substr($manifest, $at, $size));
            } elseif ($type === self::ATTRIBUTES) {
                $names = array_values((array) unpack('V*', substr($manifest, $at + 8, $size - 8)));
            } elseif ($type === self::ELEMENT) { // The first one is <manifest>, which has both.
                return self::attributes(substr($manifest, $at, $size), $texts, $names);
            }
            $at += $size;
        }

        return new self(null, null);
    }

    /**
     * @param  list<string>  $texts
     * @param  list<mixed>  $names
     */
    private static function attributes(string $element, array $texts, array $names): self
    {
        $found = [];
        $start = 16 + (self::short($element, 24) ?? 0);
        for ($place = 0; $place < (self::short($element, 28) ?? 0); $place++) {
            $at = $start + $place * 20;
            $value = self::long($element, $at + 16);
            $isText = ord($element[$at + 15] ?? "\0") === self::IS_TEXT;
            $name = $names[self::long($element, $at + 4) ?? -1] ?? null;
            $found[is_int($name) ? $name : 0] = $isText ? $texts[$value ?? -1] ?? null : $value;
        }
        $code = $found[self::VERSION_CODE] ?? null;
        $name = $found[self::VERSION_NAME] ?? null;

        return new self(is_int($code) ? $code : null, is_string($name) ? $name : null);
    }

    /** @return list<string> */
    private static function texts(string $pool): array
    {
        $isUtf8 = ((self::long($pool, 16) ?? 0) & self::IN_UTF8) !== 0;
        $start = self::long($pool, 20) ?? 0;
        $texts = [];
        for ($place = 0; $place < (self::long($pool, 8) ?? 0); $place++) {
            $at = $start + (self::long($pool, 28 + $place * 4) ?? 0);
            if ($isUtf8) { // First the length in characters, then in bytes. A long one takes two bytes.
                $at += ord($pool[$at] ?? "\0") > 0x7F ? 2 : 1;
                $length = ord($pool[$at] ?? "\0");
                $isLong = $length > 0x7F;
                $texts[] = substr($pool, $at + ($isLong ? 2 : 1), $isLong ? (($length & 0x7F) << 8) | ord($pool[$at + 1] ?? "\0") : $length);
            } else {
                $texts[] = mb_convert_encoding(substr($pool, $at + 2, 2 * (self::short($pool, $at) ?? 0)), 'UTF-8', 'UTF-16LE');
            }
        }

        return $texts;
    }

    private static function unzip(string $file, string $name): ?string
    {
        $at = (int) self::long($file, (int) strrpos($file, "PK\5\6") + 16);
        while (substr($file, $at, 4) === "PK\1\2") {
            $length = self::short($file, $at + 28) ?? 0;
            if (substr($file, $at + 46, $length) === $name) {
                $local = self::long($file, $at + 42) ?? 0;
                $content = substr($file, $local + 30 + (self::short($file, $local + 26) ?? 0) + (self::short($file, $local + 28) ?? 0), self::long($file, $at + 20) ?? 0);

                return self::short($file, $at + 10) === 0 ? $content : (@gzinflate($content) ?: null);
            }
            $at += 46 + $length + (self::short($file, $at + 30) ?? 0) + (self::short($file, $at + 32) ?? 0);
        }

        return null;
    }

    private static function short(string $bytes, int $at): ?int
    {
        return self::whole('v', substr($bytes, $at, 2), 2);
    }

    private static function long(string $bytes, int $at): ?int
    {
        return self::whole('V', substr($bytes, $at, 4), 4);
    }

    private static function whole(string $format, string $bytes, int $length): ?int
    {
        $read = strlen($bytes) === $length ? unpack($format, $bytes) : false;

        return is_array($read) && is_int($read[1]) ? $read[1] : null;
    }
}
