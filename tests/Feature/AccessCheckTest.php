<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\AccessStep;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Server\Request;
use JonoBuilds\StripeFake\Server\Server;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\WebhookEvent;
use PHPUnit\Framework\AssertionFailedError;
use Stripe\StripeClient;

/* An application that keeps the status of each customer, which it learns from webhooks. */

beforeEach(function () {
    $this->stripe = StripeFake::install();
    $this->client = new StripeClient('sk_test_example');
    $price = $this->client->prices->create(['currency' => 'gbp', 'unit_amount' => 1500, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Video plan']])->id;
    $this->statuses = [];
    $this->listensTo = ['customer.subscription.created', 'customer.subscription.updated', 'customer.subscription.deleted'];
    $this->lets = ['trialing', 'active'];

    $this->subscribe = function (array $with = [], string $card = 'pm_card_visa') use ($price): string {
        $customer = $this->client->customers->create(['payment_method' => $card, 'invoice_settings' => ['default_payment_method' => $card]])->id;

        return $this->client->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], ...$with])->id;
    };
    $this->hasAccess = fn (string $customer): bool => in_array($this->statuses[$customer] ?? null, $this->lets, true);
    $this->deliver = fn () => $this->stripe->deliverWebhooks(function (mixed $webhook, WebhookEvent $event): void {
        $subscription = json_decode($event->payload)->data->object;
        $this->statuses[$subscription->customer] = $subscription->status;
    }, types: $this->listensTo);
    $this->check = fn (mixed ...$with): array => $this->stripe->checkAccess(...[...['subscribe' => fn () => ($this->subscribe)(), 'hasAccess' => $this->hasAccess, 'deliver' => $this->deliver], ...$with]);
    $this->shown = fn (array $steps): array => array_map(fn (AccessStep $step): array => [$step->story, $step->happened, $step->status, $step->access, $step->hasAccess], $steps);
});

it('takes a customer through every story without a trial', function () {
    expect(($this->shown)(($this->check)()))->toBe([
        ['renewal', 'the customer subscribes', 'active', true, true],
        ['renewal', 'the renewal is paid', 'active', true, true],
        ['renewal', 'the subscription is cancelled at once', 'canceled', false, false],
        ['failed_renewal', 'the customer subscribes', 'active', true, true],
        ['failed_renewal', 'the renewal is declined', 'past_due', null, false],
        ['failed_renewal', 'a retry is paid', 'active', true, true],
        ['failed_renewal', 'the next renewal is declined', 'past_due', null, false],
        ['failed_renewal', 'the last retry fails', 'canceled', false, false],
        ['cancellation', 'the customer subscribes', 'active', true, true],
        ['cancellation', 'the customer cancels, for the end of the period', 'active', true, true],
        ['cancellation', 'the customer wants to stay after all', 'active', true, true],
        ['cancellation', 'the renewal is paid', 'active', true, true],
        ['cancellation', 'the customer cancels, for the end of the period', 'active', true, true],
        ['cancellation', 'the period ends', 'canceled', false, false],
        ['refund', 'the customer subscribes', 'active', true, true],
        ['refund', 'you refund the payment in the Dashboard', 'active', null, true],
        ['refund', 'the renewal is paid', 'active', true, true],
        ['refund', 'the subscription is cancelled at once', 'canceled', false, false],
        ['dispute', 'the customer subscribes', 'active', true, true],
        ['dispute', 'the customer disputes the payment', 'active', null, true],
        ['dispute', 'you win the dispute', 'active', true, true],
        ['dispute', 'the renewal is paid', 'active', true, true],
        ['dispute', 'the customer disputes that payment too', 'active', null, true],
        ['dispute', 'you lose the dispute', 'active', null, true],
        ['dispute', 'the subscription is cancelled at once', 'canceled', false, false],
    ]);
});

it('begins every story with the trial that the application gives', function () {
    $steps = ($this->shown)(($this->check)(subscribe: fn () => ($this->subscribe)(['trial_period_days' => 14])));

    expect(array_slice($steps, 0, 9))->toBe([
        ['trial', 'the customer starts a trial', 'trialing', true, true],
        ['trial', 'the trial ends and the card is charged', 'active', true, true],
        ['trial', 'the subscription is cancelled at once', 'canceled', false, false],
        ['cancelled_trial', 'the customer starts a trial', 'trialing', true, true],
        ['cancelled_trial', 'the customer cancels, for the end of the trial', 'trialing', true, true],
        ['cancelled_trial', 'the trial ends', 'canceled', false, false],
        ['unpaid_trial', 'the customer starts a trial', 'trialing', true, true],
        ['unpaid_trial', 'the trial ends and the card is declined', 'past_due', null, false],
        ['unpaid_trial', 'the last retry fails', 'canceled', false, false],
    ])->and($steps[10])->toBe(['renewal', 'the trial ends and the card is charged', 'active', true, true]);
});

