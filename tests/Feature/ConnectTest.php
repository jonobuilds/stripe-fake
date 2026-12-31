<?php

declare(strict_types=1);

// Payments, fees, transfers and their refunds were compared with Stripe test mode on 2026-12-29, on 2026-12-16.endive and with a
// connected account that was ready. Subscriptions, invoices, Checkout and quotes with Connect, and /v1/accounts, follow the documentation.

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\PermissionException;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

/** What an account can use now and what it still waits for, in one currency. */
function balanceOf(?string $account = null, string $currency = 'gbp'): array
{
    $balance = stripe()->balance->retrieve([], $account === null ? [] : ['stripe_account' => $account]);
    $in = fn (array $amounts): int => array_sum(array_map(fn (StripeObject $one): int => $one->currency === $currency ? $one->amount : 0, $amounts));

    return [$in($balance->available), $in($balance->pending)];
}

/** A payment whose money can be used at once. https://docs.stripe.com/testing#available-balance */
function shared(array $extra, array $options = []): PaymentIntent
{
    return stripe()->paymentIntents->create(confirmed('pm_card_bypassPending', ['expand' => ['latest_charge'], ...$extra]), $options);
}

// https://docs.stripe.com/connect/destination-charges
describe('a destination charge', function () {
    it('passes the payment on and keeps the fee', function () {
        $seller = $this->fake->connectAccount('acct_seller')->id;
        $payment = shared(['application_fee_amount' => 1230, 'transfer_data' => ['destination' => $seller]]);
        $charge = $payment->latest_charge;
        $transfer = stripe()->transfers->retrieve($charge->transfer);
        $fee = stripe()->applicationFees->retrieve($charge->application_fee);

        expect($payment->application_fee_amount)->toBe(1230)
            ->and($payment->transfer_data->destination)->toBe($seller)
            ->and($payment->application)->toBeNull()
            ->and($charge->application_fee_amount)->toBe(1230)
            ->and($charge->transfer_group)->toBe("group_{$payment->id}")
            ->and($transfer->amount)->toBe(10000)
            ->and($transfer->destination)->toBe($seller)
            ->and($transfer->source_transaction)->toBe($charge->id)
            ->and($transfer->transfer_group)->toBe($charge->transfer_group)
            ->and($fee->amount)->toBe(1230)
            ->and($fee->account)->toBe($seller)
            ->and($fee->charge)->toBe($transfer->destination_payment)
            ->and($fee->originating_transaction)->toBe($charge->id)
            ->and(balanceOf())->toBe([1230, 0])
            ->and(balanceOf($seller))->toBe([8770, 0])
            ->and($this->fake->lastEvent('transfer.created')->account)->toBeNull()
            ->and($this->fake->lastEvent('application_fee.created')->account)->toBeNull();
    });

    it('can pass a part of it on instead', function () {
        $seller = $this->fake->connectAccount()->id;
        $payment = shared(['transfer_data' => ['destination' => $seller, 'amount' => 8000], 'on_behalf_of' => $seller]);

        expect($payment->transfer_data->amount)->toBe(8000)
            ->and($payment->on_behalf_of)->toBe($seller)
            ->and($payment->latest_charge->on_behalf_of)->toBe($seller)
            ->and($payment->latest_charge->application_fee)->toBeNull()
            ->and(balanceOf())->toBe([2000, 0])
            ->and(balanceOf($seller))->toBe([8000, 0]);
    });

    it('shares the money when it is captured', function () {
        $seller = $this->fake->connectAccount()->id;
        $payment = shared(['application_fee_amount' => 1000, 'capture_method' => 'manual', 'transfer_data' => ['destination' => $seller]]);

        expect($payment->latest_charge->transfer)->toBeNull()
            ->and(stripe()->transfers->all()->data)->toBe([]);

        $captured = stripe()->paymentIntents->capture($payment->id, ['amount_to_capture' => 5000, 'application_fee_amount' => 400]);

        expect($captured->application_fee_amount)->toBe(400)
            ->and(balanceOf())->toBe([400, 0])
            ->and(balanceOf($seller))->toBe([4600, 0]);
    });

    it('can still change before it is confirmed', function () {
        $seller = $this->fake->connectAccount()->id;
        $id = stripe()->paymentIntents->create(['amount' => 10000, 'currency' => 'gbp', 'application_fee_amount' => 100, 'transfer_data' => ['destination' => $seller]])->id;

        expect(stripe()->paymentIntents->update($id, ['application_fee_amount' => 700])->application_fee_amount)->toBe(700)
            ->and(stripe()->paymentIntents->retrieve($id)->transfer_data->destination)->toBe($seller);
    });

    // Checked in Stripe test mode on 2026-12-28.
    it('needs an account that exists', function (array $given, string $code, string $param) {
        $error = thrownBy(fn () => shared($given));

        expect($error->getStripeCode())->toBe($code)
            ->and($error->getStripeParam())->toBe($param)
            ->and($error->getHttpStatus())->toBe(400);
    })->with([
        'destination' => [['transfer_data' => ['destination' => 'acct_nope']], 'resource_missing', 'transfer_data[destination]'],
        'on behalf of' => [['on_behalf_of' => 'acct_nope'], 'resource_missing', 'on_behalf_of'],
        'a fee alone' => [['application_fee_amount' => 100], 'parameter_missing', 'application_fee_amount'],
    ]);
});

// https://docs.stripe.com/connect/direct-charges
it('takes a fee from a direct charge', function () {
    $seller = $this->fake->connectAccount()->id;
    $payment = shared(['application_fee_amount' => 500], ['stripe_account' => $seller]);
    $fee = stripe()->applicationFees->all()->data[0];

    expect($payment->application)->toStartWith('ca_')
        ->and($payment->latest_charge->application_fee)->toBe($fee->id)
        ->and($payment->latest_charge->transfer ?? null)->toBeNull()
        ->and($fee->charge)->toBe($payment->latest_charge->id)
        ->and($fee->originating_transaction)->toBeNull()
        ->and(balanceOf())->toBe([500, 0])
        ->and(balanceOf($seller))->toBe([9500, 0])
        ->and($this->fake->lastEvent('payment_intent.succeeded')->account)->toBe($seller);
});

