<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use Stripe\Invoice;
use Stripe\Subscription;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** A customer whose default way to pay is this account. */
function debtor(string $account = 'pm_bacsDebit_success'): string
{
    $customer = stripe()->customers->create()->id;
    $method = stripe()->paymentMethods->attach($account, ['customer' => $customer])->id;
    stripe()->customers->update($customer, ['invoice_settings' => ['default_payment_method' => $method]]);

    return $customer;
}

function debitSubscription(string $customer, array $extra = []): Subscription
{
    return stripe()->subscriptions->create($extra + ['customer' => $customer, 'items' => [['price' => weekly()]]]);
}

function debitInvoice(string $customer, array $extra = []): Invoice
{
    $invoice = stripe()->invoices->create($extra + ['customer' => $customer, 'currency' => 'gbp', 'auto_advance' => false]);
    stripe()->invoiceItems->create(['customer' => $customer, 'invoice' => $invoice->id, 'amount' => 1000, 'currency' => 'gbp']);

    return stripe()->invoices->finalizeInvoice($invoice->id);
}

function newestInvoice(string $customer): Invoice
{
    return stripe()->invoices->all(['customer' => $customer])->data[0];
}

// https://docs.stripe.com/billing/subscriptions/bacs-debit
it('begins a subscription before the money of a direct debit is there', function () {
    $customer = debtor();
    $subscription = null;
    $sent = listenTo(function () use (&$subscription, $customer) {
        $subscription = debitSubscription($customer);
    });
    $invoice = newestInvoice($customer);

    expect([$subscription->status, $invoice->status, $invoice->attempted, $invoice->attempt_count, $invoice->next_payment_attempt])->toBe(['active', 'open', true, 1, null])
        ->and($sent)->not->toContain('invoice.payment_failed')->not->toContain('invoice.paid');

    $later = listenTo(fn () => $this->fake->lastPayment()->settles());
    expect($later)->toBe(['payment_intent.succeeded', 'charge.succeeded', 'invoice.updated', 'invoice.paid', 'invoice.payment_succeeded'])
        ->and(newestInvoice($customer)->status)->toBe('paid')
        ->and($this->fake->captured('gbp'))->toBe(1000);
});

it('is past due when the money of the first direct debit does not come', function () {
    $customer = debtor('pm_bacsDebit_insufficientFunds');
    $id = debitSubscription($customer)->id;
    $sent = listenTo(fn () => $this->fake->lastPayment()->failsToSettle());
    $invoice = newestInvoice($customer);

    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('past_due')
        ->and([$invoice->status, $invoice->attempt_count, $invoice->next_payment_attempt === null])->toBe(['open', 1, false])
        ->and(stripe()->customers->retrieve($customer)->delinquent)->toBeTrue()
        ->and($sent)->toBe(['payment_intent.payment_failed', 'charge.failed', 'customer.subscription.updated', 'customer.updated', 'invoice.updated', 'invoice.payment_failed']);
});

it('pays a failed direct debit from another account', function () {
    $customer = debtor('pm_bacsDebit_insufficientFunds');
    $id = debitSubscription($customer)->id;
    $this->fake->lastPayment()->failsToSettle();
    $account = stripe()->paymentMethods->attach('pm_bacsDebit_success', ['customer' => $customer])->id;
    $paid = stripe()->invoices->pay(newestInvoice($customer)->id, ['payment_method' => $account]);

    expect([$paid->status, stripe()->subscriptions->retrieve($id)->status])->toBe(['open', 'past_due']);
    $this->fake->lastPayment()->settles();
    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('active')
        ->and(stripe()->customers->retrieve($customer)->delinquent)->toBeFalse();
});

it('starts a subscription once the customer gave an account in the browser', function () {
    $customer = stripe()->customers->create()->id;
    $subscription = debitSubscription($customer, [
        'payment_behavior' => 'default_incomplete',
        'payment_settings' => ['payment_method_types' => ['card', 'bacs_debit'], 'save_default_payment_method' => 'on_subscription'],
    ]);
    $payment = stripe()->paymentIntents->all(['customer' => $customer])->data[0]->id;
    $sent = listenTo(fn () => $this->fake->browser($payment)->staysProcessing('pm_bacsDebit_success'));
    $now = stripe()->subscriptions->retrieve($subscription->id, ['expand' => ['default_payment_method']]);

    expect([$subscription->status, $now->status, $now->default_payment_method->type])->toBe(['incomplete', 'active', 'bacs_debit'])
        ->and($sent)->toContain('payment_intent.processing')->toContain('customer.subscription.updated')
        ->and(newestInvoice($customer)->status)->toBe('open');
});

