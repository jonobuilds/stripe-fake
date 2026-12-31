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
    [$english, $own] = [$read(str_contains($language, '/') ? 'sellers/en' : 'en'), $read($language)];

    expect(array_map(count(...), $own))->toBe(array_map(count(...), $english));
    foreach ($english as $line => $texts) {
        foreach ($texts as $place => $text) {
            expect(trim($own[$line][$place]))->not->toBe('')
                ->and($placeholders($own[$line][$place]))->toBe($placeholders($text), "{$language}: {$text}");
        }
    }
})->with(fn (): array => [...Words::languages(), ...array_map(fn (string $language): string => "sellers/{$language}", Words::languages('/sellers'))]);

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

/** @return list<string> What somebody can read on a page and still looks like an English sentence. */
function inEnglish(Answer $page): array
{
    $text = (string) preg_replace(['#<(style|script)\b.*?</\1>#s', '#<option value="[A-Z]{2}">[A-Z]{2}</option>#', '# (?:aria-label|placeholder)="([^"]*)"[^>]*>#', '#<[^>]+>#'], ['', '', ">$1\n", "\n"], $page->body);

    return array_values(array_unique(array_filter(array_map(trim(...), explode("\n", html_entity_decode($text, ENT_QUOTES))), fn (string $line): bool => preg_match('/[A-Za-z][a-z]+ [a-z]{2,}/', $line) === 1)));
}

it('leaves no English on the pages for customers', function () {
    $server = new Server;
    $open = fn (string $address, ?array $form = null): array => inEnglish(browseIn($server, 'ja', $address, $form));
    $tea = ['line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => 1200, 'product_data' => ['name' => 'Tea']]]]];
    $session = sessionPage($server, $tea + ['allowed_payment_method_types' => ['card', 'us_bank_account']]);
    $own = stripeApi($server, 'POST', '/v1/checkout/sessions', $tea + ['mode' => 'payment', 'ui_mode' => 'elements', 'return_url' => 'https://shop.example']);
    $waiting = stripeApi($server, 'POST', '/v1/payment_intents', [
        'amount' => 1200, 'currency' => 'usd', 'allowed_payment_method_types' => ['us_bank_account'], 'payment_method' => 'pm_usBankAccount_failMicrodeposits', 'confirm' => 'true',
        'mandate_data' => ['customer_acceptance' => ['type' => 'offline']],
    ]);
    $secured = stripeApi($server, 'POST', '/v1/payment_intents', ['amount' => 1200, 'currency' => 'gbp', 'payment_method' => 'pm_card_threeDSecure2Required', 'confirm' => 'true', 'return_url' => 'https://shop.example/back']);
    $draft = stripeApi($server, 'POST', '/v1/invoices', ['customer' => stripeApi($server, 'POST', '/v1/customers')->id]);

    expect($open($session->url))->toBe([])
        ->and($open($session->url, ['do' => 'pay'] + cardNumber('4000002500003155')))->toBe([])
        ->and($open('/c/pay/'.$own->id))->toBe([])
        ->and($open($waiting->next_action->verify_with_microdeposits->hosted_verification_url))->toBe([])
        ->and($open($secured->next_action->redirect_to_url->url))->toBe([])
        ->and($open(openInvoice($server)->hosted_invoice_url))->toBe([])
        ->and($open("/i/{$draft->id}"))->toBe([])
        ->and($open("/invoice/{$draft->id}/pdf"))->toBe([]);
});

it('leaves no English in the customer portal', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $price = $subscription->items->data[0]->price;
    $settings = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['login_page' => ['enabled' => 'true'], 'features' => [
        'subscription_cancel' => ['enabled' => 'true'], 'payment_method_update' => ['enabled' => 'true'], 'invoice_history' => ['enabled' => 'true'],
        'subscription_update' => ['enabled' => 'true', 'default_allowed_updates' => ['price'], 'products' => [['product' => $price->product, 'prices' => [$price->id]]]],
        'customer_update' => ['enabled' => 'true', 'allowed_updates' => ['email', 'address', 'tax_id']], 'subscription_pause' => ['enabled' => 'true', 'duration' => ['type' => 'interval_options', 'interval_options' => [['interval' => 'month']]]],
    ]]);
    $url = stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $subscription->customer, 'configuration' => $settings->id, 'locale' => 'ja'])->url;
    $open = fn (string $address, ?array $form = null): array => inEnglish(browseIn($server, 'ja', $address, $form));
    $own = ['subscription' => $subscription->id];

    foreach (['', '?view=card', '?view=details', "?view=cancel&subscription={$subscription->id}", "?view=pause&subscription={$subscription->id}"] as $view) {
        expect($open($url.$view))->toBe([], $view);
    }
    foreach (['use-default', 'keep', 'unpause', 'resume', 'default', 'pause', 'stay'] as $do) {
        expect($open($url, ['do' => $do] + $own))->toBe([], $do);
    }
    expect($open($settings->login_page->url))->toBe([])
        ->and($open($settings->login_page->url, ['email' => 'nobody@example.com']))->toBe([]);
});