// https://docs.stripe.com/connect/destination-charges#issue-refunds
describe('a refund', function () {
    it('leaves the transfer and the fee alone unless you ask', function () {
        $seller = $this->fake->connectAccount()->id;
        $payment = shared(['application_fee_amount' => 1000, 'transfer_data' => ['destination' => $seller]]);
        $refund = stripe()->refunds->create(['payment_intent' => $payment->id]);

        expect($refund->transfer_reversal)->toBeNull()
            ->and(balanceOf())->toBe([-9000, 0])
            ->and(balanceOf($seller))->toBe([9000, 0]);
    });

    it('takes a part of both back with a part of the payment, and the rest with the rest', function () {
        $seller = $this->fake->connectAccount()->id;
        $payment = shared(['application_fee_amount' => 1000, 'transfer_data' => ['destination' => $seller]]);
        $ask = ['payment_intent' => $payment->id, 'reverse_transfer' => true, 'refund_application_fee' => true];

        $refund = stripe()->refunds->create([...$ask, 'amount' => 3333]);
        $transfer = stripe()->transfers->retrieve($payment->latest_charge->transfer);
        $fee = stripe()->applicationFees->retrieve($payment->latest_charge->application_fee);

        expect($transfer->amount_reversed)->toBe(3333)
            ->and($transfer->reversed)->toBeFalse()
            ->and($transfer->reversals->data[0]->id)->toBe($refund->transfer_reversal)
            ->and($transfer->reversals->data[0]->source_refund)->toBe($refund->id)
            ->and($fee->amount_refunded)->toBe(333)
            ->and($fee->refunded)->toBeFalse()
            ->and(balanceOf())->toBe([667, 0])
            ->and(balanceOf($seller))->toBe([6000, 0]);

        stripe()->refunds->create($ask);

        expect(stripe()->transfers->retrieve($transfer->id)->reversed)->toBeTrue()
            ->and(stripe()->applicationFees->retrieve($fee->id)->refunded)->toBeTrue()
            ->and(balanceOf())->toBe([0, 0])
            ->and(balanceOf($seller))->toBe([0, 0])
            ->and(contentOf('transfer.reversed')->reversed)->toBeTrue()
            ->and(contentOf('application_fee.refunded')->amount_refunded)->toBe(1000);
    });

    it('gives back the fee of a direct charge', function () {
        $account = ['stripe_account' => $this->fake->connectAccount()->id];
        $payment = shared(['application_fee_amount' => 1000], $account);
        stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 5000, 'refund_application_fee' => true], $account);

        expect(stripe()->applicationFees->all()->data[0]->amount_refunded)->toBe(500)
            ->and(balanceOf())->toBe([500, 0])
            ->and(balanceOf($account['stripe_account']))->toBe([4500, 0]);
    });

    // Checked in Stripe test mode on 2026-12-28.
    it('has nothing to take back from an ordinary payment', function (string $name) {
        $error = thrownBy(fn () => stripe()->refunds->create(['payment_intent' => paid(), $name => true]));

        expect($error->getHttpStatus())->toBe(400)
            ->and($error->getStripeCode())->toBeNull()
            ->and($this->fake->refunded('gbp'))->toBe(0);
    })->with(['reverse_transfer', 'refund_application_fee']);
});

