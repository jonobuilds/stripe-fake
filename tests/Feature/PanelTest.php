<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Pages\Panel;
use JonoBuilds\StripeFake\Server\Answer;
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

it('says how to begin, and opens the Stripe of the only key', function () {
    $server = new Server;
    expect(browse($server, '/')->headers['Location'])->toBe(Panel::PATH)
        ->and(browse($server, Panel::PATH)->body)->toContain('Nothing has happened yet')->toContain('http://127.0.0.1:12111/v1/customers');

    stripeApi($server, 'POST', '/v1/customers', ['name' => 'Ada <b>']);
    expect(browse($server, Panel::PATH)->headers['Location'])->toBe(panelPath())
        ->and(browse($server, panelPath())->body)->toContain('Ada &lt;b&gt;')->not->toContain('Ada <b>');

    $server->answer(new Request('GET', '/v1/customers', ['authorization' => 'Bearer sk_test_51'.str_repeat('Secret', 15)]));
    expect(browse($server, Panel::PATH)->body)->toContain('sk_test_page')->toContain('sk_test_51Se…cret')->not->toContain('SecretSecret')
        ->and(browse($server, Panel::PATH.'/0123456789ab')->status)->toBe(404);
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
    foreach (['', '/payments', '/subscriptions', "/subscriptions/{$subscription->id}", "/customers/{$subscription->customer}", '/events', '/webhooks'] as $page) {
        expect(browse($server, panelPath($page))->status)->toBe(200);
    }

    expect($steps([['requests']]))->toHaveCount($before);
});

it('lets a month pass, and says what happened', function () {
    $server = new Server;
    subscriber($server);

    $page = press($server, ['do' => 'pass', 'amount' => '32', 'unit' => 'days']);
    expect($page)->toContain('32 days have passed. Events:')->toContain('invoice.paid')
        ->and(fromStripe($server, '/v1/invoices')->data)->toHaveCount(2)
        ->and(browse($server, panelPath())->body)->not->toContain('have passed')
        ->and(press($server, ['do' => 'pass', 'amount' => '0', 'unit' => 'days']))->toContain('is not a length of time')->toContain('role="alert"');
});

it('keeps what a button said for the page itself, and not for its next look', function () {
    $server = new Server;
    subscriber($server);
    preg_match('/name="token" value="(\w+)"/', browse($server, panelPath())->body, $token);
    browse($server, panelPath(), ['do' => 'pass', 'amount' => '1', 'unit' => 'days', 'token' => $token[1]]);
    $server->answer(new Request('GET', panelPath(), [Panel::LOOKS => '1']));

    expect(browse($server, panelPath())->body)->toContain('1 day has passed.');
});

it('plans how the next payment ends, and takes it back', function () {
    $server = new Server;
    $pay = fn (): Answer => $server->answer(new Request('POST', '/v1/payment_intents', ['authorization' => 'Bearer sk_test_pages'], 'amount=500&currency=gbp&payment_method=pm_card_visa&confirm=true&return_url=https://shop.example'));
    $pay();

    expect(press($server, ['do' => 'plan', 'outcome' => 'declines insufficient_funds']))->toContain('<li>Is declined: too little money</li>')->not->toContain('What this Stripe could not do')
        ->and(json_decode($pay()->body)->error->decline_code)->toBe('insufficient_funds')
        ->and($pay()->status)->toBe(200);
    foreach (['requiresAction' => 'Asks the customer to authenticate', 'staysProcessing' => 'Takes days to arrive', 'succeedsButLosesResponse' => 'Works, but your application gets no answer'] as $outcome => $text) {
        expect(press($server, ['do' => 'plan', 'outcome' => $outcome]))->toContain("<li>{$text}</li>");
    }
    expect(press($server, ['do' => 'unplan']))->not->toContain('<li>')
        ->and($pay()->status)->toBe(200)
        ->and(press($server, ['do' => 'plan', 'outcome' => 'nonsense']))->toContain('Choose how the next payment ends.');
});

