<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;

/**
 * The parts of the dashboard that connect.js shows in a frame.
 *
 * https://docs.stripe.com/connect/supported-embedded-components
 */
final class SellerFrame
{
    public readonly Server $server;

    public readonly string $id;

    /** @param  array<string, list<string>>  $components  The features that are on, by component. */
    public function __construct(private readonly array $components)
    {
        $this->server = new Server;
        $this->id = $this->fake(['connectAccount'])['id'];
    }

    public function fake(array ...$steps): mixed
    {
        return $this->ask('POST', '/_fake', json_encode($steps), 'application/json', true)['result'];
    }

    public function post(string $path, array $params = [], bool $isOwn = false): array
    {
        return $this->ask('POST', "/v1/{$path}", http_build_query($params), isOwn: $isOwn);
    }

    public function get(string $path): array
    {
        return $this->ask('GET', "/v1/{$path}");
    }

    private function ask(string $method, string $path, string $body = '', string $type = 'application/x-www-form-urlencoded', bool $isOwn = false): array
    {
        $answer = $this->server->answer(new Request($method, $path, ['authorization' => 'Bearer sk_test_seller', 'content-type' => $type] + ($isOwn ? [] : ['stripe-account' => $this->id]), $body));
        expect($answer->status)->toBe(200, $answer->body);

        return json_decode($answer->body, true);
    }

    public function pay(int $amount, string $card = 'pm_card_visa'): array
    {
        return $this->post('payment_intents', ['amount' => $amount, 'currency' => 'usd', 'payment_method' => $card, 'allowed_payment_method_types' => ['card'], 'confirm' => 'true', 'description' => 'A "big" pot, blue']);
    }

    public function open(string $component, array $settings = [], ?array $form = null): Answer
    {
        // A session ends after an hour, so each page has a new one.
        $components = array_map(fn (array $features): array => ['enabled' => 'true'] + ($features === [] ? [] : ['features' => array_fill_keys($features, 'true')]), $this->components);
        if (isset($components['financial_account']['features'])) { // On by default.
            $components['financial_account']['features'] += ['external_account_collection' => 'false'];
        }
        $secret = $this->post('account_sessions', ['account' => $this->id, 'components' => $components], isOwn: true)['client_secret'];

        return $this->server->answer(new Request($form === null ? 'GET' : 'POST', "/connect/{$secret}/{$component}".($settings === [] ? '' : '?'.http_build_query($settings)), $form === null ? [] : ['content-type' => 'application/x-www-form-urlencoded'], http_build_query($form ?? [])));
    }

    /** What the page tells connect.js. */
    public static function told(Answer $page): array
    {
        preg_match_all('/data-tell="([^"]+)"/', $page->body, $match);

        return array_map(fn (string $told): array => json_decode(html_entity_decode($told, ENT_QUOTES), true), $match[1]);
    }
}

const SELLER_HOME = ['country' => 'US', 'line1' => '1 Main St', 'city' => 'Austin', 'state' => 'TX', 'postal_code' => '78701'];

it('reports what happened to the balance', function () {
    $frame = new SellerFrame(['balance_report' => []]);
    $frame->pay(5000);
    $frame->post('refunds', ['payment_intent' => $frame->pay(2000)['id'], 'amount' => 500]);

    $page = $frame->open('balance-report');
    $list = $frame->open('balance-report', ['file' => 'activity-itemized']);
    $sums = $frame->open('balance-report', ['file' => 'balance-summary-summary']);

    expect($page->body)->toContain('Charges (2)')->toContain('Refunds (1)')->toContain('Total (3)')->toContain('$65.00')
        ->and($list->headers['Content-Type'])->toStartWith('text/csv')
        ->and($list->body)->toContain('"A ""big"" pot, blue"')
        ->and(substr_count($list->body, "\n"))->toBe(4)
        ->and($sums->body)->toContain("starting_balance,usd,0.00\n")->toContain("ending_balance,usd,65.00\n")
        ->and($frame->open('balance-report', ['from' => '2001-01-01', 'until' => '2001-01-31', 'zone' => 'Europe/London'])->body)->toContain('There is nothing in this period.')
        ->and($frame->open('balance-report', ['from' => 'x<b>', 'zone' => '<b>'])->status)->toBe(200);
});

