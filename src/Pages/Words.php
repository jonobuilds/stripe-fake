<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

/**
 * The texts of the pages for customers in the languages of Stripe's Checkout and Elements, and of those for sellers in the languages of
 * Connect's embedded components. The files in words/ and in words/sellers/ have the same texts in the same places as their en.txt, a line
 * for each subject. Only what a developer has to change stays in English, such as errors of the API.
 *
 * @internal
 *
 * @link https://docs.stripe.com/js/appendix/supported_locales
 * @link https://docs.stripe.com/connect/get-started-connect-embedded-components
 */
final class Words
{
    /** Languages that share the texts of another. */
    private const SHARED = ['es-419' => 'es', 'fr-ca' => 'fr', 'en-gb' => 'en', 'zh-hk' => 'zh-TW', 'zh-tw' => 'zh-TW', 'pt-br' => 'pt-BR', 'no' => 'nb', 'tl' => 'fil', 'iw' => 'he', 'zh-hant' => 'zh-TW', 'zh-hant-hk' => 'zh-TW', 'zh-hant-tw' => 'zh-TW'];

    /** Texts that are written another way in English, but mean the same. */
    private const SAME = [
        'Flat, building or floor' => 'Address line 2', 'City' => 'Town or city', 'State' => 'State or region', 'Tax ID (optional)' => 'Tax ID', 'Province' => 'State or region', 'Postal code' => 'Postcode', 'ZIP code' => 'Postcode',
        'Country or region' => 'Country', 'Expiration date' => 'Expiry date', 'Select' => 'Choose', 'Select bank' => 'Choose', 'Payment method' => 'How to pay', 'New payment method' => 'Add a payment method', 'Organization name' => 'Business name',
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
        'Your postal code is incomplete.' => 'This field is incomplete.', 'Your ZIP code is invalid.' => 'This field is incomplete.', 'Your tax ID is incomplete.' => 'This field is incomplete.', 'Your PayID is incomplete.' => 'This field is incomplete.',
        'Your business name is incomplete.' => 'This field is incomplete.', 'The IBAN you entered is incomplete.' => 'This field is incomplete.', 'Your IBAN is invalid.' => 'This field is incomplete.',
        // The pages for sellers.
        'Name of the business' => 'Business name', 'What it does' => 'What the business does', 'What they are' => 'Role in the company', 'How much they own, in percent' => 'Share of the company, in percent',
        'Their first name' => 'First name', 'Their last name' => 'Last name', 'Their email' => 'Email', 'Transit and institution number' => 'Sort code', 'Change these details' => 'Change details',
        'Somebody else' => 'Another reason', 'Something else' => 'Another reason', 'A day' => 'per day', 'A week' => 'per week', 'A month' => 'per month', 'A year' => 'per year', 'There are none.' => 'There is none yet.',
        'Your money is on its way to your bank account.' => 'The money is on its way to your bank account.', 'The money is on its way.' => 'The money is on its way', 'paid' => 'Paid', 'refunded' => 'Refunded', 'refund' => 'Refunded',
        'void' => 'Void', 'posted' => 'succeeded', 'Dispute' => 'Dispute it', 'You have left the form.' => 'You can close this page.', 'Fill in the name and the address to send it to.' => 'Fill in the whole address.',
        'warning needs response' => 'needs response', 'warning under review' => 'under review', 'warning closed' => 'closed', 'prevented' => 'closed', 'Debit not authorized' => 'Unrecognized', 'Bank cannot process' => 'General',
        'Check returned' => 'General', 'Customer initiated' => 'General', 'Incorrect account details' => 'General', 'Insufficient funds' => 'General', 'Noncompliant' => 'General', 'Inbound transfer' => 'Received credit',
        'Credit reversal' => 'Received debit', 'Debit reversal' => 'Received credit', 'Issuing authorization' => 'Payment', 'Other' => 'Payment', 'Company: verification document' => 'Documents',
        'Choose a country.' => 'This field is incomplete.', 'Choose how often you get payouts.' => 'This field is incomplete.', 'Say why the payment is right.' => 'This field is incomplete.',
        'Choose why you dispute it.' => 'This field is incomplete.', 'Choose the period of the limit.' => 'This field is incomplete.', 'Choose one of the countries.' => 'This field is incomplete.',
        'Say what the matter is.' => 'This field is incomplete.', 'Choose the kind of business.' => 'This field is incomplete.', 'Choose what the business does.' => 'This field is incomplete.',
        'Type how much of the company they own, from 0 to 100.' => 'This field is incomplete.',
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
        self::$language = self::chosen($locale, self::languages());
    }

