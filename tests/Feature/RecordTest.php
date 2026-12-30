<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/billing/customer/tax-ids Checked in Stripe test mode on 2026-12-28.
it('keeps the tax IDs of a customer, and puts them on invoices', function () {
    $customer = stripe()->customers->create(['tax_id_data' => [['type' => 'gb_vat', 'value' => 'GB123456789']]])->id;
    $other = stripe()->customers->createTaxId($customer, ['type' => 'eu_vat', 'value' => 'DE123456789']);
    $invoice = stripe()->invoices->create(['customer' => $customer]);

    expect($other->country)->toBe('DE')
        ->and($other->verification->status)->toBe('pending')
        ->and(stripe()->customers->allTaxIds($customer)->data)->toHaveCount(2)
        ->and(stripe()->customers->retrieve($customer, ['expand' => ['tax_ids']])->tax_ids->data)->toHaveCount(2)
        ->and($invoice->customer_tax_ids)->toHaveCount(2)
        ->and(contentOf('customer.tax_id.created')->id)->toBe($other->id);

    stripe()->invoices->finalizeInvoice($invoice->id);
    stripe()->customers->deleteTaxId($customer, $other->id);

    expect(stripe()->invoices->retrieve($invoice->id)->customer_tax_ids)->toHaveCount(2)
        ->and(stripe()->customers->allTaxIds($customer)->data)->toHaveCount(1);
});

// Checked in Stripe test mode on 2026-12-28.
it('refuses a tax ID that is wrong or known already', function () {
    $customer = customer();
    $of = stripe()->customers;
    $of->createTaxId($customer, ['type' => 'gb_vat', 'value' => 'GB123456789']);
    $wrong = thrownBy(fn () => $of->createTaxId($customer, ['type' => 'gb_vat', 'value' => '1']));

    expect($wrong->getStripeCode())->toBe('tax_id_invalid')
        ->and($wrong->getStripeParam())->toBe('value')
        ->and(thrownBy(fn () => $of->createTaxId($customer, ['type' => 'gb_vat', 'value' => 'GB123456789']))->getStripeCode())->toBe('resource_already_exists');
});

// https://docs.stripe.com/api/plans Checked in Stripe test mode on 2026-12-28.
it('has a plan for every recurring price', function () {
    $plan = stripe()->plans->create(['id' => 'gold', 'amount' => 900, 'currency' => 'gbp', 'interval' => 'month', 'product' => ['name' => 'Gold']]);

    expect($plan->id)->toBe('gold')
        ->and(stripe()->prices->retrieve('gold')->unit_amount)->toBe(900)
        ->and(stripe()->plans->retrieve(monthly())->amount)->toBe(1000)
        ->and(stripe()->plans->all()->data)->toHaveCount(2)
        ->and(eventTypes())->toContain('plan.created', 'price.created');

    $subscription = stripe()->subscriptions->create(['customer' => member(), 'items' => [['plan' => 'gold']]]);

    expect(invoiceOf($subscription)->total)->toBe(900);

    stripe()->plans->delete('gold');

    expect(thrownBy(fn () => stripe()->plans->retrieve('gold'))->getHttpStatus())->toBe(404);
});

// https://docs.stripe.com/api/files Checked in Stripe test mode on 2026-12-28.
it('takes a file, and shares it with a link', function () {
    $path = tempnam(sys_get_temp_dir(), 'receipt').'.png';
    file_put_contents($path, 'image');
    $file = stripe()->files->create(['purpose' => 'dispute_evidence', 'file' => fopen($path, 'r')]);
    $link = stripe()->fileLinks->create(['file' => $file->id]);
    unlink($path);

    expect($file->size)->toBe(5)
        ->and($file->type)->toBe('png')
        ->and($file->filename)->toBe(basename($path))
        ->and($link->file)->toBe($file->id)
        ->and($link->expired)->toBeFalse()
        ->and(stripe()->files->all(['purpose' => 'dispute_evidence'])->data)->toHaveCount(1)
        ->and(stripe()->fileLinks->update($link->id, ['expires_at' => 'now'])->expired)->toBeTrue();
});

// https://docs.stripe.com/file-upload#download-file-contents
it('gives back what is in a file', function () {
    $path = tempnam(sys_get_temp_dir(), 'receipt').'.png';
    $content = str_repeat("\x89image", 5000);
    file_put_contents($path, $content);
    $file = stripe()->files->create(['purpose' => 'dispute_evidence', 'file' => fopen($path, 'r')]);
    unlink($path);
    $key = ['Authorization: Bearer sk_test_x', 'Stripe-Version: '.Stripe\Stripe::getApiVersion()];
    $chunks = [];

    [$whole, $status, $headers] = installedClient()->request('get', $file->url, $key, [], false);
    installedClient('_streamingHttpClient')->requestStream('get', $file->url, $key, [], false, function (string $chunk) use (&$chunks) {
        $chunks[] = $chunk;
    });
    [$error, $missing] = installedClient()->request('get', 'https://files.stripe.com/v1/files/file_unknown/contents', $key, [], false);

    expect($whole)->toBe($content)
        ->and($status)->toBe(200)
        ->and($headers['Content-Type'])->toBe('image/png')
        ->and(implode('', $chunks))->toBe($content)
        ->and(count($chunks))->toBeGreaterThan(1)
        ->and($missing)->toBe(404)
        ->and($error)->toContain('file_unknown');
});

// https://docs.stripe.com/api/radar/value_lists Checked in Stripe test mode on 2026-12-28.
it('keeps lists of values', function () {
    $list = stripe()->radar->valueLists->create(['alias' => 'blocked', 'name' => 'Blocked', 'item_type' => 'email']);
    $item = stripe()->radar->valueListItems->create(['value_list' => $list->id, 'value' => 'sam@shop.test']);

    expect(stripe()->radar->valueLists->retrieve($list->id)->list_items->data)->toHaveCount(1)
        ->and(stripe()->radar->valueListItems->all(['value_list' => $list->id])->data[0]->value)->toBe('sam@shop.test')
        ->and(thrownBy(fn () => stripe()->radar->valueLists->create(['alias' => 'blocked', 'name' => 'x']))->getHttpStatus())->toBe(400);

    stripe()->radar->valueListItems->delete($item->id);

    expect(stripe()->radar->valueListItems->all(['value_list' => $list->id])->data)->toBe([])
        ->and(stripe()->radar->valueLists->delete($list->id)->deleted)->toBeTrue();
});

// https://docs.stripe.com/api/customers/create
it('keeps the shipping address, languages and tax status of a customer', function () {
    $customer = stripe()->customers->create(['shipping' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'country' => 'GB']], 'preferred_locales' => ['en', 'fr'], 'tax_exempt' => 'reverse']);

    expect($customer->shipping->address->line1)->toBe('1 High Street')
        ->and($customer->preferred_locales)->toBe(['en', 'fr'])
        ->and($customer->tax_exempt)->toBe('reverse')
        ->and(stripe()->customers->update($customer->id, ['shipping' => ''])->shipping)->toBeNull();
});