it('declines every payment of a customer, until they have a card that works', function () {
    $server = new Server;
    $subscription = subscriber($server);
    $own = stripeApi($server, 'POST', '/v1/payment_methods/pm_card_mastercard/attach', ['customer' => $subscription->customer]);
    stripeApi($server, 'POST', "/v1/subscriptions/{$subscription->id}", ['default_payment_method' => $own->id]);
    $status = fn (): string => fromStripe($server, "/v1/subscriptions/{$subscription->id}")->status;
    $page = "/customers/{$subscription->customer}";

    expect(press($server, ['do' => 'break-card', 'id' => $subscription->customer], $page))->toContain('always declined')->toContain('Give them a card that works');
    press($server, ['do' => 'pass', 'amount' => '32', 'unit' => 'days']);
    expect($status())->toBe('past_due');
    press($server, ['do' => 'mend-card', 'id' => $subscription->customer], $page);
    press($server, ['do' => 'retry', 'id' => $subscription->id], "/subscriptions/{$subscription->id}");
    expect($status())->toBe('active');
});

it('moves a subscription', function () {
    $server = new Server;
    $id = subscriber($server)->id;
    $page = "/subscriptions/{$id}";

    expect(browse($server, panelPath($page))->body)->toContain('Pro, $20.00 per month')->toContain('Renew it')
        ->and(press($server, ['do' => 'renew', 'id' => $id], $page))->toContain('invoice.paid')
        ->and(press($server, ['do' => 'fail-renewal', 'id' => $id], $page))->toContain('Try the payment again')
        ->and(press($server, ['do' => 'end', 'id' => $id], $page))->toContain('is not set to end')
        ->and(press($server, ['do' => 'cancel', 'id' => $id], $page))->toContain('customer.subscription.deleted')->not->toContain('Cancel it now')
        ->and(press($server, ['do' => 'cancel', 'id' => 'sub_other'], $page))->toContain('This Stripe has no sub_other.')
        ->and(press($server, ['do' => 'explode'], $page))->toContain('no such button');

    $first = fromStripe($server, "/v1/subscriptions/{$id}");
    $trial = stripeApi($server, 'POST', '/v1/subscriptions', ['customer' => $first->customer, 'items' => [['price' => $first->items->data[0]->price->id]], 'trial_period_days' => 7]);
    expect(press($server, ['do' => 'end-trial', 'id' => $trial->id], "/subscriptions/{$trial->id}"))->toContain('The trial is over.');
    stripeApi($server, 'POST', "/v1/subscriptions/{$trial->id}", ['cancel_at_period_end' => 'true']);
    expect(browse($server, panelPath("/subscriptions/{$trial->id}"))->body)->toContain('End it with its period')->not->toContain('Renew it')
        ->and(press($server, ['do' => 'end', 'id' => $trial->id], "/subscriptions/{$trial->id}"))->toContain('has ended');
});