it('renews by direct debit', function () {
    $customer = debtor();
    $id = debitSubscription($customer)->id;
    $this->fake->lastPayment()->settles();
    $sent = listenTo(fn () => $this->fake->subscription($id)->renews());
    $invoice = newestInvoice($customer);

    expect([$invoice->status, $invoice->attempted, $invoice->attempt_count, stripe()->subscriptions->retrieve($id)->status])->toBe(['open', true, 1, 'active'])
        ->and($sent)->toContain('payment_intent.processing')->not->toContain('invoice.payment_failed');
    $this->fake->lastPayment()->settles();
    expect(newestInvoice($customer)->status)->toBe('paid')->and($this->fake->captured('gbp'))->toBe(2000);
});

it('fails to renew by direct debit, tries again and gives up', function () {
    $customer = debtor();
    $id = debitSubscription($customer)->id;
    $this->fake->lastPayment()->settles();
    $this->fake->subscription($id)->failsToRenew();
    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('past_due');

    $this->fake->subscription($id)->retries();
    expect([newestInvoice($customer)->attempt_count, newestInvoice($customer)->next_payment_attempt])->toBe([2, null]);
    expect(fn () => $this->fake->subscription($id)->retries())->toThrow(StripeFakeException::class, 'on its way');
    $this->fake->lastPayment()->failsToSettle();
    $this->fake->subscription($id)->stopsRetrying('canceled');

    expect(stripe()->subscriptions->retrieve($id)->status)->toBe('canceled');
});

it('settles each of several payments', function () {
    $customer = debtor();
    $id = debitSubscription($customer)->id;
    $first = stripe()->paymentIntents->all(['customer' => $customer])->data[0]->id;
    $this->fake->subscription($id)->renews();
    $this->fake->lastPayment($first)->settles();
    $this->fake->lastPayment()->failsToSettle();

    expect(array_map(fn ($invoice) => $invoice->status, stripe()->invoices->all(['customer' => $customer])->data))->toBe(['open', 'paid'])
        ->and(fn () => $this->fake->lastPayment('pi_nope'))->not->toThrow(StripeFakeException::class)
        ->and(fn () => $this->fake->lastPayment('pi_nope')->settles())->toThrow(StripeFakeException::class, 'pi_nope');
});

it('pays an invoice by direct debit', function () {
    $invoice = debitInvoice(debtor());
    $sent = listenTo(fn () => stripe()->invoices->pay($invoice->id));
    $open = stripe()->invoices->retrieve($invoice->id);

    expect([$open->status, $open->attempted, $open->attempt_count])->toBe(['open', true, 1])
        ->and($sent)->toBe(['payment_intent.processing', 'charge.pending', 'invoice.updated']);
    $this->fake->lastPayment()->settles();
    expect(stripe()->invoices->retrieve($invoice->id)->status)->toBe('paid');
});

it('leaves an invoice alone while its money is on its way', function (Closure $call, ?string $param = null) {
    $invoice = stripe()->invoices->pay(debitInvoice(debtor())->id);

    expect(refusal(fn () => $call($invoice->id)))->toBe([400, null, $param]);
})->with([
    'pay' => [fn (string $id) => stripe()->invoices->pay($id)],
    'pay elsewhere' => [fn (string $id) => stripe()->invoices->pay($id, ['paid_out_of_band' => true])],
    'void' => [fn (string $id) => stripe()->invoices->voidInvoice($id)],
    'give up' => [fn (string $id) => stripe()->invoices->markUncollectible($id)],
    'credit' => [fn (string $id) => stripe()->creditNotes->create(['invoice' => $id, 'amount' => 100]), 'invoice'],
]);

it('says only that the payment failed for an invoice that nobody collects', function () {
    $invoice = stripe()->invoices->pay(debitInvoice(debtor())->id);
    $sent = listenTo(fn () => $this->fake->lastPayment()->failsToSettle());

    expect($sent)->toBe(['payment_intent.payment_failed', 'charge.failed', 'invoice.payment_failed'])
        ->and(stripe()->invoices->retrieve($invoice->id))->attempt_count->toBe(1)->next_payment_attempt->toBeNull();
});

it('is past due after a change until the money is there', function (array $extra, string $status) {
    $subscription = debitSubscription(debtor());
    $this->fake->lastPayment()->settles();
    $change = ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]], 'proration_behavior' => 'always_invoice'] + $extra;

    expect(stripe()->subscriptions->update($subscription->id, $change)->status)->toBe($status);
    $this->fake->lastPayment()->settles();
    expect(stripe()->subscriptions->retrieve($subscription->id)->status)->toBe('active')
        ->and($this->fake->captured('gbp'))->toBe(3000);
})->with([
    'by default' => [[], 'past_due'],
    'error_if_incomplete' => [['payment_behavior' => 'error_if_incomplete'], 'active'],
]);