it('explains automatic payouts, and nothing without them', function () {
    $frame = new SellerFrame(['payout_reconciliation_report' => []]);
    $frame->pay(5000);
    $waiting = $frame->open('payout-reconciliation-report');
    $frame->fake(['paysOutAutomatically', $frame->id]);
    $frame->fake(['timePasses', '10 days']);
    $payout = $frame->open('payout-reconciliation-report');
    $frame->post("accounts/{$frame->id}", ['settings' => ['payouts' => ['schedule' => ['interval' => 'manual']]]], isOwn: true);

    expect(SellerFrame::told($waiting))->toBe([['event' => 'OnReportAvailabilityLoaded', 'value' => ['isReportAvailable' => true]]])
        ->and($waiting->body)->toContain('Ending balance reconciliation')->toContain('Charges (1)')
        ->and($payout->body)->toMatch('/Payout reconciliation.*Charges \(1\).*Ending balance reconciliation.*There is nothing/s')
        ->and(SellerFrame::told($frame->open('payout-reconciliation-report')))->toBe([['event' => 'OnReportAvailabilityLoaded', 'value' => ['isReportAvailable' => false]], ['event' => 'nothing']]);
});

it('filters the payments that it shows', function (array $filters, bool $hasSmall, bool $hasLarge) {
    $frame = new SellerFrame(['payments' => []]);
    $frame->pay(2000);
    $frame->post('refunds', ['payment_intent' => $frame->pay(5000)['id']]);
    $body = $frame->open('payments', ['DefaultFilters' => json_encode($filters)])->body;

    expect([str_contains($body, '$20.00'), str_contains($body, '$50.00')])->toBe([$hasSmall, $hasLarge]);
})->with([
    'by amount' => [['amount' => ['greaterThan' => 2000]], false, true],
    'between' => [['amount' => ['between' => ['lowerBound' => 2000, 'upperBound' => 4000]]], true, false],
    'by state' => [['status' => ['refunded', 'failed']], false, true],
    'successful' => [['status' => ['successful']], true, false],
    'by date' => [['date' => ['before' => '2001-01-01T00:00:00.000Z']], false, false],
    'by method' => [['paymentMethod' => 'klarna'], false, false],
    'card, after a date' => [['paymentMethod' => 'card', 'date' => ['after' => '2001-01-01T00:00:00.000Z']], true, true],
]);

it('draws a chart of the volume', function () {
    $frame = new SellerFrame(['reporting_chart' => []]);
    $empty = $frame->open('reporting-chart', ['ReportName' => 'net_volume']);
    $frame->post('refunds', ['payment_intent' => $frame->pay(5000)['id'], 'amount' => 1000]);

    expect($empty->body)->toContain('There are no payments in this period yet.')
        ->and($frame->open('reporting-chart')->body)->toContain('setReportName()')
        ->and($frame->open('reporting-chart', ['ReportName' => 'gross_volume'])->body)->toContain('<p class="big">$50.00</p>')
        ->and($frame->open('reporting-chart', ['ReportName' => 'net_volume', 'IntervalType' => 'month', 'Height' => '320px'])->body)->toContain('<p class="big">$40.00</p>')->toContain('height:140px')
        ->and($frame->open('reporting-chart', ['ReportName' => 'net_volume', 'IntervalEnd' => '2001-01-01T00:00:00.000Z'])->body)->toContain('There are no payments in this period yet.')
        ->and($frame->open('reporting-chart', ['ReportName' => 'net_volume', 'IntervalStart' => '1970-01-01T00:00:00.000Z', 'IntervalType' => 'day'])->status)->toBe(200);
});

it('has no tax documents before a month with fees is over', function () {
    $frame = new SellerFrame(['documents' => []]);

    expect($frame->open('documents')->body)->toContain('There are no documents yet.');
});