it('finds an application that never hears of a cancellation', function () {
    $this->listensTo = ['customer.subscription.created', 'customer.subscription.updated'];

    expect(fn () => ($this->check)(stories: ['failed_renewal', 'cancellation']))->toThrow(AssertionFailedError::class, <<<'TEXT'
          cancellation
          ✓ the customer subscribes (active): has access
          ✓ the customer cancels, for the end of the period (active): has access
          ✓ the customer wants to stay after all (active): has access
          ✓ the renewal is paid (active): has access
          ✓ the customer cancels, for the end of the period (active): has access
          ✗ the period ends (canceled): still has access, and should not
        TEXT);
});

it('compares what is up to you once you have said it', function (string $choice, string $story, bool $has) {
    $this->lets = $has ? ['trialing', 'active', 'past_due'] : ['trialing', 'active'];
    $does = $choice === 'pastDue' ? $has : true;

    ($this->check)(...[$choice => $does, 'stories' => [$story]]);
    ($this->check)(...[$choice => null, 'stories' => [$story]]);
    expect(fn () => ($this->check)(...[$choice => ! $does, 'stories' => [$story]]))->toThrow(AssertionFailedError::class, "You decided about {$choice} yourself");
})->with([
    ['pastDue', 'failed_renewal', true],
    ['pastDue', 'failed_renewal', false],
    ['refunded', 'refund', true],
    ['disputed', 'dispute', true],
]);

it('goes by the settings of the account for the last retry', function (string $status, ?bool $access) {
    $this->stripe->afterLastRetry($status);
    $this->stripe->retriesPaymentsAfter(3, 5);

    $steps = ($this->shown)(($this->check)(stories: ['failed_renewal']));

    expect($steps[4])->toBe(['failed_renewal', 'the last retry fails', $status, $access, false])
        ->and($steps[5][1])->toBe('the subscription is cancelled at once');
})->with([['unpaid', false], ['past_due', null]]);

it('ends a story when the application cancels the subscription itself', function () {
    $deliver = function (): void {
        foreach ($this->stripe->events() as $event) {
            if ($event->type === 'charge.dispute.created') {
                $id = $this->stripe->lastEvent('customer.subscription.created')->payload;
                $id = json_decode($id)->data->object->id;
                if ($this->client->subscriptions->retrieve($id)->status !== 'canceled') {
                    $this->client->subscriptions->cancel($id);
                }
            }
        }
        ($this->deliver)();
    };

    expect(($this->shown)(($this->check)(deliver: $deliver, stories: ['dispute'])))->toBe([
        ['dispute', 'the customer subscribes', 'active', true, true],
        ['dispute', 'the customer disputes the payment', 'canceled', false, false],
        ['dispute', 'you win the dispute', 'canceled', false, false],
    ]);
});

it('moves the clock of an application that compares dates', function (bool $follows) {
    $now = new DateTimeImmutable;
    $paidUntil = [];
    if ($follows) {
        $this->stripe->timeFollows(function () use (&$now) {
            return $now;
        });
    }

    $this->stripe->checkAccess(
        subscribe: function () use (&$now): string {
            return ($this->subscribe)(['trial_end' => $now->getTimestamp() + 14 * 86400]); // Stripe refuses a time that is over.
        },
        hasAccess: function (string $customer) use (&$now, &$paidUntil): bool {
            return ($paidUntil[$customer] ?? 0) + 3600 > $now->getTimestamp();
        },
        deliver: function () use (&$paidUntil): void {
            $this->stripe->deliverWebhooks(function (mixed $webhook, WebhookEvent $event) use (&$paidUntil): void {
                $object = json_decode($event->payload)->data->object;
                if ($event->type === 'invoice.paid') {
                    $paidUntil[$object->customer] = $object->lines->data[0]->period->end;
                } elseif ($event->type === 'customer.subscription.deleted') {
                    $paidUntil[$object->customer] = 0;
                }
            });
        },
        travel: function (DateTimeInterface $time) use (&$now): void {
            $now = DateTimeImmutable::createFromInterface($time);
        },
        pastDue: false,
    );

    expect($now->getTimestamp())->toBeGreaterThan(time() + 300 * 86400);
})->with([false, true]);