it('leaves no English on the pages for sellers', function () {
    $server = new Server;
    $account = stripeApi($server, 'POST', '/v1/accounts', ['type' => 'express', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']]]);
    $address = stripeApi($server, 'POST', '/v1/account_links', ['account' => $account->id, 'type' => 'account_onboarding', 'return_url' => 'https://shop.test', 'refresh_url' => 'https://shop.test'])->url;
    $components = array_fill_keys(['balances', 'documents', 'payouts', 'payments'], ['enabled' => 'true']);
    $secret = stripeApi($server, 'POST', '/v1/account_sessions', ['account' => $account->id, 'components' => $components])->client_secret;

    expect(inEnglish(browseIn($server, 'ja', $address)))->toBe([]);
    foreach (array_keys($components) as $component) {
        expect(inEnglish(browseIn($server, 'ja', "/connect/{$secret}/{$component}")))->toBe([], $component);
    }
});

it('writes a quote and a credit note in the language of the customer', function () {
    $server = new Server;
    $subscription = subscriber($server);
    stripeApi($server, 'POST', "/v1/customers/{$subscription->customer}", ['preferred_locales' => ['de']]);
    $quote = stripeApi($server, 'POST', '/v1/quotes', ['customer' => $subscription->customer, 'line_items' => [['price' => $subscription->items->data[0]->price->id]]]);
    $note = stripeApi($server, 'POST', '/v1/credit_notes', ['invoice' => $subscription->latest_invoice, 'amount' => 500, 'credit_amount' => 500]);

    stripeApi($server, 'POST', "/v1/quotes/{$quote->id}/finalize");
    $file = $server->answer(new Request('GET', "/v1/quotes/{$quote->id}/pdf", ['authorization' => 'Bearer sk_test_pages']));

    expect($file?->body)->toContain('Angebot')->toContain('kein echtes Angebot')->toContain('Status: Offen')->not->toContain('no real')
        ->and(browse($server, $note->pdf)->body)->toContain('keine echte Gutschrift')->toContain('Status: Ausgestellt')->not->toContain('no real');
});

it('gives the script for card forms its texts in every language', function () {
    preg_match('/const WORDS = (\{.*\});/', StripeJs::script('endive', 'http://127.0.0.1:12111'), $found);
    $words = json_decode($found[1], true, flags: JSON_THROW_ON_ERROR);

    expect($words)->toHaveCount(count(Words::languages()) - 1)
        ->and($words['de'])->toHaveKeys(['Card number', 'Expiration date', 'Your card number is incomplete.', 'Your card was declined.', 'Pay {amount}'])
        ->and($words['de']['Card number'])->toBe('Kartennummer');
});

it('speaks to a seller in the language that the page of the platform names, or in that of the browser', function () {
    $server = new Server;
    $account = stripeApi($server, 'POST', '/v1/accounts', ['type' => 'express', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']]]);
    $components = array_fill_keys(['account_onboarding', 'notification_banner', 'payouts', 'tax_registrations'], ['enabled' => 'true']);
    $secret = stripeApi($server, 'POST', '/v1/account_sessions', ['account' => $account->id, 'components' => $components])->client_secret;
    $open = fn (string $component, string $query, string $browser = 'nl'): string => browseIn($server, $browser, "/connect/{$secret}/{$component}{$query}")->body;

    expect($open('payouts', '?locale=de'))->toContain('<html lang="de">')->toContain('Es gibt noch keine Auszahlungen.')
        ->and($open('payouts', '?locale=fr-BE'))->toContain('<html lang="fr">')
        ->and($open('payouts', '?locale=zh-Hant-HK'))->toContain('<html lang="zh-TW">')
        ->and($open('payouts', ''))->toContain('<html lang="nl">')
        ->and($open('payouts', '', 'ar,fr;q=0.5'))->toContain('<html lang="fr">')
        ->and($open('payouts', '?locale=he'))->toContain('<html lang="en">')->toContain('There are no payouts yet.')
        ->and($open('tax-registrations', '?locale=ja'))->not->toContain('Add a registration')->not->toContain('One Stop Shop');

    $form = browseIn($server, 'nl', "/connect/{$secret}/account-onboarding?locale=de")->headers['Location'];
    $page = browseIn($server, 'nl', $form)->body;
    preg_match('/name="visit" value="(\w+)"/', $page, $visit);

    expect($page)->toContain('<html lang="de">')->toContain('Richten Sie Ihr Konto ein')->not->toContain('First name')
        ->and(browseIn($server, 'nl', $form, ['do' => 'submit', 'visit' => $visit[1]])->body)->toContain('Vorname')->not->toContain('Fill in this field')
        ->and(browseIn($server, 'nl', $form, ['do' => 'leave', 'visit' => $visit[1]])->headers['Location'])->toEndWith('/account-onboarding?locale=de&left=1');
});

it('speaks to the owner of an account behind a login link and an account link', function () {
    $server = new Server;
    $account = stripeApi($server, 'POST', '/v1/accounts', ['type' => 'express', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']]]);
    $link = stripeApi($server, 'POST', '/v1/account_links', ['account' => $account->id, 'type' => 'account_onboarding', 'return_url' => 'https://shop.test', 'refresh_url' => 'https://shop.test']);

    expect(browseIn($server, 'sv', $link->url)->body)->toContain('<html lang="sv">')->toContain('Konfigurera ditt konto');
});

it('says in the language of the browser where a bank transfer goes', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers', []);
    $payment = stripeApi($server, 'POST', '/v1/payment_intents', [
        'amount' => 2550, 'currency' => 'eur', 'customer' => $customer->id, 'allowed_payment_method_types' => ['customer_balance'], 'payment_method_data' => ['type' => 'customer_balance'], 'confirm' => 'true',
        'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'eu_bank_transfer', 'eu_bank_transfer' => ['country' => 'DE']]]],
    ]);

    expect(browseIn($server, 'es', $payment->next_action->display_bank_transfer_instructions->hosted_instructions_url)->body)->toContain("Envía 25,50\u{a0}€ por transferencia bancaria")->not->toContain('Account holder name');
});

it('reads numbers as the language of the page writes them', function (string $language, string $typed, string $number) {
    Words::speak($language);

    expect(Words::typed($typed))->toBe($number);
})->with([
    ['en', '25,50', '25.50'],
    ['en', '1,250', '1250'],
    ['en', '1,250,000.5', '1250000.5'],
    ['en', '1,250.50', '1250.50'], ['de', '25,50', '25.50'], ['de', '1.250,50', '1250.50'], ['de', '1.250', '1250'], ['de', '25.50', '25.50'], ['fr', "1\u{a0}250,50", '1250.50'], ['fr', '25.50', '25.50'], ['ja', '1,250', '1250'],
]);