it('approves, refunds and disputes a payment, also on a connected account', function () {
    $server = new Server;
    $account = stripeApi($server, 'POST', '/v1/accounts', ['type' => 'custom', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']]])->id;
    $server->answer(new Request('POST', '/_fake', ['authorization' => 'Bearer sk_test_pages'], json_encode([['connectedAccount', $account], ['finishesOnboarding']])));
    $pay = fn (string $card, array $headers = []): string => json_decode($server->answer(new Request('POST', '/v1/payment_intents', ['authorization' => 'Bearer sk_test_pages'] + $headers, "amount=2500&currency=gbp&payment_method={$card}&confirm=true&return_url=https://shop.example"))->body)->id;

    $id = $pay('pm_card_threeDSecure2Required');
    expect(browse($server, panelPath("/payments/{$id}"))->body)->toContain('Approve as the customer')
        ->and(press($server, ['do' => 'approve', 'id' => $id], "/payments/{$id}"))->toContain('payment_intent.succeeded')->toContain('Refund it')->toContain('/receipts/')
        ->and(press($server, ['do' => 'dispute', 'id' => $id], "/payments/{$id}"))->toContain('charge.dispute.created')->toContain('disputed');

    $theirs = $pay('pm_card_visa', ['stripe-account' => $account]);
    expect(browse($server, panelPath('/payments'))->body)->toContain("{$theirs} on {$account}")
        ->and(press($server, ['do' => 'refund', 'id' => $theirs], "/payments/{$theirs}"))->toContain('charge.refunded')->toContain('refunded</dd>')
        ->and(browse($server, panelPath('/payments/pi_other'))->status)->toBe(404);
});

it('shows open Checkout pages', function () {
    $server = new Server;
    $session = sessionPage($server);

    expect(browse($server, panelPath('/payments'))->body)->toContain('href="'.$session->url.'"')->toContain('£12.00')
        ->and(press($server, ['do' => 'pay-session', 'id' => $session->id], '/payments'))->toContain('checkout.session.completed')->not->toContain('Open the page')
        ->and(press($server, ['do' => 'expire-session', 'id' => sessionPage($server)->id], '/payments'))->toContain('checkout.session.expired');
});

it('shows events, and what the application said to their webhooks', function () {
    $server = new Server;
    stripeApi($server, 'POST', '/v1/customers', ['name' => 'Early']);
    expect(browse($server, panelPath('/events'))->body)->toContain('Not sent')
        ->and(press($server, ['do' => 'forward', 'url' => 'https://93.184.215.14/hook', 'secret' => 'whsec_test'], '/webhooks'))->toContain('private network only')
        ->and(press($server, ['do' => 'forward', 'url' => 'http://localhost:3000/hook', 'secret' => 'whsec_mine'], '/webhooks'))->toContain('go to http://localhost:3000/hook')->not->toContain('whsec_mine');

    $customer = stripeApi($server, 'POST', '/v1/customers', ['name' => 'Late']);
    expect(browse($server, panelPath('/webhooks'))->body)->toContain('On its way')
        ->and(deliverAll($server, 500, 'Undefined <plan>'))->toBe(1)
        ->and(browse($server, panelPath('/webhooks'))->body)->toContain('Failed: 500')->toContain('Send all that failed again')
        ->and(browse($server, panelPath('/webhooks/0'))->body)->toContain('Undefined &lt;plan&gt;')->toContain($customer->id)
        ->and(press($server, ['do' => 'send-failed'], '/webhooks'))->toContain('On its way')
        ->and(deliverAll($server, 200, 'ok'))->toBe(1);

    $page = browse($server, panelPath('/events?type=customer'))->body;
    expect($page)->toContain('Taken, 200')
        ->and(press($server, ['do' => 'send-again', 'number' => '0'], '/webhooks'))->toContain('The webhook goes out again.')
        ->and(press($server, ['do' => 'send-again', 'number' => '0'], '/webhooks'))->toContain('cannot be sent again now')
        ->and(deliverAll($server, 200))->toBe(1)
        ->and(browse($server, panelPath('/events?type=invoice'))->body)->toContain('There is no such event.');
    preg_match('#/events/(evt_\w+)#', $page, $event);
    expect(browse($server, panelPath("/events/{$event[1]}"))->body)->toContain('customer.created')->toContain('Late')->toContain('Taken, 200');
});

it('starts again', function () {
    $server = new Server;
    stripeApi($server, 'POST', '/v1/customers');
    preg_match('/name="token" value="(\w+)"/', browse($server, panelPath())->body, $token);

    expect(browse($server, panelPath(), ['do' => 'forget', 'token' => $token[1]])->headers['Location'])->toBe(Panel::PATH)
        ->and(browse($server, Panel::PATH)->body)->toContain('Forgotten.')->toContain('Nothing has happened yet')
        ->and(fromStripe($server, '/v1/customers')->data)->toBe([]);
});
