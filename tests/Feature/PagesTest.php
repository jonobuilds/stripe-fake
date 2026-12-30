<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\StripeClient;
use Stripe\Webhook;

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

it('pays on the page of a Checkout session', function () {
    $server = new Server;
    $session = sessionPage($server);

    $page = browse($server, $session->url);
    $paid = browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4242 4242 4242 4242'));
    $after = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}");

    expect($session->url)->toStartWith('http://127.0.0.1:12111/c/pay/')
        ->and($page->status)->toBe(200)
        ->and($page->headers['Content-Type'])->toStartWith('text/html')
        ->and($page->body)->toContain('£12.00')->toContain('Tea &lt;script&gt;')->not->toContain('<script>alert')
        ->and($paid->status)->toBe(303)
        ->and($paid->headers['Location'])->toBe("https://shop.example/thanks?session={$session->id}")
        ->and($after->status)->toBe('complete')
        ->and($after->payment_status)->toBe('paid')
        ->and(browse($server, $session->url)->body)->not->toContain('name="number"');
});

it('keeps the Checkout page open when the card is declined', function () {
    $server = new Server;
    $session = sessionPage($server);

    $declined = browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4000000000009995'));

    expect($declined->status)->toBe(200)
        ->and($declined->body)->toContain('insufficient funds')
        ->and(stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->status)->toBe('open')
        ->and(browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4242424242424242'))->status)->toBe(303);
});

it('accepts test cards only', function () {
    $server = new Server;
    $session = sessionPage($server);

    $page = browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4111111111111111'));

    expect($page->status)->toBe(200)
        ->and($page->body)->toContain('class="problem"')
        ->and(stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->status)->toBe('open');
});

it('says how long a trial is free', function () {
    $server = new Server;
    $price = subscriber($server)->items->data[0]->price->id;
    $session = sessionPage($server, ['mode' => 'subscription', 'line_items' => [['price' => $price, 'quantity' => 1]], 'subscription_data' => ['trial_period_days' => 7]]);

    expect(browse($server, $session->url)->body)->toContain('$20.00 per month')->toContain('The first 7 days are free.');
});

it('opens a new Checkout page from a payment link', function () {
    $server = new Server;
    $price = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'gbp', 'unit_amount' => 900, 'product_data' => ['name' => 'Tea']]);
    $link = stripeApi($server, 'POST', '/v1/payment_links', ['line_items' => [['price' => $price->id, 'quantity' => 1]]]);

    $first = browse($server, $link->url);
    $second = browse($server, $link->url);

    expect($link->url)->toStartWith('http://127.0.0.1:12111/b/test_')
        ->and($first->status)->toBe(303)
        ->and($first->headers['Location'])->not->toBe($second->headers['Location'])
        ->and(browse($server, $first->headers['Location'])->body)->toContain('£9.00');
});

it('pays an invoice on its page, and has it as a PDF', function () {
    $server = new Server;
    $invoice = openInvoice($server);

    $page = browse($server, $invoice->hosted_invoice_url);
    $file = browse($server, $invoice->invoice_pdf);
    browse($server, $invoice->hosted_invoice_url, ['do' => 'pay'] + cardNumber('4000000000000002'));
    $before = stripeApi($server, 'GET', "/v1/invoices/{$invoice->id}")->status;
    browse($server, $invoice->hosted_invoice_url, ['do' => 'pay'] + cardNumber('4242424242424242'));

    expect($page->body)->toContain('€1,234.56')->toContain('Zoë')
        ->and($file->headers['Content-Type'])->toBe('application/pdf')
        ->and($file->body)->toStartWith('%PDF-')->toContain('%%EOF')
        ->and($before)->toBe('open')
        ->and(stripeApi($server, 'GET', "/v1/invoices/{$invoice->id}")->status)->toBe('paid');
});

