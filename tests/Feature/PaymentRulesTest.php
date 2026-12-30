<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\ApiErrorException;
use Stripe\Invoice;
use Stripe\PaymentIntent;
use Stripe\SetupIntent;
use Stripe\Subscription;

/*
 * Smaller rules about payments, mandates and bank transfers. tests/Contract compares most of them with Stripe.
 */

beforeEach(function (): void {
    $this->fake = StripeFake::install();
});

const AGREES_ONLINE = ['mandate_data' => ['customer_acceptance' => ['type' => 'online', 'online' => ['ip_address' => '127.0.0.1', 'user_agent' => 'Safari']]]];

const FROM_BANK = ['customer_balance' => ['funding_type' => 'bank_transfer', 'bank_transfer' => ['type' => 'gb_bank_transfer']]];

/** @param  array<string, mixed>  $extra */
function triedBy(string $type, array $extra = [], string $currency = 'eur'): PaymentIntent
{
    return stripe()->paymentIntents->create($extra + ['amount' => 2000, 'currency' => $currency] + methodTypes($type));
}

/** @return array<string, mixed> */
function byData(string $type, array $data = []): array
{
    return ['confirm' => true, 'return_url' => 'https://example.com', 'payment_method_data' => $data + ['type' => $type]];
}

/**
 * What waits for the cash of a customer, in the order in which it is made.
 *
 * @param  list<array{string, int, int}>  $all  A payment ("p") or an invoice ("i"), its amount and in how many days it is due.
 * @return array<string, PaymentIntent|Invoice>
 */
function waitingForCash(string $customer, array $all): array
{
    $made = [];
    foreach ($all as [$kind, $amount, $days]) {
        if ($kind === 'p') {
            $made[] = triedBy('customer_balance', ['amount' => $amount, 'customer' => $customer, 'confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'], 'payment_method_options' => FROM_BANK], 'gbp');

            continue;
        }
        $invoice = stripe()->invoices->create(['customer' => $customer, 'currency' => 'gbp', 'collection_method' => 'send_invoice', 'days_until_due' => $days, 'payment_settings' => ['payment_method_types' => ['customer_balance'], 'payment_method_options' => FROM_BANK]]);
        stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'amount' => $amount, 'currency' => 'gbp']);
        $made[] = stripe()->invoices->finalizeInvoice($invoice->id);
    }

    return $made;
}

// https://docs.stripe.com/payments/customer-balance/reconciliation#automatic-cash-reconciliation
it('gives a bank transfer to what waits for it as Stripe does', function (array $all, int $sent, ?int $named, array $left): void {
    $made = waitingForCash($customer = customer(), $all);
    $reference = $named === null ? null : ($made[$named] instanceof Invoice ? $made[$named]->number : $made[$named]->next_action->display_bank_transfer_instructions->reference);
    stripe()->testHelpers->customers->fundCashBalance($customer, ['amount' => $sent, 'currency' => 'gbp'] + ($reference === null ? [] : ['reference' => $reference]));
    $still = array_map(fn (PaymentIntent|Invoice $one): int => $one instanceof Invoice
        ? stripe()->invoices->retrieve($one->id)->amount_remaining
        : stripe()->paymentIntents->retrieve($one->id)->next_action?->display_bank_transfer_instructions->amount_remaining ?? 0, $made);

    expect([...$still, stripe()->customers->retrieveCashBalance($customer)->available?->gbp ?? 0])->toBe($left);
})->with([
    // What each of them still needs, and what is left in the balance.
    'the one with the exact amount' => [[['p', 1000, 0], ['p', 2000, 0], ['p', 3000, 0]], 2000, null, [1000, 0, 3000, 0]],
    'two that need it together' => [[['p', 1000, 0], ['p', 2500, 0], ['p', 3000, 0]], 4000, null, [0, 2500, 0, 0]],
    'the oldest of the same amount' => [[['p', 2000, 0], ['p', 2000, 0]], 2000, null, [0, 2000, 0]],
    'the oldest in part' => [[['p', 1000, 0], ['p', 2000, 0]], 500, null, [500, 2000, 0]],
    'the oldest first, and then the next' => [[['p', 1000, 0], ['p', 2000, 0]], 1500, null, [0, 1500, 0]],
    'all of them' => [[['p', 1000, 0], ['p', 2000, 0]], 3500, null, [0, 0, 500]],
    'the payment that the reference names' => [[['p', 1000, 0], ['p', 2000, 0]], 1000, 1, [1000, 1000, 0]],
    'an invoice and a payment together' => [[['p', 1000, 0], ['i', 2000, 5]], 3000, null, [0, 0, 0]],
    'an invoice before a payment' => [[['p', 1000, 0], ['i', 1000, 5]], 1000, null, [1000, 0, 0]],
    'the invoice that is due first' => [[['i', 1000, 9], ['i', 2000, 3], ['p', 500, 0]], 2700, null, [1000, 0, 0, 200]],
    'no part of an invoice' => [[['i', 3000, 5], ['i', 1000, 9], ['p', 500, 0]], 1200, null, [3000, 0, 300, 0]],
    'the invoice that the reference names' => [[['i', 1000, 3], ['i', 1000, 9]], 1000, 1, [1000, 0, 0]],
    'another one when it is too little for that invoice' => [[['i', 3000, 3], ['i', 1000, 9]], 1500, 0, [3000, 0, 500]],
    'invoices rather than payments' => [[['p', 1000, 0], ['p', 2000, 0], ['i', 1000, 5], ['i', 2000, 6]], 3000, null, [1000, 2000, 0, 0, 0]],
]);