it('refuses what Stripe refuses about direct debits of a subscription', function (Closure $call, array $refused) {
    expect(refusal($call))->toBe($refused);
})->with([
    'another currency' => [function () {
        $customer = stripe()->customers->create()->id;
        $account = stripe()->paymentMethods->attach('pm_sepaDebit_success_de', ['customer' => $customer])->id;
        debitSubscription($customer, ['default_payment_method' => $account]);
    }, [400, null, 'default_payment_method']],
    'a type that its settings leave out' => [function () {
        $customer = stripe()->customers->create()->id;
        $account = stripe()->paymentMethods->attach('pm_bacsDebit_success', ['customer' => $customer])->id;
        debitSubscription($customer, ['default_payment_method' => $account, 'payment_settings' => ['payment_method_types' => ['card']]]);
    }, [400, null, 'default_payment_method']],
    'a change that waits for its payment' => [function () {
        $subscription = debitSubscription(debtor());
        test()->fake->lastPayment()->settles();
        stripe()->subscriptions->update($subscription->id, ['items' => [['id' => $subscription->items->data[0]->id, 'quantity' => 3]], 'proration_behavior' => 'always_invoice', 'payment_behavior' => 'pending_if_incomplete']);
    }, [400, null, null]],
]);

it('goes on with the first payment of a cancelled subscription', function () {
    $customer = debtor();
    $id = debitSubscription($customer)->id;
    stripe()->subscriptions->cancel($id);
    $this->fake->lastPayment()->settles();

    expect(newestInvoice($customer)->status)->toBe('paid')
        ->and(stripe()->subscriptions->retrieve($id)->status)->toBe('canceled');
});

it('begins a trial with a bank account', function (string $account, string $currency, bool $isWaiting) {
    $customer = stripe()->customers->create()->id;
    $method = stripe()->paymentMethods->attach($account, ['customer' => $customer])->id;
    $price = stripe()->prices->create(['currency' => $currency, 'unit_amount' => 1000, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Pro']])->id;
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'default_payment_method' => $method, 'trial_period_days' => 7, 'items' => [['price' => $price]]]);

    expect([$subscription->status, $subscription->pending_setup_intent !== null])->toBe(['trialing', $isWaiting]);
    $this->fake->subscription($subscription->id)->trialEnds();
    $this->fake->lastPayment()->settles();
    expect($this->fake->captured($currency))->toBe(1000);
})->with([
    'Bacs, whose mandate is still missing' => ['pm_bacsDebit_success', 'gbp', true],
    'the United States, whose mandate is still missing' => ['pm_usBankAccount_success', 'usd', true],
    'SEPA' => ['pm_sepaDebit_success_de', 'eur', false],
]);

it('names what it does not know about invoices that are not paid by card', function (Closure $call, string $named) {
    $error = thrownBy($call);

    expect($error)->toBeInstanceOf(UnsupportedRequest::class)->and($error->getMessage())->toContain($named);
    StripeFake::finish();
})->with([
    'a Canadian account for a subscription' => [fn () => debitSubscription(debtor('pm_acssDebit_success')), 'acss_debit'],
    'microdeposits' => [function () {
        $invoice = debitInvoice(customer());
        stripe()->paymentIntents->confirm(stripe()->paymentIntents->all(['customer' => $invoice->customer])->data[0]->id, ['payment_method' => 'pm_usBankAccount_failMicrodeposits', 'return_url' => 'https://example.com']);
    }, 'microdeposits'],
]);

// Checked in Stripe test mode on 2026-12-30.
it('refuses a default account for another currency', function () {
    expect(refusal(fn () => debitSubscription(debtor('pm_sepaDebit_success_de'))))->toBe([400, null, 'currency']);
});

it('says what a bank account cannot do when a subscription renews', function (Closure $do) {
    $id = debitSubscription(debtor())->id;
    test()->fake->lastPayment()->settles();

    expect(fn () => $do($this->fake->subscription($id)))->toThrow(StripeFakeException::class, 'bacs_debit');
})->with([
    'authentication' => [fn ($times) => $times->renewalRequiresAction()],
    'a decline code' => [fn ($times) => $times->failsToRenew('lost_card')],
]);

it('does not cancel the payment of an invoice while its money is on its way', function () {
    $customer = debtor();
    debitSubscription($customer);
    $payment = stripe()->paymentIntents->all(['customer' => $customer])->data[0]->id;

    expect(refusal(fn () => stripe()->paymentIntents->cancel($payment))[0])->toBe(400);
    $this->fake->lastPayment()->settles();
    expect(newestInvoice($customer)->status)->toBe('paid');
});
