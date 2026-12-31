<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\ChangedField;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\LostField;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\WebhookUpgrade;
use Stripe\Util\ApiVersion;

beforeEach(fn () => $this->fake = StripeFake::install());

function upgradeFrom(string $from, string $to, Closure $do): WebhookUpgrade
{
    test()->fake->webhooksHaveVersion($from);
    $upgrade = test()->fake->webhookUpgrade($to);
    $do();

    return $upgrade;
}

/** @param  list<LostField|ChangedField>  $fields */
function fieldAt(array $fields, string $path, string $event): LostField|ChangedField|null
{
    return array_values(array_filter($fields, fn (LostField|ChangedField $field): bool => $field->path === $path && in_array($event, $field->events, true)))[0] ?? null;
}

// https://docs.stripe.com/changelog/basil/2025-03-31/deprecate-subscription-current-period-start-and-end
it('says that the period of a subscription moved to its items', function () {
    $upgrade = upgradeFrom('2025-02-24.acacia', '2025-03-31.basil', function () use (&$subscription): void {
        $subscription = subscribe();
        test()->fake->subscription($subscription->id)->renews();
    });
    $end = fieldAt($upgrade->lostFields(), 'data.object.current_period_end', 'customer.subscription.created');
    $before = fieldAt($upgrade->lostFields(), 'data.previous_attributes.current_period_end', 'customer.subscription.updated');

    expect($end?->events)->toBe(['customer.subscription.created', 'customer.subscription.updated'])
        ->and($end->value)->toBeInt()
        ->and([$end->nowIn, $end->since])->toBe(['data.object.items.data[].current_period_end', '2025-03-31.basil'])
        ->and([$before?->nowIn, $before?->since])->toBe(['data.previous_attributes.items.data[].current_period_end', '2025-03-31.basil']);
});

it('says where the subscription and the price of an invoice are now, and what is nowhere', function () {
    $lost = upgradeFrom('2025-02-24.acacia', '2025-03-31.basil', fn () => subscribe())->lostFields();
    $in = fn (string $path): ?string => fieldAt($lost, $path, 'invoice.paid')?->nowIn;

    expect($in('data.object.subscription'))->toBe('data.object.parent.subscription_details.subscription')
        ->and($in('data.object.lines.data[].price'))->toBe('data.object.lines.data[].pricing.price_details.price')
        ->and(fieldAt($lost, 'data.object.payment_intent', 'invoice.paid')?->value)->toStartWith('pi_')
        ->and($in('data.object.payment_intent'))->toBeNull()
        ->and(fieldAt($lost, 'data.object.quote', 'invoice.paid')?->value)->toBeNull()
        ->and(fieldAt($lost, 'data.object.customer', 'invoice.paid'))->toBeNull();

    $isEmpty = array_map(fn (LostField $field): bool => $field->value === null, $lost);
    expect(array_search(true, $isEmpty, true))->toBe(count(array_filter($isEmpty, fn (bool $one): bool => ! $one)));
});

it('finds a coupon by the ID that the application chose', function () {
    onlySince('2024-06-20'); // A subscription took one coupon before.
    $upgrade = upgradeFrom('2025-08-27.basil', '2025-09-30.clover', function (): void {
        stripe()->coupons->create(['id' => 'SUMMER', 'percent_off' => 20, 'duration' => 'once']);
        subscribe(extra: ['discounts' => [['coupon' => 'SUMMER']]]);
    });
    $coupon = fieldAt($upgrade->lostFields(), 'data.object.coupon', 'customer.discount.created');

    expect([$coupon?->nowIn, $coupon?->since])->toBe(['data.object.source.coupon', '2025-09-30.clover']);
});

it('says what differs, and which events are no longer sent', function () {
    $upgrade = upgradeFrom('2025-02-24.acacia', '2018-11-08', function (): void {
        stripe()->paymentIntents->create(confirmed('pm_card_authenticationRequired'));
        stripe()->refunds->create(['payment_intent' => paid(), 'amount' => 400]);
    });
    $status = fieldAt($upgrade->changedFields(), 'data.object.status', 'payment_intent.requires_action');

    expect([$status?->before, $status?->after])->toBe(['requires_action', 'requires_source_action'])
        ->and($upgrade->lostEvents())->toHaveKey('refund.created', null)
        ->and($upgrade->report())->toContain("Events that are no longer sent\n  refund.created", 'was "requires_action", and is now "requires_source_action"');
})->skip(fn () => ApiVersion::CURRENT < '2024-10-28.acacia', 'The refund has no event of its own.');