// https://docs.stripe.com/connect/separate-charges-and-transfers
describe('a transfer', function () {
    it('needs money that is available', function () {
        $seller = $this->fake->connectAccount()->id;
        paid();
        $send = fn () => stripe()->transfers->create(['amount' => 7000, 'currency' => 'gbp', 'destination' => $seller, 'transfer_group' => 'ORDER10']);

        expect(balanceOf())->toBe([0, 10000])
            ->and(thrownBy($send)->getStripeCode())->toBe('balance_insufficient');

        $this->fake->fundsBecomeAvailable();
        $transfer = $send();

        expect($transfer->transfer_group)->toBe('ORDER10')
            ->and($transfer->source_transaction)->toBeNull()
            ->and(balanceOf())->toBe([3000, 0])
            ->and(balanceOf($seller))->toBe([7000, 0])
            ->and(contentOf('balance.available')->available[0]->amount)->toBe(10000);
    });

    it('waits for the money of its charge', function () {
        $sellers = [$this->fake->connectAccount()->id, $this->fake->connectAccount()->id];
        $charge = stripe()->paymentIntents->retrieve(paid())->latest_charge;
        $send = fn (int $amount, string $seller) => stripe()->transfers->create(['amount' => $amount, 'currency' => 'gbp', 'destination' => $seller, 'source_transaction' => $charge]);
        $first = $send(6000, $sellers[0]);
        $second = $send(3000, $sellers[1]);

        expect($first->transfer_group)->toStartWith('group_pi_')
            ->and($second->transfer_group)->toBe($first->transfer_group)
            ->and(stripe()->charges->retrieve($charge)->transfer_group)->toBe($first->transfer_group)
            ->and(balanceOf($sellers[0]))->toBe([0, 6000])
            ->and(balanceOf())->toBe([0, 1000])
            ->and(thrownBy(fn () => $send(1001, $sellers[0]))->getHttpStatus())->toBe(400)
            ->and(stripe()->transfers->all(['transfer_group' => $first->transfer_group])->data)->toHaveCount(2)
            ->and(stripe()->transfers->all(['destination' => $sellers[1]])->data)->toHaveCount(1);
    });

    it('can be described, reversed in parts and listed', function () {
        $seller = $this->fake->connectAccount()->id;
        shared([]);
        $id = stripe()->transfers->create(['amount' => 1000, 'currency' => 'gbp', 'destination' => $seller, 'metadata' => ['a' => 'b']])->id;
        $updated = stripe()->transfers->update($id, ['description' => 'March', 'metadata' => ['c' => 'd']]);
        $reversal = stripe()->transfers->createReversal($id, ['amount' => 400, 'metadata' => ['why' => 'returned']]);
        $changed = stripe()->transfers->updateReversal($id, $reversal->id, ['metadata' => ['why' => 'broken']]);

        expect($updated->description)->toBe('March')
            ->and($updated->metadata->toArray())->toBe(['a' => 'b', 'c' => 'd'])
            ->and($changed->metadata->toArray())->toBe(['why' => 'broken'])
            ->and(stripe()->transfers->retrieveReversal($id, $reversal->id)->amount)->toBe(400)
            ->and(stripe()->transfers->allReversals($id)->data)->toHaveCount(1)
            ->and(stripe()->transfers->retrieve($id)->amount_reversed)->toBe(400)
            ->and(thrownBy(fn () => stripe()->transfers->createReversal($id, ['amount' => 601]))->getHttpStatus())->toBe(400)
            ->and(stripe()->transfers->createReversal($id)->amount)->toBe(600)
            ->and(thrownBy(fn () => stripe()->transfers->createReversal($id))->getHttpStatus())->toBe(400)
            ->and(balanceOf($seller))->toBe([0, 0]);
    });

    // https://docs.stripe.com/connect/separate-charges-and-transfers#reverse-transfers The error follows the documentation. Not checked in Stripe test mode.
    it('cannot be reversed without reserves when the money is not there', function () {
        $seller = $this->fake->connectAccount()->id;
        shared([]);
        $id = stripe()->transfers->create(['amount' => 1000, 'currency' => 'gbp', 'destination' => $seller])->id;
        stripe()->accounts->createExternalAccount($seller, ['external_account' => ['object' => 'bank_account', 'country' => 'GB', 'currency' => 'gbp', 'account_number' => '00012345', 'routing_number' => '108800']]);
        stripe()->payouts->create(['amount' => 700, 'currency' => 'gbp'], ['stripe_account' => $seller]);
        $this->fake->connectedAccount($seller)->hasNoReserves();

        expect(thrownBy(fn () => stripe()->transfers->createReversal($id, ['amount' => 301]))->getStripeCode())->toBe('balance_insufficient')
            ->and(stripe()->transfers->retrieve($id)->amount_reversed)->toBe(0)
            ->and(stripe()->transfers->createReversal($id, ['amount' => 300])->amount)->toBe(300);
    });

    it('is not taken back by a refund either when the money is not there', function () {
        $seller = $this->fake->connectAccount()->id;
        $payment = stripe()->paymentIntents->create(confirmed('pm_card_visa', ['transfer_data' => ['destination' => $seller]]));
        $this->fake->connectedAccount($seller)->hasNoReserves();
        $refund = fn (): int => stripe()->refunds->create(['payment_intent' => $payment->id, 'reverse_transfer' => true])->amount;

        expect(thrownBy($refund)->getStripeCode())->toBe('balance_insufficient')
            ->and(stripe()->refunds->all()->data)->toBe([]);

        $this->fake->fundsBecomeAvailable($seller);

        expect($refund())->toBe($payment->amount);
    });

    // https://docs.stripe.com/api/transfer_reversals/create#create_transfer_reversal-refund_application_fee "an amount proportional to the amount of the transfer reversed"
    it('gives back the fee of the payment that it came from', function () {
        $seller = $this->fake->connectAccount()->id;
        $fees = $transfers = [];
        foreach ([100, 300] as $fee) {
            $charge = shared(['application_fee_amount' => $fee, 'transfer_data' => ['destination' => $seller]])->latest_charge;
            [$fees[], $transfers[]] = [$charge->application_fee, $charge->transfer];
        }
        $refunded = fn (): array => array_map(fn (string $fee): int => stripe()->applicationFees->retrieve($fee)->amount_refunded, $fees);

        stripe()->transfers->createReversal($transfers[1], ['amount' => 5000, 'refund_application_fee' => true]);
        expect($refunded())->toBe([0, 150]);

        stripe()->transfers->createReversal($transfers[0], ['refund_application_fee' => true]);
        expect($refunded())->toBe([100, 150]);
    });

    it('gives back every penny of a fee that does not divide evenly', function () {
        $charge = shared(['application_fee_amount' => 100, 'transfer_data' => ['destination' => $this->fake->connectAccount()->id]])->latest_charge;
        $refunded = [];
        foreach ([3333, 3333, 3334] as $amount) {
            stripe()->transfers->createReversal($charge->transfer, ['amount' => $amount, 'refund_application_fee' => true]);
            $refunded[] = stripe()->applicationFees->retrieve($charge->application_fee)->amount_refunded;
        }

        expect($refunded)->toBe([33, 66, 100]);
    });

    it('is a payment on the connected account', function () {
        $seller = ['stripe_account' => $this->fake->connectAccount()->id];
        shared([]);
        $transfer = stripe()->transfers->create(['amount' => 1000, 'currency' => 'gbp', 'destination' => $seller['stripe_account'], 'expand' => ['destination_payment']]);
        $payment = stripe()->charges->retrieve($transfer->destination_payment->id, [], $seller);

        expect($payment->id)->toStartWith('py_')
            ->and($payment->amount)->toBe(1000)
            ->and($payment->source_transfer)->toBe($transfer->id)
            ->and(stripe()->charges->all([], $seller)->data[0]->id)->toBe($payment->id)
            ->and(thrownBy(fn () => stripe()->charges->update($payment->id, ['description' => 'x'], $seller)))->toBeInstanceOf(UnsupportedRequest::class);
        StripeFake::finish();
    });

    // Checked in Stripe test mode on 2026-12-28.
    it('gives the errors of Stripe', function (array $given, string $code, string $param) {
        $error = thrownBy(fn () => stripe()->transfers->create($given + ['amount' => 100, 'currency' => 'gbp']));

        expect($error->getStripeCode())->toBe($code)->and($error->getStripeParam())->toBe($param);
    })->with([
        'no destination' => [[], 'parameter_missing', 'destination'],
        'unknown destination' => [['destination' => 'acct_nope'], 'resource_missing', 'destination'],
        'nothing' => [['amount' => 0, 'destination' => 'acct_nope'], 'parameter_invalid_integer', 'amount'],
        'unknown charge' => [['destination' => 'acct_nope', 'source_transaction' => 'ch_nope'], 'resource_missing', 'source_transaction'],
    ]);

    it('is not there under another ID', function (Closure $call, string $param) {
        $error = thrownBy($call);

        expect($error->getHttpStatus())->toBe(404)->and($error->getStripeParam())->toBe($param);
    })->with([
        'transfer' => [fn () => stripe()->transfers->retrieve('tr_nope'), 'transfer'],
        'reversal' => [fn () => stripe()->transfers->createReversal('tr_nope'), 'id'],
        'fee' => [fn () => stripe()->applicationFees->retrieve('fee_nope'), 'id'],
    ]);
});

