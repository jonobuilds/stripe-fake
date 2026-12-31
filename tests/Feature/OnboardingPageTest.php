<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\StripeClient;

const SELLER = [
    'type' => 'individual', 'category' => '5942', 'website' => 'books.example.org', 'first_name' => 'Jenny', 'last_name' => 'Rosen', 'email' => 'jenny@example.com',
    'support_phone' => '0000000000', 'phone' => '0000000000', 'birthday' => '1901-01-01', 'address' => ['line1' => 'address_full_match', 'city' => 'London', 'postal_code' => 'SW1A 1AA'],
];

/** Names no version, so the server answers as the newest one, whichever stripe-php is installed. */
function askOnboarding(Server $server, string $method, string $path, array $params = [], bool $isJson = false): array
{
    $answer = $server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_seller', 'content-type' => $isJson ? 'application/json' : 'application/x-www-form-urlencoded'], $isJson ? json_encode($params) : http_build_query($params)));
    expect($answer?->status)->toBe(200, (string) $answer?->body);

    return json_decode((string) $answer?->body, true);
}

function seller(Server $server, array $more = []): string
{
    return askOnboarding($server, 'POST', '/v1/accounts', $more + ['type' => 'express', 'country' => 'GB', 'capabilities' => ['card_payments' => ['requested' => 'true'], 'transfers' => ['requested' => 'true']]])['id'];
}

function sellerBelowV2(Server $server, array $more = []): string
{
    return askOnboarding($server, 'POST', '/v2/core/accounts', businessBelowV2($more), true)['id'];
}

function onboardingLink(Server $server, string $account, string $type = 'account_onboarding'): string
{
    return askOnboarding($server, 'POST', '/v1/account_links', ['account' => $account, 'type' => $type, 'refresh_url' => 'https://shop.example/again', 'return_url' => 'https://shop.example/back'])['url'];
}

/** A browser that opens the page and keeps what the page put into the form. */
function openOnboarding(Server $server, string $url): Closure
{
    $send = function (?array $form) use ($server, $url): Answer {
        return $server->answer(new Request($form === null ? 'GET' : 'POST', str_replace('http://127.0.0.1:12111', '', $url), $form === null ? [] : ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($form ?? [])));
    };
    $page = $send(null);
    preg_match('/name="visit" value="(\w+)"/', $page->body, $visit);

    return fn (?array $form = null): Answer => $form === null ? $page : $send($form + ['visit' => $visit[1] ?? '']);
}