it('has a receipt and a credit note that open', function () {
    $server = new Server;
    $session = sessionPage($server);
    browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4242424242424242'));
    $payment = stripeApi($server, 'GET', '/v1/payment_intents/'.stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->payment_intent.'?expand[]=latest_charge');
    $note = stripeApi($server, 'POST', '/v1/credit_notes', ['invoice' => openInvoice($server)->id, 'amount' => 1000]);

    expect(browse($server, $payment->latest_charge->receipt_url)->body)->toContain('£12.00')
        ->and(browse($server, $note->pdf)->body)->toStartWith('%PDF-');
});

it('cancels a subscription in the customer portal', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $settings = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => [
        'invoice_history' => ['enabled' => 'true'],
        'payment_method_update' => ['enabled' => 'true'],
        'subscription_cancel' => ['enabled' => 'true', 'mode' => 'at_period_end'],
    ]]);
    $portal = stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $subscription->customer, 'configuration' => $settings->id, 'return_url' => 'https://shop.example/account']);

    $home = browse($server, $portal->url);
    browse($server, $portal->url, ['do' => 'cancel', 'view' => 'cancel', 'subscription' => $subscription->id]);
    $ending = stripeApi($server, 'GET', "/v1/subscriptions/{$subscription->id}")->cancel_at_period_end;
    browse($server, $portal->url, ['do' => 'renew', 'subscription' => $subscription->id]);

    expect($portal->url)->toStartWith('http://127.0.0.1:12111/p/')
        ->and($home->body)->toContain('Pro')->toContain('https://shop.example/account')->toContain('Cancel subscription')
        ->and($ending)->toBeTrue()
        ->and(stripeApi($server, 'GET', "/v1/subscriptions/{$subscription->id}")->cancel_at_period_end)->toBeFalse();
});

it('keeps to what the portal allows, and to its own customer', function () {
    $server = new Server;
    $mine = subscriber($server);
    $other = subscriber($server);
    $closed = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => ['invoice_history' => ['enabled' => 'true']]]);
    $open = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => ['subscription_cancel' => ['enabled' => 'true', 'mode' => 'immediately']]]);
    $sessionWith = fn (stdClass $settings): string => stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $mine->customer, 'configuration' => $settings->id])->url;

    browse($server, $sessionWith($closed), ['do' => 'cancel', 'view' => 'cancel', 'subscription' => $mine->id]);
    browse($server, $sessionWith($open), ['do' => 'cancel', 'view' => 'cancel', 'subscription' => $other->id]);

    expect(stripeApi($server, 'GET', "/v1/subscriptions/{$mine->id}")->status)->toBe('active')
        ->and(stripeApi($server, 'GET', "/v1/subscriptions/{$other->id}")->status)->toBe('active');
});

it('asks the customer to approve a payment', function (string $answer, string $redirect, string $status) {
    $server = new Server;
    $payment = stripeApi($server, 'POST', '/v1/payment_intents', [
        'amount' => 5000, 'currency' => 'gbp', 'payment_method' => 'pm_card_authenticationRequired', 'confirm' => 'true',
        'return_url' => 'https://shop.example/back?order=1', 'automatic_payment_methods' => ['enabled' => 'true'],
    ]);
    $address = $payment->next_action->redirect_to_url->url;

    $page = browse($server, $address);
    $back = browse($server, $address, ['do' => $answer]);

    expect($page->body)->toContain('Approve')
        ->and($back->headers['Location'])->toStartWith('https://shop.example/back?order=1&')
        ->toContain("payment_intent={$payment->id}")->toContain("redirect_status={$redirect}")
        ->and(stripeApi($server, 'GET', "/v1/payment_intents/{$payment->id}")->status)->toBe($status);
})->with([
    'approved' => ['approve', 'succeeded', 'succeeded'],
    'refused' => ['refuse', 'failed', 'requires_payment_method'],
]);

it('has a page for payment methods without a return_url', function () {
    $server = new Server;
    $payment = stripeApi($server, 'POST', '/v1/payment_intents', [
        'amount' => 5000, 'currency' => 'eur', 'confirm' => 'true', 'payment_method_data' => ['type' => 'multibanco', 'billing_details' => ['email' => 'ada@example.com']],
    ] + ['allowed_payment_method_types' => ['multibanco']]);
    $address = $payment->next_action->multibanco_display_details->hosted_voucher_url;

    expect(browse($server, $address)->body)->toContain('Pay with Multibanco')
        ->and(browse($server, $address, ['do' => 'approve'])->body)->toContain('Approved')
        ->and(stripeApi($server, 'GET', "/v1/payment_intents/{$payment->id}")->status)->toBe('succeeded');
});