it('says that the clock of the application stood still', function () {
    expect(fn () => ($this->check)(subscribe: fn () => ($this->subscribe)(['trial_end' => time() + 14 * 86400])))
        ->toThrow(StripeFakeException::class, 'the clock of your application did not move. Pass travel');
});

it('needs travel when the time follows the application', function () {
    $this->stripe->timeFollows(fn () => new DateTimeImmutable);

    expect(fn () => ($this->check)())->toThrow(StripeFakeException::class, 'Pass travel')
        ->and(fn () => ($this->check)(travel: fn () => null))->toThrow(StripeFakeException::class, 'travel did not move it');
});

it('says why a story cannot begin', function (Closure $subscribe, string $why) {
    expect(fn () => ($this->check)(subscribe: fn () => $subscribe->call($this)))->toThrow(StripeFakeException::class, $why);
})->with([
    'nothing returned' => [fn () => null, 'has to return the ID'],
    'another ID' => [fn () => 'sub_nobody', "not 'sub_nobody'"],
    'not paid' => [fn () => ($this->subscribe)(['payment_behavior' => 'default_incomplete']), 'its status is incomplete'],
    'ends already' => [fn () => ($this->subscribe)(['cancel_at_period_end' => true]), 'set to end already'],
    'sent invoices' => [fn () => ($this->subscribe)(['collection_method' => 'send_invoice', 'days_until_due' => 7]), 'its invoices are sent'],
]);

it('refuses other mistakes', function () {
    expect(fn () => ($this->check)(stories: ['holiday']))->toThrow(StripeFakeException::class, "no story 'holiday'")
        ->and(fn () => ($this->check)(stories: ['trial']))->toThrow(StripeFakeException::class, 'needs a subscription in a trial')
        ->and(fn () => ($this->check)(hasAccess: fn () => null))->toThrow(StripeFakeException::class, 'true or false, and not null');
});

it('takes one story a step at a time', function () {
    $id = ($this->subscribe)();
    expect(fn () => $this->stripe->accessStory($id, 'refund')->expects())->toThrow(StripeFakeException::class, 'not begun');

    $seen = [];
    while ($this->stripe->accessStory($id, 'refund')->goesOn()) {
        $step = $this->stripe->accessStory($id, 'refund')->expects();
        $seen[] = [$step->status, $step->access, $step->choice];
    }

    expect($seen)->toBe([['active', true, null], ['active', null, 'refunded'], ['active', true, null], ['canceled', false, null]])
        ->and(fn () => $this->stripe->accessStory($id, 'refund')->expects())->toThrow(StripeFakeException::class, 'over')
        ->and(fn () => $this->stripe->accessStory($id, 'dispute'))->toThrow(StripeFakeException::class, "in the story 'refund' already");
});

it('tells a story to other languages through the server', function () {
    $server = new Server;
    $ask = function (string $path, string $body) use ($server): mixed {
        $answer = $server->answer(new Request('POST', $path, ['host' => '127.0.0.1:12111', 'authorization' => 'Bearer sk_test_other', 'content-type' => $path === '/_fake' ? 'application/json' : 'application/x-www-form-urlencoded'], $body));

        return json_decode($answer->body, true);
    };
    $customer = $ask('/v1/customers', 'payment_method=pm_card_visa&invoice_settings[default_payment_method]=pm_card_visa')['id'];
    $id = $ask('/v1/subscriptions', "customer={$customer}&items[0][price_data][currency]=gbp&items[0][price_data][unit_amount]=900&items[0][price_data][recurring][interval]=month&items[0][price_data][product]=".$ask('/v1/products', 'name=Plan')['id'])['id'];

    $seen = [];
    while ($ask('/_fake', json_encode([['accessStory', $id, 'failed_renewal'], ['goesOn']]))['result']) {
        $seen[] = $ask('/_fake', json_encode([['accessStory', $id, 'failed_renewal'], ['expects']]))['result'];
    }

    expect($seen)->toHaveCount(5)
        ->and($seen[1])->toBe(['story' => 'failed_renewal', 'happened' => 'the renewal is declined', 'status' => 'past_due', 'access' => null, 'choice' => 'pastDue', 'hasAccess' => null]);
});