it('compares versions from before those of stripe-php, also with the oldest of these', function () {
    $lost = upgradeFrom('2018-11-08', '2023-08-16', fn () => subscribe())->lostFields();

    expect(fieldAt($lost, 'data.object.billing', 'customer.subscription.created')?->nowIn)->toBe('data.object.collection_method');
});

it('leaves what the application receives as it was', function () {
    $this->fake->webhooksHaveVersion('2024-06-20');
    $this->fake->webhookUpgrade('2026-12-16.endive');
    stripe()->refunds->create(['payment_intent' => paid()]);
    $types = array_map(fn ($event): string => $event->type, $this->fake->events());

    expect($types)->toContain('charge.refunded')->not->toContain('refund.created')
        ->and($this->fake->lastEvent('charge.refunded')->decoded()->api_version)->toBe('2024-06-20');
});

it('only looks at the types of the endpoint, and at events since the first call', function () {
    $this->fake->webhooksHaveVersion('2025-02-24.acacia');
    subscribe();
    $before = count($this->fake->events());
    $this->fake->webhookUpgrade('2025-03-31.basil');
    subscribe();
    $upgrade = $this->fake->webhookUpgrade('2025-03-31.basil', ['customer.subscription.created']);

    expect(array_unique(array_merge(...array_map(fn (LostField $field): array => $field->events, $upgrade->lostFields()))))->toBe(['customer.subscription.created'])
        ->and($upgrade->report())->toContain("1 event of 1 type compared.\n{$before} earlier events not compared");
});

it('does not pass when there is nothing to compare', function () {
    subscribe();
    $upgrade = $this->fake->webhookUpgrade('2025-03-31.basil');

    expect(fn () => $upgrade->lostFields())->toThrow(StripeFakeException::class, 'before your application does anything');
    customer();
    expect(fn () => $this->fake->webhookUpgrade('2025-03-31.basil', ['invoice.paid'])->report())->toThrow(StripeFakeException::class, 'Stripe has only sent customer.created.')
        ->and(fn () => $this->fake->webhookUpgrade('2016-07-06'))->toThrow(StripeFakeException::class, '2017-04-06');
});

it('writes a report', function () {
    $upgrade = upgradeFrom('2025-02-24.acacia', '2025-03-31.basil', fn () => subscribe());
    $same = $this->fake->webhookUpgrade('2025-02-24.acacia', ['customer.created']);
    customer();

    expect($upgrade->report())->toStartWith("Your webhooks in 2025-03-31.basil, compared with 2025-02-24.acacia\n")
        ->toContain("Lost in customer.subscription.created\n", "\n    now in data.object.items.data[].current_period_end\n", 'but empty in this test', 'https://docs.stripe.com/changelog/basil#2025-03-31.basil')
        ->and($same->report())->toEndWith("\nNothing is lost.\n");
});

it('answers on the local server', function () {
    $server = new Server;
    $send = fn (string $target, string $body): stdClass => json_decode((string) $server->answer(new Request('POST', $target, ['authorization' => 'Bearer sk_test_one', 'content-type' => 'application/x-www-form-urlencoded', 'stripe-version' => '2025-02-24.acacia'], $body))?->body);

    $empty = $send('/_fake', '[["webhookUpgrade", "2025-03-31.basil"]]')->result;
    $price = $send('/v1/prices', 'currency=gbp&unit_amount=1000&recurring[interval]=month&product_data[name]=Pro')->id;
    $customer = $send('/v1/customers', 'payment_method=pm_card_visa&invoice_settings[default_payment_method]=pm_card_visa')->id;
    $send('/v1/subscriptions', "customer={$customer}&items[0][price]={$price}");
    $result = $send('/_fake', '[["webhookUpgrade", "2025-03-31.basil", ["customer.subscription.created"]]]')->result;
    $end = array_values(array_filter($result->lostFields, fn (stdClass $field): bool => $field->path === 'data.object.current_period_end'))[0];

    expect([$empty->events, $empty->lostFields, $result->events, $result->comparedWith])->toEqual([0, [], 1, ['2025-02-24.acacia']])
        ->and($result->lostEvents)->toEqual(new stdClass)
        ->and($end->nowIn)->toBe('data.object.items.data[].current_period_end')
        ->and($send('/_fake', '[["webhookUpgrade", "2025-03-31.basil"], ["report"]]')->result)->toStartWith('Your webhooks in 2025-03-31.basil');
});