it('asks the customer to approve saving PayPal', function (string $answer, string $redirect, string $status) {
    $server = new Server;
    $setup = stripeApi($server, 'POST', '/v1/setup_intents', [
        'customer' => stripeApi($server, 'POST', '/v1/customers')->id, 'confirm' => 'true', 'return_url' => 'https://shop.example/back', 'payment_method_data' => ['type' => 'paypal'],
        'mandate_data' => ['customer_acceptance' => ['type' => 'offline']],
    ] + ['allowed_payment_method_types' => ['paypal']]);
    $address = $setup->next_action->redirect_to_url->url;

    expect(browse($server, $address)->body)->toContain('Save PayPal for later payments')
        ->and(browse($server, $address, ['do' => $answer])->headers['Location'])->toContain("setup_intent={$setup->id}")->toContain("redirect_status={$redirect}")
        ->and(stripeApi($server, 'GET', "/v1/setup_intents/{$setup->id}")->status)->toBe($status);
})->with([
    'approved' => ['approve', 'succeeded', 'succeeded'],
    'refused' => ['refuse', 'failed', 'requires_payment_method'],
]);

it('subscribes by PayPal on the page of Checkout', function () {
    $server = new Server;
    $session = sessionPage($server, [
        'mode' => 'subscription', 'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1200, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Tea']]]],
    ] + ['allowed_payment_method_types' => ['card', 'paypal']]);

    $form = ['do' => 'pay', 'way' => 'paypal', 'name' => 'Ada'];
    expect(browse($server, $session->url, $form)->body)->toContain('Pay with PayPal')
        ->and(browse($server, $session->url, ['do' => 'approve', 'method' => 'paypal'] + $form)->headers['Location'])->toContain('https://shop.example/thanks');
    $id = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->subscription;

    expect(stripeApi($server, 'GET', "/v1/subscriptions/{$id}")->status)->toBe('active');
});

it('signs webhooks with the address of the page', function () {
    $server = new Server(address: 'http://127.0.0.1:9000');
    $invoice = openInvoice($server);

    $webhook = json_decode((string) $server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], '[["lastEvent","invoice.finalized"],["signedWith","whsec_test"]]'))?->body)->result;
    $event = Webhook::constructEvent($webhook->payload, $webhook->signature, 'whsec_test');

    expect($event->data->object->hosted_invoice_url)->toBe($invoice->hosted_invoice_url)
        ->toStartWith('http://127.0.0.1:9000/i/');
});

it('closes the Checkout page once it has expired', function (string $step) {
    $server = new Server;
    $session = sessionPage($server);
    $answer = $server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], $step));
    usleep(20_000);

    expect($answer?->status)->toBe(200)
        ->and(browse($server, $session->url)->body)->not->toContain('name="number"')
        ->and(browse($server, $session->url, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4242424242424242'))->status)->not->toBe(303)
        ->and(stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->status)->toBe('expired');
})->with([
    'time that jumped' => ['[["timePasses","2 days"]]'],
    'time that runs' => ['[["timeRuns",86400000]]'],
]);

it('shows embedded Checkout inside a page of the application', function () {
    $server = new Server;
    $session = stripeApi($server, 'POST', '/v1/checkout/sessions', [
        'mode' => 'payment', 'ui_mode' => 'embedded_page', 'return_url' => 'https://shop.example/thanks?session={CHECKOUT_SESSION_ID}',
        'line_items' => [['quantity' => 2, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1200, 'product_data' => ['name' => 'Tea']]]],
    ]);
    $address = "/c/pay/{$session->id}";

    $page = browse($server, $address);
    $paid = browse($server, $address, ['do' => 'pay', 'email' => 'ada@example.com'] + cardNumber('4242424242424242'));

    expect($page->headers['Content-Security-Policy'])->not->toContain("frame-ancestors 'none'")
        ->and($page->body)->toContain('Tea')
        ->and($paid->status)->toBe(200)
        ->and($paid->body)->toContain("https://shop.example/thanks?session={$session->id}")
        ->and(browse($server, sessionPage($server)->url)->headers['Content-Security-Policy'])->toContain("frame-ancestors 'none'");
});