// https://docs.stripe.com/connect/direct-charges#issue-refunds
it('gives a fee back in parts', function () {
    $seller = $this->fake->connectAccount()->id;
    $id = shared(['application_fee_amount' => 1000, 'transfer_data' => ['destination' => $seller]])->latest_charge->application_fee;
    $refund = stripe()->applicationFees->createRefund($id, ['amount' => 300, 'metadata' => ['a' => 'b']]);

    expect($refund->fee)->toBe($id)
        ->and(stripe()->applicationFees->retrieveRefund($id, $refund->id)->metadata->toArray())->toBe(['a' => 'b'])
        ->and(stripe()->applicationFees->updateRefund($id, $refund->id, ['metadata' => ['a' => 'c']])->metadata->toArray())->toBe(['a' => 'c'])
        ->and(stripe()->applicationFees->allRefunds($id)->data)->toHaveCount(1)
        ->and(stripe()->applicationFees->retrieve($id)->amount_refunded)->toBe(300)
        ->and(thrownBy(fn () => stripe()->applicationFees->createRefund($id, ['amount' => 701]))->getHttpStatus())->toBe(400)
        ->and(stripe()->applicationFees->createRefund($id)->amount)->toBe(700)
        ->and(balanceOf($seller))->toBe([10000, 0]);
});

// https://docs.stripe.com/connect/subscriptions
describe('a subscription', function () {
    it('shares every invoice by percentage', function () {
        $seller = $this->fake->connectAccount()->id;
        $subscription = subscribe(extra: ['application_fee_percent' => 12.5, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]]);

        expect($subscription->application_fee_percent)->toBe(12.5)
            ->and($subscription->on_behalf_of)->toBe($seller)
            ->and($subscription->transfer_data->destination)->toBe($seller)
            ->and(stripe()->applicationFees->all()->data[0]->amount)->toBe(125)
            ->and(paymentOf($subscription)->application_fee_amount)->toBe(125)
            ->and(invoiceOf($subscription)->on_behalf_of)->toBe($seller);

        $this->fake->subscription($subscription->id)->renews();

        expect(stripe()->applicationFees->all()->data)->toHaveCount(2)
            ->and(stripe()->transfers->all(['destination' => $seller])->data)->toHaveCount(2);
    });

    it('can pass a percentage on instead', function () {
        $seller = $this->fake->connectAccount()->id;
        $subscription = subscribe(extra: ['transfer_data' => ['destination' => $seller, 'amount_percent' => 80]]);

        expect($subscription->transfer_data->amount_percent)->toBe(80)
            ->and(stripe()->transfers->all()->data[0]->amount)->toBe(800);
    });

    it('takes a fee from the account that it was made on', function () {
        $account = ['stripe_account' => $this->fake->connectAccount()->id];
        $customer = stripe()->customers->create([], $account)->id;
        $card = stripe()->paymentMethods->attach('pm_card_visa', ['customer' => $customer], $account)->id;
        $product = stripe()->products->create(['name' => 'Club'], $account)->id;
        $price = stripe()->prices->create(['product' => $product, 'currency' => 'gbp', 'unit_amount' => 1000, 'recurring' => ['interval' => 'month']], $account)->id;
        $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'application_fee_percent' => 10, 'default_payment_method' => $card], $account);

        expect($subscription->application)->toStartWith('ca_')
            ->and(stripe()->applicationFees->all()->data[0]->amount)->toBe(100)
            ->and($this->fake->lastEvent('customer.subscription.created')->account)->toBe($account['stripe_account']);
    });

    it('changes and removes the shares', function () {
        $seller = $this->fake->connectAccount()->id;
        $id = subscribe(extra: ['application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller]])->id;

        expect(stripe()->subscriptions->update($id, ['application_fee_percent' => 20])->application_fee_percent)->toBe(20)
            ->and(stripe()->subscriptions->update($id, ['application_fee_percent' => '', 'transfer_data' => ''])->transfer_data)->toBeNull();

        $this->fake->subscription($id)->renews();

        expect(stripe()->applicationFees->all()->data)->toHaveCount(1);
    });

    it('refuses shares that make no sense', function (Closure $given, ?string $param) {
        $error = thrownBy(fn () => subscribe(extra: $given($this->fake->connectAccount()->id)));

        expect($error->getHttpStatus())->toBe(400)->and($error->getStripeParam())->toBe($param);
    })->with([
        'a fee without an account' => [fn () => ['application_fee_percent' => 10], 'application_fee_percent'],
        'more than everything' => [fn (string $id) => ['application_fee_percent' => 101, 'transfer_data' => ['destination' => $id]], 'application_fee_percent'],
        'an unknown account' => [fn () => ['transfer_data' => ['destination' => 'acct_nope']], 'transfer_data[destination]'],
        'both' => [fn (string $id) => ['application_fee_percent' => 10, 'transfer_data' => ['destination' => $id, 'amount_percent' => 90]], null],
    ]);
});

it('shares an invoice', function () {
    $seller = $this->fake->connectAccount()->id;
    $invoice = invoiced([3000], ['application_fee_amount' => 200, 'on_behalf_of' => $seller, 'transfer_data' => ['destination' => $seller]]);
    stripe()->invoices->update($invoice->id, ['application_fee_amount' => 300]);
    stripe()->invoices->pay($invoice->id, ['payment_method' => savedCard($invoice->customer)]);

    expect(stripe()->invoices->retrieve($invoice->id)->on_behalf_of)->toBe($seller)
        ->and(stripe()->applicationFees->all()->data[0]->amount)->toBe(300)
        ->and(stripe()->transfers->all()->data[0]->amount)->toBe(3000);
});

// https://docs.stripe.com/connect/collect-then-transfer-guide
it('shares what is bought in Checkout and through a payment link', function () {
    $seller = $this->fake->connectAccount()->id;
    $once = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 2000, 'product_data' => ['name' => 'Mug']])->id;
    $terms = ['application_fee_amount' => 150, 'transfer_data' => ['destination' => $seller]];
    $session = stripe()->checkout->sessions->create([
        'mode' => 'payment', 'success_url' => 'https://example.com', 'line_items' => [['price' => $once, 'quantity' => 1]], 'payment_intent_data' => $terms,
    ]);
    $this->fake->checkout($session->id)->completes();
    $link = stripe()->paymentLinks->create(['line_items' => [['price' => monthly(4000), 'quantity' => 1]], 'application_fee_percent' => 5, 'transfer_data' => ['destination' => $seller]]);
    $this->fake->openPaymentLink($link->id)->completes();

    expect($link->application_fee_percent)->toBe(5)
        ->and(array_map(fn ($fee) => $fee->amount, stripe()->applicationFees->all()->data))->toEqualCanonicalizing([150, 200]);
});

