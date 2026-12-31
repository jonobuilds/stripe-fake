<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Pages\Panel;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Asked;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;

/** The panel of the key that stripeApi() uses. */
function panelPath(string $more = ''): string
{
    return Panel::PATH.'/'.Panel::idOf('sk_test_pages').$more;
}

/** Presses a button of the panel, and gives the page that the browser then sees. */
function press(Server $server, array $form, string $more = ''): string
{
    preg_match('/name="token" value="(\w+)"/', browse($server, panelPath($more))->body, $token);
    $answer = browse($server, panelPath($more), $form + ['token' => $token[1]]);
    expect($answer->status)->toBe(303);

    return browse($server, $answer->headers['Location'])->body;
}

function fromStripe(Server $server, string $path): stdClass
{
    return stripeApi($server, 'GET', $path);
}

/** What went out, with the answer that an application gave. */
function deliverAll(Server $server, int $status, string $body = ''): int
{
    for ($sent = 0; ($due = $server->due()) !== []; $sent += count($due)) {
        foreach ($due as $delivery) {
            $delivery->start();
            $delivery->end($status, null, "HTTP/1.1 {$status} Status\r\n\r\n{$body}");
        }
    }

    return $sent;
}

it('says what it is for and how to begin, and opens the Stripe of the only key', function () {
    $server = new Server;
    expect(browse($server, '/')->headers['Location'])->toBe(Panel::PATH)
        ->and(browse($server, Panel::PATH)->body)->toContain('Test your webhooks')->toContain('http://127.0.0.1:12111</pre>');

    stripeApi($server, 'POST', '/v1/customers', ['name' => 'Ada <b>']);
    expect(browse($server, Panel::PATH)->headers['Location'])->toBe(panelPath())
        ->and(browse($server, Panel::PATH.'/start')->headers['Location'])->toBe(panelPath())
        ->and(browse($server, panelPath('/customers'))->body)->toContain('Ada &lt;b&gt;')->not->toContain('Ada <b>');

    $server->answer(new Request('GET', '/v1/customers', ['authorization' => 'Bearer sk_test_51'.str_repeat('Secret', 15)]));
    expect(browse($server, Panel::PATH)->body)->toContain('sk_test_page')->toContain('sk_test_51Se…cret')->not->toContain('SecretSecret')
        ->and(browse($server, Panel::PATH.'/0123456789ab')->status)->toBe(404);
});

it('sends the webhooks of every key to the address of the first page', function () {
    $server = new Server;
    preg_match('/name="token" value="(\w+)"/', browse($server, Panel::PATH)->body, $token);
    $save = fn (string $url): string => browse($server, browse($server, Panel::PATH, ['do' => 'forward', 'url' => $url, 'token' => $token[1]])->headers['Location'])->body;
    expect($save('https://93.184.215.14/hook'))->toContain('private network only')
        ->and($save('http://localhost:3000/hook'))->toContain('Webhooks go to http://localhost:3000/hook');

    stripeApi($server, 'POST', '/v1/customers', ['name' => 'Ada']);
    expect($server->due()[0]->url)->toBe('http://localhost:3000/hook');
});

it('makes an example with an app that fails, and sends nothing of it over the network', function () {
    $server = new Server(['http://localhost:3000/mine' => 'whsec_test']);
    expect(browse($server, Panel::PATH, ['do' => 'example'])->status)->toBe(403)
        ->and(browse($server, Panel::PATH)->status)->toBe(200);
    preg_match('/name="token" value="(\w+)"/', browse($server, Panel::PATH)->body, $token);
    $do = fn (string $path, array $form): string => browse($server, browse($server, $path, $form + ['token' => $token[1]])->headers['Location'])->body;

    foreach ([1, 2] as $time) {
        $home = browse($server, Panel::PATH, ['do' => 'example', 'token' => $token[1]])->headers['Location'];
        expect(browse($server, "{$home}/customers")->body)->toContain('2 in stripe-fake');
    }
    $page = browse($server, $home)->body;
    expect($server->due())->toBe([])
        ->and($page)->toContain('Example data, not from your app.')->toContain('Failed (1)')->toContain('The renewal of Alan Turing for £12.00 was declined')
        ->and(browse($server, "{$home}/requests")->body)->toContain('Refused, 402')->toContain('Your card was declined');
    preg_match('#/webhooks/(evt_\w+)[^>]*><strong>invoice\.payment_failed#', $page, $event);
    expect(browse($server, "{$home}/webhooks/{$event[1]}")->body)->toContain('handleFailedPayment')
        ->and($do("{$home}/webhooks/{$event[1]}", ['do' => 'send', 'id' => $event[1]]))->toContain('Failed (0)')->toContain('Sent again</span>')
        ->and($do($home, ['do' => 'forget']))->toContain('Failed (1)');

    stripeApi($server, 'POST', '/v1/customers', ['name' => 'Mine']);
    expect(browse($server, Panel::PATH)->headers['Location'])->toBe(panelPath())
        ->and(browse($server, $home)->body)->toContain('See your app')
        ->and($server->due())->toHaveCount(1);
});