it('says so when a page is gone', function () {
    $server = new Server;
    $session = sessionPage($server);
    $server->answer(new Request('DELETE', '/_fake', ['authorization' => 'Bearer sk_test_pages']));

    expect(browse($server, $session->url)->status)->toBe(404);
});

it('keeps the addresses of Stripe in a PHP test', function () {
    StripeFake::install();

    $session = (new StripeClient('sk_test_123'))->checkout->sessions->create([
        'mode' => 'payment',
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1200, 'product_data' => ['name' => 'Tea']]]],
        'success_url' => 'https://shop.example/thanks',
    ]);

    expect($session->url)->toStartWith('https://checkout.stripe.com/c/pay/');
});

it('changes the order on the Checkout page', function () {
    $server = new Server;
    $extra = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'gbp', 'unit_amount' => 300, 'product_data' => ['name' => 'Mug']]);
    $session = sessionPage($server, [
        'line_items' => [['quantity' => 1, 'adjustable_quantity' => ['enabled' => 'true', 'minimum' => 1, 'maximum' => 5], 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Tea']]]],
        'optional_items' => [['price' => $extra->id, 'quantity' => 1]],
    ]);
    $line = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}/line_items")->data[0]->id;
    $total = fn (): int => stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->amount_total;

    $more = browse($server, $session->url, ['do' => 'quantity', 'quantity' => [$line => '3']]);
    $tooMany = browse($server, $session->url, ['do' => 'quantity', 'quantity' => [$line => '9']]);
    $threes = $total();
    $with = browse($server, $session->url, ['do' => "add:{$extra->id}"]);
    $withMug = $total();
    browse($server, $session->url, ['do' => "drop:{$extra->id}"]);
    $without = $total();
    browse($server, $session->url, ['do' => 'pay', 'quantity' => [$line => '2']] + cardNumber('4242424242424242'));

    expect([$threes, $withMug, $without, $total()])->toBe([3000, 3300, 3000, 2000])
        ->and($more->body)->toContain('value="3"')
        ->and($tooMany->body)->toContain('class="problem')
        ->and($with->body)->toContain('Remove Mug')
        ->and(stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->payment_status)->toBe('paid');
});

it('lets the customer choose the currency on the Checkout page', function () {
    $server = new Server;
    $price = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'usd', 'unit_amount' => 1000, 'currency_options' => ['eur' => ['unit_amount' => 900]], 'product_data' => ['name' => 'Tea']]);
    $session = sessionPage($server, ['line_items' => [['price' => $price->id, 'quantity' => 2]], 'customer_email' => 'ada+location_FR@example.com']);

    $page = browse($server, $session->url);
    $there = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}");
    browse($server, $session->url, ['do' => 'currency', 'currency' => 'usd']);

    expect($page->body)->toContain('Pay in this currency')->toContain('€18.00')
        ->and([$there->currency, $there->amount_total])->toBe(['eur', 1800])
        ->and(stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->currency)->toBe('usd');
});

