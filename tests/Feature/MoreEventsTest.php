<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;

beforeEach(function () {
    $this->fake = StripeFake::install();
});

afterEach(function () {
    expect(StripeFake::finish())->toBe([]);
});

it('says what the government answered about a tax ID', function () {
    $customer = customer();
    $id = stripe()->customers->createTaxId($customer, ['type' => 'eu_vat', 'value' => 'DE123456789']);

    $this->fake->verifyTaxId($id->id, 'verified', 'Ada GmbH', 'Berlin');

    $data = json_decode($this->fake->lastEvent('customer.tax_id.updated')->payload, true)['data'];
    expect($data['object']['verification'])->toBe(['status' => 'verified', 'verified_address' => 'Berlin', 'verified_name' => 'Ada GmbH'])
        ->and($data['previous_attributes']['verification']['status'])->toBe('pending')
        ->and(stripe()->customers->retrieveTaxId($customer, $id->id)->verification->status)->toBe('verified');
});

it('knows which tax IDs Stripe checks', function () {
    $ein = stripe()->customers->createTaxId(customer(), ['type' => 'us_ein', 'value' => '12-3456789'])->id;
    $vat = stripe()->customers->createTaxId(customer(), ['type' => 'gb_vat', 'value' => 'GB123456789'])->id;

    expect(fn () => $this->fake->verifyTaxId($ein))->toThrow(StripeFakeException::class, 'us_ein')
        ->and(fn () => $this->fake->verifyTaxId($vat, 'perhaps'))->toThrow(StripeFakeException::class, 'perhaps')
        ->and(fn () => $this->fake->verifyTaxId('txi_nope'))->toThrow(StripeFakeException::class, 'txi_nope');
});

it('takes a top-up back', function () {
    $topUp = stripe()->topups->create(['amount' => 5000, 'currency' => 'usd', 'description' => 'Top-up', 'statement_descriptor' => 'Top-up'])->id;
    expect(fn () => $this->fake->topUp($topUp)->reverses())->toThrow(StripeFakeException::class, 'succeeded');
    $this->fake->topUp($topUp)->succeeds();

    $this->fake->topUp($topUp)->reverses();

    expect(stripe()->topups->retrieve($topUp)->status)->toBe('reversed')
        ->and(stripe()->balance->retrieve()->available[0]->amount)->toBe(0)
        ->and(stripe()->balanceTransactions->all()->data[0]->toArray())->toMatchArray(['type' => 'topup_reversal', 'amount' => -5000])
        ->and($this->fake->lastEvent('topup.reversed')->payload)->toContain($topUp);
});

it('says once that a card of a customer is about to expire', function () {
    $this->fake->acceptsCardTokens();
    $card = stripe()->customers->createSource(customer(), ['source' => 'tok_visa']);
    $month = sprintf('%d-%02d', $card->exp_year, $card->exp_month);

    $this->fake->timePasses('3 years');

    $events = array_values(array_filter($this->fake->events(), fn ($event) => $event->type === 'customer.source.expiring'));
    expect($events)->toHaveCount(1)
        ->and(gmdate('Y-m-d', json_decode($events[0]->payload)->created))->toBe("{$month}-01");
});

it('describes an event about an object that it has', function () {
    $customer = customer();

    $event = json_decode($this->fake->customEvent('customer.checked', $customer)->payload);

    expect($event->type)->toBe('customer.checked')
        ->and($event->data->object->id)->toBe($customer)
        ->and(array_map(fn ($one) => $one->type, $this->fake->events()))->not->toContain('customer.checked')
        ->and(fn () => $this->fake->customEvent('customer.checked', 'cus_nope'))->toThrow(StripeFakeException::class, 'cus_nope');
});