// Checked in Stripe test mode on 2026-12-30.
it('refuses what Stripe refuses about payments', function (Closure $call, array $refused): void {
    expect(refusal($call))->toBe($refused);
})->with([
    'an unknown currency' => [fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'xyz']), [400, null, 'currency']],
    'an unknown payment method' => [fn () => stripe()->paymentIntents->create(confirmed('pm_nope')), [400, 'resource_missing', 'payment_method']],
    'a payment method of an unknown type' => [fn () => stripe()->paymentMethods->create(['type' => 'nope']), [400, null, 'type']],
    'a mandate that does not exist' => [fn () => stripe()->paymentIntents->create(confirmed(extra: ['mandate' => 'mandate_nope'])), [400, 'resource_missing', 'mandate']],
    'an unknown token' => [fn () => stripe()->paymentMethods->create(['type' => 'card', 'card' => ['token' => 'tok_nope']]), [400, null, 'token']],
    'no action with the methods of the account' => [fn () => stripe()->paymentIntents->create(confirmed(extra: ['error_on_requires_action' => true])), [400, null, null]],
    'cash without the customer' => [fn () => triedBy('customer_balance', ['confirm' => true, 'payment_method_data' => ['type' => 'customer_balance'], 'off_session' => true, 'customer' => customer(), 'payment_method_options' => FROM_BANK], 'gbp'), [400, null, null]],
    'a customer whose default card is none' => [fn () => stripe()->customers->create(['invoice_settings' => ['default_payment_method' => 'pm_nope']]), [400, 'resource_missing', 'invoice_settings[default_payment_method]']],
    'a mandate for later invoices in a payment' => [fn () => triedBy('acss_debit', ['payment_method_options' => ['acss_debit' => ['mandate_options' => ['default_for' => ['invoice', 'subscription'], 'transaction_type' => 'personal']]]], 'cad'), [400, 'parameter_unknown', 'default_for']],
    'a mandate for invoices only' => [fn () => canadianSetup(['default_for' => ['invoice']]), [400, null, null]],
    'a mandate for later invoices with a schedule' => [fn () => canadianSetup(['default_for' => ['invoice', 'subscription'], 'payment_schedule' => 'sporadic']), [400, null, null]],
    'a mandate for something else' => [fn () => canadianSetup(['default_for' => ['nope']]), [400, null, 'payment_method_options[acss_debit][mandate_options][default_for][0]']],
]);

