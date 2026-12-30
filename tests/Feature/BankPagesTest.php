<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Server;

function byBank(Server $server, array $more = []): stdClass
{
    return stripeApi($server, 'POST', '/v1/checkout/sessions', $more + [
        'mode' => 'payment', 'allowed_payment_method_types' => ['us_bank_account'], 'customer_email' => 'ada@example.com', 'success_url' => 'https://shop.example/thanks',
        'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => 1200, 'product_data' => ['name' => 'Tea']]]],
    ]);
}

const WAITS = ['do' => 'pay', 'email' => 'ada@example.com', 'way' => 'us_bank_account', 'account' => ['us_bank_account' => 'pm_usBankAccount_failMicrodeposits']];

function kinds(Server $server): array
{
    return array_column(stripeApi($server, 'GET', '/v1/events', ['limit' => 100])->data, 'type');
}

it('completes Checkout with a bank account that the customer verifies later', function () {
    $server = new Server;
    $session = byBank($server);
    $paid = browse($server, $session->url, WAITS);
    $after = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}");
    $waiting = stripeApi($server, 'GET', "/v1/payment_intents/{$after->payment_intent}");
    $address = $waiting->next_action->verify_with_microdeposits->hosted_verification_url;
    $page = browse($server, $address);
    $wrong = browse($server, $address, ['code' => 'SM99ZZ']);
    $right = browse($server, $address, ['code' => 'sm11aa']);

    expect($paid->headers['Location'])->toBe('https://shop.example/thanks')
        ->and([$after->status, $after->payment_status, $waiting->status])->toBe(['complete', 'unpaid', 'requires_action'])
        ->and($address)->toStartWith('http://127.0.0.1:12111/microdeposits/pi_')
        ->and($page->body)->toContain('Code on your bank statement')
        ->and($wrong->body)->toContain('attempts left')
        ->and($right->body)->toContain('Your bank account is verified')
        ->and(stripeApi($server, 'GET', "/v1/payment_intents/{$waiting->id}")->status)->toBe('processing')
        ->and(browse($server, $address)->body)->toContain('There is nothing to verify');
});

it('tells the application when nobody verified the account in time', function () {
    $server = new Server;
    $session = byBank($server);
    browse($server, $session->url, WAITS);
    $payment = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->payment_intent;
    browse($server, "/microdeposits/{$payment}", ['code' => 'SM44DD']);

    expect(kinds($server))->toContain('checkout.session.async_payment_failed')
        ->and(stripeApi($server, 'GET', "/v1/payment_intents/{$payment}")->status)->toBe('requires_payment_method');
});

it('saves an account in Checkout once it is verified', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers');
    $session = stripeApi($server, 'POST', '/v1/checkout/sessions', ['mode' => 'setup', 'currency' => 'usd', 'customer' => $customer->id, 'allowed_payment_method_types' => ['us_bank_account'], 'success_url' => 'https://shop.example/thanks']);
    browse($server, $session->url, WAITS);
    $setup = stripeApi($server, 'GET', "/v1/checkout/sessions/{$session->id}")->setup_intent;
    $before = stripeApi($server, 'GET', "/v1/setup_intents/{$setup}");
    browse($server, $before->next_action->verify_with_microdeposits->hosted_verification_url, ['code' => 'SM11AA']);
    $after = stripeApi($server, 'GET', "/v1/setup_intents/{$setup}", ['expand' => ['payment_method']]);

    expect($before->status)->toBe('requires_action')
        ->and($after->status)->toBe('succeeded')
        ->and($after->payment_method->customer)->toBe($customer->id);
});

it('does not offer an account to verify for a subscription', function () {
    $server = new Server;
    $session = byBank($server, ['mode' => 'subscription', 'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'usd', 'unit_amount' => 1200, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']]]]]);

    expect(browse($server, $session->url)->body)->toContain('Test account for')->not->toContain('failMicrodeposits');
});

it('takes the two amounts of an account in Canada', function () {
    $server = new Server;
    $payment = stripeApi($server, 'POST', '/v1/payment_intents', [
        'amount' => 2000, 'currency' => 'cad', 'confirm' => 'true', 'allowed_payment_method_types' => ['acss_debit'], 'payment_method_data' => ['type' => 'acss_debit', 'billing_details' => ['name' => 'Ada', 'email' => 'ada@example.com'], 'acss_debit' => ['account_number' => '000666666661', 'institution_number' => '000', 'transit_number' => '11000']],
        'payment_method_options' => ['acss_debit' => ['mandate_options' => ['payment_schedule' => 'sporadic', 'transaction_type' => 'personal'], 'verification_method' => 'microdeposits']],
        'mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Browser']]],
    ]);
    $address = $payment->next_action->verify_with_microdeposits->hosted_verification_url;
    $page = browse($server, $address)->body;

    expect($page)->toContain('Second amount')
        ->and(browse($server, $address, ['first' => '45', 'second' => '32'])->body)->toContain('Your bank account is verified');
});

it('shows a mandate', function () {
    $server = new Server;
    $setup = stripeApi($server, 'POST', '/v1/setup_intents', ['confirm' => 'true', 'allowed_payment_method_types' => ['sepa_debit'], 'payment_method' => 'pm_sepaDebit_success_de', 'mandate_data' => ['customer_acceptance' => ['type' => 'offline']]]);
    $address = stripeApi($server, 'GET', "/v1/mandates/{$setup->mandate}")->payment_method_details->sepa_debit->url;

    expect(browse($server, $address)->body)->toContain($setup->mandate)->toContain('SEPA')
        ->and(browse($server, '/mandates/mandate_unknown')->status)->toBe(404);
});

it('shows where a bank transfer goes, and sends it', function () {
    $server = new Server;
    $customer = stripeApi($server, 'POST', '/v1/customers');
    $payment = stripeApi($server, 'POST', '/v1/payment_intents', [
        'amount' => 5000, 'currency' => 'gbp', 'customer' => $customer->id, 'confirm' => 'true', 'allowed_payment_method_types' => ['customer_balance'], 'payment_method_data' => ['type' => 'customer_balance'],
        'payment_method_options' => ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]],
    ]);
    $told = $payment->next_action->display_bank_transfer_instructions;
    $page = browse($server, $told->hosted_instructions_url)->body;
    browse($server, $told->hosted_instructions_url, ['amount' => '2000']);
    $half = browse($server, $told->hosted_instructions_url)->body;
    browse($server, $told->hosted_instructions_url, ['amount' => '3000']);

    expect($page)->toContain('£50.00')->toContain($told->reference)
        ->and($half)->toContain('£30.00')
        ->and(stripeApi($server, 'GET', "/v1/payment_intents/{$payment->id}")->status)->toBe('succeeded');
});
