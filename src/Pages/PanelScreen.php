<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Events;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\OutcomeQueue;
use JonoBuilds\StripeFake\PageAddresses;
use JonoBuilds\StripeFake\PaymentMethod;
use JonoBuilds\StripeFake\Server\Delivery;
use JonoBuilds\StripeFake\Server\Webhooks;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tree;
use JonoBuilds\StripeFake\WebhookEvent;

/**
 * What the control panel shows of one key, and what its buttons do. It is for developers, so it is in English only.
 *
 * Showing something changes nothing: the panel looks into the fake, and makes no request that a test could count.
 *
 * @internal
 */
final readonly class PanelScreen
{
    public const TABS = ['customers' => 'Customers', 'payments' => 'Payments', 'subscriptions' => 'Subscriptions', 'events' => 'Events', 'webhooks' => 'Webhooks'];

    /** How many rows a table has, because the page looks again every two seconds. */
    private const ROWS = 100;

    /** How much of an answer of the application is shown. */
    private const MOST_LETTERS = 5000;

    private const PAYMENTS = [
        'declines insufficient_funds' => 'Is declined: too little money',
        'declines generic_decline' => 'Is declined, without a reason',
        'declines expired_card' => 'Is declined: the card has expired',
        'declines lost_card' => 'Is declined: the card was lost',
        'declines fraudulent' => 'Is declined: the bank suspects fraud',
        'requiresAction' => 'Asks the customer to authenticate',
        'staysProcessing' => 'Takes days to arrive',
        'succeedsButLosesResponse' => 'Works, but your application gets no answer',
    ];

    private const DECLINING = 'pm_card_chargeCustomerFail';

    public function __construct(
        private StripeFake $fake,
        private Library $library,
        private Inside $inside,
        private Events $events,
        private OutcomeQueue $payments,
        private PageAddresses $addresses,
        private Webhooks $webhooks,
        /** The path of the panel of this key. */
        private string $path,
        /** What every form sends back. */
        private string $token,
    ) {}

    /**
     * What a button does.
     *
     * @param  array<array-key, mixed>  $form
     * @return string What to tell about it.
     */
    public function act(array $form): string
    {
        $id = Html::text($form, 'id');
        $before = count($this->events->sent);
        $this->fake->catchUp();
        $done = match (Html::text($form, 'do')) {
            'pass' => $this->pass(Html::text($form, 'amount').' '.Html::text($form, 'unit')),
            'plan' => $this->plan(Html::text($form, 'outcome')),
            'unplan' => $this->unplan(),
            'break-card' => $this->giveCard($id, self::DECLINING, 'From now on every payment of this customer is declined.'),
            'mend-card' => $this->giveCard($id, 'pm_card_visa', 'The customer has a card that works again.'),
            'renew' => self::after('The next period has begun.', fn () => $this->fake->subscription($id)->renews()),
            'fail-renewal' => self::after('The next period has begun, and the card was declined.', fn () => $this->fake->subscription($id)->failsToRenew()),
            'retry' => self::after('Stripe has tried the payment again.', fn () => $this->fake->subscription($id)->retries()),
            'end-trial' => self::after('The trial is over.', fn () => $this->fake->subscription($id)->trialEnds()),
            'end' => self::after('The subscription has ended with its period.', fn () => $this->fake->subscription($id)->ends()),
            'expire' => self::after('Nobody made the first payment in time.', fn () => $this->fake->subscription($id)->expires()),
            'cancel' => self::after('The subscription is cancelled.', fn () => $this->call('DELETE /v1/subscriptions/{id}', 'subscription', $id)),
            'approve' => self::after('The customer has approved the payment.', fn () => $this->fake->browser($id)->completesAuthentication()),
            'refuse' => self::after('The customer has refused the payment.', fn () => $this->fake->browser($id)->failsAuthentication()),
            'settle' => self::after('The money has arrived.', fn () => $this->fake->lastPayment($id)->settles()),
            'fail-to-settle' => self::after('The money did not arrive.', fn () => $this->fake->lastPayment($id)->failsToSettle()),
            'refund' => self::after('The payment is refunded.', fn () => $this->inside->call('POST /v1/refunds', ['payment_intent' => $id], $this->accountOf('payment_intent', $id), ApiVersion::newest())),
            'dispute' => self::after('The customer disputes the payment.', fn () => $this->fake->disputePayment($id)),
            'pay-session' => self::after('The customer has completed the page.', fn () => $this->fake->checkout($id)->completes()),
            'expire-session' => self::after('The page has expired.', fn () => $this->fake->checkout($id)->expires()),
            'send-again' => self::after('The webhook goes out again.', fn () => $this->webhooks->sendAgain((int) Html::text($form, 'number'))),
            'send-failed' => self::after('Those that failed go out again.', fn () => $this->webhooks->retry()),
            default => throw new StripeFakeException('The panel has no such button.'),
        };
        $new = array_filter(array_slice($this->events->sent, $before), fn (WebhookEvent $event): bool => ! $event->isOnlyElsewhere());

        return $done.self::told(array_values(array_map(fn (WebhookEvent $event): string => $event->type, $new)));
    }

    /**
     * @param  string  $header  The top of the page.
     * @param  array<array-key, mixed>  $query
     */
    public function show(string $header, string $tab, string $id, array $query): Panel
    {
        $tab = isset(self::TABS[$tab]) ? $tab : 'customers';
        $content = match (true) {
            $id === '' => match ($tab) {
                'customers' => $this->customers(),
                'payments' => $this->allPayments(),
                'subscriptions' => $this->subscriptions(),
                'events' => $this->allEvents(Html::text($query, 'type')),
                'webhooks' => $this->allWebhooks(),
            },
            default => match ($tab) {
                'customers' => $this->customer($id),
                'payments' => $this->payment($id),
                'subscriptions' => $this->subscription($id),
                'events' => $this->event($id),
                'webhooks' => $this->webhook((int) $id),
            },
        };
        $links = '';
        foreach (self::TABS as $name => $title) {
            $links .= '<a href="'.Html::e("{$this->path}/{$name}").'"'.($name === $tab ? ' aria-current="page"' : '').'>'.$title.'</a>';
        }
        $body = $header.$this->controls().'<nav class="tabs" aria-label="What to show">'.$links.'</nav>'
            .($content === null ? '<p>This Stripe has nothing with that ID.</p>' : ($tab === 'events' && $id === '' ? $this->filter(Html::text($query, 'type')) : '').($tab === 'webhooks' && $id === '' ? $this->destinations() : '').Panel::live('content', $content));

        return new Panel(self::TABS[$tab], $body, $content === null ? 404 : 200);
    }

    private function controls(): string
    {
        $buttons = '';
        foreach (['1 day' => 'A day', '1 week' => 'A week', '32 days' => 'A month (32 days)', '1 year' => 'A year'] as $time => $text) {
            [$amount, $unit] = explode(' ', $time);
            $buttons .= $this->button($text, 'pass', ['amount' => $amount, 'unit' => $unit]);
        }
        $units = '';
        foreach (['minutes', 'hours', 'days', 'weeks', 'months'] as $unit) {
            $units .= '<option'.($unit === 'days' ? ' selected' : '').">{$unit}</option>";
        }
        $outcomes = '';
        foreach (self::PAYMENTS as $outcome => $text) {
            $outcomes .= '<option value="'.$outcome.'">'.Html::e($text).'</option>';
        }

        return '<div class="controls"><section class="box"><h2>Let time pass</h2>'
            .Panel::live('time', '<p class="soft">In this Stripe it is '.self::time(Clock::now()).'.</p>')
            .'<div class="actions">'.$buttons.'</div>'
            .'<form method="post" class="line">'.$this->token().'<label class="first" for="amount">How many</label><input id="amount" name="amount" type="number" min="1" max="999999" value="3" required>'
            .'<label class="first" for="unit">Unit</label><select id="unit" name="unit">'.$units.'</select><button name="do" value="pass">Skip</button></form></section>'
            .'<section class="box"><h2>The next payment</h2><p class="soft">Decides how the next payment that your application confirms will end. Renewals and Checkout pages go by the card, so open a customer to decline theirs.</p>'
            .'<form method="post" class="line">'.$this->token().'<label class="first" for="outcome">How it ends</label><select id="outcome" name="outcome">'.$outcomes.'</select><button name="do" value="plan">Set</button></form>'
            .Panel::live('planned', $this->planned()).'</section></div>'.Panel::live('problems', $this->problems());
    }

    private function planned(): string
    {
        $all = [];
        foreach ($this->payments->planned() as $outcome) {
            $name = lcfirst($outcome->outcome->name).($outcome->code === null ? '' : " {$outcome->code}");
            $all[] = '<li>'.Html::e(self::PAYMENTS[$name] ?? ucfirst(self::words($name))).'</li>';
        }

        return $all === [] ? '' : '<p><strong>Planned</strong>, in this order:</p><ol>'.implode('', $all).'</ol>'.$this->button('Take back', 'unplan');
    }

    private function problems(): string
    {
        // What was planned is above, and is no problem before the test ends.
        $planned = $this->payments->unused();
        $all = array_filter($this->fake->problems(), fn (string $problem): bool => ! in_array($problem, $planned, true));

        return $all === [] ? '' : '<div class="problem"><strong>What this Stripe could not do</strong><ul>'.implode('', array_map(fn (string $problem): string => '<li>'.Html::e($problem).'</li>', $all)).'</ul></div>';
    }

    private function customers(): string
    {
        $subscriptions = [];
        foreach ($this->all('subscription') as [$subscription]) {
            $subscriptions[Html::text($subscription, 'customer')][] = self::words(Html::text($subscription, 'status'));
        }

        return $this->table('customer', ['Customer', 'Card', 'Subscriptions', 'Since'], fn (array $customer, ?string $account): array => [
            $this->link('customers', $customer, self::nameOf($customer), $account),
            Html::e($this->cardOf($customer, $account)),
            Html::e(implode(', ', $subscriptions[Html::text($customer, 'id')] ?? []) ?: 'None'),
            self::time(Html::number($customer, 'created')),
        ], 'There are no customers yet. They appear here as soon as your application makes one.');
    }

    private function customer(string $id): ?string
    {
        [$customer, $account] = $this->one('customer', $id);
        if ($customer === null) {
            return null;
        }
        $isOf = fn (array $object): bool => Html::text($object, 'customer') === $id;
        $isDeclining = $this->isDeclining($customer, $account);

        return '<h2>'.Html::e(self::nameOf($customer)).'</h2><div class="box"><dl>'.self::rows([
            'ID' => $id, 'Email' => Html::text($customer, 'email'), 'Account' => (string) $account, 'Card' => $this->cardOf($customer, $account), 'Since' => self::time(Html::number($customer, 'created')),
        ]).'</dl><div class="actions">'
            .($isDeclining ? '' : $this->button('Decline their card from now on', 'break-card', ['id' => $id]))
            .($isDeclining || Html::text($customer, 'invoice_settings.default_payment_method') === '' ? $this->button('Give them a card that works', 'mend-card', ['id' => $id]) : '').'</div></div>'
            .'<h2>Subscriptions</h2>'.$this->subscriptions($isOf, 'This customer has no subscriptions.')
            .'<h2>Payments</h2>'.$this->payments($isOf, 'This customer has made no payments.')
            .$this->json($customer);
    }

    private function allPayments(): string
    {
        $open = '';
        foreach ($this->all('checkout.session') as [$session]) {
            if (Html::text($session, 'status') === 'open') {
                $url = Html::text($session, 'url');
                $id = Html::text($session, 'id');
                $open .= '<tr><td><span class="id">'.Html::e($id).'</span></td><td>'.($session['amount_total'] === null ? 'Saves a card' : Html::e(Html::money(Html::number($session, 'amount_total'), Html::text($session, 'currency')))).'</td><td><div class="actions">'
                    .($url !== '' && Html::opens($url) ? '<a class="button" href="'.Html::e($url).'">Open the page</a>' : '')
                    .$this->button('Complete it', 'pay-session', ['id' => $id]).$this->button('Let it expire', 'expire-session', ['id' => $id]).'</div></td></tr>';
            }
        }

        return ($open === '' ? '' : '<h2>Checkout pages that wait for the customer</h2>'.self::framed(['Session', 'Amount', ''], $open, 'Checkout pages').'<h2>Payments</h2>')
            .$this->payments(fn (array $payment): bool => true, 'There are no payments yet.');
    }

    /** @param  callable(array<string, mixed>): bool  $isShown */
    private function payments(callable $isShown, string $nothing): string
    {
        return $this->table('payment_intent', ['Payment', 'Status', 'Customer', 'Made'], fn (array $payment, ?string $account): array => [
            $this->link('payments', $payment, Html::money(Html::number($payment, 'amount'), Html::text($payment, 'currency')), $account),
            self::status($this->statusOf($payment, $account), Html::text($payment, 'last_payment_error.decline_code') ?: Html::text($payment, 'last_payment_error.code')),
            $this->customerOf($payment),
            self::time(Html::number($payment, 'created')),
        ], $nothing, $isShown);
    }

    private function payment(string $id): ?string
    {
        [$payment, $account] = $this->one('payment_intent', $id);
        if ($payment === null) {
            return null;
        }
        $status = $this->statusOf($payment, $account);
        $charge = $this->one('charge', Html::text($payment, 'latest_charge'))[0] ?? [];
        $receipt = Html::text($charge, 'receipt_url');
        $buttons = match ($status) {
            'requires_action' => $this->button('Approve as the customer', 'approve', ['id' => $id]).$this->button('Refuse as the customer', 'refuse', ['id' => $id]),
            'processing' => $this->button('Let the money arrive', 'settle', ['id' => $id]).$this->button('Let it fail', 'fail-to-settle', ['id' => $id]),
            'succeeded' => $this->button('Refund it', 'refund', ['id' => $id]).$this->button('Dispute it as the customer', 'dispute', ['id' => $id]),
            default => '',
        }.($receipt !== '' && Html::opens($receipt) ? '<a class="button" href="'.Html::e($receipt).'">Receipt</a>' : '');

        return '<h2>'.Html::e(Html::money(Html::number($payment, 'amount'), Html::text($payment, 'currency'))).'</h2><div class="box"><dl>'.self::rows([
            'ID' => $id, 'Status' => self::words($status), 'Problem' => Html::text($payment, 'last_payment_error.message'), 'Account' => (string) $account,
            'Description' => Html::text($payment, 'description'), 'Made' => self::time(Html::number($payment, 'created')),
        ]).'<div class="row"><dt>Customer</dt><dd>'.$this->customerOf($payment).'</dd></div></dl>'.($buttons === '' ? '' : "<div class=\"actions\">{$buttons}</div>").'</div>'.$this->json($payment);
    }

    /** @param  (callable(array<string, mixed>): bool)|null  $isShown */
    private function subscriptions(?callable $isShown = null, string $nothing = 'There are no subscriptions yet.'): string
    {
        return $this->table('subscription', ['Subscription', 'Status', 'Customer', 'Period ends'], fn (array $subscription, ?string $account): array => [
            $this->link('subscriptions', $subscription, $this->planOf($subscription, $account), $account),
            self::status(Html::text($subscription, 'status'), self::isEnding($subscription) ? 'ends with its period' : ''),
            $this->customerOf($subscription),
            self::time(Html::number($subscription, 'items.data.0.current_period_end')),
        ], $nothing, $isShown);
    }

    private function subscription(string $id): ?string
    {
        [$subscription, $account] = $this->one('subscription', $id);
        if ($subscription === null) {
            return null;
        }
        $status = Html::text($subscription, 'status');
        $hidden = ['id' => $id];
        $end = self::isEnding($subscription) ? $this->button('End it with its period', 'end', $hidden) : null;
        $fail = $this->button('Renew it, but decline the card', 'fail-renewal', $hidden);
        $buttons = match ($status) {
            'trialing' => $end ?? $this->button('End the trial', 'end-trial', $hidden),
            'active', 'unpaid' => $end ?? $this->button('Renew it', 'renew', $hidden).($status === 'active' ? $fail : ''),
            'past_due' => $this->button('Try the payment again', 'retry', $hidden).($end ?? $this->button('Renew it', 'renew', $hidden)),
            'incomplete' => $this->button('Let it expire', 'expire', $hidden),
            default => '',
        }.(in_array($status, ['canceled', 'incomplete_expired'], true) ? '' : $this->button('Cancel it now', 'cancel', $hidden));
        $invoices = $this->table('invoice', ['Invoice', 'Status', 'Made', ''], fn (array $invoice): array => [
            Html::e(Html::money(Html::number($invoice, 'total'), Html::text($invoice, 'currency'))).'<br><span class="id">'.Html::e(Html::text($invoice, 'id')).'</span>',
            self::status(Html::text($invoice, 'status')),
            self::time(Html::number($invoice, 'created')),
            Html::opens($url = Html::text($invoice, 'hosted_invoice_url')) ? '<a href="'.Html::e($url).'">Open the page</a>' : '',
        ], 'There are no invoices.', fn (array $invoice): bool => Html::text($invoice, 'parent.subscription_details.subscription') === $id);

        return '<h2>'.Html::e($this->planOf($subscription, $account)).'</h2><div class="box"><dl>'.self::rows([
            'ID' => $id, 'Status' => self::words($status).(self::isEnding($subscription) ? ', ends with its period' : ''), 'Account' => (string) $account,
            'Period' => self::time(Html::number($subscription, 'items.data.0.current_period_start')).' to '.self::time(Html::number($subscription, 'items.data.0.current_period_end')),
        ]).'<div class="row"><dt>Customer</dt><dd>'.$this->customerOf($subscription).'</dd></div></dl>'.($buttons === '' ? '' : "<div class=\"actions\">{$buttons}</div>").'</div><h2>Invoices</h2>'.$invoices.$this->json($subscription);
    }

    private function filter(string $type): string
    {
        $options = '';
        foreach (array_unique(array_map(fn (WebhookEvent $event): string => $event->type, $this->shownEvents())) as $one) {
            $options .= '<option>'.Html::e($one).'</option>';
        }

        return '<form class="line"><label class="first" for="type">Type</label><input id="type" name="type" list="types" value="'.Html::e($type).'" placeholder="Type, such as invoice.paid" autocomplete="off"><datalist id="types">'.$options.'</datalist><button>Filter</button>'.($type === '' ? '' : '<a class="button" href="?">Show all</a>').'</form>';
    }

    private function allEvents(string $type): string
    {
        $events = array_reverse(array_filter($this->shownEvents(), fn (WebhookEvent $event): bool => str_contains($event->type, $type)));
        $results = [];
        foreach ($this->webhooks->deliveries() as $delivery) {
            $results[$delivery->eventId()][] = self::result($delivery);
        }
        $rows = '';
        foreach (array_slice($events, 0, self::ROWS) as $event) {
            $shown = $event->decoded();
            $id = is_string($shown->id ?? null) ? $shown->id : '';
            $object = is_object($shown->data ?? null) && is_object($shown->data->object ?? null) ? $shown->data->object->id ?? null : null;
            $rows .= '<tr><td><a href="'.Html::e("{$this->path}/events/{$id}").'">'.Html::e($event->type).'</a>'.($event->account === null ? '' : '<br><span class="id">on '.Html::e($event->account).'</span>').'</td><td><span class="id">'.Html::e(is_string($object) ? $object : '').'</span></td><td>'
                .(implode('<br>', $results[$id] ?? []) ?: '<span class="soft">Not sent</span>').'</td><td>'.self::time(is_numeric($shown->created ?? null) ? (int) $shown->created : 0).'</td></tr>';
        }

        return $rows === '' ? self::nothing($type === '' ? 'Nothing has happened yet.' : 'There is no such event.') : self::framed(['Event', 'About', 'Webhook', 'When'], $rows, 'Events').self::rest(count($events));
    }

    private function event(string $id): ?string
    {
        foreach ($this->shownEvents() as $event) {
            $shown = $event->decoded();
            if (($shown->id ?? null) !== $id) {
                continue;
            }
            $sent = array_filter($this->webhooks->deliveries(), fn (Delivery $delivery): bool => $delivery->eventId() === $id);

            return '<h2>'.Html::e($event->type).'</h2>'.($sent === [] ? self::nothing('This event went to no webhook address.') : $this->sent($sent)).'<h2>What it says</h2>'.self::code($shown);
        }

        return null;
    }

    private function destinations(): string
    {
        $all = array_map(fn (string $url): string => '<li>'.Html::e($url).' <span class="soft">gets every event</span></li>', $this->webhooks->addresses());
        foreach (['webhook_endpoint' => 'url', 'v2.core.event_destination' => 'webhook_endpoint.url'] as $kind => $field) {
            foreach ($this->library->everywhere($kind) as $endpoint) {
                $all[] = '<li>'.Html::e(Html::text($endpoint->values, $field)).' <span class="soft">made through the API, '.Html::e((string) $endpoint->text('status')).'</span></li>';
            }
        }

        return '<section class="box"><h2>Where webhooks go</h2>'.($all === [] ? '<p>Nowhere yet. Give the address of your application, and events from now on go there.</p>' : '<ul>'.implode('', $all).'</ul>')
            .'<form method="post" class="line">'.$this->token().'<div class="field"><label for="url">Address</label><input id="url" name="url" type="url" placeholder="http://localhost:3000/stripe/webhook" required></div>'
            .'<div class="field"><label for="secret">Signing secret</label><input id="secret" name="secret" value="whsec_test" autocomplete="off" required></div><button name="do" value="forward">Send events here</button></form></section>';
    }

    private function allWebhooks(): string
    {
        $all = $this->webhooks->deliveries();
        if ($all === []) {
            return self::nothing('No webhook was sent yet.');
        }
        $hasFailed = array_filter($all, fn (Delivery $delivery): bool => $delivery->isOver && ! $delivery->isDelivered()) !== [];

        return ($hasFailed ? '<div class="actions">'.$this->button('Send all that failed again', 'send-failed').'</div>' : '').$this->sent(array_slice(array_reverse($all, true), 0, self::ROWS, true)).self::rest(count($all));
    }

    /** @param  array<int, Delivery>  $deliveries  By their number. */
    private function sent(array $deliveries): string
    {
        $rows = '';
        foreach ($deliveries as $number => $delivery) {
            $rows .= '<tr><td><a href="'.Html::e("{$this->path}/webhooks/{$number}").'">'.Html::e($delivery->event->type).'</a></td><td>'.Html::e($delivery->url).'</td><td>'.self::result($delivery).'</td><td>'.$delivery->attempts.'</td><td>'
                .($delivery->isOver && ! $delivery->isQuestion() ? $this->button('Send again', 'send-again', ['number' => $number]) : '').'</td></tr>';
        }

        return self::framed(['Event', 'Address', 'Answer', 'Attempts', ''], $rows, 'Webhooks');
    }

    private function webhook(int $number): ?string
    {
        $delivery = $this->webhooks->deliveries()[$number] ?? null;
        if ($delivery === null) {
            return null;
        }
        $said = $delivery->body();
        $isCut = mb_strlen($said, 'UTF-8') > self::MOST_LETTERS;

        return '<h2>'.Html::e($delivery->event->type).'</h2>'.$this->sent([$number => $delivery])
            .'<h2>What your application answered</h2>'.($said === '' ? self::nothing('Nothing.') : '<pre class="box">'.Html::e($isCut ? mb_substr($said, 0, self::MOST_LETTERS, 'UTF-8') : $said).($isCut ? "\n…" : '').'</pre>')
            .'<h2>What was sent</h2>'.self::code($delivery->event->decoded());
    }

    /** @return list<WebhookEvent> */
    private function shownEvents(): array
    {
        return array_values(array_filter($this->events->sent, fn (WebhookEvent $event): bool => ! $event->isOnlyElsewhere()));
    }

    private function pass(string $time): string
    {
        $this->fake->timePasses($time);

        return ucfirst(str_starts_with($time, '1 ') ? rtrim($time, 's').' has passed.' : "{$time} have passed.");
    }

    private function plan(string $outcome): string
    {
        if (! isset(self::PAYMENTS[$outcome])) {
            throw new StripeFakeException('Choose how the next payment ends.');
        }
        $next = $this->fake->nextConfirmation();
        match ($outcome) {
            'requiresAction' => $next->requiresAction(),
            'staysProcessing' => $next->staysProcessing(),
            'succeedsButLosesResponse' => $next->succeedsButLosesResponse(),
            default => $next->declines(explode(' ', $outcome)[1]),
        };

        return 'Planned. Now make a payment in your application.';
    }

    private function unplan(): string
    {
        $this->payments->forget();

        return 'The next payment ends as its card says.';
    }

    /** The customer pays with another card from now on, also for subscriptions that have a card of their own. */
    private function giveCard(string $customer, string $card, string $done): string
    {
        $account = $this->accountOf('customer', $customer);
        $version = ApiVersion::newest();
        $attached = $this->inside->call('POST /v1/payment_methods/{id}/attach', ['customer' => $customer], $account, $version, $card)['id'] ?? '';
        $this->inside->call('POST /v1/customers/{id}', ['invoice_settings' => ['default_payment_method' => $attached]], $account, $version, $customer);
        foreach ($this->all('subscription') as [$subscription]) {
            if (Html::text($subscription, 'customer') === $customer && Html::text($subscription, 'default_payment_method') !== '' && ! in_array(Html::text($subscription, 'status'), ['canceled', 'incomplete_expired'], true)) {
                $this->inside->call('POST /v1/subscriptions/{id}', ['default_payment_method' => $attached], $account, $version, Html::text($subscription, 'id'));
            }
        }

        return $done;
    }

    private function call(string $endpoint, string $kind, string $id): void
    {
        $this->inside->call($endpoint, [], $this->accountOf($kind, $id), ApiVersion::newest(), $id);
    }

    private function accountOf(string $kind, string $id): ?string
    {
        [$found, $account] = $this->one($kind, $id);

        return $found === null ? throw new StripeFakeException("This Stripe has no {$id}.") : $account;
    }

    /** @return list<string|null> The accounts that can have something: your own, and the connected ones. */
    private function accounts(): array
    {
        return [null, ...array_map(strval(...), array_keys($this->library->everywhere('account')))];
    }

    /** @return array{array<string, mixed>|null, string|null} An object, and the account that it is on. */
    private function one(string $kind, string $id): array
    {
        foreach ($id === '' ? [] : $this->accounts() as $account) {
            $found = $this->library->find($kind, $id, $account);
            if ($found !== null) {
                return [$this->plain($found), $account];
            }
        }

        return [null, null];
    }

    /** @return iterable<array{array<string, mixed>, string|null}> The newest first, with their accounts. */
    private function all(string $kind): iterable
    {
        foreach ($this->accounts() as $account) {
            foreach (array_reverse($this->library->all($kind, $account)) as $object) {
                yield [$this->plain($object), $account];
            }
        }
    }

    /** @return array<string, mixed> With the addresses of the pages of this server. */
    private function plain(object $object): array
    {
        $plain = json_decode($this->addresses->in((string) json_encode(Library::plain($object))), true);

        return is_array($plain) ? Library::named($plain) : [];
    }

    /**
     * @param  list<string>  $titles
     * @param  callable(array<string, mixed>, string|null): list<string>  $row  Its cells, whose texts were escaped.
     * @param  (callable(array<string, mixed>): bool)|null  $isShown
     */
    private function table(string $kind, array $titles, callable $row, string $nothing, ?callable $isShown = null): string
    {
        $rows = '';
        $count = 0;
        foreach ($this->all($kind) as [$object, $account]) {
            if ($isShown !== null && ! $isShown($object)) {
                continue;
            }
            if (++$count > self::ROWS) {
                break;
            }
            $rows .= '<tr><td>'.implode('</td><td>', $row($object, $account)).'</td></tr>';
        }

        return $rows === '' ? self::nothing($nothing) : self::framed($titles, $rows, $titles[0].'s').self::rest($count);
    }

    /** @param  list<string>  $titles */
    private static function framed(array $titles, string $rows, string $name): string
    {
        $head = implode('', array_map(fn (string $title): string => '<th scope="col">'.($title === '' ? '<span class="first">What you can do</span>' : $title).'</th>', $titles));

        return '<div class="box scroll" tabindex="0" role="region" aria-label="'.Html::e($name)."\"><table><thead><tr>{$head}</tr></thead><tbody>{$rows}</tbody></table></div>";
    }

    private static function rest(int $count): string
    {
        return $count > self::ROWS ? '<p class="soft">Only the newest '.self::ROWS.' are shown.</p>' : '';
    }

    private static function nothing(string $text): string
    {
        return '<p class="box">'.Html::e($text).'</p>';
    }

    /** @param  array<string, mixed>  $object */
    private function link(string $tab, array $object, string $text, ?string $account): string
    {
        $id = Html::text($object, 'id');

        return '<a href="'.Html::e("{$this->path}/{$tab}/{$id}").'">'.Html::e($text).'</a><br><span class="id">'.Html::e($id.($account === null ? '' : " on {$account}")).'</span>';
    }

    /** @param  array<string, mixed>  $object */
    private function customerOf(array $object): string
    {
        $id = Html::text($object, 'customer');
        $customer = $this->one('customer', $id)[0];

        return $customer === null ? Html::e($id === '' ? 'None' : "{$id} (deleted)") : '<a href="'.Html::e("{$this->path}/customers/{$id}").'">'.Html::e(self::nameOf($customer)).'</a>';
    }

    /** @param  array<string, mixed>  $customer */
    private static function nameOf(array $customer): string
    {
        return Html::text($customer, 'name') ?: Html::text($customer, 'email') ?: Html::text($customer, 'description') ?: Html::text($customer, 'id');
    }

    /** @param  array<string, mixed>  $customer */
    private function isDeclining(array $customer, ?string $account): bool
    {
        $id = Html::text($customer, 'invoice_settings.default_payment_method');
        $card = $id === '' ? null : $this->library->find('payment_method', $id, $account);

        return $card instanceof PaymentMethod && $card->testCard === self::DECLINING;
    }

    /** @param  array<string, mixed>  $customer */
    private function cardOf(array $customer, ?string $account): string
    {
        $id = Html::text($customer, 'invoice_settings.default_payment_method') ?: Html::text($customer, 'default_source');
        $card = $id === '' ? null : $this->library->find('payment_method', $id, $account);
        if ($card === null) {
            return 'No default card';
        }
        $shown = $this->plain($card);
        $last4 = Html::text($shown, 'card.last4');

        return ($last4 === '' ? self::words(Html::text($shown, 'type')) : Html::text($shown, 'card.brand')." {$last4}").($this->isDeclining($customer, $account) ? ', always declined' : '');
    }

    /** @param  array<string, mixed>  $subscription */
    private function planOf(array $subscription, ?string $account): string
    {
        $product = $this->library->find('product', Html::text($subscription, 'items.data.0.price.product'), $account);
        $name = $product === null ? '' : Html::text($this->plain($product), 'name');
        $price = is_array($found = Tree::get($subscription, 'items.data.0.price')) ? $found : [];
        $amount = isset($price['unit_amount']) ? Html::money(Html::number($price, 'unit_amount'), Html::text($price, 'currency')).' '.Html::interval($price['recurring'] ?? null) : '';

        return trim("{$name}, {$amount}", ', ') ?: Html::text($subscription, 'id');
    }

    /** @param  array<string, mixed>  $subscription */
    private static function isEnding(array $subscription): bool
    {
        return ($subscription['cancel_at_period_end'] ?? null) === true;
    }

    /**
     * A payment stays "succeeded" at Stripe when the money goes back.
     *
     * @param  array<string, mixed>  $payment
     */
    private function statusOf(array $payment, ?string $account): string
    {
        $found = $this->library->find('charge', Html::text($payment, 'latest_charge'), $account);
        $charge = $found === null ? [] : $this->plain($found);

        return match (true) {
            Html::text($payment, 'status') !== 'succeeded' => Html::text($payment, 'status'),
            ($charge['disputed'] ?? null) === true => 'disputed',
            ($charge['refunded'] ?? null) === true => 'refunded',
            default => 'succeeded',
        };
    }

    private static function result(Delivery $delivery): string
    {
        $shown = $delivery->toArray();

        return match (true) {
            ! $delivery->isOver => '<span class="soft">On its way</span>',
            $delivery->isDelivered() => '<span class="good">Taken, '.Html::text($shown, 'status').'</span>',
            default => '<span class="bad">Failed: '.Html::e(Html::text($shown, 'error') ?: Html::text($shown, 'status')).'</span>',
        };
    }

    private static function status(string $status, string $more = ''): string
    {
        $kind = match ($status) {
            'succeeded', 'active', 'trialing', 'paid' => 'good',
            'requires_payment_method', 'past_due', 'unpaid', 'incomplete', 'incomplete_expired', 'disputed', 'uncollectible' => 'bad',
            default => 'soft',
        };

        return "<span class=\"{$kind}\">".Html::e(ucfirst(self::words($status))).'</span>'.($more === '' ? '' : '<br><span class="soft">'.Html::e(self::words($more)).'</span>');
    }

    private static function words(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])|_/', ' ', $name));
    }

    private static function time(int $time): string
    {
        return $time === 0 ? '' : gmdate('j M Y, H:i', $time).' UTC';
    }

    /** @param  array<string, string>  $rows */
    private static function rows(array $rows): string
    {
        $written = '';
        foreach ($rows as $name => $value) {
            $written .= $value === '' ? '' : Html::row($name, $value);
        }

        return $written;
    }

    /** @param  array<string, mixed>  $object */
    private function json(array $object): string
    {
        return '<details><summary>Everything about it, as JSON</summary>'.self::code($object).'</details>';
    }

    private static function code(mixed $value): string
    {
        return '<pre class="box">'.Html::e((string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'</pre>';
    }

    /** @param  array<array-key, mixed>  $hidden */
    private function button(string $text, string $do, array $hidden = []): string
    {
        return Html::button($text, $do, $hidden + ['token' => $this->token]);
    }

    private function token(): string
    {
        return Html::hidden(['token' => $this->token]);
    }

    /** @param  callable(): mixed  $do */
    private static function after(string $told, callable $do): string
    {
        $do();

        return $told;
    }

    /** @param  list<string>  $types */
    private static function told(array $types): string
    {
        $counted = [];
        foreach (array_count_values($types) as $type => $times) {
            $counted[] = $times === 1 ? $type : "{$type} ({$times} times)";
        }
        $rest = count($counted) - 12;

        return $counted === [] ? '' : ' Events: '.implode(', ', array_slice($counted, 0, 12)).($rest > 0 ? " and {$rest} other types" : '').'.';
    }
}
