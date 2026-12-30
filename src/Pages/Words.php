<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

/**
 * The texts of the pages for customers in the languages of Stripe's Checkout and Elements. The files in words/ have the same texts in the
 * same places as en.txt, a line for each subject. What the fake says about itself stays in English, and so do the pages for accounts of
 * Connect and errors of the API.
 *
 * @internal
 *
 * @link https://docs.stripe.com/js/appendix/supported_locales
 */
final class Words
{
    /** Languages that share the texts of another. */
    private const SHARED = ['es-419' => 'es', 'fr-ca' => 'fr', 'en-gb' => 'en', 'zh-hk' => 'zh-TW', 'zh-tw' => 'zh-TW', 'pt-br' => 'pt-BR', 'no' => 'nb', 'tl' => 'fil', 'iw' => 'he'];

    /** Texts that are written another way in English, but mean the same. */
    private const SAME = [
        'Flat, building or floor' => 'Address line 2', 'City' => 'Town or city', 'State' => 'State or region', 'Tax ID (optional)' => 'Tax ID', 'Province' => 'State or region', 'Postal code' => 'Postcode', 'ZIP code' => 'Postcode',
        'Country or region' => 'Country', 'Expiration date' => 'Expiry date', 'Select' => 'Choose', 'Select bank' => 'Choose', 'Payment method' => 'How to pay', 'Organization name' => 'Business name',
        'Your business name' => 'Business name', 'Your full name' => 'Full name', 'Street address' => 'Address', 'Refund' => 'Refunded',
        'Go back' => 'Back', 'Done' => 'Thank you', 'Your change was saved.' => 'Your details were saved.', 'This Checkout page was completed.' => 'Your order is complete.', 'Nobody paid in time.' => 'No money is taken now.',
        'Manage your billing' => 'Your billing', 'There is nothing to pay any more.' => 'You have paid already', 'Choose how long it is to be paused.' => 'For how long?', 'Type an amount, such as 25.00.' => 'This field is incomplete.',
        'Type a quantity, such as 2.' => 'This field is incomplete.', 'Type a quantity of 1 or more.' => 'This field is incomplete.', 'Choose the kind of tax ID.' => 'This field is incomplete.',
        'Agree to the terms of service first.' => 'This field is incomplete.', 'Choose a country first, and type the postcode where the country has one.' => 'This field is incomplete.',
        'Another step will appear to pay with {name}.' => 'Pay with {name}', 'Name must be at least 3 characters long' => 'This field is incomplete.', 'Shipping' => 'Delivery',
        'Your card has been declined.' => 'Your card was declined.', 'Your card was declined. You can call your bank for details.' => 'Your card was declined.', 'A processing error occurred.' => 'Your card was declined.',
        'Your card has insufficient funds. Try a different card.' => 'Your card has insufficient funds.', 'Your card has insufficient funds. Use a different payment method to complete this purchase.' => 'Your card has insufficient funds.',
        'We are unable to authenticate your payment method. Please choose a different payment method and try again.' => 'We could not authenticate your card. Try again, or use another one.',
        'This is no email address.' => 'This is no valid email address.', 'Your email is invalid.' => 'This is no valid email address.', 'Your card’s expiration month is invalid.' => 'The expiry date is incomplete.',
        'Your expiration date is incomplete.' => 'The expiry date is incomplete.', 'Your card’s expiration year is in the past.' => 'The expiry date is in the past.', 'Your card’s expiration date is in the past.' => 'The expiry date is in the past.',
        'Your security code is incomplete.' => 'The security code is incomplete.', "Your card's security code is incorrect." => 'Your card was declined.', 'Your email is incomplete.' => 'This field is incomplete.',
        'Your phone number is incomplete.' => 'This field is incomplete.', 'Please provide your full name.' => 'This field is incomplete.', 'Your ZIP code is incomplete.' => 'This field is incomplete.',
        'Your postal code is incomplete.' => 'This field is incomplete.', 'Your ZIP code is invalid.' => 'This field is incomplete.', 'Your tax ID is incomplete.' => 'This field is incomplete.',
        'Your business name is incomplete.' => 'This field is incomplete.', 'The IBAN you entered is incomplete.' => 'This field is incomplete.', 'Your IBAN is invalid.' => 'This field is incomplete.',
    ];

    /** How amounts are written, where that differs from English: the point, what stands between thousands, and whether the sign comes last. */
    private const NUMBERS = [
        'bg' => [',', "\u{a0}", true], 'cs' => [',', "\u{a0}", true], 'da' => [',', '.', true], 'de' => [',', '.', true], 'el' => [',', '.', true], 'es' => [',', '.', true], 'et' => [',', "\u{a0}", true],
        'fi' => [',', "\u{a0}", true], 'fr' => [',', "\u{a0}", true], 'hr' => [',', '.', true], 'hu' => [',', "\u{a0}", true], 'id' => [',', '.', false], 'it' => [',', '.', true], 'lt' => [',', "\u{a0}", true],
        'lv' => [',', "\u{a0}", true], 'nb' => [',', "\u{a0}", true], 'nl' => [',', '.', false], 'pl' => [',', "\u{a0}", true], 'pt' => [',', "\u{a0}", true], 'pt-BR' => [',', '.', false],
        'ro' => [',', '.', true], 'ru' => [',', "\u{a0}", true], 'sk' => [',', "\u{a0}", true], 'sl' => [',', '.', true], 'sv' => [',', "\u{a0}", true], 'tr' => [',', '.', false], 'vi' => [',', '.', true],
    ];