it('fails instead of waiting for the customer when the request says so', function (): void {
    $error = thrownBy(fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_threeDSecure2Required', 'error_on_requires_action' => true] + methodTypes('card')));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->payment_intent->status])->toBe([402, 'authentication_required', 'requires_payment_method']);
});

it('confirms a payment again while it waits', function (): void {
    $first = triedBy('eps', byData('eps'));
    $again = stripe()->paymentIntents->confirm($first->id, ['return_url' => 'https://example.com/again']);

    expect([$again->status, $again->next_action->redirect_to_url->return_url])->toBe(['requires_action', 'https://example.com/again'])
        ->and(array_filter($this->fake->events(), fn ($event): bool => $event->type === 'payment_intent.requires_action'))->toHaveCount(2);

    if (Version::isBefore('2025-03-31.basil')) { // It keeps the page of the first request.
        expect(stripe()->paymentIntents->confirm($first->id)->next_action->redirect_to_url->return_url)->toBe('https://example.com/again')
            ->and(array_filter($this->fake->events(), fn ($event): bool => $event->type === 'payment_intent.requires_action'))->toHaveCount(2);

        return;
    }
    expect(refusal(fn () => stripe()->paymentIntents->confirm($first->id)))->toBe([400, null, null])
        ->and(stripe()->paymentIntents->retrieve($first->id)->status)->toBe('requires_confirmation');
});

/** @param  array<string, mixed>  $mandate */
function canadianSetup(array $mandate, ?string $customer = null): SetupIntent
{
    return stripe()->setupIntents->create(AGREES_ONLINE + ['customer' => $customer ?? customer(), 'confirm' => true, 'payment_method' => 'pm_acssDebit_success', 'payment_method_options' => ['acss_debit' => ['currency' => 'cad', 'mandate_options' => $mandate + ['transaction_type' => 'personal']]]] + methodTypes('acss_debit'));
}

// https://docs.stripe.com/api/mandates
it('shows what a customer agreed to', function (): void {
    $setup = stripe()->setupIntents->create(AGREES_ONLINE + ['customer' => customer(), 'confirm' => true, 'payment_method' => 'pm_usBankAccount_success'] + methodTypes('us_bank_account'));
    $mandate = stripe()->mandates->retrieve($setup->mandate, ['expand' => ['payment_method']]);
    $once = stripe()->paymentIntents->create(AGREES_ONLINE + ['amount' => 2000, 'currency' => 'eur', 'confirm' => true, 'payment_method' => 'pm_sepaDebit_success_de', 'expand' => ['latest_charge']] + methodTypes('sepa_debit'));
    $single = stripe()->mandates->retrieve($once->latest_charge->payment_method_details->sepa_debit->mandate);

    expect([$mandate->status, $mandate->type, $mandate->payment_method->id, $mandate->customer_acceptance->online->user_agent])->toBe(['active', 'multi_use', $setup->payment_method, 'Safari'])
        ->and([$single->type, $single->single_use->amount, $single->payment_method_details->type])->toBe(['single_use', 2000, 'sepa_debit'])
        ->and(refusal(fn () => stripe()->mandates->retrieve('mandate_nope')))->toBe([404, 'resource_missing', 'mandate']);

    stripe()->paymentMethods->detach($setup->payment_method);
    expect(stripe()->mandates->retrieve($setup->mandate)->status)->toBe('inactive');
});

// https://docs.stripe.com/payments/sofort Stripe has discontinued it, and its test mode answers so. Checked on 2026-12-30.
it('fails every payment by sofort', function (): void {
    $error = thrownBy(fn () => triedBy('sofort', byData('sofort', ['sofort' => ['country' => 'DE']])));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()->payment_intent->status])->toBe([402, 'payment_method_not_available', 'requires_payment_method'])
        ->and(stripe()->paymentMethods->create(['type' => 'giropay', 'billing_details' => ['name' => 'Ada']])->type)->toBe('giropay');
});