it('does nothing for the page of another website', function (array $form) {
    $server = new Server;
    subscriber($server);
    $answer = browse($server, panelPath(), $form + ['do' => 'pass', 'amount' => '32', 'unit' => 'days']);

    expect($answer->status)->toBe(403)
        ->and(fromStripe($server, '/v1/invoices')->data)->toHaveCount(1)
        ->and($answer->headers)->not->toHaveKey('Access-Control-Allow-Origin')
        ->and($answer->headers['Content-Security-Policy'])->toContain("frame-ancestors 'none'");
})->with([[[]], [['token' => 'guess']], [['token' => ['a']]]]);

it('leaves no trace of looking', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $steps = fn (array $steps): mixed => json_decode($server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], json_encode($steps)))->body)->result;
    $steps([['nextRequest'], ['isRateLimited']]);
    $before = count($steps([['requests']]));
    foreach (['', '/requests', '/requests/1', '/customers', "/customers/{$subscription->customer}", '/webhooks', '/webhooks?show=failed', '/webhooks?show=all'] as $page) {
        expect(browse($server, panelPath($page))->status)->toBe(200);
    }

    expect($steps([['requests']]))->toHaveCount($before);
});

it('shows what the application asked, and what it got back', function () {
    $server = new Server;
    subscriber($server);
    $ask = fn (string $method, string $path, string $body = ''): ?Answer => $server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_pages'], $body));
    $ask('POST', '/v1/payment_intents', 'amount=900&currency=gbp&metadata[order]=<7>&payment_method=pm_card_visa_chargeDeclined&confirm=true&return_url=https://shop.example');
    $ask('GET', '/v1/customers?limit=1');
    $server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], json_encode([['nextConfirmation'], ['succeedsButLosesResponse']])));
    expect($ask('POST', '/v1/payment_intents', 'amount=500&currency=gbp&payment_method=pm_card_visa&confirm=true&return_url=https://shop.example'))->toBeNull();

    $page = browse($server, panelPath('/requests'))->body;
    preg_match('#(\d+) received#', $page, $count);
    [$declined, $list, $lost] = [$count[1] - 2, $count[1] - 1, $count[1]];
    expect($page)->toContain('Refused, 402')->toContain('Your card was declined')->toContain('1 found')->toContain('No answer')->toContain('subscribed. ')
        ->and(browse($server, panelPath("/requests/{$declined}"))->body)->toContain('metadata[order]: &lt;7&gt;')->toContain('generic_decline')
        ->and(browse($server, panelPath("/requests/{$list}"))->body)->toContain('limit: 1')
        ->and(browse($server, panelPath("/requests/{$lost}"))->body)->toContain('Nothing, as you chose.')
        ->and(browse($server, panelPath('/requests/999'))->status)->toBe(404);
});

it('remembers only the last requests, and a part of a long answer', function () {
    $server = new Server;
    for ($asked = 0; $asked < Asked::MOST + 5; $asked++) {
        fromStripe($server, '/v1/customers');
    }
    expect(browse($server, panelPath('/requests'))->body)->toContain((Asked::MOST + 5).' received')->toContain('Only the newest 100')
        ->and(browse($server, panelPath('/requests/5'))->status)->toBe(404)
        ->and(browse($server, panelPath('/requests/6'))->status)->toBe(200)
        ->and(strlen((new Asked(1, 0, 'GET', '/v1/customers', [], 200, str_repeat('é', 100_000)))->answer))->toBeLessThan(100_010);
});

