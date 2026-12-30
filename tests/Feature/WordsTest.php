<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Pages\StripeJs;
use JonoBuilds\StripeFake\Pages\Words;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;

afterEach(fn () => Words::hear(''));

/** Opens a page with a browser that is set to a language. */
function browseIn(Server $server, string $language, string $address, ?array $form = null): Answer
{
    return $server->answer(new Request($form === null ? 'GET' : 'POST', str_replace('http://127.0.0.1:12111', '', $address), ['accept-language' => $language, 'content-type' => 'application/x-www-form-urlencoded'], http_build_query($form ?? [])));
}

it('has every text in every language', function (string $language) {
    $read = fn (string $name): array => array_map(fn (string $line): array => explode(' | ', $line), explode("\n", trim((string) file_get_contents(dirname(__DIR__, 2)."/src/Pages/words/{$name}.txt"))));
    $placeholders = function (string $text): array {
        preg_match_all('/{\w+}/', $text, $found);
        sort($found[0]);

        return $found[0];
    };
    [$english, $own] = [$read('en'), $read($language)];

    expect(array_map(count(...), $own))->toBe(array_map(count(...), $english));
    foreach ($english as $line => $texts) {
        foreach ($texts as $place => $text) {
            expect(trim($own[$line][$place]))->not->toBe('')
                ->and($placeholders($own[$line][$place]))->toBe($placeholders($text), "{$language}: {$text}");
        }
    }
})->with(fn (): array => Words::languages());

it('speaks the language of the Checkout session', function () {
    $server = new Server;
    $german = browse($server, sessionPage($server, ['locale' => 'de'], 123456)->url)->body;
    $arabic = browse($server, sessionPage($server, ['locale' => 'ar'])->url)->body;
    $brazilian = browse($server, sessionPage($server, ['locale' => 'pt'])->url)->body;

    expect($german)->toContain('<html lang="de">')->toContain('Kartennummer')->toContain("1.234,56\u{a0}£")->toContain('Tea &lt;script&gt;')->not->toContain('Card number')
        ->and($arabic)->toContain('<html lang="ar" dir="rtl">')
        ->and($brazilian)->toContain('<html lang="pt-BR">');
});

it('follows the browser when the session names no language', function () {
    $server = new Server;
    $address = sessionPage($server)->url;

    expect(browseIn($server, 'xx, fr-CA;q=0.9, en;q=0.8', $address)->body)->toContain('<html lang="fr">')
        ->and(browseIn($server, 'en-GB,de;q=0.5', $address)->body)->toContain('<html lang="en">')
        ->and(browseIn($server, 'de;q=0.5,it', $address)->body)->toContain('<html lang="it">')
        ->and(browse($server, $address)->body)->toContain('<html lang="en">')
        ->and(browseIn($server, 'de', sessionPage($server, ['locale' => 'es'])->url)->body)->toContain('<html lang="es">');
});

it('says what is wrong in the language of the page, and leaves the names of the application alone', function () {
    $server = new Server;
    $session = sessionPage($server, ['locale' => 'nl', 'custom_fields' => [['key' => 'who', 'label' => ['type' => 'custom', 'custom' => 'Name'], 'type' => 'text', 'optional' => 'true']]]);
    $declined = browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4000000000000002'))->body;

    expect($declined)->toContain('Je kaart is geweigerd.')->toContain('>Name <span');
});

it('writes to a customer in their own language', function () {
    $server = new Server;
    $invoice = openInvoice($server);
    stripeApi($server, 'POST', "/v1/customers/{$invoice->customer}", ['preferred_locales' => ['fr']]);
    $page = browse($server, $invoice->hosted_invoice_url)->body;
    $file = browse($server, $invoice->invoice_pdf)->body;

    expect($page)->toContain('<html lang="fr">')->toContain('Facture')->toContain("1\u{a0}234,56\u{a0}€")
        ->and($file)->toStartWith('%PDF-')->toContain('Facture');
});

it('shows the customer portal in the language of its session', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $settings = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => ['subscription_cancel' => ['enabled' => 'true'], 'payment_method_update' => ['enabled' => 'true'], 'invoice_history' => ['enabled' => 'true']]]);
    $portal = stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $subscription->customer, 'configuration' => $settings->id, 'locale' => 'ja']);
    $home = browse($server, $portal->url)->body;

    expect($home)->toContain('<html lang="ja">')->not->toContain('Subscriptions')->not->toContain('Cancel subscription')->not->toContain('Renews on')->not->toContain('per month')
        ->and(browseIn($server, 'he', stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $subscription->customer, 'configuration' => $settings->id])->url)->body)->toContain('<html lang="en">');
});

it('gives the script for card forms its texts in every language', function () {
    preg_match('/const WORDS = (\{.*\});/', StripeJs::script('endive', 'http://127.0.0.1:12111'), $found);
    $words = json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);

    expect($words)->toHaveCount(count(Words::languages()) - 1)
        ->and($words['de'])->toHaveKeys(['Card number', 'Expiration date', 'Your card number is incomplete.', 'Your card was declined.', 'Pay {amount}'])
        ->and($words['de']['Card number'])->toBe('Kartennummer');
});