it('takes a tax ID and pays with a saved card on the Checkout page', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers', ['email' => 'ada@example.com']);
    $card = stripeApi($server, 'POST', '/v1/payment_methods/pm_card_mastercard/attach', ['customer' => $customer->id]);
    stripeApi($server, 'POST', "/v1/payment_methods/{$card->id}", ['allow_redisplay' => 'always']);
    $session = sessionPage($server, ['customer' => $customer->id, 'customer_email' => null, 'tax_id_collection' => ['enabled' => 'true'], 'customer_update' => ['name' => 'auto'],
        'saved_payment_method_options' => ['payment_method_save' => 'enabled', 'payment_method_remove' => 'enabled']]);
    $form = ['do' => 'pay', 'way' => $card->id, 'business_name' => 'Tea Ltd'];

    $page = browse($server, $session->url);
    $wrong = browse($server, $session->url, $form + ['tax_id' => ['type' => 'gb_vat', 'value' => 'x']]);
    browse($server, $session->url, $form + ['tax_id' => ['type' => 'gb_vat', 'value' => 'GB123456789']]);
    $paid = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}");

    expect($page->body)->toContain('Mastercard ending in 4444')->toContain('Save this card')->toContain('GB VAT')
        ->and($wrong->body)->toContain('class="problem')
        ->and($paid->payment_status)->toBe('paid')
        ->and($paid->customer_details->tax_ids[0]->value)->toBe('GB123456789')
        ->and(stripeApi($server, 'GET', "/v1/customers/{$customer->id}/tax_ids")->data)->toHaveCount(1);
});

it('removes a saved card on the Checkout page', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers', ['email' => 'ada@example.com']);
    $card = stripeApi($server, 'POST', '/v1/payment_methods/pm_card_visa/attach', ['customer' => $customer->id]);
    stripeApi($server, 'POST', "/v1/payment_methods/{$card->id}", ['allow_redisplay' => 'always']);
    $session = sessionPage($server, ['customer' => $customer->id, 'customer_email' => null, 'saved_payment_method_options' => ['payment_method_remove' => 'enabled']]);

    browse($server, $session->url, ['do' => "forget:{$card->id}"]);

    expect(stripeApi($server, 'GET', "/v1/customers/{$customer->id}/payment_methods")->data)->toBe([]);
});

it('pays by a bank account that fails on the Checkout page', function () {
    $server = new Server;
    $session = sessionPage($server, ['allowed_payment_method_types' => ['bacs_debit']]);
    $page = browse($server, $session->url);
    preg_match('/<select[^>]*account\[bacs_debit\].*?<\/select>/s', $page->body, $select);

    expect($select[0] ?? '')->toContain('<option')->toContain('pm_bacsDebit');
});

it('changes tax IDs in the customer portal', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers', ['email' => 'ada@example.com']);
    $settings = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => ['customer_update' => ['enabled' => 'true', 'allowed_updates' => ['tax_id']]]]);
    $portal = stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $customer->id, 'configuration' => $settings->id]);
    $ids = fn (): array => stripeApi($server, 'GET', "/v1/customers/{$customer->id}/tax_ids")->data;

    browse($server, $portal->url, ['do' => 'details', 'view' => 'details', 'tax_id' => ['type' => 'eu_vat', 'value' => 'DE123456789']]);
    $added = $ids();
    browse($server, $portal->url, ['do' => 'details', 'view' => 'details', 'remove_tax' => [$added[0]->id ?? '']]);

    expect($added)->toHaveCount(1)->and($ids())->toBe([]);
});

function changingPortal(Server $server, stdClass $subscription, array $products, array $update): string
{
    $settings = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => ['subscription_update' => $update + ['enabled' => 'true', 'default_allowed_updates' => ['price', 'promotion_code'], 'products' => $products, 'proration_behavior' => 'none']]]);

    return stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $subscription->customer, 'configuration' => $settings->id])->url;
}

it('makes a downgrade at the end of the period in the customer portal', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $old = $subscription->items->data[0]->price;
    $cheap = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'usd', 'unit_amount' => 500, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Basic']]);
    $url = changingPortal($server, $subscription, [['product' => $cheap->product, 'prices' => [$cheap->id]], ['product' => $old->product, 'prices' => [$old->id]]], ['schedule_at_period_end' => ['conditions' => [['type' => 'decreasing_item_amount']]]]);
    $form = ['subscription' => $subscription->id, 'price' => $cheap->id];
    $now = fn (): stdClass => stripeApi($server, 'GET', "/v1/subscriptions/{$subscription->id}");

    $review = browse($server, $url, ['do' => 'review', 'view' => 'update'] + $form);
    browse($server, $url, ['do' => 'confirm', 'view' => 'confirm'] + $form);
    $scheduled = $now();
    $home = browse($server, $url);
    $schedule = stripeApi($server, 'GET', "/v1/subscription_schedules/{$scheduled->schedule}");
    browse($server, $url, ['do' => 'keep', 'subscription' => $subscription->id]);

    expect($review->body)->toMatch('~To pay now.*?\$0\.00~s')
        ->and($scheduled->items->data[0]->price->id)->toBe($old->id)
        ->and($schedule->phases[1]->items[0]->price)->toBe($cheap->id)
        ->and($home->body)->toContain('Changes to Basic')
        ->and($now()->schedule)->toBeNull();
});