it('skips time, and keeps what a button said for the page itself and not for its next look', function () {
    $server = new Server;
    subscriber($server);
    expect(press($server, ['do' => 'pass', 'amount' => '32', 'unit' => 'days']))->toMatch('/role="status">32 days later\. \d+ events, sent nowhere yet\./')->toContain('for $20.00 was paid')
        ->and(fromStripe($server, '/v1/invoices')->data)->toHaveCount(2)
        ->and(browse($server, panelPath())->body)->not->toContain('role="status">32 days')
        ->and(press($server, ['do' => 'pass', 'amount' => '0', 'unit' => 'days']))->toContain('is not a length of time')->toContain('role="alert"');

    preg_match('/name="token" value="(\w+)"/', browse($server, panelPath())->body, $token);
    browse($server, panelPath(), ['do' => 'pass', 'amount' => '1', 'unit' => 'days', 'token' => $token[1]]);
    $server->answer(new Request('GET', panelPath(), [Panel::LOOKS => '1']));
    expect(browse($server, panelPath())->body)->toContain('role="status">1 day later.');
});

it('plans how the next payment ends, and takes it back', function () {
    $server = new Server;
    $pay = fn (): Answer => $server->answer(new Request('POST', '/v1/payment_intents', ['authorization' => 'Bearer sk_test_pages'], 'amount=500&currency=gbp&payment_method=pm_card_visa&confirm=true&return_url=https://shop.example'));
    $pay();

    expect(press($server, ['do' => 'plan', 'outcome' => 'declines insufficient_funds']))->toContain('selected>Declined: too little money</option>')->not->toContain('could not answer')
        ->and(json_decode($pay()->body)->error->decline_code)->toBe('insufficient_funds')
        ->and($pay()->status)->toBe(200);
    foreach (['requiresAction' => 'Customer must approve it', 'staysProcessing' => 'Takes days to arrive', 'succeedsButLosesResponse' => 'Works, but your app gets no answer'] as $outcome => $text) {
        expect(press($server, ['do' => 'plan', 'outcome' => $outcome]))->toContain("selected>{$text}</option>")->toContain('For one payment');
    }
    expect(press($server, ['do' => 'plan', 'outcome' => '']))->toContain('Choose here to see it fail')
        ->and($pay()->status)->toBe(200)
        ->and(press($server, ['do' => 'plan', 'outcome' => 'nonsense']))->toContain('Choose how the next payment ends.');
});

it('declines a renewal and its next try, until the customer pays', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $own = stripeApi($server, 'POST', '/v1/payment_methods/pm_card_mastercard/attach', ['customer' => $subscription->customer]);
    stripeApi($server, 'POST', "/v1/subscriptions/{$subscription->id}", ['default_payment_method' => $own->id]);
    $status = fn (): string => fromStripe($server, "/v1/subscriptions/{$subscription->id}")->status;
    $page = "/customers/{$subscription->customer}";
    $renew = fn (string $how): string => press($server, ['do' => 'renew', 'id' => $subscription->id, 'how' => $how], $page);

    expect(browse($server, panelPath($page))->body)->toContain('Renewal: Pro, $20.00 per month')
        ->and($renew('declined'))->toContain('Stripe tries the $20.00 again')->toContain('for $20.00 was declined</strong>')
        ->and($status())->toBe('past_due')
        ->and($renew('declined'))->toContain('was declined again</strong>')
        ->and($renew('paid'))->toContain('Renewal: Pro')->toContain('for $20.00 was paid')
        ->and($status())->toBe('active');

    $renew('declined');
    expect(press($server, ['do' => 'pay-now', 'id' => $subscription->id], $page))->toContain('They paid with another card')
        ->and($status())->toBe('active')
        ->and(press($server, ['do' => 'break-card', 'id' => $subscription->customer], $page))->toContain('are declined')->toContain('Their card works again')
        ->and(press($server, ['do' => 'mend-card', 'id' => $subscription->customer], $page))->toContain('Their card stops working');
});

