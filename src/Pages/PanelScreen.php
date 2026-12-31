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
use stdClass;

/**
 * What the control panel shows of one key, and what its buttons do. It is for developers, so it is in English only.
 *
 * Showing something changes nothing: the panel looks into the fake, and makes no request that a test could count.
 *
 * @internal
 */
final readonly class PanelScreen
{
    public const TABS = ['customers' => 'Customers', 'payments' => 'Payments', 'webhooks' => 'Webhooks'];

    /** How many rows a table has, because the page looks again every two seconds. */
    private const ROWS = 100;

    /** How many steps "What happened" goes back, and how many events it looks at for them. */
    private const STEPS = 12;

    private const LOOKED_AT = 400;

    /** How much of an answer of the application is shown. */
    private const MOST_LETTERS = 5000;

    /** A month is a little longer, because Stripe takes the money an hour after a period ends. */
    private const SKIPS = ['1 day' => ['1 day', '1 day later'], '1 week' => ['1 week', '1 week later'], '32 days' => ['1 month', '1 month (32 days) later'], '1 year' => ['1 year', '1 year later']];

    private const PAYMENTS = [
        'declines insufficient_funds' => 'Declined: too little money',
        'declines generic_decline' => 'Declined: no reason given',
        'declines expired_card' => 'Declined: card expired',
        'declines lost_card' => 'Declined: card lost',
        'declines fraudulent' => 'Declined: suspected fraud',
        'requiresAction' => 'Customer must approve it',
        'staysProcessing' => 'Takes days to arrive',
        'succeedsButLosesResponse' => 'Works, but your app gets no answer',
    ];

    private const PAYMENT_STATUSES = [
        'succeeded' => ['Paid', 'good'], 'refunded' => ['Refunded', 'soft'], 'disputed' => ['Disputed', 'bad'], 'requires_action' => ['Waiting for the customer to approve', 'wait'],
        'processing' => ['On its way from the bank', 'wait'], 'requires_capture' => ['On hold until your app captures it', 'wait'], 'canceled' => ['Cancelled', 'soft'],
        'requires_payment_method' => ['Not paid yet', 'soft'], 'requires_confirmation' => ['Not paid yet', 'soft'],
    ];

    private const SUBSCRIPTION_STATUSES = [
        'active' => ['Active', 'good'], 'trialing' => ['In trial', 'good'], 'past_due' => ['Payment failed', 'bad'], 'unpaid' => ['Unpaid', 'bad'], 'incomplete' => ['First payment is open', 'wait'],
        'incomplete_expired' => ['Never started', 'soft'], 'canceled' => ['Ended', 'soft'], 'paused' => ['Paused', 'soft'],
    ];

    /** What a person wants to know of what happened. The other events are counted. */
    private const NEWS = [
        'customer.created' => '{who} is a new customer', 'customer.deleted' => '{who} was deleted', 'customer.subscription.created' => '{who} subscribed', 'customer.subscription.deleted' => 'The subscription of {who} ended',
        'customer.subscription.trial_will_end' => 'The trial of {who} ends soon', 'customer.subscription.paused' => 'The subscription of {who} is paused', 'customer.subscription.resumed' => 'The subscription of {who} goes on',
        'invoice.paid' => '{who} paid {amount}', 'invoice.payment_failed' => 'A payment of {amount} by {who} failed', 'invoice.payment_action_required' => '{who} must approve a payment of {amount}', 'invoice.upcoming' => 'The subscription of {who} renews soon',
        'payment_intent.succeeded' => '{who} paid {amount}', 'payment_intent.payment_failed' => 'A payment of {amount} by {who} failed', 'payment_intent.requires_action' => '{who} must approve a payment of {amount}', 'payment_intent.processing' => '{amount} from {who} is on its way',
        'payment_intent.canceled' => 'A payment of {amount} by {who} was cancelled', 'charge.refunded' => '{who} got a refund', 'charge.dispute.created' => 'A payment of {amount} is disputed', 'charge.dispute.closed' => 'The dispute about {amount} is over',
        'checkout.session.completed' => 'A Checkout page was completed', 'checkout.session.expired' => 'A Checkout page expired', 'payout.paid' => 'A payout of {amount} arrived', 'payout.failed' => 'A payout of {amount} failed',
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
        /** @var list<array{string, int, int}> What buttons have done: what that was, and how many events there were before and after. */
        private array $deeds = [],
    ) {}

    /**
     * What a button does.
     *
     * @param  array<array-key, mixed>  $form
     * @return array{string, int, int} What it was, and how many events there were before and after.
     */
    public function act(array $form): array
    {
        $id = Html::text($form, 'id');
        $before = count($this->events->sent);
        $this->fake->catchUp();
        $done = match (Html::text($form, 'do')) {
            'pass' => $this->pass(Html::text($form, 'amount').' '.Html::text($form, 'unit')),
            'reach' => $this->reach($id),
            'plan' => $this->plan(Html::text($form, 'outcome')),
            'break-card' => $this->giveCard($id, self::DECLINING, 'Payments of %s are declined from now on'),
            'mend-card' => $this->giveCard($id, 'pm_card_visa', 'Payments of %s work from now on'),
            'retry' => self::after('Tried the payment again', fn () => $this->fake->subscription($id)->retries()),
            'cancel' => self::after('Cancelled the subscription', fn () => $this->inside->call('DELETE /v1/subscriptions/{id}', [], $this->accountOf('subscription', $id), ApiVersion::newest(), $id)),
            'approve' => self::after('Approved the payment as the customer', fn () => $this->fake->browser($id)->completesAuthentication()),
            'refuse' => self::after('Refused the payment as the customer', fn () => $this->fake->browser($id)->failsAuthentication()),
            'settle' => self::after('Let the money arrive', fn () => $this->fake->lastPayment($id)->settles()),
            'fail-to-settle' => self::after('Let the bank refuse the money', fn () => $this->fake->lastPayment($id)->failsToSettle()),
            'refund' => self::after('Refunded the payment', fn () => $this->inside->call('POST /v1/refunds', ['payment_intent' => $id], $this->accountOf('payment_intent', $id), ApiVersion::newest())),
            'dispute' => self::after('Disputed the payment as the customer', fn () => $this->fake->disputePayment($id)),
            'pay-session' => self::after('Completed the Checkout page', fn () => $this->fake->checkout($id)->completes()),
            'expire-session' => self::after('Let the Checkout page expire', fn () => $this->fake->checkout($id)->expires()),
            'send-again' => self::after('Sent the webhook again', fn () => $this->webhooks->sendAgain((int) Html::text($form, 'number'))),
            'send-failed' => self::after('Sent the failed webhooks again', fn () => $this->webhooks->retry()),
            default => throw new StripeFakeException('The panel has no such button.'),
        };

        return [$done, $before, count($this->events->sent)];
    }

    /** Something to look around in, for who has no application at hand. */
    public function makeExample(): void
    {
        $this->events->begin();
        $version = ApiVersion::newest();
        foreach (['Pro' => ['1200', 'Ada Lovelace'], 'Team' => ['4900', 'Grace Hopper']] as $plan => [$amount, $name]) {
            $price = $this->inside->make('POST /v1/prices', ['currency' => 'gbp', 'unit_amount' => $amount, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => $plan]], null, $version);
            $customer = $this->inside->make('POST /v1/customers', ['name' => $name, 'email' => strtolower(strtok($name, ' ') ?: '').'@example.com', 'payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']], null, $version);
            $this->inside->call('POST /v1/subscriptions', ['customer' => $customer, 'items' => [['price' => $price]]], null, $version);
        }
    }

    /**
     * @param  string  $keys  A way to the panels of other keys.
     * @param  array<array-key, mixed>  $query
     */
    public function show(string $keys, string $tab, string $id, array $query): Panel
    {
        $tab = isset(self::TABS[$tab]) ? $tab : 'customers';
        $content = match ($tab) {
            'customers' => $id === '' ? $this->customers() : $this->customer($id),
            'payments' => $id === '' ? $this->allPayments() : $this->payment($id),
            'webhooks' => $id === '' ? $this->events(Html::text($query, 'type'), Html::text($query, 'show') === 'failed') : $this->event($id),
        };
        $failed = count(array_filter($this->webhooks->deliveries(), self::hasFailed(...)));
        $links = '';
        foreach (self::TABS as $name => $title) {
            $links .= '<a href="'.Html::e("{$this->path}/{$name}").'"'.($name === $tab ? ' aria-current="page"' : '').'>'.$title.($name === 'webhooks' && $failed > 0 ? " <span class=\"count\">{$failed} failed</span>" : '').'</a>';
        }
        $back = $id === '' ? '' : '<p class="back"><a href="'.Html::e("{$this->path}/{$tab}").'">Back to '.strtolower(self::TABS[$tab]).'</a></p>';

        return new Panel(self::TABS[$tab], '<div class="desk"><div class="work"><nav class="tabs" aria-label="What to show">'.Panel::live('tabs', $links).'</nav>'.Panel::live('problems', $this->problems()).$back
            .($tab === 'webhooks' && $id === '' ? $this->destinations() : '')
            .Panel::live('content', $content ?? self::nothing('This is not here', 'This Stripe has nothing with that ID. Perhaps the server started again since.')).'</div>'
            .'<aside aria-labelledby="happened"><h2 id="happened">What happened</h2>'.Panel::live('feed', $this->feed()).'</aside></div>', $content === null ? 404 : 200, $this->controls($keys));
    }

    /** Time and the next payment, which count for everything and so stay in sight. */
    private function controls(string $keys): string
    {
        $skips = '';
        foreach (self::SKIPS as $time => [$text, $title]) {
            [$amount, $unit] = explode(' ', $time);
            $skips .= $this->button($text, 'pass', ['amount' => $amount, 'unit' => $unit], label: 'Skip '.str_replace(' later', '', $title));
        }
        $units = '';
        foreach (['minutes', 'hours', 'days', 'weeks', 'months'] as $unit) {
            $units .= '<option'.($unit === 'days' ? ' selected' : '').">{$unit}</option>";
        }

        return $keys.'<div class="tools"><section aria-labelledby="time"><h2 id="time">Skip time</h2><div class="skips">'.$skips
            .'<details class="more"><summary>Other</summary><form method="post">'.$this->token().'<label for="amount">How long?</label><div class="line"><input id="amount" name="amount" type="number" min="1" max="999999" value="3" required>'
            .'<select name="unit" aria-label="Unit">'.$units.'</select><button name="do" value="pass">Skip</button></div></form></details></div>'
            .Panel::live('clock', 'It is now '.self::time(Clock::now()).' here').'</section>'
            .'<section><h2><label for="outcome">Next payment in your app</label></h2>'.Panel::live('planned', $this->planned()).'</section></div>';
    }

    private function planned(): string
    {
        $planned = $this->payments->planned();
        $chosen = $planned === [] ? '' : lcfirst($planned[0]->outcome->name).($planned[0]->code === null ? '' : " {$planned[0]->code}");
        $options = '<option value="">Works if the card does</option>';
        foreach (self::PAYMENTS + ($chosen === '' ? [] : [$chosen => ucfirst(self::words($chosen))]) as $outcome => $text) {
            $options .= '<option value="'.Html::e($outcome).'"'.($outcome === $chosen ? ' selected' : '').'>'.Html::e($text).'</option>';
        }

        return '<form method="post">'.$this->token().'<input type="hidden" name="do" value="plan"><select id="outcome" name="outcome" data-now'.($chosen === '' ? '' : ' class="set"').">{$options}</select><noscript><button>Set</button></noscript></form>"
            .'<p>'.match (count($planned)) {
                0 => 'Choose here to see it fail',
                1 => 'For one payment, then cards count again',
                default => 'And '.(count($planned) - 1).' more planned after it',
            }.'</p>';
    }

    private function problems(): string
    {
        // What was planned is in its menu, and is no problem before the test ends.
        $planned = $this->payments->unused();
        $all = array_filter($this->fake->problems(), fn (string $problem): bool => ! in_array($problem, $planned, true));

        return $all === [] ? '' : '<details class="problem"><summary>stripe-fake could not answer '.(count($all) === 1 ? 'a request' : count($all).' requests').' of your app</summary><ul>'.implode('', array_map(fn (string $problem): string => '<li>'.Html::e($problem).'</li>', $all)).'</ul></details>';
    }

    /** The steps that led to events, the newest first: what a button did, and what the application asked. */
    private function feed(): string
    {
        $all = $this->events->sent;
        $steps = [];
        for ($at = count($all) - 1; $at >= max(0, count($all) - self::LOOKED_AT); $at--) {
            if ($all[$at]->isOnlyElsewhere()) {
                continue;
            }
            $shown = $all[$at]->decoded();
            $by = 'Stripe, by itself';
            $step = 'by itself';
            foreach ($this->deeds as $number => [$title, $from, $to]) {
                if ($at >= $from && $at < $to) {
                    [$by, $step] = [$title, "deed {$number}"];
                }
            }
            $request = is_object($shown->request ?? null) ? $shown->request->id ?? null : null;
            if ($step === 'by itself' && is_string($request)) {
                [$by, $step] = ['Your app', $request];
            }
            $last = array_key_last($steps);
            if ($last === null || $steps[$last]['step'] !== $step) {
                if (count($steps) === self::STEPS) {
                    break;
                }
                $last = count($steps);
                $steps[$last] = ['step' => $step, 'by' => $by, 'events' => []];
            }
            $steps[$last]['events'][] = $shown;
        }

        $sent = [];
        foreach ($this->webhooks->deliveries() as $delivery) {
            $sent[$delivery->eventId()][] = $delivery;
        }
        $written = '';
        foreach ($steps as $one) {
            $written .= $this->step($one['by'], array_reverse($one['events']), $sent);
        }

        return $written === '' ? '<p class="soft">Nothing yet. Use your app, or skip some time, and it shows here.</p>' : "<ol class=\"feed\">{$written}</ol>";
    }

    /**
     * @param  non-empty-list<stdClass>  $events  In order.
     * @param  array<string, list<Delivery>>  $sent  By event.
     */
    private function step(string $by, array $events, array $sent): string
    {
        $types = array_map(fn (stdClass $event): string => Html::text((array) $event, 'type'), $events);
        $hasInvoice = array_intersect($types, ['invoice.paid', 'invoice.payment_failed', 'invoice.payment_action_required']) !== [];
        $lines = [];
        $failed = 0;
        $list = '';
        foreach ($events as $at => $event) {
            $shown = Library::named((array) json_decode((string) json_encode($event), true));
            $id = Html::text($shown, 'id');
            $bad = count(array_filter($sent[$id] ?? [], self::hasFailed(...)));
            $failed += $bad;
            $list .= '<li><a href="'.Html::e("{$this->path}/webhooks/{$id}").'"'.($bad > 0 ? ' class="bad"' : '').'>'.Html::e($types[$at]).'</a></li>';
            if (! ($hasInvoice && str_starts_with($types[$at], 'payment_intent.')) && ($line = $this->news($shown)) !== null) {
                $lines[$line] = '<li>'.Html::e($line).'</li>'; // Once, because the payment of an invoice has events of its own.
            }
        }
        $first = ucfirst(self::words(str_replace('.', ' ', $types[0])));
        $count = count($events);

        return '<li><p class="by"><strong>'.Html::e($by).'</strong> <span>'.gmdate('j M, H:i', is_numeric($end = $events[$count - 1]->created ?? null) ? (int) $end : 0).'</span></p>'
            .'<ul>'.($lines === [] ? '<li>'.Html::e($first).'</li>' : implode('', array_slice($lines, 0, 8)).(count($lines) > 8 ? '<li>and '.(count($lines) - 8).' more</li>' : '')).'</ul>'
            .($failed === 0 ? '' : '<p><a class="bad" href="'.Html::e("{$this->path}/webhooks?show=failed").'">'.($failed === 1 ? '1 webhook failed' : "{$failed} webhooks failed").'</a></p>')
            .'<details><summary>'.($count === 1 ? '1 event' : "{$count} events")."</summary><ul class=\"types\">{$list}</ul></details></li>";
    }

    /** @param  array<string, mixed>  $event */
    private function news(array $event): ?string
    {
        $text = self::NEWS[Html::text($event, 'type')] ?? null;
        if ($text === null) {
            return null;
        }
        $object = Tree::map($event, 'data.object');
        $amount = Html::text($object, 'object') === 'invoice' ? Html::number($object, 'amount_due') : Html::number($object, 'amount');
        if ($amount === 0 && str_contains($text, '{amount}')) {
            return null; // Such as the first invoice of a trial.
        }
        $customer = Html::text($object, 'object') === 'customer' ? $object : ($this->one('customer', Html::text($object, 'customer'))[0] ?? []);

        return ucfirst(strtr($text, ['{who}' => $customer === [] ? 'a customer' : self::nameOf(Library::named($customer)), '{amount}' => Html::money($amount, Html::text($object, 'currency') ?: 'usd')]));
    }

    private function customers(): string
    {
        $subscriptions = [];
        foreach ($this->all('subscription') as [$subscription, $account]) {
            $subscriptions[Html::text($subscription, 'customer')][] = '<li>'.self::status(self::SUBSCRIPTION_STATUSES, Html::text($subscription, 'status')).' <span class="soft">'.Html::e($this->planOf($subscription, $account)).'</span></li>';
        }
        $rows = '';
        $count = 0;
        foreach ($this->all('customer') as [$customer, $account]) {
            if (++$count > self::ROWS) {
                break;
            }
            $id = Html::text($customer, 'id');
            $card = $this->cardOf($customer, $account);
            $email = Html::text($customer, 'email');
            $rows .= '<tr><td><a class="whole" href="'.Html::e("{$this->path}/customers/{$id}").'">'.Html::e($name = self::nameOf($customer)).'</a>'.($email === '' || $email === $name ? '' : '<br><span class="soft">'.Html::e($email).'</span>').($account === null ? '' : '<br><span class="id">on '.Html::e($account).'</span>').'</td>'
                .'<td><ul class="plain">'.(implode('', $subscriptions[$id] ?? []) ?: '<li class="soft">None</li>').'</ul></td>'
                .'<td>'.($card === '' ? '<span class="soft">None</span>' : ($this->isDeclining($customer, $account) ? self::mark('bad', 'Always declined') : Html::e($card))).'</td></tr>';
        }

        return $rows === '' ? self::nothing('No customers yet', 'They appear here as soon as your app makes one.') : self::framed(['Customer', 'Subscription', 'Card'], $rows, 'Customers').self::rest($count);
    }

    private function customer(string $id): ?string
    {
        [$customer, $account] = $this->one('customer', $id);
        if ($customer === null) {
            return null;
        }
        $isDeclining = $this->isDeclining($customer, $account);
        $card = $this->cardOf($customer, $account);
        $email = Html::text($customer, 'email');
        $subscriptions = '';
        foreach ($this->all('subscription') as [$subscription, $on]) {
            $subscriptions .= Html::text($subscription, 'customer') === $id ? $this->subscription($subscription, $on, Html::text($customer, 'test_clock') !== '') : '';
        }

        return '<header class="who"><h1>'.Html::e($name = self::nameOf($customer)).'</h1><p class="soft">'.($email === '' || $email === $name ? '' : Html::e($email).' · ').'<span class="id">'.Html::e($id.($account === null ? '' : " on {$account}")).'</span></p></header>'
            .'<section class="box card"><div><h2>Their card</h2><p class="soft">'.($card === '' ? 'They have none yet. Choose one for them.' : Html::e($card).'. Counts for renewals and other later payments.').'</p></div><div class="switch" role="group" aria-label="Their card">'
            .$this->button('Works', 'mend-card', ['id' => $id], isPressed: $card !== '' && ! $isDeclining).$this->button('Is declined', 'break-card', ['id' => $id], isPressed: $isDeclining).'</div></section>'
            .'<h2>Subscriptions</h2>'.($subscriptions === '' ? '<p class="soft">None.</p>' : $subscriptions)
            .'<h2>Payments</h2>'.($this->payments($id) ?? '<p class="soft">None.</p>').$this->json($customer);
    }

    /** @param  array<string, mixed>  $subscription */
    private function subscription(array $subscription, ?string $account, bool $hasClock): string
    {
        $id = Html::text($subscription, 'id');
        $status = Html::text($subscription, 'status');
        $end = Html::number($subscription, 'items.data.0.current_period_end');
        $isEnding = ($subscription['cancel_at_period_end'] ?? null) === true;
        $isOver = in_array($status, ['canceled', 'incomplete_expired'], true);
        $goesOn = in_array($status, ['active', 'trialing', 'past_due', 'unpaid'], true);
        [$next, $verb] = match (true) {
            $isEnding => ['end', 'Ends'],
            $status === 'trialing' => ['end of the trial', 'Trial ends'],
            default => ['renewal', 'Renews'],
        };
        $buttons = ($status === 'past_due' ? $this->button('Try the payment again', 'retry', ['id' => $id]) : '')
            .($goesOn && ! $hasClock ? $this->button("Skip to the {$next}", 'reach', ['id' => $id]) : '')
            .($isOver ? '' : $this->button('Cancel now', 'cancel', ['id' => $id], isQuiet: true));
        $invoices = '';
        foreach ($this->all('invoice') as [$invoice]) {
            $url = Html::text($invoice, 'hosted_invoice_url');
            if (Html::text($invoice, 'parent.subscription_details.subscription') === $id) {
                $invoices .= '<li><span>'.gmdate('j M Y', Html::number($invoice, 'created')).'</span><span>'.Html::e(Html::money(Html::number($invoice, 'total'), Html::text($invoice, 'currency')).', '.self::words(Html::text($invoice, 'status'))).'</span>'.($url !== '' && Html::opens($url) ? '<a href="'.Html::e($url).'">Open</a>' : '').'</li>';
            }
        }

        return '<section class="box"><div class="head"><h3>'.Html::e($this->planOf($subscription, $account)).'</h3>'.self::status(self::SUBSCRIPTION_STATUSES, $status).'</div>'
            .'<p class="soft">'.($goesOn ? "{$verb} on ".gmdate('j M Y', $end).' · ' : '').'<span class="id">'.Html::e($id).'</span></p>'
            .($buttons === '' ? '' : "<div class=\"actions\">{$buttons}</div>")
            .($invoices === '' ? '' : "<details><summary>Invoices</summary><ul class=\"lines\">{$invoices}</ul></details>").$this->json($subscription).'</section>';
    }

    private function allPayments(): string
    {
        $open = '';
        foreach ($this->all('checkout.session') as [$session]) {
            if (Html::text($session, 'status') === 'open') {
                $url = Html::text($session, 'url');
                $id = Html::text($session, 'id');
                $open .= '<tr><td>'.(($session['amount_total'] ?? null) === null ? 'Saves a card' : Html::e(Html::money(Html::number($session, 'amount_total'), Html::text($session, 'currency')))).'<br><span class="id">'.Html::e(strlen($id) > 28 ? substr($id, 0, 27).'…' : $id).'</span></td><td><div class="actions">'
                    .($url !== '' && Html::opens($url) ? '<a class="button" href="'.Html::e($url).'">Open</a>' : '')
                    .$this->button('Complete', 'pay-session', ['id' => $id]).$this->button('Let expire', 'expire-session', ['id' => $id], isQuiet: true).'</div></td></tr>';
            }
        }
        $payments = $this->payments() ?? ($open === '' ? self::nothing('No payments yet', 'They appear here as soon as your app starts one.') : '<p class="soft">None yet.</p>');

        return ($open === '' ? '' : '<h2>Open Checkout pages</h2>'.self::framed(['Amount', ''], $open, 'Open Checkout pages').'<h2>Payments</h2>').$payments;
    }

    /** @param  string|null  $of  The customer, or null for those of everybody. */
    private function payments(?string $of = null): ?string
    {
        $rows = '';
        $count = 0;
        foreach ($this->all('payment_intent') as [$payment, $account]) {
            if ($of !== null && Html::text($payment, 'customer') !== $of) {
                continue;
            }
            if (++$count > self::ROWS) {
                break;
            }
            $id = Html::text($payment, 'id');
            $customer = $this->one('customer', Html::text($payment, 'customer'))[0];
            $rows .= '<tr><td><a class="whole" href="'.Html::e("{$this->path}/payments/{$id}").'">'.Html::e(Html::money(Html::number($payment, 'amount'), Html::text($payment, 'currency'))).'</a>'.($account === null ? '' : '<br><span class="id">on '.Html::e($account).'</span>').'</td>'
                .($of !== null ? '' : '<td>'.($customer === null ? '<span class="soft">No customer</span>' : Html::e(self::nameOf($customer))).'</td>')
                .'<td>'.$this->statusOf($payment, $account).$this->answers($payment).'</td><td class="soft">'.gmdate('j M, H:i', Html::number($payment, 'created')).'</td></tr>';
        }

        return $rows === '' ? null : self::framed($of !== null ? ['Amount', 'Status', 'When'] : ['Amount', 'Customer', 'Status', 'When'], $rows, 'Payments').self::rest($count);
    }

    /**
     * The buttons of a payment that waits for somebody.
     *
     * @param  array<string, mixed>  $payment
     */
    private function answers(array $payment): string
    {
        $id = ['id' => Html::text($payment, 'id')];
        $buttons = match (Html::text($payment, 'status')) {
            'requires_action' => $this->button('Approve', 'approve', $id).$this->button('Refuse', 'refuse', $id),
            'processing' => $this->button('Let it arrive', 'settle', $id).$this->button('Let it fail', 'fail-to-settle', $id),
            default => '',
        };

        return $buttons === '' ? '' : "<div class=\"actions\">{$buttons}</div>";
    }

    private function payment(string $id): ?string
    {
        [$payment, $account] = $this->one('payment_intent', $id);
        if ($payment === null) {
            return null;
        }
        $customer = Html::text($payment, 'customer');
        $payer = $this->one('customer', $customer)[0];
        $charge = $this->one('charge', Html::text($payment, 'latest_charge'))[0] ?? [];
        $receipt = Html::text($charge, 'receipt_url');
        $isPaid = Html::text($payment, 'status') === 'succeeded' && ($charge['refunded'] ?? null) !== true && ($charge['disputed'] ?? null) !== true;
        $buttons = ($isPaid ? $this->button('Refund', 'refund', ['id' => $id]).$this->button('Dispute as the customer', 'dispute', ['id' => $id]) : '')
            .($receipt !== '' && Html::opens($receipt) ? '<a class="button" href="'.Html::e($receipt).'">Open the receipt</a>' : '');

        return '<header class="who"><h1>'.Html::e(Html::money(Html::number($payment, 'amount'), Html::text($payment, 'currency'))).'</h1><p class="soft"><span class="id">'.Html::e($id.($account === null ? '' : " on {$account}")).'</span></p></header>'
            .'<section class="box"><p>'.$this->statusOf($payment, $account).'</p>'.$this->answers($payment)
            .($buttons === '' ? '' : "<div class=\"actions\">{$buttons}</div>")
            .'<dl>'.self::rows(['Stripe said' => Html::text($payment, 'last_payment_error.message'), 'Description' => Html::text($payment, 'description'), 'When' => self::time(Html::number($payment, 'created'))])
            .($payer === null ? '' : '<div class="row"><dt>Customer</dt><dd><a href="'.Html::e("{$this->path}/customers/{$customer}").'">'.Html::e(self::nameOf($payer)).'</a></dd></div>').'</dl></section>'.$this->json($payment);
    }

    private function events(string $type, bool $isFailed): string
    {
        $sent = [];
        foreach ($this->webhooks->deliveries() as $number => $delivery) {
            $sent[$delivery->eventId()][$number] = $delivery;
        }
        $rows = '';
        $count = 0;
        $failed = count(array_filter($this->webhooks->deliveries(), self::hasFailed(...)));
        foreach (array_reverse($this->shownEvents()) as $event) {
            if ($type !== '' && ! str_contains($event->type, $type)) {
                continue;
            }
            $shown = Library::named((array) json_decode($event->payload, true));
            $of = $sent[Html::text($shown, 'id')] ?? [];
            $bad = array_filter($of, self::hasFailed(...));
            if ($isFailed && $bad === []) {
                continue;
            }
            if (++$count > self::ROWS) {
                break;
            }
            $results = implode('', array_map(fn (Delivery $delivery): string => '<li>'.self::result($delivery).'</li>', $of));
            $again = implode('', array_map(fn (int $number): string => $this->button('Send again', 'send-again', ['number' => $number]), array_keys($bad)));
            $rows .= '<tr><td><a class="whole" href="'.Html::e("{$this->path}/webhooks/".Html::text($shown, 'id')).'">'.Html::e($event->type).'</a>'.(($news = $this->news($shown)) === null ? '' : '<br><span class="soft">'.Html::e($news).'</span>').'</td>'
                .'<td><ul class="plain">'.($results ?: '<li class="soft">Not sent</li>').'</ul>'.($again === '' ? '' : "<div class=\"actions\">{$again}</div>").'</td><td class="soft">'.gmdate('j M, H:i', Html::number($shown, 'created')).'</td></tr>';
        }
        $here = Html::e("{$this->path}/webhooks");
        $filter = '<div class="filter"><nav aria-label="Which webhooks"><a href="'.$here.'"'.($isFailed ? '' : ' aria-current="true"').'>All</a><a href="'.$here.'?show=failed"'.($isFailed ? ' aria-current="true"' : '').">Failed ({$failed})</a></nav>"
            .'<form><input name="type" type="search" aria-label="Type of event" value="'.Html::e($type).'" placeholder="Find a type, such as invoice.paid" autocomplete="off"><button>Find</button></form>'
            .($failed > 1 ? $this->button('Send all failed again', 'send-failed') : '').'</div>';

        return $filter.match (true) {
            $rows !== '' => self::framed(['Event', 'What your app answered', 'When'], $rows, 'Webhooks').self::rest($count),
            $isFailed => self::nothing('No webhook has failed', 'Your app took everything that was sent to it.'),
            $type !== '' => self::nothing('There is no such event', 'Try a part of its type, such as invoice.'),
            default => self::nothing('No events yet', 'Every change in this Stripe makes one. They appear here, also when nobody gets them.'),
        };
    }

    private function event(string $id): ?string
    {
        foreach ($this->shownEvents() as $event) {
            $shown = $event->decoded();
            if (($shown->id ?? null) !== $id) {
                continue;
            }
            $news = $this->news(Library::named((array) json_decode($event->payload, true)));
            $sent = '';
            foreach ($this->webhooks->deliveries() as $number => $delivery) {
                if ($delivery->eventId() !== $id) {
                    continue;
                }
                $said = $delivery->body();
                $isCut = mb_strlen($said, 'UTF-8') > self::MOST_LETTERS;
                $sent .= '<section class="box"><div class="head"><h2>'.Html::e($delivery->url).'</h2>'.self::result($delivery).'</div>'
                    .($said === '' ? '' : '<p class="soft">Your app answered:</p><pre>'.Html::e($isCut ? mb_substr($said, 0, self::MOST_LETTERS, 'UTF-8') : $said).($isCut ? "\n…" : '').'</pre>')
                    .($delivery->isOver && ! $delivery->isQuestion() ? '<div class="actions">'.$this->button('Send again', 'send-again', ['number' => $number]).'<span class="soft">Sent '.($delivery->attempts === 1 ? 'once' : "{$delivery->attempts} times").'</span></div>' : '').'</section>';
            }

            return '<header class="who"><h1>'.Html::e($event->type).'</h1><p class="soft">'.($news === null ? '' : Html::e($news).' · ').'<span class="id">'.Html::e($id).'</span></p></header>'
                .($sent === '' ? '<p class="soft">This event was not sent to your app.</p>' : $sent).'<h2>What it says</h2>'.self::code($shown);
        }

        return null;
    }

    private function destinations(): string
    {
        $all = array_map(fn (string $url): string => '<li><strong>'.Html::e($url).'</strong> <span class="soft">every event</span></li>', $this->webhooks->addresses());
        foreach (['webhook_endpoint' => 'url', 'v2.core.event_destination' => 'webhook_endpoint.url'] as $kind => $field) {
            foreach ($this->library->everywhere($kind) as $endpoint) {
                $all[] = '<li><strong>'.Html::e(Html::text($endpoint->values, $field)).'</strong> <span class="soft">made through the API, '.Html::e((string) $endpoint->text('status')).'</span></li>';
            }
        }
        $form = '<form method="post" class="line">'.$this->token().'<div class="field"><label for="url">Address of your app</label><input id="url" name="url" type="url" placeholder="http://localhost:3000/stripe/webhook" required></div>'
            .'<div class="field"><label for="secret">Signing secret</label><input id="secret" name="secret" value="whsec_test" autocomplete="off" required></div><button name="do" value="forward">Send webhooks here</button></form>';

        return '<section class="box to">'.($all === []
            ? '<h2>Where is your app?</h2><p class="soft">Webhooks go nowhere yet. Those from now on go to the address that you give.</p>'.$form
            : '<h2>Webhooks go to</h2><ul class="plain">'.implode('', $all).'</ul><details><summary>Add an address</summary>'.$form.'</details>').'</section>';
    }

    /** @return list<WebhookEvent> */
    private function shownEvents(): array
    {
        return array_values(array_filter($this->events->sent, fn (WebhookEvent $event): bool => ! $event->isOnlyElsewhere()));
    }

    private function pass(string $time): string
    {
        $this->fake->timePasses($time);

        return self::SKIPS[$time][1] ?? "{$time} later";
    }

    /** Goes on until a period of a subscription is over and its payment is made, for everything alike. */
    private function reach(string $id): string
    {
        [$subscription] = $this->one('subscription', $id);
        $left = Html::number($subscription, 'items.data.0.current_period_end') - Clock::now();
        if ($subscription === null || $left <= 0) {
            throw new StripeFakeException('This subscription has no next step to go to.');
        }
        $this->fake->timePasses(((int) ceil($left / 3600) + 2).' hours');

        return ceil($left / 86400).' days later';
    }

    private function plan(string $outcome): string
    {
        if ($outcome !== '' && ! isset(self::PAYMENTS[$outcome])) {
            throw new StripeFakeException('Choose how the next payment ends.');
        }
        $this->payments->forget();
        $next = $this->fake->nextConfirmation();
        match ($outcome) {
            '' => null,
            'requiresAction' => $next->requiresAction(),
            'staysProcessing' => $next->staysProcessing(),
            'succeedsButLosesResponse' => $next->succeedsButLosesResponse(),
            default => $next->declines(explode(' ', $outcome)[1]),
        };

        return $outcome === '' ? 'The next payment goes by its card' : 'Set. Now pay in your app';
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

        return sprintf($done, self::nameOf($this->one('customer', $customer)[0] ?? []));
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

    private static function nothing(string $title, string $text): string
    {
        return '<div class="nothing"><h2>'.Html::e($title).'</h2><p>'.Html::e($text).'</p></div>';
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

    /**
     * The card that later payments use.
     *
     * @param  array<string, mixed>  $customer
     */
    private function cardOf(array $customer, ?string $account): string
    {
        $id = Html::text($customer, 'invoice_settings.default_payment_method') ?: Html::text($customer, 'default_source');
        $card = $id === '' ? null : $this->library->find('payment_method', $id, $account);
        $shown = $card === null ? [] : $this->plain($card);
        $last4 = Html::text($shown, 'card.last4');

        return $last4 === '' ? self::words(Html::text($shown, 'type')) : ucfirst(Html::text($shown, 'card.brand'))." {$last4}";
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

    /**
     * A payment stays "succeeded" at Stripe when the money goes back.
     *
     * @param  array<string, mixed>  $payment
     */
    private function statusOf(array $payment, ?string $account): string
    {
        $found = $this->library->find('charge', Html::text($payment, 'latest_charge'), $account);
        $charge = $found === null ? [] : $this->plain($found);
        $status = Html::text($payment, 'status');
        $why = Html::text($payment, 'last_payment_error.decline_code') ?: Html::text($payment, 'last_payment_error.code');

        return match (true) {
            $status === 'requires_payment_method' && $why !== '' => self::mark('bad', 'Failed: '.self::words($why), $status),
            $status === 'succeeded' && ($charge['disputed'] ?? null) === true => self::status(self::PAYMENT_STATUSES, 'disputed'),
            $status === 'succeeded' && ($charge['refunded'] ?? null) === true => self::status(self::PAYMENT_STATUSES, 'refunded'),
            default => self::status(self::PAYMENT_STATUSES, $status),
        };
    }

    private static function hasFailed(Delivery $delivery): bool
    {
        return $delivery->isOver && ! $delivery->isDelivered();
    }

    private static function result(Delivery $delivery): string
    {
        $shown = $delivery->toArray();

        return match (true) {
            ! $delivery->isOver => self::mark('wait', 'On its way'),
            $delivery->isDelivered() => self::mark('good', 'OK ('.Html::text($shown, 'status').')'),
            default => self::mark('bad', 'Failed: '.(Html::text($shown, 'error') ?: 'error '.Html::text($shown, 'status'))),
        };
    }

    /** @param  array<string, array{string, string}>  $texts */
    private static function status(array $texts, string $status): string
    {
        [$text, $kind] = $texts[$status] ?? [ucfirst(self::words($status)), 'soft'];

        return self::mark($kind, $text, $status);
    }

    /** @param  string  $raw  What the API calls it. */
    private static function mark(string $kind, string $text, string $raw = ''): string
    {
        return "<span class=\"mark {$kind}\"".($raw === '' ? '' : ' title="'.Html::e($raw).'"').'>'.Html::e($text).'</span>';
    }

    private static function words(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])|_/', ' ', $name));
    }

    private static function time(int $time): string
    {
        return gmdate('j M Y, H:i', $time).' UTC';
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
        return '<details><summary>As JSON</summary>'.self::code($object).'</details>';
    }

    private static function code(mixed $value): string
    {
        return '<pre>'.Html::e((string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)).'</pre>';
    }

    /**
     * @param  array<array-key, mixed>  $hidden
     * @param  bool|null  $isPressed  For one of several to choose from.
     */
    private function button(string $text, string $do, array $hidden = [], ?bool $isPressed = null, bool $isQuiet = false, string $label = ''): string
    {
        return '<form method="post">'.Html::hidden($hidden + ['token' => $this->token]).'<button name="do" value="'.$do.'"'.($isPressed === null ? '' : ' aria-pressed="'.($isPressed ? 'true' : 'false').'"').($isQuiet ? ' class="quiet"' : '').($label === '' ? '' : ' aria-label="'.Html::e($label).'" title="'.Html::e($label).'"').'>'.Html::e($text).'</button></form>';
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
}