    private static string $language = 'en';

    /** The header Accept-Language of the request. */
    private static string $accepted = '';

    /** @var array<string, array<string, string>> By language, the texts by the English ones. */
    private static array $read = [];

    /** A new request, whose page is in English until its screen chooses. */
    public static function hear(string $accepted): void
    {
        [self::$language, self::$accepted] = ['en', $accepted];
    }

    /** Takes a locale of Stripe's. Without one, or with "auto", the browser says which languages its reader knows. */
    public static function speak(?string $locale): void
    {
        self::$language = $locale === null || $locale === '' || $locale === 'auto' ? self::wanted() : self::known($locale) ?? 'en';
    }

    public static function language(): string
    {
        return self::$language;
    }

    public static function isFromRight(): bool
    {
        return in_array(self::$language, ['ar', 'he'], true);
    }

    /**
     * A text in the language of the page, or as it is where there is none.
     *
     * @param  array<string, string|int>  $values  What stands in its braces.
     */
    public static function in(string $text, array $values = []): string
    {
        $found = self::$language === 'en' ? $text : self::all(self::$language)[self::SAME[$text] ?? $text] ?? $text;

        return strtr($found, array_combine(array_map(fn (string $name): string => "{{$name}}", array_keys($values)), array_map(strval(...), array_values($values))));
    }

    /**
     * Some texts in every language, for the script of the card forms.
     *
     * @param  list<string>  $texts
     * @return array<string, array<string, string>>
     */
    public static function everywhere(array $texts): array
    {
        $everywhere = [];
        foreach (self::languages() as $language) {
            foreach ($language === 'en' ? [] : $texts as $text) {
                $everywhere[$language][$text] = self::all($language)[self::SAME[$text] ?? $text] ?? $text;
            }
        }

        return $everywhere;
    }

    /** @return list<string> Every text there is, in English. */
    public static function texts(): array
    {
        return [...self::read('en'), ...array_keys(self::SAME)];
    }

    /** @return array<string, string> The names under which a language has the texts of another. */
    public static function shared(): array
    {
        return self::SHARED;
    }

    /** Such as "4 March 2027". */
    public static function date(int $time): string
    {
        [$day, $month, $year] = explode(' ', date('j F Y', $time));

        return self::in('{day} {month} {year}', ['day' => $day, 'month' => self::in($month), 'year' => $year]);
    }

    /** An amount as English has it, such as "-£1,250.00" or "1,250.00 CHF". */
    public static function amount(string $written): string
    {
        $style = self::NUMBERS[self::$language] ?? null;
        if (self::isFromRight()) {
            return "\u{200e}{$written}\u{200e}"; // Keeps the sign before the number.
        }
        if ($style === null || preg_match('/^(-?)([^\d]*)([\d,]+)(?:\.(\d+))?(.*)$/u', $written, $found) !== 1) {
            return $written;
        }
        [$point, $between, $isLast] = $style;
        $number = str_replace(',', $between, $found[3]).($found[4] === '' ? '' : $point.$found[4]);
        $sign = trim($found[2]);

        return $found[1].($isLast && $sign !== '' ? "{$number}\u{a0}{$sign}{$found[5]}" : "{$found[2]}{$number}{$found[5]}");
    }

    /** @return list<string> */
    public static function languages(): array
    {
        return array_map(fn (string $path): string => basename($path, '.txt'), array_values(array_filter(array_map(fn (string $name): string => __DIR__."/words/{$name}", scandir(__DIR__.'/words') ?: []), is_file(...))));
    }

    private static function wanted(): string
    {
        $wanted = [];
        foreach (explode(',', self::$accepted) as $place => $one) {
            [$locale, $weight] = explode(';q=', str_replace(' ', '', $one)) + ['', '1'];
            $wanted[$locale] = (float) $weight - $place / 1000;
        }
        arsort($wanted);
        foreach (array_keys($wanted) as $locale) {
            $known = self::known((string) $locale);
            if ($known !== null) {
                return $known;
            }
        }

        return 'en';
    }

    /** The language whose texts a locale has. */
    private static function known(string $locale): ?string
    {
        $locale = strtolower($locale);
        foreach ([$locale, explode('-', $locale)[0]] as $name) {
            $found = self::SHARED[$name] ?? $name;
            if (in_array($found, self::languages(), true)) {
                return $found;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function all(string $language): array
    {
        return self::$read[$language] ??= array_combine(self::read('en'), self::read($language));
    }

    /** @return list<string> */
    private static function read(string $language): array
    {
        return array_merge(...array_map(fn (string $line): array => explode(' | ', $line), explode("\n", trim((string) file_get_contents(__DIR__."/words/{$language}.txt")))));
    }
}