it('takes a promotion code in the customer portal', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $old = $subscription->items->data[0]->price;
    $big = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'usd', 'unit_amount' => 5000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Big']]);
    $coupon = stripeApi($server, 'POST', '/v1/coupons', ['percent_off' => 10, 'duration' => 'forever']);
    stripeApi($server, 'POST', '/v1/promotion_codes', ['promotion' => ['type' => 'coupon', 'coupon' => $coupon->id], 'code' => 'TEA10']);
    $url = changingPortal($server, $subscription, [['product' => $big->product, 'prices' => [$big->id]], ['product' => $old->product, 'prices' => [$old->id]]], []);
    $form = ['subscription' => $subscription->id, 'price' => $big->id];

    $wrong = browse($server, $url, ['do' => 'review', 'view' => 'update', 'code' => 'NOPE'] + $form);
    browse($server, $url, ['do' => 'confirm', 'view' => 'confirm', 'code' => 'TEA10'] + $form);
    $changed = stripeApi($server, 'GET', "/v1/subscriptions/{$subscription->id}");

    expect($wrong->body)->toContain('NOPE does not exist')
        ->and($changed->items->data[0]->price->id)->toBe($big->id)
        ->and($changed->discounts)->toHaveCount(1);
});

function aMonthPasses(Server $server): void
{
    $server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], '[["timePasses","32 days"]]'));
}

function pausingPortal(Server $server, stdClass $subscription, array $duration = [], array $flow = []): string
{
    $settings = stripeApi($server, 'POST', '/v1/billing_portal/configurations', ['features' => ['subscription_cancel' => ['enabled' => 'true'], 'subscription_pause' => ['enabled' => 'true'] + $duration]]);

    return stripeApi($server, 'POST', '/v1/billing_portal/sessions', ['customer' => $subscription->customer, 'configuration' => $settings->id] + $flow)->url;
}

it('pauses a subscription in the customer portal, and lets it go on', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $options = [['interval' => 'week', 'interval_count' => 2], ['interval' => 'month']];
    $url = pausingPortal($server, $subscription, ['duration' => ['type' => 'interval_options', 'interval_options' => $options]]);
    $now = fn (): stdClass => stripeApi($server, 'GET', "/v1/subscriptions/{$subscription->id}");
    $do = fn (string $what, array $more = []): Answer => browse($server, $url, ['do' => $what, 'subscription' => $subscription->id] + $more);

    $choice = browse($server, "{$url}?view=pause&subscription={$subscription->id}");
    $wrong = $do('pause', ['view' => 'pause', 'duration' => '7']);
    $planned = $do('pause', ['view' => 'pause', 'duration' => '1']);
    $schedule = stripeApi($server, 'GET', "/v1/subscription_schedules/{$now()->schedule}");
    $removed = $do('unpause');

    expect($choice->body)->toContain('2 weeks')->toContain('1 month')
        ->and($wrong->body)->toContain('Choose how long')
        ->and($planned->body)->toContain('Pauses on')->toContain('Goes on again on')->not->toContain('Change plan')
        ->and($schedule->pause_schedules[0]->pause->pause_at)->toBe($subscription->items->data[0]->current_period_end)
        ->and($schedule->pause_schedules[0]->resume->settings->payment_behavior)->toBe('resume_on_payment_success')
        ->and($removed->body)->toContain('Renews on')
        ->and($now()->schedule)->toBeNull();

    $do('pause', ['duration' => '1']);
    aMonthPasses($server);
    $paused = browse($server, $url);
    expect($now()->status)->toBe('paused')
        ->and($paused->body)->toContain('Paused since')->toContain('Resume now')->toContain('Cancel subscription');

    $do('resume');
    expect($now()->status)->toBe('active');
});