it('offers an instant payout only when there is money', function () {
    $frame = new SellerFrame(['instant_payouts_promotion' => ['instant_payouts']]);
    $empty = $frame->open('instant-payouts-promotion');
    $frame->pay(7000, 'pm_card_bypassPending');
    $offer = $frame->open('instant-payouts-promotion');
    $paid = $frame->open('instant-payouts-promotion', form: ['do' => 'instant', 'currency' => 'usd']);
    $payout = $frame->get('payouts')['data'][0];

    expect(SellerFrame::told($empty))->toBe([['event' => 'OnInstantPayoutsPromotionLoaded', 'value' => ['promotionShown' => false]], ['event' => 'nothing']])
        ->and($offer->body)->toContain('$70.00')
        ->and(SellerFrame::told($paid)[0])->toBe(['event' => 'OnInstantPayoutCreated', 'value' => ['payoutId' => $payout['id']]])
        ->and([$payout['amount'], $payout['method']])->toBe([7000, 'instant']);
});

it('sends money from a financial account', function () {
    $frame = new SellerFrame(['financial_account' => ['send_money', 'transfer_balance'], 'financial_account_transactions' => []]);
    $asked = ['requested' => 'true'];
    $id = $frame->post('treasury/financial_accounts', ['supported_currencies' => ['usd'], 'features' => ['financial_addresses' => ['aba' => $asked], 'outbound_payments' => ['ach' => $asked], 'outbound_transfers' => ['ach' => $asked]]])['id'];
    $frame->post('test_helpers/treasury/received_credits', ['amount' => 10000, 'currency' => 'usd', 'financial_account' => $id, 'network' => 'ach']);
    $about = ['FinancialAccount' => $id];

    $sent = $frame->open('financial-account', $about, ['do' => 'send', 'name' => 'Ada', 'routing_number' => '110000000', 'account_number' => '000123456789', 'amount' => '25.50', 'network' => 'ach']);
    $moved = $frame->open('financial-account', $about, ['do' => 'transfer', 'amount' => '10']);
    $tooMuch = $frame->open('financial-account', $about, ['do' => 'transfer', 'amount' => '1000']);

    expect($sent->body)->toContain('Your payment is on its way.')->toContain('$74.50')
        ->and($moved->body)->toContain('on its way to your bank account')->toContain('$64.50')
        ->and($tooMuch->body)->toContain('role="alert"')
        ->and($frame->open('financial-account-transactions', $about)->body)->toContain('-$25.50')->toContain('-$10.00')->toContain('$100.00')
        ->and(SellerFrame::told($frame->open('financial-account', ['FinancialAccount' => 'fa_none']))[0])->toHaveKey('error');
});

it('issues, limits and freezes cards', function () {
    $frame = new SellerFrame(['issuing_cards_list' => ['card_management', 'cardholder_management', 'spend_control_management', 'card_spend_dispute_management'], 'issuing_card' => []]);
    $list = fn (?array $form = null, array $settings = []) => $frame->open('issuing-cards-list', $settings, $form);
    $list(['do' => 'holder', 'name' => 'Ada <b>', 'address' => SELLER_HOME]);
    $holder = $frame->get('issuing/cardholders')['data'][0];
    $frame->post("issuing/cardholders/{$holder['id']}", ['individual' => ['first_name' => 'Ada', 'last_name' => 'B', 'card_issuing' => ['user_terms_acceptance' => ['date' => 1, 'ip' => '127.0.0.1']], 'dob' => ['day' => 1, 'month' => 1, 'year' => 1990]]]);
    $made = $list(['do' => 'issue', 'cardholder' => $holder['id'], 'currency' => 'usd']);
    $id = $frame->get('issuing/cards')['data'][0]['id'];
    $list(['do' => 'limit', 'id' => $id, 'amount' => '120', 'interval' => 'monthly']);
    $limited = $frame->get("issuing/cards/{$id}")['spending_controls']['spending_limits'];
    $frame->post('topups', ['amount' => 10000, 'currency' => 'usd', 'destination_balance' => 'issuing']);
    $frame->fake(['timePasses', '10 days']);
    $frame->post('test_helpers/issuing/transactions/create_force_capture', ['card' => $id, 'amount' => 900, 'currency' => 'usd']);
    $purchase = $frame->get('issuing/transactions')['data'][0]['id'];
    $disputed = array_map(fn (string $reason): string => $list(['do' => 'dispute', 'id' => $purchase, 'reason' => $reason, 'explanation' => 'Late'], ['card' => $id])->body, ['nonsense', 'not_received', 'fraudulent']);
    $list(['do' => 'status', 'id' => $id, 'status' => 'inactive']);

    expect($made->body)->toContain('is ready')->toContain('Ada &lt;b&gt;')
        ->and(array_column($limited, 'amount', 'interval'))->toMatchArray(['monthly' => 12000])
        ->and($disputed[0])->toContain('Choose why you dispute it.')
        ->and($disputed[1])->toContain('Your dispute was sent.')->toContain('You disputed this.')
        ->and($disputed[2])->toContain('already been disputed')
        ->and($frame->get('issuing/disputes')['data'][0]['status'])->toBe('submitted')
        ->and($frame->get("issuing/cards/{$id}")['status'])->toBe('inactive')
        ->and($frame->open('issuing-card', ['DefaultCard' => $id, 'ShowSpendControls' => 'true'])->body)->toContain('Spending limits')->toContain('$120.00')->not->toContain('Set this limit')
        ->and($frame->open('issuing-card', form: ['do' => 'status', 'id' => $id, 'status' => 'active'])->body)->toContain('features[card_management]');
});