// https://docs.stripe.com/payments/payto/set-up-future-payments
it('keeps to the limit of a PayTo mandate', function (): void {
    $setup = stripe()->setupIntents->create(AGREES_ONLINE + ['customer' => $customer = customer(), 'confirm' => true, 'payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'ada+succeed@example.com'], 'billing_details' => ['name' => 'Ada']], 'payment_method_options' => ['payto' => ['mandate_options' => ['amount' => 1500]]]] + methodTypes('payto'));
    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $pay = fn (int $amount): PaymentIntent => triedBy('payto', ['amount' => $amount, 'customer' => $customer, 'payment_method' => $setup->payment_method, 'confirm' => true, 'off_session' => true], 'aud');

    expect(stripe()->mandates->retrieve($setup->mandate)->payment_method_details->payto->amount)->toBe(1500)
        ->and($pay(1500)->status)->toBeIn(['processing', 'succeeded'])
        ->and(thrownBy(fn () => $pay(1501)))->toBeInstanceOf(ApiErrorException::class);
})->skip(fn () => Version::isBefore('2026-02-25.clover'), 'Older versions do not know PayTo.');

// Checked in Stripe test mode on 2026-12-30 with the PayIDs. The accounts follow https://docs.stripe.com/payments/payto/accept-a-payment?payment-ui=direct-api#web-test-integration
it('fails payments and setups by PayTo as their PayID says', function (array $account, string $code, array $sent): void {
    $data = AGREES_ONLINE + ['confirm' => true, 'payment_method_data' => ['type' => 'payto', 'payto' => $account, 'billing_details' => ['name' => 'Ada']]] + methodTypes('payto');
    $payment = stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'aud'] + $data);
    $events = listenTo(fn () => $this->fake->browser($payment->id)->failsAuthentication());
    $setup = stripe()->setupIntents->create($data);
    $this->fake->browserSetup($setup->id)->failsAuthentication();

    $failed = stripe()->paymentIntents->retrieve($payment->id, ['expand' => ['latest_charge']]);
    expect([$failed->status, $failed->last_payment_error->code, $failed->last_payment_error->decline_code])->toBe(['requires_payment_method', $code, 'generic_decline'])
        ->and(stripe()->mandates->retrieve($failed->latest_charge->payment_method_details->payto->mandate)->status)->toBe('inactive')
        ->and(stripe()->setupIntents->retrieve($setup->id)->last_setup_error->code)->toBe($code)
        ->and(stripe()->mandates->retrieve($setup->mandate)->status)->toBe('inactive')
        ->and($events)->toBe($sent);
})->with([
    'declined' => [['pay_id' => 'ada+decline@example.com'], 'payment_method_customer_decline', ['mandate.updated', 'payment_intent.payment_failed', 'charge.failed']],
    'expired' => [['pay_id' => 'ada+expire@example.com'], 'payment_method_provider_timeout', ['mandate.updated', 'payment_intent.payment_failed', 'charge.failed']],
    'too little money' => [['bsb_number' => '000000', 'account_number' => '222222227'], 'insufficient_funds', ['mandate.updated', 'payment_intent.processing', 'charge.pending', 'payment_intent.payment_failed', 'charge.failed']],
])->skip(fn () => Version::isBefore('2026-02-25.clover'), 'Older versions do not know PayTo.');

// Checked in Stripe test mode on 2026-12-30.
it('ends a mandate of PayTo a minute after the customer agreed with the PayID for that', function (): void {
    $setup = stripe()->setupIntents->create(AGREES_ONLINE + ['customer' => $customer = customer(), 'confirm' => true, 'payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'ada+revoke@example.com'], 'billing_details' => ['name' => 'Ada']]] + methodTypes('payto'));
    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $pay = fn () => stripe()->paymentIntents->create(['amount' => 2000, 'currency' => 'aud', 'customer' => $customer, 'confirm' => true, 'off_session' => true, 'payment_method' => $setup->payment_method] + methodTypes('payto'))->status;
    expect($pay())->toBe('processing');

    expect(listenTo(fn () => $this->fake->timePasses('1 minute')))->toContain('mandate.updated')
        ->and(stripe()->mandates->retrieve($setup->mandate)->status)->toBe('inactive')
        ->and(refusal($pay))->toBe([400, null, null])
        ->and(listenTo(fn () => $this->fake->timePasses('1 hour')))->not->toContain('mandate.updated');
})->skip(fn () => Version::isBefore('2026-02-25.clover'), 'Older versions do not know PayTo.');

// Checked in Stripe test mode on 2026-12-30.
it('ends a subscription whose renewal is above the limit of a PayTo mandate', function (): void {
    $setup = stripe()->setupIntents->create(AGREES_ONLINE + ['customer' => $customer = customer(), 'confirm' => true, 'payment_method_data' => ['type' => 'payto', 'payto' => ['pay_id' => 'ada+succeed@example.com'], 'billing_details' => ['name' => 'Ada']], 'payment_method_options' => ['payto' => ['mandate_options' => ['amount' => 1500]]]] + methodTypes('payto'));
    $this->fake->browserSetup($setup->id)->completesAuthentication();
    $price = stripe()->prices->create(['currency' => 'aud', 'unit_amount' => 2000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Mugs']])->id;
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => $setup->payment_method, 'trial_period_days' => 7, 'items' => [['price' => $price]]]);
    $this->fake->subscription($subscription->id)->trialEnds();

    $ended = stripe()->subscriptions->retrieve($subscription->id, ['expand' => ['latest_invoice']]);
    expect([$ended->status, $ended->cancellation_details->reason, $ended->latest_invoice->status, $ended->latest_invoice->attempt_count])->toBe(['canceled', 'payment_failed', 'open', 0]);
})->skip(fn () => Version::isBefore('2026-02-25.clover'), 'Older versions do not know PayTo.');

// https://docs.stripe.com/payments/stablecoin-payments/set-up-future-payments
it('charges a saved crypto wallet later', function (): void {
    $first = triedBy('crypto', AGREES_ONLINE + byData('crypto') + ['customer' => $customer = customer(), 'setup_future_usage' => 'off_session'], 'usd');
    $this->fake->browser($first->id)->completesAuthentication();

    expect(triedBy('crypto', ['customer' => $customer, 'payment_method' => $first->payment_method, 'confirm' => true, 'off_session' => true], 'usd')->status)->toBe('succeeded');
})->skip(fn () => Version::isBefore('2025-08-27.basil'), 'Older versions do not know crypto.');

// https://docs.stripe.com/billing/subscriptions/boleto
it('sends a new voucher for every period paid by Boleto', function (): void {
    $customer = customer();
    $method = stripe()->paymentMethods->create(['type' => 'boleto', 'boleto' => ['tax_id' => '000.000.000-00'], 'billing_details' => ['name' => 'Ada', 'email' => 'ada@example.com', 'address' => ['line1' => 'Rua 1', 'city' => 'Rio', 'state' => 'RJ', 'postal_code' => '01000-000', 'country' => 'BR']]])->id;
    stripe()->paymentMethods->attach($method, ['customer' => $customer]);
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => $method, 'items' => [['price' => monthly(currency: 'brl')]], 'off_session' => true]);
    expect($subscription->status)->toBe('incomplete');
    $this->fake->browser(paymentOf($subscription)->id)->completesAuthentication();
    expect(again($subscription)->status)->toBe('active');

    $this->fake->subscription($subscription->id)->renews();
    expect([again($subscription)->status, paymentOf(again($subscription))->status])->toBe(['past_due', 'requires_action']);
});