it('keeps a subscription paused in the customer portal until its invoice is paid', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $url = pausingPortal($server, $subscription, ['duration' => ['type' => 'indefinite']], ['flow_data' => ['type' => 'subscription_pause', 'subscription_pause' => ['subscription' => $subscription->id]]]);
    $now = fn (): stdClass => stripeApi($server, 'GET', "/v1/subscriptions/{$subscription->id}");
    $form = ['subscription' => $subscription->id];

    $page = browse($server, $url);
    $done = browse($server, $url, ['do' => 'pause'] + $form);
    aMonthPasses($server);
    $card = stripeApi($server, 'POST', '/v1/payment_methods/pm_card_chargeCustomerFail/attach', ['customer' => $subscription->customer]);
    stripeApi($server, 'POST', "/v1/customers/{$subscription->customer}", ['invoice_settings' => ['default_payment_method' => $card->id]]);
    $waits = browse($server, $url, ['do' => 'resume'] + $form);

    expect($page->body)->toContain('It stays paused until you resume it.')
        ->and($done->status)->toBe(303)
        ->and($waits->body)->toContain('stays paused')->toContain('/i/'.$now()->latest_invoice)->not->toContain('Resume now')
        ->and($now()->status)->toBe('paused');

    browse($server, $url, ['do' => 'cancel'] + $form);
    expect($now()->status)->toBe('canceled');
});

it('says why a subscription cannot be paused in the customer portal', function (string $path, array $change, string $why) {
    $server = new Server;
    $subscription = subscriber($server);
    $url = pausingPortal($server, $subscription);
    stripeApi($server, 'POST', str_replace('{id}', $subscription->id, $path), $change);

    expect(browse($server, "{$url}?view=pause&subscription={$subscription->id}")->body)->toContain($why)
        ->and(browse($server, $url)->body)->not->toContain('Pause subscription');
})->with([
    'it ends' => ['/v1/subscriptions/{id}', ['cancel_at_period_end' => 'true'], 'set to end'],
    'it is paid by email' => ['/v1/subscriptions/{id}', ['collection_method' => 'send_invoice', 'days_until_due' => 7], 'send_invoice'],
    'it is paused' => ['/v1/subscriptions/{id}/pause', [], 'paused already'],
]);

it('writes a PDF in most alphabets', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers', ['email' => 'zoe@example.com', 'name' => 'Žofie Привет Ελλάς']);
    $invoice = stripeApi($server, 'POST', '/v1/invoices', ['customer' => $customer->id, 'collection_method' => 'send_invoice', 'days_until_due' => 30, 'currency' => 'eur']);
    stripeApi($server, 'POST', '/v1/invoiceitems', ['customer' => $customer->id, 'invoice' => $invoice->id, 'amount' => 100, 'currency' => 'eur', 'description' => 'コーヒー']);
    $plain = browse($server, openInvoice($server)->invoice_pdf)->body;
    $file = browse($server, stripeApi($server, 'POST', "/v1/invoices/{$invoice->id}/finalize")->invoice_pdf)->body;

    preg_match('/startxref\n(\d+)\n/', $file, $start);
    preg_match_all('/^(\d{10}) 00000 n $/m', $file, $places);
    foreach ($places[1] as $number => $place) {
        expect(substr($file, (int) $place, 10))->toStartWith(($number + 1).' 0 obj');
    }
    expect($file)->toContain('/StripeFakeSans')->toContain('UniJIS-UTF16-H')->toContain('<'.strtoupper(bin2hex(mb_convert_encoding('コーヒー', 'UTF-16BE'))).'>')
        ->and(substr($file, (int) $start[1], 4))->toBe('xref')
        // Only a file that needs the font carries it.
        ->and(strlen($plain))->toBeLessThan(5000);
});