// https://docs.stripe.com/connect/supported-embedded-components/issuing-card#sensitive-data-display
it('shows the number of a card with an ephemeral key only', function () {
    $frame = new SellerFrame(['issuing_card' => []]);
    $holder = $frame->post('issuing/cardholders', ['type' => 'company', 'name' => 'Pots', 'billing' => ['address' => SELLER_HOME]])['id'];
    $id = $frame->post('issuing/cards', ['cardholder' => $holder, 'currency' => 'usd', 'type' => 'virtual'])['id'];
    $key = $frame->post('ephemeral_keys', ['issuing_card' => $id, 'nonce' => 'ephkn_1'])['secret'];
    $numbers = fn (string $secret, string $nonce): string => $frame->open('issuing-card', form: ['do' => 'numbers', 'id' => $id, 'secret' => $secret, 'nonce' => $nonce])->body;

    expect($numbers($key, 'ephkn_1'))->toContain('Security code')->toContain('Card number')
        ->and($numbers($key, 'ephkn_2'))->not->toContain('Security code')
        ->and($numbers('ek_test_guess', 'ephkn_1'))->not->toContain('Security code');
});

it('saves the payment methods, and asks for what they need', function () {
    $frame = new SellerFrame(['payment_method_settings' => []]);
    $page = $frame->open('payment-method-settings');
    $saved = $frame->open('payment-method-settings', form: ['do' => 'methods', 'on' => ['card' => '1', 'klarna' => '1']]);
    $configuration = $frame->get('payment_method_configurations')['data'][0];

    expect($page->body)->toContain('name="on[klarna]" value="1"><span>Klarna')->toContain('name="on[card]" value="1" checked')
        ->and($saved->body)->toContain('were saved')
        ->and([$configuration['card']['display_preference']['value'], $configuration['klarna']['display_preference']['value'], $configuration['link']['display_preference']['value']])->toBe(['on', 'on', 'off'])
        ->and($frame->get("accounts/{$frame->id}")['capabilities'])->toHaveKey('klarna_payments')
        ->and($frame->open('payment-method-settings', ['PaymentMethodConfiguration' => $configuration['id']], ['do' => 'methods', 'on' => ['card' => '1', 'klarna' => '1']])->body)->toContain('Nothing has changed.');
});