    /** The same on a page for a seller. Connect has fewer languages than Checkout. */
    public static function speakToSeller(?string $locale): void
    {
        self::$language = self::chosen($locale, self::languages('/sellers'));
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
     * @template T of array-key
     *
     * @param  array<T, string>  $texts  Such as the options of a select.
     * @return array<T, string>
     */
    public static function each(array $texts): array
    {
        return array_map(fn (string $text): string => self::in($text), $texts);
    }

    /** A text in the middle of a line, where English writes it small. */
    public static function within(string $text): string
    {
        return self::$language === 'en' ? strtolower($text) : self::in($text);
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
        return self::day(date('j F Y', $time));
    }

    /** The same from a day that PHP wrote as "j F Y". */
    public static function day(string $written): string
    {
        [$day, $month, $year] = explode(' ', $written);

        return self::in('{day} {month} {year}', ['day' => $day, 'month' => self::in($month), 'year' => $year]);
    }

    /** Such as "March 2027" in UTC. Many languages have another form of the name in a date, so they get "03/2027". */
    public static function month(int $time): string
    {
        return gmdate(self::$language === 'en' ? 'F Y' : 'm/Y', $time);
    }

    /** A number that somebody typed as their language writes it, such as "1.250,50", as PHP reads it. */
    public static function typed(string $number): string
    {
        [$point, $between] = self::NUMBERS[self::$language] ?? ['.', ','];
        $number = str_replace([' ', "\u{a0}", "\u{202f}"], '', $number);
        if ($point === '.') {
            // A comma before three digits stands between thousands. Any other is the point of somebody who writes numbers as in most of Europe.
            return str_replace(',', '.', (string) preg_replace('/,(?=\d{3}(?!\d))/', '', $number));
        }

        // A full stop before three digits stands between thousands. Any other is the point of somebody who writes numbers as in English.
        return str_replace(',', '.', $between === '.' ? (string) preg_replace('/\.(?=\d{3}(?!\d))/', '', $number) : $number);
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
    public static function languages(string $folder = ''): array
    {
        return array_map(fn (string $path): string => basename($path, '.txt'), array_values(array_filter(array_map(fn (string $name): string => __DIR__."/words{$folder}/{$name}", scandir(__DIR__."/words{$folder}") ?: []), is_file(...))));
    }

    /** @param  list<string>  $languages  Those that the page has. */
    private static function chosen(?string $locale, array $languages): string
    {
        return $locale === null || $locale === '' || $locale === 'auto' ? self::wanted($languages) : self::known($locale, $languages) ?? 'en';
    }

    /** @param  list<string>  $languages */
    private static function wanted(array $languages): string
    {
        $wanted = [];
        foreach (explode(',', self::$accepted) as $place => $one) {
            [$locale, $weight] = explode(';q=', str_replace(' ', '', $one)) + ['', '1'];
            $wanted[$locale] = (float) $weight - $place / 1000;
        }
        arsort($wanted);
        foreach (array_keys($wanted) as $locale) {
            $known = self::known((string) $locale, $languages);
            if ($known !== null) {
                return $known;
            }
        }

        return 'en';
    }

    /**
     * The language whose texts a locale has.
     *
     * @param  list<string>  $languages
     */
    private static function known(string $locale, array $languages): ?string
    {
        $locale = strtolower($locale);
        foreach ([$locale, explode('-', $locale)[0]] as $name) {
            $found = self::SHARED[$name] ?? $name;
            if (in_array($found, $languages, true)) {
                return $found;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    private static function all(string $language): array
    {
        return self::$read[$language] ??= array_combine(self::read('en'), self::read($language))
            + (in_array($language, self::languages('/sellers'), true) ? array_combine(self::read('sellers/en'), self::read("sellers/{$language}")) : []);
    }

    /** @return list<string> */
    private static function read(string $language): array
    {
        return array_merge(...array_map(fn (string $line): array => explode(' | ', $line), explode("\n", trim((string) file_get_contents(__DIR__."/words/{$language}.txt")))));
    }
}