it('takes a seller through the page of an account link', function () {
    $server = new Server;
    $id = seller($server);
    $url = onboardingLink($server, $id);

    $browser = openOnboarding($server, $url);
    $page = $browser();
    $done = $browser(['do' => 'submit'] + SELLER);
    $account = askOnboarding($server, 'GET', "/v1/accounts/{$id}");

    expect($url)->toStartWith("http://127.0.0.1:12111/setup/c/{$id}/")
        ->and($page->body)->toContain('Set up your account')->toContain('name="website"')->toContain('test bank account')->toContain('name="birthday"')
        ->and($done->status)->toBe(303)
        ->and($done->headers['Location'])->toBe('https://shop.example/back')
        ->and($account)->toMatchArray(['charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true, 'business_type' => 'individual', 'email' => 'jenny@example.com'])
        ->and($account['capabilities'])->toBe(['card_payments' => 'active', 'transfers' => 'active'])
        ->and($account['business_profile'])->toMatchArray(['mcc' => '5942', 'url' => 'https://books.example.org'])
        ->and($account['individual'])->toMatchArray(['first_name' => 'Jenny', 'last_name' => 'Rosen'])
        ->and($account['tos_acceptance']['date'])->toBeInt()
        ->and($account['external_accounts']['data'])->toHaveCount(1)
        ->and($account['requirements']['currently_due'])->toBe([]);
});

it('sends the events of a seller who signs up', function () {
    $server = new Server;
    $id = seller($server);
    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit'] + SELLER);

    $types = array_column(askOnboarding($server, 'GET', '/v1/events', ['limit' => 100])['data'], 'type');
    $own = $server->answer(new Request('GET', '/v1/events?limit=100', ['authorization' => 'Bearer sk_test_seller', 'stripe-account' => $id]));

    expect([...$types, ...array_column(json_decode($own->body, true)['data'], 'type')])
        ->toContain('account.updated', 'capability.updated', 'account.external_account.created', 'person.created');
});

it('opens a link once, and within five minutes', function () {
    $server = new Server;
    $id = seller($server);
    $url = onboardingLink($server, $id);
    $browser = openOnboarding($server, $url);
    $again = openOnboarding($server, $url)();
    $stranger = openOnboarding($server, $url)(['do' => 'submit'] + SELLER);

    $late = onboardingLink($server, $id);
    askOnboarding($server, 'POST', '/_fake', [['timePasses', '6 minutes']], true);

    expect($again->status)->toBe(303)
        ->and($again->headers['Location'])->toBe('https://shop.example/again')
        ->and($stranger->headers['Location'])->toBe('https://shop.example/again')
        ->and(openOnboarding($server, $late)()->headers['Location'])->toBe('https://shop.example/again')
        // Whoever opened it in time can take as long as they need, and sends it once.
        ->and($browser(['do' => 'submit'] + SELLER)->headers['Location'])->toBe('https://shop.example/back')
        ->and($browser(['do' => 'submit'] + SELLER)->headers['Location'])->toBe('https://shop.example/again');
});

it('saves what there is for later', function () {
    $server = new Server;
    $id = seller($server);

    $left = openOnboarding($server, onboardingLink($server, $id))(['do' => 'later', 'first_name' => 'Jenny', 'website' => 'https://books.example.org']);
    $account = askOnboarding($server, 'GET', "/v1/accounts/{$id}");

    expect($left->headers['Location'])->toBe('https://shop.example/back')
        ->and($account)->toMatchArray(['charges_enabled' => false, 'details_submitted' => false])
        ->and($account['requirements']['currently_due'])->toContain('external_account')->not->toContain('business_profile.url')
        ->and(json_encode($account['requirements']['currently_due']))->toMatch('/"person_\w+\.last_name"/')->not->toContain('first_name')
        ->and(openOnboarding($server, onboardingLink($server, $id))()->body)->toContain('value="Jenny"')->toContain('value="https://books.example.org"');
});

it('says what is missing or wrong, and keeps the rest', function (array $change, string $problem) {
    $server = new Server;
    $id = seller($server);

    $page = openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit'] + $change + SELLER);

    expect($page->status)->toBe(200)
        ->and($page->body)->toContain($problem)->toContain('value="Rosen"')
        ->and(askOnboarding($server, 'GET', "/v1/accounts/{$id}")['details_submitted'])->toBeFalse();
})->with([
    'no first name' => [['first_name' => ' '], 'Fill in this field: First name'],
    'no category' => [['category' => ''], 'Fill in this field: What the business does'],
    'neither website nor description' => [['website' => ''], 'Fill in the website, or say what the business sells.'],
    'no website' => [['website' => 'books'], 'This is no address of a website.'],
    'no email' => [['email' => 'jenny'], 'This is no email address.'],
    'a company without a name' => [['type' => 'company'], 'Fill in this field: Business name'],
]);

it('can ask for a document, or still be checking', function () {
    $server = new Server;
    $id = seller($server);
    $state = fn (): array => array_intersect_key(askOnboarding($server, 'GET', "/v1/accounts/{$id}"), ['charges_enabled' => 1, 'details_submitted' => 1]);
    $needs = fn (): array => array_intersect_key(askOnboarding($server, 'GET', "/v1/accounts/{$id}")['requirements'], ['currently_due' => 1, 'disabled_reason' => 1]);

    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit', 'result' => 'asked'] + SELLER);
    $asked = [$state(), $needs()];
    $browser = openOnboarding($server, onboardingLink($server, $id));
    $without = $browser(['do' => 'submit']);
    $browser(['do' => 'submit', 'result' => 'checking', 'test' => ['individual.verification.document' => 'yes']]);
    $checking = [$state(), $needs()];
    $nothing = openOnboarding($server, onboardingLink($server, $id));
    $left = $nothing(['do' => 'leave']);
    askOnboarding($server, 'POST', '/_fake', [['connectedAccount', $id], ['finishesOnboarding']], true);

    expect($asked)->toBe([['charges_enabled' => false, 'details_submitted' => true], ['currently_due' => ['individual.verification.document'], 'disabled_reason' => 'requirements.past_due']])
        ->and($browser()->body)->toContain('name="more[individual.verification.document]"')->not->toContain('name="first_name"')
        ->and($without->body)->toContain('Add the document that Stripe asks for.')
        ->and($checking)->toBe([['charges_enabled' => false, 'details_submitted' => true], ['currently_due' => [], 'disabled_reason' => 'requirements.pending_verification']])
        ->and($nothing()->body)->toContain('Nothing more to do')
        ->and($left->headers['Location'])->toBe('https://shop.example/back')
        ->and($state()['charges_enabled'])->toBeTrue();
});

it('keeps the name of a company, and changes it later', function () {
    $server = new Server;
    $id = seller($server, ['type' => 'custom']);

    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit', 'type' => 'company', 'company_name' => 'Rosen Ltd'] + SELLER);
    $browser = openOnboarding($server, onboardingLink($server, $id, 'account_update'));
    $browser(['do' => 'submit', 'type' => 'company', 'company_name' => 'Rosen & Co'] + SELLER);
    $account = askOnboarding($server, 'GET', "/v1/accounts/{$id}");

    expect($browser()->body)->toContain('value="Rosen Ltd"')
        ->and($account['company']['name'])->toBe('Rosen & Co')
        ->and($account['charges_enabled'])->toBeTrue()
        ->and($account)->not->toHaveKey('individual');
});

it('goes to the refresh address when the platform lost the account', function () {
    $server = new Server;
    $id = seller($server);
    $url = onboardingLink($server, $id);
    askOnboarding($server, 'DELETE', "/v1/accounts/{$id}");

    expect(openOnboarding($server, $url)()->headers['Location'])->toBe('https://shop.example/again');
});

it('takes a seller below v2 through the page', function (string $type) {
    $server = new Server;
    $id = sellerBelowV2($server);
    $urls = ['refresh_url' => 'https://shop.example/again', 'return_url' => 'https://shop.example/back'];
    $url = askOnboarding($server, 'POST', '/v2/core/account_links', ['account' => $id, 'use_case' => ['type' => 'account_onboarding', 'account_onboarding' => $urls]], true)['url'];

    $browser = openOnboarding($server, $url);
    $done = $browser(['do' => 'submit', 'type' => $type, 'company_name' => 'Rosen Ltd'] + SELLER);
    $account = askOnboarding($server, 'GET', "/v2/core/accounts/{$id}?include[0]=identity&include[1]=requirements&include[2]=configuration.merchant&include[3]=defaults");

    expect($browser()->body)->toContain('name="birthday"')->toContain('name="address[line1]"')->toContain('name="support_phone"')
        ->and($done->headers['Location'] ?? $done->body)->toBe('https://shop.example/back')
        ->and($account['configuration']['merchant'])->toMatchArray(['mcc' => '5942'])
        ->and($account['configuration']['merchant']['capabilities']['card_payments']['status'])->toBe('active')
        ->and($account['defaults']['profile']['business_url'])->toBe('https://books.example.org')
        ->and($account['identity']['entity_type'])->toBe($type)
        ->and($type === 'company' ? $account['identity']['business_details']['registered_name'] : $account['identity']['individual']['surname'])->toBe($type === 'company' ? 'Rosen Ltd' : 'Rosen')
        ->and($account['requirements']['entries'])->toBe([]);
})->with(['individual', 'company']);

it('takes somebody whom you only pay through the page', function () {
    $server = new Server;
    $id = askOnboarding($server, 'POST', '/v2/core/accounts', [
        'contact_email' => 'jenny@example.com', 'identity' => ['country' => 'us'],
        'configuration' => ['recipient' => ['capabilities' => ['bank_accounts' => ['ach' => ['requested' => true]]]]],
    ], true)['id'];
    $url = askOnboarding($server, 'POST', '/v2/core/account_links', ['account' => $id, 'use_case' => ['type' => 'account_onboarding', 'account_onboarding' => ['refresh_url' => 'https://shop.example/again']]], true)['url'];

    $browser = openOnboarding($server, $url);
    $wrong = $browser(['do' => 'submit'] + SELLER);
    $done = $browser(['do' => 'submit', 'address' => ['line1' => '1 Main Street', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111']] + SELLER);
    $account = askOnboarding($server, 'GET', "/v2/core/accounts/{$id}?include[0]=configuration.recipient");

    expect($wrong->body)->toContain('Fill in the whole address.')
        ->and($done->body)->toContain('You can close this page.')
        ->and($account['configuration']['recipient']['capabilities']['bank_accounts']['ach']['status'])->toBe('active');
});

it('keeps the address of Stripe for an account link in a PHP test', function () {
    StripeFake::install();
    $client = new StripeClient('sk_test_123');
    $id = $client->accounts->create(['type' => 'express', 'country' => 'GB'])->id;

    expect($client->accountLinks->create(['account' => $id, 'type' => 'account_onboarding', 'refresh_url' => 'https://shop.example/again', 'return_url' => 'https://shop.example/back'])->url)
        ->toStartWith("https://connect.stripe.com/setup/c/{$id}/");
});

it('lets the owner choose the country when the platform named none', function () {
    $server = new Server;
    $id = askOnboarding($server, 'POST', '/v1/accounts', ['type' => 'express'])['id'];
    $browser = openOnboarding($server, onboardingLink($server, $id));

    $page = $browser(['do' => 'country', 'country' => 'FR', 'first_name' => 'Jenny']);
    $browser(['do' => 'submit', 'country' => 'FR'] + SELLER);
    $account = askOnboarding($server, 'GET', "/v1/accounts/{$id}");
    $fixed = openOnboarding($server, onboardingLink($server, seller($server)))();

    expect($browser()->body)->toContain('name="country"')
        ->and($page->body)->toContain('<option value="FR" selected>')->toContain('value="Jenny"')->toContain('IBAN')
        ->and([$account['country'], $account['default_currency'], $account['charges_enabled']])->toBe(['FR', 'eur', true])
        ->and($fixed->body)->not->toContain('name="country"');
});

it('takes a bank account of the owner', function () {
    $server = new Server;
    $id = seller($server, ['type' => 'custom']);
    $banks = fn (): array => askOnboarding($server, 'GET', "/v1/accounts/{$id}/external_accounts")['data'];

    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit', 'bank' => ['account_number' => '00012345', 'routing_number' => '10-88-00']] + SELLER);
    $first = $banks();
    $update = openOnboarding($server, onboardingLink($server, $id, 'account_update'));
    $update(['do' => 'submit', 'bank' => ['account_number' => '00099999', 'routing_number' => '10-88-00']] + SELLER);
    $default = array_values(array_filter($banks(), fn (array $bank): bool => $bank['default_for_currency']));

    expect($first)->toHaveCount(1)
        ->and($first[0])->toMatchArray(['last4' => '2345', 'routing_number' => '10-88-00', 'currency' => 'gbp', 'account_holder_name' => 'Jenny Rosen'])
        ->and($update()->body)->toContain('ending in 2345')
        ->and(array_column($default, 'last4'))->toBe(['9999']);
});

it('takes the owners and directors of a company', function (string $made, string $persons, string $first) {
    $server = new Server;
    $id = $made($server);
    $browser = openOnboarding($server, onboardingLink($server, $id));
    $someone = fn (string $name, array $roles): array => ['someone' => ['first_name' => $name, 'last_name' => 'Hopper', 'email' => 'hopper@example.com', 'roles' => $roles, 'share' => '40']];
    $names = fn (): array => array_column(askOnboarding($server, 'GET', sprintf($persons, $id))['data'], $first);

    $without = $browser(['do' => 'person'] + $someone('Grace', []));
    $page = $browser(['do' => 'person', 'type' => 'company', 'company_name' => 'Rosen Ltd'] + $someone('Grace', ['owner', 'director']));
    preg_match('/value="without:(\w+)"/', $page->body, $match);
    $added = $names();
    $browser(['do' => "without:{$match[1]}"]);
    $removed = $names();
    $browser(['do' => 'submit', 'type' => 'company', 'company_name' => 'Rosen Ltd', 'more' => ['company.tax_id' => '12345678', 'representative.relationship.title' => 'Director']] + $someone('Ada', ['owner']) + SELLER);

    expect($without->body)->toContain('what they are in the company')
        ->and($page->body)->toContain('Grace Hopper')->toContain('Owner, Director')->toContain('value="Rosen Ltd"')
        ->and($added)->toContain('Grace')->and($removed)->not->toContain('Grace')
        ->and($names())->toContain('Ada')->toContain('Jenny');
})->with([['seller', '/v1/accounts/%s/persons', 'first_name'], ['sellerBelowV2', '/v2/core/accounts/%s/persons', 'given_name']]);

it('opens the dashboard of a connected account', function () {
    $server = new Server;
    $id = askOnboarding($server, 'POST', '/_fake', [['connectAccount']], true)['result']['id'];
    $own = fn (string $path, array $params): array => json_decode($server->answer(new Request('POST', $path, ['authorization' => 'Bearer sk_test_seller', 'stripe-account' => $id, 'content-type' => 'application/x-www-form-urlencoded'], http_build_query($params)))->body, true);
    $own('/v1/payment_intents', ['amount' => 5000, 'currency' => 'usd', 'payment_method' => 'pm_card_bypassPending', 'allowed_payment_method_types' => ['card'], 'confirm' => 'true', 'description' => 'A <b>pot']);
    $url = askOnboarding($server, 'POST', "/v1/accounts/{$id}/login_links")['url'];
    $path = str_replace('http://127.0.0.1:12111', '', $url);
    $open = fn (string $query = '', ?array $form = null): Answer => $server->answer(new Request($form === null ? 'GET' : 'POST', $path.$query, $form === null ? [] : ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($form ?? [])));

    $first = $open();
    $visit = $first->headers['Location'];
    $home = $open($visit);
    $paid = $open($visit, ['do' => 'payout', 'currency' => 'usd', 'all' => 1, 'places' => 2, 'amount' => '12.50']);
    $refused = $open($visit, ['do' => 'refund', 'id' => 'ch_1']);
    $edit = $open("{$visit}&section=account-management", ['do' => 'edit']);

    expect($url)->toStartWith("http://127.0.0.1:12111/express/{$id}/")
        ->and($open()->body)->toContain('does not work any more')
        ->and($open('?visit=guess')->body)->toContain('does not work any more')
        ->and($home->body)->toContain('Your balance')
        ->and($open("{$visit}&section=payments")->body)->toContain('A &lt;b&gt;pot')->toContain('$50.00')
        ->and($paid->body)->toContain('on its way')
        ->and($open("{$visit}&section=payouts-list")->body)->toContain('$12.50')
        ->and($refused->body)->toContain('does not allow this here')
        ->and($open("{$visit}&section=account-management")->body)->toContain('•••• 6789')
        ->and($edit->headers['Location'])->toStartWith("/setup/c/{$id}/");
});

it('shows a part of the dashboard in a frame', function () {
    $server = new Server;
    $id = askOnboarding($server, 'POST', '/_fake', [['connectAccount']], true)['result']['id'];
    $charge = json_decode($server->answer(new Request('POST', '/v1/payment_intents', ['authorization' => 'Bearer sk_test_seller', 'stripe-account' => $id, 'content-type' => 'application/x-www-form-urlencoded'], 'amount=5000&currency=usd&payment_method=pm_card_visa&allowed_payment_method_types[]=card&confirm=true'))->body, true)['latest_charge'];
    $secret = askOnboarding($server, 'POST', '/v1/account_sessions', ['account' => $id, 'components' => ['payments' => ['enabled' => 'true', 'features' => ['refund_management' => 'true']], 'payouts' => ['enabled' => 'false']]])['client_secret'];
    $frame = fn (string $component, ?array $form = null): Answer => $server->answer(new Request($form === null ? 'GET' : 'POST', "/connect/{$secret}/{$component}", $form === null ? [] : ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($form ?? [])));

    $payments = $frame('payments');
    $frame('payments', ['do' => 'refund', 'id' => $charge]);
    $script = $server->answer(new Request('GET', '/v1.0/connect.js'));

    expect($payments->headers['Content-Security-Policy'])->toContain('frame-ancestors *')
        ->and($payments->body)->toContain('Refund')
        ->and($frame('payments')->body)->toContain('refunded')
        ->and($frame('payouts')->body)->toContain('components[payouts][enabled]')
        ->and($frame('sales-robot')->status)->toBe(404)
        ->and($script->body)->toContain('window.StripeConnect')->not->toContain('__COMPONENTS__');
});

it('keeps what Stripe asks for later', function () {
    $server = new Server;
    $id = seller($server);
    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit'] + SELLER);
    $ask = fn (string $name) => askOnboarding($server, 'POST', '/_fake', [['connectedAccount', $id], ['needsInformation', $name]], true);
    $get = fn (): array => askOnboarding($server, 'GET', "/v1/accounts/{$id}");

    $ask('individual.id_number');
    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit', 'more' => ['individual.id_number' => 'AB123456C']]);
    $numbered = $get();
    $ask('individual.verification.document');
    $url = onboardingLink($server, $id);
    preg_match('/name="visit" value="(\w+)"/', openOnboarding($server, $url)()->body, $visit);
    $parts = ['do' => 'submit', 'visit' => $visit[1], 'more[individual.verification.document]"; filename="passport.png' => 'PICTURE'];
    $body = implode('', array_map(fn (string $name, string $value): string => "--x\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n", array_keys($parts), $parts))."--x--\r\n";
    $sent = $server->answer(new Request('POST', str_replace('http://127.0.0.1:12111', '', $url), ['content-type' => 'multipart/form-data; boundary=x'], $body));
    $account = $get();
    $file = $account['individual']['verification']['document']['front'];
    $contents = $server->answer(new Request('GET', "/v1/files/{$file}/contents", ['authorization' => 'Bearer sk_test_seller', 'stripe-account' => $id]));

    expect($numbered['individual']['id_number_provided'])->toBeTrue()
        ->and($sent->headers['Location'])->toBe('https://shop.example/back')
        ->and($account['charges_enabled'])->toBeTrue()
        ->and($contents->body)->toBe('PICTURE');
});

// https://docs.stripe.com/api/v2/core/accounts/create#v2_create_accounts-identity-business_details-id_numbers-type
it('keeps every number that Stripe asks for later, below v2 too', function (string $country, array $asked, array $company, array $person) {
    $server = new Server;
    $id = sellerBelowV2($server, ['identity' => ['country' => $country, 'entity_type' => 'company']]);
    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit', 'type' => 'company', 'company_name' => 'Rosen Ltd', 'address' => ['line1' => 'address_full_match', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701']] + SELLER);
    askOnboarding($server, 'POST', '/_fake', [['connectedAccount', $id], ['needsInformation', ...array_keys($asked)]], true);
    openOnboarding($server, onboardingLink($server, $id))(['do' => 'submit', 'more' => $asked]);
    $identity = askOnboarding($server, 'GET', "/v2/core/accounts/{$id}?include[0]=identity")['identity'];
    $representative = askOnboarding($server, 'GET', "/v2/core/accounts/{$id}/persons")['data'][0];

    expect(array_column($identity['business_details']['id_numbers'], 'type'))->toBe($company)
        ->and(array_column($representative['id_numbers'], 'type'))->toBe($person)
        ->and($identity['business_details']['id_numbers'][0] ?? [])->not->toHaveKey('value');
})->with([
    'Germany' => ['DE', ['company.tax_id' => 'HRB 1234', 'company.vat_id' => 'DE123456789', 'representative.id_number' => '12'], ['de_hrn', 'de_vat'], ['de_stn']],
    'the United States' => ['US', ['company.tax_id' => '000000000', 'representative.ssn_last_4' => '0000', 'representative.id_number' => '000000000'], ['us_ein'], ['us_ssn_last_4', 'us_ssn']],
    'Brazil' => ['BR', ['company.tax_id' => '1', 'representative.id_number' => '2'], ['br_cnpj'], ['br_cpf']],
    'Thailand' => ['TH', ['company.registration_number' => '1', 'representative.id_number' => '2', 'representative.id_number_secondary' => 'JT1'], ['th_crn'], ['th_pin', 'th_lc']],
]);