it('sets up taxes', function () {
    $frame = new SellerFrame(['tax_settings' => [], 'tax_registrations' => []]);
    $offered = ['DisplayHeadOfficeCountries' => 'US,GB', 'HideProductTaxCodeSelector' => 'true'];
    $page = $frame->open('tax-settings', $offered);
    $wrong = $frame->open('tax-settings', $offered, ['do' => 'tax', 'address' => ['country' => 'FR'] + SELLER_HOME]);
    $saved = $frame->open('tax-settings', form: ['do' => 'tax', 'address' => SELLER_HOME, 'tax_code' => 'txcd_20030000', 'tax_behavior' => 'inclusive']);
    $settings = $frame->get('tax/settings');
    $register = fn (array $form) => $frame->open('tax-registrations', form: ['do' => 'register'] + $form);
    $texas = $register(['country' => 'US', 'state' => 'tx']);
    $pages = array_map(fn (array $form): string => $register($form)->body, [['country' => 'US'], ['country' => 'GB', 'kind' => 'ioss'], ['country' => 'FR'], ['country' => 'IE', 'kind' => 'oss_union'], ['country' => 'CA', 'state' => 'BC'], ['country' => 'MX']]);
    $all = $frame->get('tax/registrations')['data'];
    $first = SellerFrame::told($texas)[0]['value']['id'];
    $ended = $frame->open('tax-registrations', form: ['do' => 'end', 'id' => $first]);

    expect($page->body)->toContain('value="GB"')->not->toContain('value="FR"')->not->toContain('What you sell most')
        ->and($wrong->body)->toContain('Choose one of the countries.')
        ->and(SellerFrame::told($saved)[0]['event'])->toBe('OnTaxSettingsUpdated')
        ->and([$settings['status'], $settings['defaults']['tax_code'], $settings['defaults']['tax_behavior'], $settings['head_office']['address']['city']])->toBe(['active', 'txcd_20030000', 'inclusive', 'Austin'])
        ->and($pages[0])->toContain('Type the state')
        ->and($pages[1])->toContain('does not have this kind')
        ->and(array_column($all, 'country'))->toEqualCanonicalizing(['US', 'FR', 'IE', 'CA', 'MX'])
        ->and(SellerFrame::told($ended)[0])->toBe(['event' => 'OnAfterTaxRegistrationExpired', 'value' => ['id' => $first]])
        ->and($frame->get("tax/registrations/{$first}")['status'])->toBe('expired');
});

it('sells card readers and follows the orders', function () {
    $frame = new SellerFrame(['terminal_hardware_shop' => [], 'terminal_hardware_orders' => []]);
    $buy = fn (array $form): Answer => $frame->open('terminal-hardware-shop', form: $form + ['do' => 'buy', 'items' => ['reader_m2' => 2], 'name' => 'Ada', 'address' => SELLER_HOME, 'number' => '4242 4242 4242 4242', 'expiry' => '12/40', 'cvc' => '123']);
    $refusals = [$buy(['items' => []])->body, $buy(['name' => ''])->body, $buy(['number' => '4000000000000002'])->body];
    $none = $frame->open('terminal-hardware-orders');
    $bought = $buy([]);
    preg_match('/order (thor_\w+)/', $bought->body, $match);
    $orders = fn (?array $form = null): string => $frame->open('terminal-hardware-orders', ['order' => $match[1]], $form)->body;
    $new = $orders();
    $early = $orders(['do' => 'return', 'id' => $match[1], 'why' => 'Broken']);

    expect($refusals[0])->toContain('Choose at least one reader.')
        ->and($refusals[1])->toContain('Fill in the name')
        ->and($refusals[2])->toContain('declined')
        ->and($none->body)->toContain('There are no orders.')
        ->and(SellerFrame::told($bought))->toBe([['event' => 'OnCheckoutFinished', 'value' => null]])
        ->and($frame->open('terminal-hardware-orders')->body)->toContain('$118.00')
        ->and($new)->toContain('Being prepared')->not->toContain('Tracking number')
        ->and($early)->toContain('not possible');

    $frame->fake(['timePasses', '2 days']);
    $sent = $orders();
    $frame->fake(['timePasses', '5 days']);
    $claimed = $orders(['do' => 'return', 'id' => $match[1], 'why' => 'Broken']);
    expect($sent)->toContain('On its way')->toContain('Tracking number')
        ->and($claimed)->toContain('Your return has started.')->toContain('Broken')
        ->and($frame->open('terminal-hardware-orders', ['state' => 'shipped'])->body)->toContain('There are no orders.');
});