it('shares an accepted quote', function () {
    $seller = $this->fake->connectAccount()->id;
    $quote = stripe()->quotes->create(['customer' => customer(), 'line_items' => [['price' => monthly()]], 'application_fee_percent' => 10, 'transfer_data' => ['destination' => $seller]]);
    stripe()->quotes->finalizeQuote($quote->id);
    $id = stripe()->quotes->accept($quote->id)->subscription;

    expect(stripe()->subscriptions->retrieve($id)->application_fee_percent)->toBe(10)
        ->and(stripe()->subscriptions->retrieve($id)->transfer_data->destination)->toBe($seller);
});

// https://docs.stripe.com/connect/accounts
describe('an account', function () {
    it('has to finish onboarding before it can take payments', function () {
        $id = stripe()->accounts->create(['type' => 'express', 'country' => 'GB', 'email' => 'seller@example.com', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]])->id;
        $new = stripe()->accounts->retrieve($id);
        $link = stripe()->accountLinks->create(['account' => $id, 'type' => 'account_onboarding', 'refresh_url' => 'https://example.com/again', 'return_url' => 'https://example.com/back']);

        expect($new->charges_enabled)->toBeFalse()
            ->and($new->details_submitted)->toBeFalse()
            ->and($new->capabilities->toArray())->toBe(['card_payments' => 'inactive', 'transfers' => 'inactive'])
            ->and($new->requirements->currently_due)->not->toBe([])
            ->and($new->default_currency)->toBe('gbp')
            ->and($link->url)->toStartWith('https://connect.stripe.com/')
            ->and($link->expires_at)->toBeGreaterThan(time());

        $this->fake->connectedAccount($id)->finishesOnboarding();
        $ready = stripe()->accounts->retrieve($id);

        expect($ready->charges_enabled)->toBeTrue()
            ->and($ready->payouts_enabled)->toBeTrue()
            ->and($ready->details_submitted)->toBeTrue()
            ->and($ready->requirements->currently_due)->toBe([])
            ->and($ready->external_accounts->data)->toHaveCount(1)
            ->and($this->fake->lastEvent('account.updated')->account)->toBe($id)
            ->and(contentOf('account.updated')->charges_enabled)->toBeTrue()
            ->and(contentOf('capability.updated')->status)->toBe('active');
    });

    it('can lose what it could do and get it back', function () {
        $account = $this->fake->connectAccount('acct_seller');
        stripe()->accounts->all();
        $account->needsInformation('individual.verification.document');

        expect(contentOf('account.updated')->charges_enabled)->toBeFalse()
            ->and(contentOf('account.updated')->requirements->currently_due)->toBe(['individual.verification.document']);

        $account->finishesOnboarding();

        expect(stripe()->accounts->retrieve('acct_seller')->charges_enabled)->toBeTrue();
    });

    it('can be changed, listed, rejected and deleted', function () {
        $id = $this->fake->connectAccount()->id;
        $updated = stripe()->accounts->update($id, ['email' => 'new@example.com', 'metadata' => ['shop' => '7'], 'business_profile' => ['name' => 'Mugs']]);

        expect($updated->email)->toBe('new@example.com')
            ->and($updated->business_profile->name)->toBe('Mugs')
            ->and($updated->metadata->toArray())->toBe(['shop' => '7'])
            ->and(stripe()->accounts->all()->data)->toHaveCount(1)
            ->and(stripe()->accounts->reject($id, ['reason' => Version::isBefore('2026-09-30.endive') ? 'fraud' : 'fraud_other'])->requirements->disabled_reason)->toBe(Version::isBefore('2026-09-30.endive') ? 'rejected.fraud' : 'rejected.platform_fraud')
            ->and(stripe()->accounts->retrieve($id)->payouts_enabled)->toBeFalse()
            ->and(stripe()->accounts->delete($id)->deleted)->toBeTrue()
            ->and(thrownBy(fn () => stripe()->accounts->retrieve($id)))->toBeInstanceOf(PermissionException::class);
    });

    it('has capabilities, bank accounts, persons, a login link and a session', function () {
        $id = $this->fake->connectAccount()->id;
        $bank = stripe()->accounts->allExternalAccounts($id)->data[0];
        $added = stripe()->accounts->createExternalAccount($id, ['external_account' => 'btok_us_verified', 'default_for_currency' => true]);
        $person = stripe()->accounts->createPerson($id, ['first_name' => 'Jane', 'last_name' => 'Diaz', 'relationship' => ['owner' => true], 'id_number' => '000000000']);

        expect(stripe()->accounts->updateCapability($id, 'card_payments', ['requested' => false])->status)->toBe('unrequested')
            ->and(stripe()->accounts->retrieveCapability($id, 'transfers')->status)->toBe('active')
            ->and(stripe()->accounts->allCapabilities($id)->data)->toHaveCount(2)
            ->and($added->default_for_currency)->toBeTrue()
            ->and(stripe()->accounts->retrieveExternalAccount($id, $bank->id)->default_for_currency)->toBeFalse()
            ->and(stripe()->accounts->updateExternalAccount($id, $bank->id, ['metadata' => ['a' => 'b']])->metadata->toArray())->toBe(['a' => 'b'])
            ->and(stripe()->accounts->deleteExternalAccount($id, $bank->id)->deleted)->toBeTrue()
            ->and($person->id_number_provided)->toBeTrue()
            ->and(stripe()->accounts->updatePerson($id, $person->id, ['first_name' => 'Joan'])->first_name)->toBe('Joan')
            ->and(stripe()->accounts->allPersons($id)->data)->toHaveCount(1)
            ->and(stripe()->accounts->deletePerson($id, $person->id)->deleted)->toBeTrue()
            ->and(stripe()->accounts->createLoginLink($id)->url)->toStartWith('https://connect.stripe.com/express/')
            ->and(stripe()->accountSessions->create(['account' => $id, 'components' => ['account_onboarding' => ['enabled' => true]]])->components->account_onboarding->enabled)->toBeTrue();
    });

    // https://docs.stripe.com/api/accounts/object#account_object-requirements-currently_due
    it('needs a bank account again when its only one is deleted', function () {
        $id = stripe()->accounts->create(['country' => 'GB', 'type' => 'custom', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]])->id;
        $needed = fn (): array => stripe()->accounts->retrieve($id)->requirements->currently_due;
        // It is in dollars, and the account is paid out in pounds. The last one in that currency could not be deleted.
        $bank = stripe()->accounts->createExternalAccount($id, ['external_account' => 'btok_us_verified'])->id;
        expect($needed())->not->toContain('external_account');

        stripe()->accounts->deleteExternalAccount($id, $bank);

        expect($needed())->toContain('external_account');
    });

    // https://docs.stripe.com/api/persons/update
    it('no longer needs what its representative has given', function () {
        $id = stripe()->accounts->create(['country' => 'US', 'type' => 'custom', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]])->id;
        $person = stripe()->accounts->createPerson($id, ['first_name' => 'Jane', 'relationship' => ['representative' => true]])->id;
        $needed = fn (): array => stripe()->accounts->retrieve($id)->requirements->currently_due;
        expect($needed())->toContain("{$person}.last_name")->not->toContain('representative.first_name');

        stripe()->accounts->updatePerson($id, $person, ['last_name' => 'Diaz']);

        expect($needed())->not->toContain("{$person}.last_name");
    });

    it('stops working for you when its owner disconnects it', function () {
        $account = $this->fake->connectAccount();
        stripe()->accounts->retrieve($account->id);
        $event = $account->disconnects();

        expect($event->type)->toBe('account.application.deauthorized')
            ->and($event->account)->toBe($account->id)
            ->and(thrownBy(fn () => stripe()->accounts->retrieve($account->id)))->toBeInstanceOf(PermissionException::class);
    });

    // The status and code were checked in Stripe test mode on 2026-12-28.
    it('is refused when it is not yours', function () {
        $error = thrownBy(fn () => stripe()->accounts->retrieve('acct_nope'));

        expect($error)->toBeInstanceOf(PermissionException::class)->and($error->getStripeCode())->toBe('account_invalid');
    });

    it('has to have an ID of its own in a test', function () {
        $this->fake->connectAccount('acct_1');

        expect(thrownBy(fn () => $this->fake->connectAccount('acct_1')))->toBeInstanceOf(StripeFakeException::class)
            ->and(thrownBy(fn () => $this->fake->connectAccount('seller')))->toBeInstanceOf(StripeFakeException::class)
            ->and(thrownBy(fn () => $this->fake->connectedAccount('acct_2')->finishesOnboarding()))->toBeInstanceOf(Throwable::class);
    });
});