it('goes to the end of a trial and of a subscription, and ends one at once', function () {
    $server = new Server;
    $first = subscriber($server);
    $page = "/customers/{$first->customer}";

    expect(press($server, ['do' => 'cancel', 'id' => $first->id], $page))->toContain('customer.subscription.deleted')->not->toContain('Their subscription ends')->not->toContain('Skip to it')
        ->and(press($server, ['do' => 'cancel', 'id' => 'sub_other'], $page))->toContain('This Stripe has no sub_other.')
        ->and(press($server, ['do' => 'renew', 'id' => 'sub_other'], $page))->toContain('no next step')
        ->and(press($server, ['do' => 'explode'], $page))->toContain('no such button');

    $trial = stripeApi($server, 'POST', '/v1/subscriptions', ['customer' => $first->customer, 'items' => [['price' => $first->items->data[0]->price->id]], 'trial_period_days' => 7]);
    expect(browse($server, panelPath($page))->body)->toContain('The trial ends: Pro');
    press($server, ['do' => 'renew', 'id' => $trial->id, 'how' => 'paid'], $page);
    expect(fromStripe($server, "/v1/subscriptions/{$trial->id}")->status)->toBe('active');
    stripeApi($server, 'POST', "/v1/subscriptions/{$trial->id}", ['cancel_at_period_end' => 'true']);
    expect(browse($server, panelPath($page))->body)->toContain('The subscription ends: Pro')->not->toContain('It is paid');
    press($server, ['do' => 'renew', 'id' => $trial->id, 'how' => 'as-is'], $page);
    expect(fromStripe($server, "/v1/subscriptions/{$trial->id}")->status)->toBe('canceled');
});

it('goes to the day on which a subscription ends, before its next renewal', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $page = "/customers/{$subscription->customer}";
    $day = time() + 5 * 86400;
    stripeApi($server, 'POST', "/v1/subscriptions/{$subscription->id}", ['cancel_at' => $day]);

    expect(browse($server, panelPath($page))->body)->toContain('Comes next, '.gmdate('j M', $day))->toContain('The subscription ends: ')->not->toContain('It is paid');
    press($server, ['do' => 'renew', 'id' => $subscription->id, 'how' => 'as-is'], $page);
    expect(fromStripe($server, "/v1/subscriptions/{$subscription->id}"))->status->toBe('canceled')->ended_at->toBe($day);
});