/** @param  array<string, mixed>  $extra */
function canadianPlan(string $customer, string $method, array $extra = []): Subscription
{
    return stripe()->subscriptions->create($extra + ['customer' => $customer, 'default_payment_method' => $method, 'items' => [['price' => monthly(currency: 'cad')]]]);
}

// https://docs.stripe.com/billing/subscriptions/acss-debit "The customer only needs to acknowledge the mandate terms once"
it('pays a subscription by a debit in Canada', function (): void {
    $setup = canadianSetup(['default_for' => ['invoice', 'subscription']], $customer = customer());
    $subscription = canadianPlan($customer, $setup->payment_method, ['payment_behavior' => 'default_incomplete']);
    expect($subscription->status)->toBe('incomplete')
        ->and(refusal(fn () => canadianPlan($customer, $setup->payment_method, ['payment_behavior' => 'error_if_incomplete'])))->toBe([400, 'billing_invalid_mandate', null]);

    stripe()->paymentIntents->confirm(paymentOf($subscription)->id, ['payment_method' => $setup->payment_method, 'mandate' => $setup->mandate, 'return_url' => 'https://example.com']);
    $this->fake->lastPayment()->settles();
    expect(again($subscription)->status)->toBe('active');

    $this->fake->subscription($subscription->id)->renews();
    $renewal = stripe()->paymentIntents->retrieve(paymentOf(again($subscription))->id, ['expand' => ['latest_charge']]);
    expect([$renewal->status, $renewal->latest_charge->payment_method_details->acss_debit->mandate])->toBe(['processing', $setup->mandate]);
});

it('does not try a debit in Canada that nobody confirmed for a subscription', function (): void {
    $setup = canadianSetup(['payment_schedule' => 'sporadic'], $customer = customer());
    $subscription = canadianPlan($customer, $setup->payment_method);
    $invoice = invoiceOf($subscription);

    expect([$subscription->status, $invoice->attempted, $invoice->attempt_count, paymentOf($subscription)->status])->toBe(['incomplete', true, 0, 'requires_payment_method']);
});