// Compared with Stripe test mode on 2026-12-29, on 2026-12-16.endive.
describe('Connect as Stripe answers', function () {
    it('names the group of a payment with a destination', function () {
        $data = ['transfer_data' => ['destination' => $this->fake->connectAccount()->id]];
        $waiting = shared([...$data, 'confirm' => false, 'expand' => []]);
        $error = thrownBy(fn () => stripe()->paymentIntents->confirm($waiting->id, ['payment_method' => 'pm_card_visa_chargeDeclined']));
        $declined = stripe()->paymentIntents->retrieve($waiting->id, ['expand' => ['latest_charge']]);
        $held = shared([...$data, 'capture_method' => 'manual']);
        $paid = shared($data);
        $own = shared([...$data, 'transfer_group' => 'ORDER10']);

        expect($waiting->transfer_group)->toBeNull()
            ->and($error->getStripeCode())->toBe('card_declined')
            ->and($declined->transfer_group)->toBeNull()
            ->and($declined->latest_charge->transfer_group)->toBe("group_{$waiting->id}")
            ->and($held->transfer_group)->toBe("group_{$held->id}")
            ->and($held->latest_charge->transfer_group)->toBe("group_{$held->id}")
            ->and($paid->transfer_group)->toBe("group_{$paid->id}")
            ->and($own->transfer_group)->toBe('ORDER10')
            ->and($own->latest_charge->transfer_group)->toBe('ORDER10');
    });

    it('gives the payment the group of a transfer from its charge', function () {
        $payment = shared([]);
        stripe()->transfers->create(['amount' => 100, 'currency' => 'gbp', 'destination' => $this->fake->connectAccount()->id, 'source_transaction' => $payment->latest_charge->id]);

        expect($payment->transfer_group)->toBeNull()
            ->and(stripe()->paymentIntents->retrieve($payment->id)->transfer_group)->toBe("group_{$payment->id}");
    });

    it('refuses to pass on more than the payment', function () {
        $seller = $this->fake->connectAccount()->id;
        $id = shared(['confirm' => false, 'transfer_data' => ['destination' => $seller, 'amount' => 9000]])->id;
        $errors = [
            thrownBy(fn () => shared(['transfer_data' => ['destination' => $seller, 'amount' => 10001]])),
            thrownBy(fn () => stripe()->paymentIntents->update($id, ['transfer_data' => ['amount' => 10001]])),
            thrownBy(fn () => stripe()->paymentIntents->update($id, ['amount' => 8999])),
        ];

        expect(array_map(fn ($error) => $error->getStripeCode(), $errors))->toBe(array_fill(0, 3, 'payment_intent_invalid_parameter'))
            ->and(array_map(fn ($error) => $error->getStripeParam(), $errors))->toBe([null, null, null])
            ->and(stripe()->paymentIntents->retrieve($id)->transfer_data->amount)->toBe(9000);
    });

    it('only changes how much is passed on', function (array $data, array|string $change, string $code, string $param) {
        $seller = $this->fake->connectAccount('acct_seller')->id;
        $id = shared(['confirm' => false, ...$data])->id;
        $error = thrownBy(fn () => stripe()->paymentIntents->update($id, ['transfer_data' => $change]));

        expect($error->getHttpStatus())->toBe(400)->and($error->getStripeCode())->toBe($code)->and($error->getStripeParam())->toBe($param);
    })->with([
        'a first destination' => [[], ['destination' => 'acct_seller'], 'parameter_unknown', 'transfer_data[destination]'],
        'the same destination' => [['transfer_data' => ['destination' => 'acct_seller']], ['destination' => 'acct_seller', 'amount' => 5], 'parameter_unknown', 'transfer_data[destination]'],
        'nothing' => [['transfer_data' => ['destination' => 'acct_seller']], '', 'parameter_invalid_empty', 'transfer_data'],
        'an amount without a destination' => [[], ['amount' => 5], 'payment_intent_invalid_parameter', 'transfer_data[amount]'],
    ]);

    it('names no parameter when more is reversed than is left', function () {
        shared([]);
        $id = stripe()->transfers->create(['amount' => 1000, 'currency' => 'gbp', 'destination' => $this->fake->connectAccount()->id])->id;
        $error = thrownBy(fn () => stripe()->transfers->createReversal($id, ['amount' => 1001]));

        expect($error->getHttpStatus())->toBe(400)->and($error->getStripeParam())->toBeNull();
    });

    it('refuses a fee together with an amount to pass on', function () {
        $error = thrownBy(fn () => shared(['application_fee_amount' => 10, 'transfer_data' => ['destination' => $this->fake->connectAccount()->id, 'amount' => 50]]));

        expect($error->getStripeCode())->toBe('parameters_exclusive')->and($error->getStripeParam())->toBe('application_fee_amount');
    });

    it('refuses an account that passes a payment on to itself', function () {
        $seller = $this->fake->connectAccount()->id;
        $error = thrownBy(fn () => shared(['transfer_data' => ['destination' => $seller]], ['stripe_account' => $seller]));

        expect($error->getHttpStatus())->toBe(400)
            ->and($error->getStripeCode())->toBeNull()
            ->and($error->getStripeParam())->toBe('transfer_data[destination]');
    });

    it('names the charge when its transfers do not fit', function (array $given) {
        $charge = shared([])->latest_charge->id;
        $error = thrownBy(fn () => stripe()->transfers->create($given + ['amount' => 100, 'currency' => 'gbp', 'destination' => $this->fake->connectAccount()->id, 'source_transaction' => $charge]));

        expect($error->getHttpStatus())->toBe(400)->and($error->getStripeParam())->toBe('source_transaction');
    })->with(['too much' => [['amount' => 10001]], 'another currency' => [['currency' => 'usd']]]);

    it('reverses a transfer without a fee, also when the fee was asked for', function () {
        shared([]);
        $id = stripe()->transfers->create(['amount' => 1000, 'currency' => 'gbp', 'destination' => $this->fake->connectAccount()->id])->id;

        expect(stripe()->transfers->createReversal($id, ['amount' => 100, 'refund_application_fee' => true])->amount)->toBe(100);
    });

    it('refunds nothing of a fee that was refunded already', function () {
        $fee = shared(['application_fee_amount' => 500, 'transfer_data' => ['destination' => $this->fake->connectAccount()->id]])->latest_charge->application_fee;
        stripe()->applicationFees->createRefund($fee);
        $nothing = stripe()->applicationFees->createRefund($fee);
        $after = stripe()->applicationFees->retrieve($fee);

        expect($nothing->amount)->toBe(0)
            ->and($nothing->balance_transaction)->toBeNull()
            ->and(array_filter(stripe()->events->all()->data, fn ($event): bool => $event->type === 'application_fee.refunded'))->toHaveCount(2)
            ->and(thrownBy(fn () => stripe()->applicationFees->createRefund($fee, ['amount' => 0]))->getStripeCode())->toBe('parameter_invalid_integer')
            ->and($after->amount_refunded)->toBe(500)
            ->and($after->refunds->total_count)->toBe(2)
            ->and(balanceOf())->toBe([0, 0])
            ->and(thrownBy(fn () => stripe()->applicationFees->createRefund($fee, ['amount' => 1]))->getStripeParam())->toBe('amount');
    });

    it('writes every movement to the balance of the account it belongs to', function () {
        $seller = $this->fake->connectAccount()->id;
        $payment = shared(['application_fee_amount' => 1000, 'transfer_data' => ['destination' => $seller]]);
        stripe()->transfers->update($payment->latest_charge->transfer, ['description' => 'March']);
        stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 2000, 'reverse_transfer' => true, 'refund_application_fee' => true]);
        $transfer = stripe()->transfers->retrieve($payment->latest_charge->transfer);
        $received = $transfer->destination_payment;
        $refund = $transfer->reversals->data[0]->destination_payment_refund;
        $rows = fn (array $options = []): array => array_values(array_filter(
            array_map(fn ($entry): array => [$entry->type, $entry->reporting_category, $entry->source, $entry->amount, $entry->description], stripe()->balanceTransactions->all([], $options)->data),
            fn (array $row): bool => ! in_array($row[0], ['charge', 'payment', 'refund', 'transfer'], true),
        ));

        expect($rows())->toEqualCanonicalizing([
            ['application_fee', 'platform_earning', $payment->latest_charge->application_fee, 1000, null],
            ['transfer_refund', 'transfer_reversal', $transfer->id, 2000, 'REFUND FOR TRANSFER (March)'],
            ['application_fee_refund', 'platform_earning_refund', $payment->latest_charge->application_fee, -200, 'REFUND FOR APPLICATION FEE'],
        ])->and($rows(['stripe_account' => $seller]))->toEqualCanonicalizing([
            ['payment_refund', 'refund', $refund, -2000, 'REFUND FOR PAYMENT'],
            ['adjustment', 'fee', $received, 200, "Application fee refund for {$received}"],
        ]);
    });

    it('shows the connected account the refund of what it received', function () {
        $seller = $this->fake->connectAccount()->id;
        $account = ['stripe_account' => $seller];
        $payment = shared(['application_fee_amount' => 1000, 'transfer_data' => ['destination' => $seller]]);
        stripe()->refunds->create(['payment_intent' => $payment->id, 'amount' => 2000, 'reverse_transfer' => true]);
        $transfer = stripe()->transfers->retrieve($payment->latest_charge->transfer);
        $reversal = $transfer->reversals->data[0];
        $refund = stripe()->refunds->retrieve($reversal->destination_payment_refund, [], $account);
        $updated = stripe()->refunds->update($refund->id, ['metadata' => ['a' => 'b']], $account);

        expect($refund->id)->toStartWith('pyr_')
            ->and($refund->amount)->toBe(2000)
            ->and($refund->charge)->toBe($transfer->destination_payment)
            ->and($refund->payment_intent)->toBeNull()
            ->and($refund->status)->toBe('succeeded')
            ->and($refund->transfer_reversal)->toBe($reversal->id)
            ->and($refund->source_transfer_reversal)->toBe($reversal->id)
            ->and(stripe()->balanceTransactions->retrieve($refund->balance_transaction, [], $account)->source)->toBe($refund->id)
            ->and(stripe()->refunds->all(['charge' => $transfer->destination_payment], $account)->data[0]->id)->toBe($refund->id)
            ->and($updated->metadata->toArray())->toBe(['a' => 'b'])
            ->and(contentOf('charge.refund.updated')->id)->toBe($refund->id)
            ->and($this->fake->lastEvent('charge.refund.updated')->account)->toBe($seller)
            ->and(Version::isBefore('2024-10-28.acacia') || contentOf('refund.updated')->id === $refund->id)->toBeTrue()
            ->and(thrownBy(fn () => stripe()->refunds->retrieve($refund->id))->getHttpStatus())->toBe(404);
    });

    it('sends the events of the transfer and the fee after those of the payment', function () {
        $seller = $this->fake->connectAccount()->id;
        shared(['capture_method' => 'automatic_async', 'application_fee_amount' => 1000, 'transfer_data' => ['destination' => $seller]]);
        $types = array_map(fn ($event): string => $event->type, array_reverse(stripe()->events->all()->data));

        expect(array_slice($types, -5))->toBe(['payment_intent.created', 'charge.succeeded', 'payment_intent.succeeded', 'transfer.created', 'application_fee.created'])
            ->and(contentOf('payment.created')->id)->toBe(stripe()->transfers->all()->data[0]->destination_payment)
            ->and($this->fake->lastEvent('payment.created')->account)->toBe($seller);
    });

    it('says in its events what a reversal and a refunded fee looked like before', function () {
        $charge = shared(['application_fee_amount' => 1000, 'transfer_data' => ['destination' => $this->fake->connectAccount()->id]])->latest_charge;
        $before = fn (string $type) => json_decode($this->fake->lastEvent($type)->payload, true)['data']['previous_attributes'] ?? null;
        stripe()->transfers->createReversal($charge->transfer, ['amount' => 500]);
        $part = $before('transfer.reversed');
        stripe()->transfers->createReversal($charge->transfer, ['refund_application_fee' => true]);

        expect($part)->toEqual(['amount_reversed' => 0, 'reversals' => ['data' => [], 'total_count' => 0]])
            ->and(array_keys($before('transfer.reversed')))->toEqualCanonicalizing(['amount_reversed', 'reversals', 'reversed'])
            ->and($before('transfer.reversed')['reversals']['total_count'])->toBe(1)
            ->and($before('transfer.reversed')['reversals']['data'])->toHaveCount(1)
            ->and($before('application_fee.refunded'))->toBeNull();
    });

    it('sends the event of the transfer first when the money is captured at once or by hand', function (string $method) {
        $payment = shared(['capture_method' => $method, 'application_fee_amount' => 1000, 'transfer_data' => ['destination' => $this->fake->connectAccount()->id]]);
        if ($method === 'manual') {
            stripe()->paymentIntents->capture($payment->id);
        }
        $types = array_map(fn ($event): string => $event->type, array_reverse(stripe()->events->all()->data));

        expect(array_values(array_intersect($types, ['transfer.created', 'payment_intent.succeeded', 'application_fee.created'])))
            ->toBe(['transfer.created', 'payment_intent.succeeded', 'application_fee.created']);
    })->with(['automatic', 'manual']);

    it('gives the charge the group that a transfer names', function () {
        $payment = shared([]);
        stripe()->transfers->create(['amount' => 100, 'currency' => 'gbp', 'destination' => $this->fake->connectAccount()->id, 'source_transaction' => $payment->latest_charge->id, 'transfer_group' => 'ORDER11']);

        expect(stripe()->charges->retrieve($payment->latest_charge->id)->transfer_group)->toBe('ORDER11')
            ->and(stripe()->paymentIntents->retrieve($payment->id)->transfer_group)->toBeNull();
    });

    it('lists the refunds of an account in the order that they were made', function () {
        $seller = $this->fake->connectAccount()->id;
        $account = ['stripe_account' => $seller];
        shared([]);
        $refund = fn (): string => stripe()->refunds->create(['payment_intent' => shared([], $account)->id], $account)->id;
        $first = $refund();
        $transfer = stripe()->transfers->create(['amount' => 100, 'currency' => 'gbp', 'destination' => $seller]);
        $second = stripe()->transfers->createReversal($transfer->id)->destination_payment_refund;
        $third = $refund();
        $cancelled = thrownBy(fn () => stripe()->refunds->cancel($second, [], $account));

        expect(array_map(fn ($one): string => $one->id, stripe()->refunds->all([], $account)->data))->toBe([$third, $second, $first])
            ->and($cancelled)->toBeInstanceOf(UnsupportedRequest::class);
        StripeFake::finish();
    });

    it('refuses the same in Checkout and on an invoice', function () {
        $seller = $this->fake->connectAccount()->id;
        $account = ['stripe_account' => $seller];
        $open = fn (array $data, array $options = []) => stripe()->checkout->sessions->create([
            'mode' => 'payment', 'success_url' => 'https://example.com', 'payment_intent_data' => ['transfer_data' => $data],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']]]],
        ], $options);
        $over = thrownBy(fn () => $open(['destination' => $seller, 'amount' => 1500]));
        $self = thrownBy(fn () => $open(['destination' => $seller], $account));
        $customer = stripe()->customers->create([], $account)->id;
        $invoice = thrownBy(fn () => stripe()->invoices->create(['customer' => $customer, 'transfer_data' => ['destination' => $seller]], $account));

        expect([$over->getHttpStatus(), $over->getStripeCode(), $over->getStripeParam()])->toBe([400, null, null])
            ->and($self->getStripeParam())->toBe('payment_intent_data[transfer_data][destination]')
            ->and($invoice->getStripeParam())->toBe('transfer_data[destination]');
    });

    it('passes on no more than what is paid in Checkout', function () {
        $seller = $this->fake->connectAccount()->id;
        stripe()->promotionCodes->create((Version::isBefore('2025-09-30.clover') ? ['coupon' => stripe()->coupons->create(['percent_off' => 50])->id] : ['promotion' => ['type' => 'coupon', 'coupon' => stripe()->coupons->create(['percent_off' => 50])->id]]) + ['code' => 'HALF']);
        $id = stripe()->checkout->sessions->create([
            'mode' => 'payment', 'success_url' => 'https://example.com', 'allow_promotion_codes' => true, 'payment_intent_data' => ['transfer_data' => ['destination' => $seller, 'amount' => 800]],
            'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 1000, 'product_data' => ['name' => 'Mug']]]],
        ])->id;
        $this->fake->checkout($id)->entersPromotionCode('HALF');
        $this->fake->checkout($id)->completes();

        expect(stripe()->transfers->all()->data[0]->amount)->toBe(500);
    });
});

it('takes a refund of settled money out of what is available', function () {
    $payment = paid();
    $this->fake->fundsBecomeAvailable();
    stripe()->refunds->create(['payment_intent' => $payment, 'amount' => 4000]);

    expect(balanceOf())->toBe([6000, 0]);
});

it('takes a refund of waiting money out of what is still pending', function () {
    stripe()->refunds->create(['payment_intent' => paid(), 'amount' => 4000]);

    expect(balanceOf())->toBe([0, 6000]);
});
