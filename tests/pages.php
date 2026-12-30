<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;

// What the tests of the pages share: a server that is asked without a network, and what its pages are about.

function stripeApi(Server $server, string $method, string $path, array $params = []): stdClass
{
    $answer = $server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_pages', 'content-type' => 'application/x-www-form-urlencoded'], http_build_query($params)));
    $body = json_decode((string) $answer?->body);
    expect($answer?->status)->toBe(200, (string) $answer?->body);

    return $body;
}

/** Opens a page as a browser does, without a key. A form is sent with POST. */
function browse(Server $server, string $address, ?array $form = null): Answer
{
    $target = str_replace('http://127.0.0.1:12111', '', $address);

    return $server->answer(new Request($form === null ? 'GET' : 'POST', $target, $form === null ? [] : ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($form ?? [])));
}

function cardNumber(string $number): array
{
    return ['way' => 'card', 'number' => $number, 'expiry' => '12/34', 'cvc' => '123', 'name' => 'Ada'];
}

function sessionPage(Server $server, array $params = [], int $amount = 1200): stdClass
{
    return stripeApi($server, 'POST', '/v1/checkout/sessions', $params + [
        'mode' => 'payment',
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => $amount, 'product_data' => ['name' => 'Tea <script>alert(1)</script>']]]],
        'success_url' => 'https://shop.example/thanks?session={CHECKOUT_SESSION_ID}',
        'customer_email' => 'ada@example.com',
    ]);
}

function subscriber(Server $server): stdClass
{
    $customer = stripeApi($server, 'POST', '/v1/customers', ['email' => 'grace@example.com', 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $price = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'usd', 'unit_amount' => 2000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']]);

    return stripeApi($server, 'POST', '/v1/subscriptions', ['customer' => $customer->id, 'items' => [['price' => $price->id]]]);
}

function openInvoice(Server $server): stdClass
{
    $customer = stripeApi($server, 'POST', '/v1/customers', ['email' => 'zoe@example.com', 'name' => 'Zoë (Ltd)']);
    $invoice = stripeApi($server, 'POST', '/v1/invoices', ['customer' => $customer->id, 'collection_method' => 'send_invoice', 'days_until_due' => 30, 'currency' => 'eur']);
    stripeApi($server, 'POST', '/v1/invoiceitems', ['customer' => $customer->id, 'invoice' => $invoice->id, 'amount' => 123456, 'currency' => 'eur', 'description' => 'Work']);

    return stripeApi($server, 'POST', "/v1/invoices/{$invoice->id}/finalize");
}