it('pays an invoice from an account that has to be verified', function (): void {
    $invoice = stripe()->invoices->create(['customer' => customer(), 'currency' => 'usd', 'collection_method' => 'send_invoice', 'days_until_due' => 5]);
    stripe()->invoiceItems->create(['customer' => $invoice->customer, 'invoice' => $invoice->id, 'amount' => 1000, 'currency' => 'usd']);
    stripe()->invoices->finalizeInvoice($invoice->id);
    $id = stripe()->paymentIntents->all(['customer' => $invoice->customer])->data[0]->id;
    $payment = stripe()->paymentIntents->confirm($id, AGREES_ONLINE + ['payment_method' => 'pm_usBankAccount_failMicrodeposits', 'return_url' => 'https://example.com']);
    expect([$payment->next_action->type, stripe()->invoices->retrieve($invoice->id)->status])->toBe(['verify_with_microdeposits', 'open']);

    stripe()->paymentIntents->verifyMicrodeposits($id, ['amounts' => [32, 45]]);
    $this->fake->lastPayment()->settles();
    expect(stripe()->invoices->retrieve($invoice->id)->status)->toBe('paid');
});

it('counts a renewal in a currency that the bank account does not take as an attempt', function (): void {
    $subscription = subscribe();
    $account = stripe()->setupIntents->create(AGREES_ONLINE + ['customer' => $subscription->customer, 'confirm' => true, 'payment_method' => 'pm_usBankAccount_success'] + methodTypes('us_bank_account'))->payment_method;
    stripe()->subscriptions->update($subscription->id, ['default_payment_method' => '']);
    stripe()->customers->update($subscription->customer, ['invoice_settings' => ['default_payment_method' => $account]]);
    $this->fake->subscription($subscription->id)->renews();
    $invoice = invoiceOf(again($subscription));

    expect([again($subscription)->status, $invoice->status, $invoice->attempt_count, paymentOf(again($subscription))->last_payment_error])->toBe(['past_due', 'open', 1, null])
        ->and(refusal(fn () => stripe()->invoices->pay($invoice->id)))->toBe([400, null, 'currency']);
});

it('knows a declined test card by both of its names', function (string $name, string $code): void {
    foreach (["pm_card_{$name}", "pm_card_visa_{$name}"] as $card) {
        expect(thrownBy(fn () => stripe()->paymentIntents->create(confirmed($card)))->getDeclineCode())->toBe($code);
    }
})->with([
    ['chargeDeclined', 'generic_decline'], ['chargeDeclinedInsufficientFunds', 'insufficient_funds'], ['chargeDeclinedLostCard', 'lost_card'],
    ['chargeDeclinedFraudulent', 'fraudulent'], ['chargeDeclinedExpiredCard', 'expired_card'],
]);

// https://docs.stripe.com/connect/currencies/fx-quotes-api
it('converts what it passes on to a connected account', function (array $terms, array $platform, int $seller): void {
    $this->fake->settlesIn('usd', ['eur' => 1.2, 'gbp' => 1.5]);
    $account = $this->fake->connectAccount(country: 'GB')->id;
    $payment = stripe()->paymentIntents->create(confirmed(extra: ['currency' => 'eur', 'transfer_data' => ['destination' => $account] + ($terms['transfer_data'] ?? []), 'expand' => ['latest_charge']] + (($terms['on_behalf_of'] ?? false) ? ['on_behalf_of' => $account] : []) + array_diff_key($terms, ['transfer_data' => 1, 'on_behalf_of' => 1])));
    $moved = [];
    foreach (stripe()->balanceTransactions->all()->data as $transaction) {
        $moved[$transaction->type] = [$transaction->amount, $transaction->currency];
    }
    ksort($moved);
    $theirs = stripe()->balanceTransactions->all([], ['stripe_account' => $account])->data[0];

    expect($moved)->toBe($platform)
        ->and([$theirs->net, $theirs->currency])->toBe([$seller, 'gbp']);

    stripe()->refunds->create(['payment_intent' => $payment->id, 'reverse_transfer' => true]);
    expect(array_sum(array_map(fn ($one): int => in_array($one->type, ['charge', 'refund', 'transfer', 'transfer_refund'], true) ? $one->amount : 0, stripe()->balanceTransactions->all()->data)))->toBe(0);
})->with([
    // 100.00 EUR are 120.00 USD, which are 80.00 GBP.
    'with a fee' => [['application_fee_amount' => 1000], ['application_fee' => [800, 'gbp'], 'charge' => [12000, 'usd'], 'transfer' => [-12000, 'usd']], 7200],
    'with a part of it' => [['transfer_data' => ['amount' => 9000]], ['charge' => [12000, 'usd'], 'transfer' => [-10800, 'usd']], 7200],
    'on behalf of the account' => [['on_behalf_of' => true, 'application_fee_amount' => 1000], ['application_fee' => [800, 'gbp'], 'charge' => [8000, 'gbp'], 'transfer' => [-8000, 'gbp']], 7200],
]);