it('leaves the time of a test clock to the application', function () {
    $server = new Server;
    $clock = stripeApi($server, 'POST', '/v1/test_helpers/test_clocks', ['frozen_time' => time()]);
    $customer = stripeApi($server, 'POST', '/v1/customers', ['test_clock' => $clock->id, 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']]);
    $price = stripeApi($server, 'POST', '/v1/prices', ['currency' => 'usd', 'unit_amount' => 2000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']]);
    stripeApi($server, 'POST', '/v1/subscriptions', ['customer' => $customer->id, 'items' => [['price' => $price->id]]]);

    expect(browse($server, panelPath("/customers/{$customer->id}"))->body)->toContain('Their subscription ends')->not->toContain('Comes next');
});

it('approves, refunds and disputes a payment, also without a customer and on a connected account', function () {
    $server = new Server;
    $account = stripeApi($server, 'POST', '/v1/accounts', ['type' => 'custom', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']]])->id;
    $server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], json_encode([['connectedAccount', $account], ['finishesOnboarding']])));
    $pay = fn (string $card, array $headers = []): string => json_decode($server->answer(new Request('POST', '/v1/payment_intents', ['authorization' => 'Bearer sk_test_pages'] + $headers, "amount=2500&currency=gbp&payment_method={$card}&confirm=true&return_url=https://shop.example"))->body)->id;

    $id = $pay('pm_card_threeDSecure2Required');
    expect(browse($server, panelPath('/customers'))->body)->toContain('Payments without a customer</option>')->toContain('£25.00 must be approved')
        ->and(press($server, ['do' => 'approve', 'id' => $id], '/customers/none'))->toContain('payment_intent.succeeded')->toContain('They get a refund')->not->toContain('must be approved<')
        ->and(press($server, ['do' => 'dispute', 'id' => $id], '/customers/none'))->toContain('A customer disputed a payment of £25.00')->not->toContain('They get a refund');

    $theirs = $pay('pm_card_visa', ['stripe-account' => $account]);
    $page = press($server, ['do' => 'refund', 'id' => $theirs], '/customers/none');
    preg_match('#open=(evt_\w+)[^>]*><strong>charge\.refunded#', $page, $event);
    expect($page)->toContain('A customer got a refund')
        ->and(browse($server, panelPath("/customers/none?open={$event[1]}"))->body)->toContain('Open the receipt')->toContain('/receipts/')
        ->and(browse($server, panelPath('/customers/cus_other'))->status)->toBe(404);
});

it('lets money arrive or fail', function () {
    $server = new Server;
    stripeApi($server, 'POST', '/v1/products', ['name' => 'Mug']);
    foreach (['settle' => 'succeeded', 'fail-to-settle' => 'requires_payment_method'] as $do => $status) {
        press($server, ['do' => 'plan', 'outcome' => 'staysProcessing']);
        $id = stripeApi($server, 'POST', '/v1/payment_intents', ['amount' => 700, 'currency' => 'gbp', 'payment_method' => 'pm_card_visa', 'confirm' => 'true', 'return_url' => 'https://shop.example'])->id;
        expect(browse($server, panelPath('/customers/none'))->body)->toContain('£7.00 is on its way');
        press($server, ['do' => $do, 'id' => $id], '/customers');
        expect(fromStripe($server, "/v1/payment_intents/{$id}")->status)->toBe($status);
    }
});

it('shows open Checkout pages', function () {
    $server = new Server;
    $session = sessionPage($server);

    expect(browse($server, panelPath('/customers/none'))->body)->toContain('href="'.$session->url.'"')->toContain('Checkout page for £12.00 is open')
        ->and(press($server, ['do' => 'pay-session', 'id' => $session->id], '/customers/none'))->toContain('The customer completed the Checkout page')->not->toContain('is open<')
        ->and(press($server, ['do' => 'expire-session', 'id' => sessionPage($server)->id], '/customers/none'))->toContain('checkout.session.expired');
});

it('shows webhooks with every answer of the application, and sends them again', function () {
    $server = new Server;
    stripeApi($server, 'POST', '/v1/customers', ['name' => 'Early']);
    $page = browse($server, panelPath('/webhooks'))->body;
    preg_match('#/webhooks/(evt_\w+)#', $page, $early);
    expect($page)->toContain('Where does your app take webhooks?')->toContain('Not sent')
        ->and(press($server, ['do' => 'send', 'id' => $early[1]], '/webhooks'))->toContain('Say first where')
        ->and(press($server, ['do' => 'forward', 'url' => 'https://93.184.215.14/hook', 'secret' => 'whsec_test'], '/webhooks'))->toContain('private network only')
        ->and(press($server, ['do' => 'forward', 'url' => 'http://localhost:3000/hook', 'secret' => 'whsec_mine'], '/webhooks'))->toContain('go to http://localhost:3000/hook')->not->toContain('whsec_mine')
        ->and(press($server, ['do' => 'send', 'id' => $early[1]], '/webhooks'))->toContain('On its way')
        ->and(deliverAll($server, 200, 'ok'))->toBe(1);

    $customer = stripeApi($server, 'POST', '/v1/customers', ['name' => 'Late']);
    expect(deliverAll($server, 500, 'Undefined <plan>'))->toBe(1);
    $page = browse($server, panelPath('/webhooks?show=failed'))->body;
    expect($page)->toContain('Failed, 500')->toContain('Late is a new customer')->toContain('2 sent, 1 failed')->not->toContain('Early is a');
    preg_match('#<ul class="rows">.*?/webhooks/(evt_\w+)#s', $page, $event);
    $detail = panelPath("/webhooks/{$event[1]}");
    expect(browse($server, $detail)->body)->toContain('Undefined &lt;plan&gt;')->toContain($customer->id)
        ->and(browse($server, panelPath("/customers/{$customer->id}?open={$event[1]}"))->body)->toContain('class="wrong"')->toContain('Undefined &lt;plan&gt;')
        ->and(press($server, ['do' => 'send-failed'], '/webhooks'))->toContain('On its way')
        ->and(press($server, ['do' => 'send', 'id' => $event[1]], '/webhooks'))->toContain('still on its way')
        ->and(deliverAll($server, 200, 'ok'))->toBe(1)
        ->and(browse($server, panelPath('/webhooks?show=failed'))->body)->toContain('No webhook has failed');

    press($server, ['do' => 'send-twice', 'id' => $event[1]], '/webhooks');
    expect($server->due())->toHaveCount(2)
        ->and(deliverAll($server, 200, 'ok'))->toBe(2)
        ->and(browse($server, $detail)->body)->toContain('Your app got this 3 times')->toContain('Sent twice at once')->toContain('First time')->toContain('Undefined &lt;plan&gt;')
        ->and(browse($server, panelPath('/webhooks?type=customer'))->body)->toContain('OK, sent 4×')
        ->and(browse($server, panelPath('/webhooks?type=payout'))->body)->toContain('There is no such webhook')
        ->and(browse($server, panelPath('/webhooks/evt_other'))->status)->toBe(404)
        ->and(press($server, ['do' => 'send', 'id' => 'evt_other']))->toContain('This Stripe has no evt_other.');
});

it('says when no answer came, and that Stripe tried again', function () {
    $server = new Server(['http://localhost:3000/hook' => 'whsec_test']);
    stripeApi($server, 'POST', '/v1/customers');
    foreach ($server->due() as $delivery) {
        $delivery->start();
        $delivery->end(null, 'the server could not connect');
    }
    $server->due();
    $page = press($server, ['do' => 'pass', 'amount' => '1', 'unit' => 'hours']);
    preg_match('#/webhooks/(evt_\w+)#', $page, $event);
    deliverAll($server, 200);

    expect($page)->toContain('On its way')
        ->and(browse($server, panelPath("/webhooks/{$event[1]}"))->body)->toContain('Failed, no answer')->toContain('the server could not connect')->toContain('Tried again, as Stripe does');
});

it('does not send again to an endpoint that is gone', function () {
    $server = new Server;
    $endpoint = stripeApi($server, 'POST', '/v1/webhook_endpoints', ['url' => 'http://localhost:3000/api', 'enabled_events' => ['customer.created']]);
    stripeApi($server, 'POST', '/v1/customers');
    deliverAll($server, 200);
    $page = browse($server, panelPath('/webhooks'))->body;
    preg_match('#/webhooks/(evt_\w+)#', $page, $event);
    $server->answer(new Request('DELETE', "/v1/webhook_endpoints/{$endpoint->id}", ['authorization' => 'Bearer sk_test_pages']));

    expect($page)->toContain('http://localhost:3000/api')
        ->and(press($server, ['do' => 'send', 'id' => $event[1]]))->toContain('disabled or deleted');
});

it('lets the webhooks of a button arrive in another way', function (string $how, callable $expected) {
    $server = new Server(['http://localhost:3000/hook' => 'whsec_test']);
    $subscription = subscriber($server);
    deliverAll($server, 200);
    expect(press($server, ['do' => 'arrive', 'how' => $how]))->toContain('Set, for the webhooks');
    press($server, ['do' => 'cancel', 'id' => $subscription->id]);
    press($server, ['do' => 'renew', 'id' => $subscription->id]);
    $all = [];
    while (($due = $server->due()) !== []) {
        foreach ($due as $delivery) {
            $all[] = $delivery->eventId();
            $delivery->start();
            $delivery->end(200);
        }
    }
    $made = array_reverse(array_column(fromStripe($server, '/v1/events?limit=100')->data, 'id'));
    $made = array_slice($made, -count(array_unique($all)));

    expect($all)->toBe($expected($made));
})->with([
    ['repeated', fn (array $made): array => array_merge(...array_map(fn (string $id): array => [$id, $id], $made))],
    ['at_once', fn (array $made): array => array_merge(...array_map(fn (string $id): array => [$id, $id], $made))],
    ['reversed', fn (array $made): array => array_reverse($made)],
]);

it('refuses a way to arrive that there is not', function () {
    $server = new Server;
    stripeApi($server, 'POST', '/v1/customers');

    expect(press($server, ['do' => 'arrive', 'how' => 'sideways']))->toContain('cannot arrive as')
        ->and(press($server, ['do' => 'arrive', 'how' => 'in_order']))->toContain('once and in order');
});

it('starts again', function () {
    $server = new Server;
    stripeApi($server, 'POST', '/v1/customers');
    press($server, ['do' => 'pass', 'amount' => '1', 'unit' => 'months']);
    preg_match('/name="token" value="(\w+)"/', browse($server, panelPath())->body, $token);

    expect(browse($server, panelPath(), ['do' => 'forget', 'token' => $token[1]])->headers['Location'])->toBe(Panel::PATH)
        ->and(browse($server, Panel::PATH)->body)->toContain('Emptied.')
        ->and(fromStripe($server, '/v1/customers')->data)->toBe([])
        ->and(browse($server, panelPath('/requests'))->body)->toContain('1 received')
        ->and(browse($server, panelPath('/customers'))->body)->toContain('No customers yet');
});
