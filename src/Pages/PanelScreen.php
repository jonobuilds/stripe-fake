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
use JonoBuilds\StripeFake\Server\Asked;
use JonoBuilds\StripeFake\Server\Delivery;
use JonoBuilds\StripeFake\Server\Webhooks;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tree;
use JonoBuilds\StripeFake\WebhookEvent;

/**
 * What the control panel shows of one key, and what its buttons do. It is for developers, so it is in English only.
 *
 * It follows what goes back and forth: the requests of the application, what they did to each customer, and the webhooks that tell the
 * application. Beside that are the things that a developer would otherwise wait for.
 *
 * Showing something changes nothing: the panel looks into the fake, and makes no request that a test could count.
 *
 * @internal
 *
 * @phpstan-type Choice array{label: string, title: string, note: string, do: string, with: array<string, string>}
 * @phpstan-type Wait array{when: string, text: string, link: string, choices: list<Choice>}
 * @phpstan-type Step array{time: int, events: list<array<string, mixed>>}
 */
final readonly class PanelScreen
{
    /** How many rows a list has, because the panel looks again every two seconds. */
    private const ROWS = 100;

    private const STEPS = 30;

    /** How many events a list and a timeline look back. */
    private const LOOKED_AT = 400;

    private const LOOKED_AT_FOR_ONE = 3000;

    /** Stripe takes the money an hour after a period ends, which is still the same renewal. */
    private const SAME_STEP = 2 * 60 * 60;

    /** How much of an object is shown at first. */
    private const LINES = 24;

    /** For payments that have no customer. */
    private const NOBODY = 'none';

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

    private const ARRIVALS = [
        'in_order' => 'Once, in order', 'repeated' => 'Each of them twice', 'at_once' => 'Each twice, at the same moment', 'reversed' => 'In the opposite order', 'shuffled' => 'In any order',
    ];

    /** What a person wants to know of what happened. The other events are there to open. */
    private const NEWS = [
        'customer.created' => '{who} is a new customer', 'customer.deleted' => '{who} was deleted', 'customer.subscription.created' => '{who} subscribed', 'customer.subscription.updated' => 'The subscription of {who} changed', 'customer.subscription.deleted' => 'The subscription of {who} ended',
        'customer.subscription.trial_will_end' => 'The trial of {who} ends soon', 'customer.subscription.paused' => 'The subscription of {who} is paused', 'customer.subscription.resumed' => 'The subscription of {who} goes on',
        'invoice.paid' => '{who} paid {amount}', 'invoice.payment_failed' => 'A payment of {amount} by {who} was declined', 'invoice.payment_action_required' => '{who} must approve a payment of {amount}', 'invoice.upcoming' => 'The subscription of {who} renews soon',
        'payment_intent.succeeded' => '{who} paid {amount}', 'payment_intent.payment_failed' => 'A payment of {amount} by {who} was declined', 'payment_intent.requires_action' => '{who} must approve a payment of {amount}', 'payment_intent.processing' => '{amount} from {who} is on its way',
        'payment_intent.canceled' => 'A payment of {amount} by {who} was cancelled', 'charge.refunded' => '{who} got a refund', 'charge.dispute.created' => '{who} disputed a payment of {amount}', 'charge.dispute.closed' => 'The dispute about {amount} is over',
        'checkout.session.completed' => '{who} completed a Checkout page', 'checkout.session.expired' => 'A Checkout page expired', 'payout.paid' => 'A payout of {amount} arrived', 'payout.failed' => 'A payout of {amount} failed',
    ];

    /** What an invoice for a next period says instead. */
    private const RENEWAL_NEWS = ['invoice.paid' => 'The renewal of {who} for {amount} was paid', 'invoice.payment_failed' => 'The renewal of {who} for {amount} was declined'];

    private const DECLINING = 'pm_card_chargeCustomerFail';

    /**
     * @param  array<array-key, mixed>  $query  What the address of the page says, such as the customer that somebody chose.
     * @param  list<array{int, int}>  $deeds  How many events there were before and after each thing that a button did.
     * @param  list<Asked>  $asked  The last requests of the application.
     * @param  string  $arrival  How the webhooks of a button arrive.
     */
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
        private array $query,
        private array $deeds,
        private array $asked,
        private string $arrival,
        private bool $isExample,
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
            'renew' => $this->renew($id, Html::text($form, 'how')),
            'pay-now' => $this->payNow($id),
            'plan' => $this->plan(Html::text($form, 'outcome')),
            'break-card' => $this->giveCard($id, self::DECLINING, 'Later payments of %s are declined'),
            'mend-card' => $this->giveCard($id, 'pm_card_visa', 'Later payments of %s work'),
            'cancel' => self::after('The subscription ended', fn () => $this->inside->call('DELETE /v1/subscriptions/{id}', [], $this->accountOf('subscription', $id), ApiVersion::newest(), $id)),
            'approve' => self::after('The customer approved the payment', fn () => $this->fake->browser($id)->completesAuthentication()),
            'refuse' => self::after('The customer refused the payment', fn () => $this->fake->browser($id)->failsAuthentication()),
            'settle' => self::after('The money arrived', fn () => $this->fake->lastPayment($id)->settles()),
            'fail-to-settle' => self::after('The bank refused the money', fn () => $this->fake->lastPayment($id)->failsToSettle()),
            'refund' => self::after('Refunded', fn () => $this->inside->call('POST /v1/refunds', ['payment_intent' => $id], $this->accountOf('payment_intent', $id), ApiVersion::newest())),
            'dispute' => self::after('The customer disputed the payment', fn () => $this->fake->disputePayment($id)),
            'pay-session' => self::after('The customer completed the Checkout page', fn () => $this->fake->checkout($id)->completes()),
            'expire-session' => self::after('The Checkout page expired', fn () => $this->fake->checkout($id)->expires()),
            'send' => self::after('Sent again', fn () => $this->webhooks->send($this->eventOf($id))),
            'send-twice' => self::after('Sent twice', fn () => $this->webhooks->send($this->eventOf($id), true)),
            'send-failed' => self::after('Sent the failed ones again', fn () => $this->webhooks->retry()),
            default => throw new StripeFakeException('The panel has no such button.'),
        };

        return [$done, $before, count($this->events->sent)];
    }

    /** @param  string  $about  Which key this is, and a way to others. */
    public function show(string $about, string $tab, string $id): Panel
    {
        $tab = in_array($tab, ['requests', 'customers'], true) ? $tab : 'webhooks';
        $customer = $this->chosen($tab === 'customers' ? $id : '');
        $list = match ($tab) {
            'requests' => $this->requests($id),
            'customers' => $this->timeline($customer),
            'webhooks' => $this->events($id),
        };
        $opened = $tab === 'customers' ? Html::text($this->query, 'open') : $id;
        $detail = match (true) {
            $opened === '' => null,
            $tab === 'requests' => $this->request($opened),
            default => $this->event($opened, $tab === 'customers'),
        };
        $isGone = $opened !== '' && $detail === null || $tab === 'customers' && $id !== '' && $id !== self::NOBODY && $customer === null;
        if ($isGone) {
            $detail = self::nothing('This is not here', 'This Stripe has nothing with that ID. Perhaps the server started again since.');
        }
        $side = $detail === null ? $this->make($customer, $tab === 'customers') : '<div class="detail"><a class="close" href="'.Html::e($tab === 'customers' && $customer !== null ? $this->link('customers/'.Html::text($customer, 'id')) : $this->link($tab)).'">Close</a>'.$detail.'</div>';

        return new Panel(['requests' => 'Requests', 'customers' => 'Customer timeline', 'webhooks' => 'Webhooks'][$tab], '<div class="desk"><section class="list">'.Panel::live('problems', $this->problems()).Panel::live('list', $list).'</section>'
            .'<aside><div class="side">'.Panel::live('side', $side).'</div></aside></div>', $isGone ? 404 : 200, Panel::live('flow', $this->flow($about, $tab)));
    }

    /** What goes back and forth, which is also the way to each list. */
    private function flow(string $about, string $tab): string
    {
        $deliveries = $this->webhooks->deliveries();
        $failed = count(array_filter($deliveries, self::hasFailed(...)));
        $asked = $this->asked === [] ? 0 : $this->asked[count($this->asked) - 1]->number;
        $customers = 0;
        foreach ($this->accounts() as $account) {
            $customers += count($this->library->all('customer', $account));
        }
        $address = $this->webhooks->addresses()[0] ?? '';
        $links = '';
        foreach ([
            'requests' => ['Requests', "{$asked} received"],
            'customers' => ['Customers', "{$customers} in stripe-fake"],
            'webhooks' => ['Webhooks', count($deliveries).' sent'.($failed > 0 ? ", {$failed} failed" : '')],
        ] as $name => [$title, $note]) {
            $links .= '<a href="'.Html::e("{$this->path}/{$name}").'"'.($name === $tab ? ' aria-current="page"' : '').'><span><strong>'.$title.'</strong><span>'.$note.'</span></span><svg aria-hidden="true" width="28" height="20" viewBox="0 0 28 20"><path d="M2 10h23M19 4l6 6-6 6"/></svg></a>';
        }

        return '<div class="bar"><h1>stripe-fake</h1><span>Acts as Stripe. It is '.gmdate('j F Y, H:i', Clock::now()).' UTC here.</span><span class="keys">'.$about.'</span></div>'
            .'<nav class="flow" aria-label="What goes back and forth"><div class="end"><strong>Your app</strong><span>asks for something</span></div>'.$links
            .'<div class="end"><strong>Your app</strong><span>'.($address === '' ? 'hears what happened' : Html::e((string) preg_replace('#^https?://#', '', $address))).'</span></div></nav>';
    }

    private function problems(): string
    {
        // What was planned is in its menu, and is no problem before the test ends.
        $planned = $this->payments->unused();
        $all = array_filter($this->fake->problems(), fn (string $problem): bool => ! in_array($problem, $planned, true));

        return $all === [] ? '' : '<details class="problem"><summary>stripe-fake could not answer '.(count($all) === 1 ? 'a request' : count($all).' requests').' of your app</summary><ul>'.implode('', array_map(fn (string $problem): string => '<li>'.Html::e($problem).'</li>', $all)).'</ul></details>';
    }

    private function requests(string $opened): string
    {
        $caused = [];
        foreach ($this->steps($this->recent()) as $step) {
            $caused[Html::text($step['events'][0], 'request.id')] = $this->newsOf($step['events']);
        }
        $rows = '';
        foreach (array_slice(array_reverse($this->asked), 0, self::ROWS) as $one) {
            $rows .= '<li'.((string) $one->number === $opened ? ' class="chosen"' : '').'><a href="'.Html::e($this->link("requests/{$one->number}")).'"><strong>'.Html::e("{$one->method} {$one->path}").'</strong><span>'.Html::e(self::told($one, $one->id === '' ? [] : $caused[$one->id] ?? [])).'</span></a>'.self::answered($one).'</li>';
        }

        return '<header><h2>Requests</h2><p>What your app asked Stripe for. Open one to see what it sent and what it got back.</p></header>'
            .($rows === '' ? self::nothing('No requests yet', 'They appear here as soon as your app makes one.') : "<ul class=\"rows\">{$rows}</ul>").self::rest(count($this->asked));
    }

    private function request(string $number): ?string
    {
        foreach ($this->asked as $one) {
            if ((string) $one->number === $number) {
                $isJson = json_validate($one->answer);

                return '<h2 tabindex="-1">'.Html::e("{$one->method} {$one->path}").'</h2><p class="soft">'.gmdate('j M Y, H:i', $one->time).'</p>'
                    .'<h3>What your app sent</h3>'.($one->params === [] ? '<p class="soft">No parameters.</p>' : self::code(implode("\n", $one->lines())))
                    .'<h3>What it got back: '.self::answered($one).'</h3>'.($one->answer === '' ? '<p class="soft">Nothing, as you chose.</p>' : self::code($isJson ? self::json(json_decode($one->answer)) : $one->answer));
            }
        }

        return null;
    }

    /** @param  list<string>  $caused */
    private static function told(Asked $one, array $caused): string
    {
        $answer = json_decode($one->answer, true);
        $told = match (true) {
            $one->status === 501 => 'stripe-fake cannot do this',
            Html::text($answer, 'error.message') !== '' => Html::text($answer, 'error.message'),
            $caused !== [] => implode('. ', $caused),
            Html::text($answer, 'id') !== '' => Html::text($answer, 'id'),
            is_array($list = is_array($answer) ? $answer['data'] ?? null : null) => count($list) === 1 ? '1 found' : count($list).' found',
            default => '',
        };

        return trim(rtrim($told, '.').', '.gmdate('j M, H:i', $one->time), ', ');
    }

    private static function answered(Asked $one): string
    {
        return match (true) {
            $one->status === null => self::mark('bad', 'No answer'),
            $one->status < 300 => self::mark('good', 'OK'),
            default => self::mark('bad', "Refused, {$one->status}"),
        };
    }

    /**
     * What happened to one customer, with the webhooks that told the application.
     *
     * @param  array<string, mixed>|null  $customer
     */
    private function timeline(?array $customer): string
    {
        $head = '<header><h2>Customer timeline</h2><p>What happened to one customer, which webhooks that sent, and how your app answered.</p>';
        $id = $customer === null ? '' : Html::text($customer, 'id');
        $choice = $this->customers($id, 'customers', isLabelled: false);
        if ($customer === null) {
            return $head.'</header>'.($choice === '' ? self::nothing('No customers yet', 'They appear here as soon as your app makes one.') : $choice);
        }
        $about = [];
        foreach ($this->subscriptionsOf($id) as [$subscription, $account]) {
            $about[] = $this->planOf($subscription, $account).': '.self::words(Html::text($subscription, 'status'));
        }
        $head .= '<div class="line">'.$choice.'<span>'.Html::e(implode('. ', $about) ?: ($id === self::NOBODY ? '' : 'No subscription')).'</span></div></header>';

        $steps = '';
        foreach ($this->waits($customer) as $wait) {
            $buttons = '';
            foreach ($wait['choices'] as $at => $choice) {
                $buttons .= $this->button($choice['label'], $choice['do'], $choice['with'], $at === 0 ? 'main' : '', "{$choice['label']}: {$choice['title']}");
            }
            $steps .= '<li class="next"><span class="when">'.Html::e($wait['when']).'</span><strong>'.Html::e($wait['text']).'</strong><div class="actions">'.(count($wait['choices']) > 1 && $wait['choices'][0]['do'] === 'renew' ? '<span>Skip to it:</span>' : '').$buttons.($wait['link'] === '' ? '' : '<a class="button" href="'.Html::e($wait['link']).'">Open the page</a>').'</div></li>';
        }
        $sent = $this->sent();
        $count = 0;
        foreach ($this->steps($this->eventsOf($id)) as $step) {
            $news = $this->newsOf($step['events']);
            [$main, $other] = $this->sorted($step['events'], $sent);
            if ($news === [] && $main === []) {
                continue;
            }
            if (++$count > self::STEPS) {
                break;
            }
            $hasFailed = array_filter($main, fn (array $event): bool => self::state($sent[Html::text($event, 'id')] ?? [])[0] === 'bad') !== [];
            $steps .= '<li class="'.($hasFailed ? 'wrong' : 'done').'"><span class="when">'.gmdate('j M, H:i', $step['time']).'</span><strong>'.Html::e(implode('. ', $news) ?: 'Something changed').'</strong>'
                .'<ul class="rows">'.$this->hooks($main, $sent, $id).'</ul>'
                .($other === [] ? '' : '<details><summary>'.(count($other) === 1 ? '1 more webhook' : count($other).' more webhooks').'</summary><ul class="rows">'.$this->hooks($other, $sent, $id).'</ul></details>').'</li>';
        }

        return $head.($steps === '' ? self::nothing('Nothing has happened yet', 'Use your app, or make something happen here.') : "<ol class=\"timeline\">{$steps}</ol>").($count > self::STEPS ? '<p class="note">Only the last '.self::STEPS.' steps are shown.</p>' : '');
    }

    /** The list of all webhooks, or of those that somebody looks for. */
    private function events(string $opened): string
    {
        $show = Html::text($this->query, 'show');
        $type = Html::text($this->query, 'type');
        $sent = $this->sent();
        $failed = array_filter($sent, fn (array $of): bool => self::state($of)[0] === 'bad');
        $all = $this->shownEvents();
        $matching = match (true) {
            $type !== '' => array_filter($all, fn (WebhookEvent $event): bool => str_contains($event->type, $type)),
            $show === 'failed' => $failed === [] ? [] : array_filter($all, fn (WebhookEvent $event): bool => isset($failed[self::idOf($event)])),
            default => $all,
        };
        $isMain = $type === '' && $show === '';
        $listed = [];
        foreach ($this->steps($isMain ? $this->recent() : self::shown(array_slice($matching, -self::ROWS - 1, null, true))) as $step) {
            [$main, $other] = $isMain ? $this->sorted($step['events'], $sent) : [$step['events'], []];
            array_push($listed, ...array_reverse($main));
        }
        $rows = $this->hooks(array_slice($listed, 0, self::ROWS), $sent, null, $opened);
        $filters = '';
        foreach (['' => 'Main', 'all' => 'All ('.count($all).')', 'failed' => 'Failed ('.count($failed).')'] as $name => $text) {
            $filters .= '<a href="'.Html::e($this->link('webhooks', ['show' => $name, 'type' => ''])).'"'.($type === '' && $show === $name ? ' aria-current="true"' : '').($name === '' ? ' title="Without those that only repeat what another says"' : '').">{$text}</a>";
        }

        return '<header><h2>Webhooks</h2><p>What your app was told, and how it answered. Send any of them again.</p>'.($this->isExample ? '' : $this->destination())
            .'<div class="line"><nav class="filters" aria-label="Which webhooks">'.$filters.'</nav>'
            .'<form class="find"><input id="type" name="type" type="search" aria-label="Type of webhook" value="'.Html::e($type).'" placeholder="Find, such as invoice.paid" autocomplete="off"><button>Find</button></form>'
            .($failed === [] ? '' : $this->button('Send all failed again', 'send-failed', [], 'main')).'</div></header>'
            .match (true) {
                $rows !== '' => "<ul class=\"rows\">{$rows}</ul>".self::rest(count($listed)),
                $type !== '' => self::nothing('There is no such webhook', 'Try a part of its type, such as invoice.'),
                $show === 'failed' => self::nothing('No webhook has failed', 'Your app took everything that was sent to it.'),
                default => self::nothing('No webhooks yet', 'Every change in this Stripe makes one. Use your app, or make something happen here.'),
            };
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @param  array<string, list<Delivery>>  $sent
     * @param  string|null  $customer  On whose timeline they stand, or null for the list of all.
     */
    private function hooks(array $events, array $sent, ?string $customer, string $opened = ''): string
    {
        $opened = $customer === null ? $opened : Html::text($this->query, 'open');
        $rows = '';
        foreach ($events as $event) {
            $id = Html::text($event, 'id');
            $of = $sent[$id] ?? [];
            [$kind, $text] = self::state($of);
            $news = $customer === null ? '<span>'.Html::e(trim(($this->news($event) ?? '').', '.gmdate('j M, H:i', Html::number($event, 'created')), ', ')).'</span>' : '';
            $can = $kind !== 'wait' && ($of !== [] || $this->webhooks->addresses() !== []) && Html::text($event, 'type') !== 'issuing_authorization.request';
            $rows .= '<li'.($id === $opened ? ' class="chosen"' : '').'><a href="'.Html::e($customer === null ? $this->link("webhooks/{$id}") : $this->link("customers/{$customer}", ['open' => $id])).'"><strong>'.Html::e(Html::text($event, 'type')).'</strong>'.$news.'</a>'.self::mark($kind, $text)
                .($can && ($customer === null || $kind === 'bad') ? $this->button($of === [] ? 'Send' : 'Send again', 'send', ['id' => $id], '', ($of === [] ? 'Send ' : 'Send again: ').Html::text($event, 'type')) : '').'</li>';
        }

        return $rows;
    }

    private function event(string $id, bool $isOnTimeline): ?string
    {
        $event = $this->find($id);
        if ($event === null) {
            return null;
        }
        [$shown] = array_values(self::shown([$event]));
        $of = $this->sent()[$id] ?? [];
        [$kind] = self::state($of);
        $customer = $this->whose($shown);
        $news = $this->news($shown);
        $tries = [];
        foreach ($of as $delivery) {
            foreach ($delivery->tries as $try) {
                $tries[] = $try + ['url' => $delivery->url];
            }
        }
        usort($tries, fn (array $one, array $other): int => $other['at'] <=> $one['at']);
        $took = count(array_filter($tries, fn (array $try): bool => $try['status'] !== null && $try['status'] >= 200 && $try['status'] < 300));
        $places = count(array_unique(array_column($tries, 'url')));
        $answers = '';
        foreach ($tries as $try) {
            $isGood = $try['status'] !== null && $try['status'] >= 200 && $try['status'] < 300;
            $answers .= '<div class="answer"><p>'.self::mark($isGood ? 'good' : 'bad', ($isGood ? 'OK, ' : 'Failed, ').($try['status'] ?? 'no answer')).'<span class="soft">'.Html::e($try['why']).'</span></p>'
                .($places > 1 ? '<p class="soft">'.Html::e($try['url']).'</p>' : '').(($said = $try['error'] ?? $try['body']) === '' ? '' : '<pre>'.Html::e($said).'</pre>').'</div>';
        }
        $links = '';
        $object = $this->plainly(Library::named(Tree::map($shown, 'data.object')));
        foreach (['hosted_invoice_url' => 'Open the invoice', 'receipt_url' => 'Open the receipt'] as $field => $text) {
            $url = Html::text($object, $field);
            $links .= $url !== '' && Html::opens($url) ? '<a class="button" href="'.Html::e($url)."\">{$text}</a>" : '';
        }
        $buttons = $kind === 'wait' || ($of === [] && $this->webhooks->addresses() === []) || $event->type === 'issuing_authorization.request' ? ''
            : $this->button($of === [] ? 'Send' : 'Send again', 'send', ['id' => $id], 'main').$this->button('Send twice at once', 'send-twice', ['id' => $id]);

        return '<h2 tabindex="-1">'.Html::e($event->type).'</h2><p class="soft">'.Html::e(trim(($news ?? '').', '.gmdate('j M Y, H:i', Html::number($shown, 'created')), ', ')).'.'
            .($isOnTimeline || $customer === '' ? '' : ' <a href="'.Html::e($this->link("customers/{$customer}")).'">See the timeline</a>').'</p>'
            .($buttons.$links === '' ? '' : "<div class=\"actions\">{$buttons}{$links}</div>")
            .($took > $places ? "<p class=\"hint\">Your app got this {$took} times, because it was sent again. Stripe sometimes repeats webhooks too, so check that your app did its work only once.</p>" : '')
            .'<h3>How your app answered</h3>'.($kind === 'wait' ? '<p>'.self::mark('wait', 'On its way').'</p>' : '').($answers === '' && $kind !== 'wait' ? '<p class="soft">It was not sent, because nobody listened for it.</p>' : $answers)
            .'<h3>What was sent</h3>'.self::code(self::json(($of === [] ? $event : $of[count($of) - 1]->event)->decoded()));
    }

    /**
     * What a developer would otherwise wait for.
     *
     * @param  array<string, mixed>|null  $customer
     */
    private function make(?array $customer, bool $isOnTimeline): string
    {
        $id = $customer === null ? '' : Html::text($customer, 'id');
        $choices = [];
        foreach ($customer === null || $isOnTimeline ? [] : $this->waits($customer) as $wait) {
            array_push($choices, ...$wait['choices']);
        }
        array_push($choices, ...$customer === null ? [] : $this->now($customer));
        $list = '';
        foreach ($choices as $choice) {
            $list .= '<li><form method="post">'.Html::hidden($choice['with'] + ['token' => $this->token]).'<button name="do" value="'.$choice['do'].'"><strong>'.Html::e($choice['title']).'</strong><span>'.Html::e($choice['note']).'</span></button></form></li>';
        }
        $units = '';
        foreach (['minutes', 'hours', 'days', 'weeks', 'months'] as $unit) {
            $units .= '<option'.($unit === 'days' ? ' selected' : '').">{$unit}</option>";
        }

        return '<h2>Make something happen</h2><p class="soft">'.($customer === null ? 'Once your app has made a customer, their renewals, refunds and disputes are here.' : ($isOnTimeline ? 'To '.Html::e(self::nameOf($customer)).', now. ' : 'What you would otherwise wait for. ').'Your app gets the webhooks at once.').'</p>'
            .($isOnTimeline || $customer === null ? '' : $this->customers($id, 'webhooks', isLabelled: true))
            .($list === '' ? '' : "<ul class=\"choices\">{$list}</ul>")
            .'<form method="post">'.$this->hiddenToken().'<label for="amount">Skip time, for everybody</label><div class="line"><input id="amount" name="amount" type="number" min="1" max="999999" value="32" required><select id="unit" name="unit" aria-label="Unit">'.$units.'</select><button name="do" value="pass">Skip</button></div></form>'
            .$this->menu('arrive', 'how', 'The webhooks arrive', self::ARRIVALS, $this->arrival, 'Stripe promises neither the order nor that each comes once. This is for what you do here.')
            .$this->planned()
            .'<form method="post">'.$this->hiddenToken().'<button class="quiet" name="do" value="forget">'.($this->isExample ? 'Start the example again' : 'Empty everything and start again').'</button></form>';
    }

    private function planned(): string
    {
        $planned = $this->payments->planned();
        $chosen = $planned === [] ? '' : lcfirst($planned[0]->outcome->name).($planned[0]->code === null ? '' : " {$planned[0]->code}");

        return $this->menu('plan', 'outcome', 'The next payment in your app', ['' => 'Works if the card does'] + self::PAYMENTS + ($chosen === '' ? [] : [$chosen => ucfirst(self::words($chosen))]), $chosen, match (count($planned)) {
            0 => 'Choose here to see it fail while the customer is there.',
            1 => 'For one payment, then cards count again.',
            default => 'And '.(count($planned) - 1).' more planned after it.',
        });
    }

    /** @param  array<string, string>  $options */
    private function menu(string $do, string $name, string $label, array $options, string $chosen, string $note): string
    {
        $written = '';
        foreach ($options as $value => $text) {
            $written .= '<option value="'.Html::e($value).'"'.($value === $chosen ? ' selected' : '').'>'.Html::e($text).'</option>';
        }

        return '<form method="post">'.$this->hiddenToken()."<input type=\"hidden\" name=\"do\" value=\"{$do}\"><label for=\"{$name}\">{$label}</label><select id=\"{$name}\" name=\"{$name}\" data-now>{$written}</select><noscript><button>Set</button></noscript><p class=\"soft\">{$note}</p></form>";
    }

    /** The menu of customers, or nothing when there are none. */
    private function customers(string $chosen, string $page, bool $isLabelled): string
    {
        $options = [];
        foreach ($this->all('customer') as [$customer]) {
            if (count($options) === self::ROWS) {
                break;
            }
            $options[Html::text($customer, 'id')] = self::nameOf($customer);
        }
        if ($chosen !== '' && $chosen !== self::NOBODY && ! isset($options[$chosen])) {
            $options[$chosen] = self::nameOf($this->one('customer', $chosen)[0] ?? ['id' => $chosen]);
        }
        if ($chosen === self::NOBODY || $this->hasPaymentsOfNobody()) {
            $options[self::NOBODY] = 'Payments without a customer';
        }
        if ($options === []) {
            return '';
        }
        $written = '';
        foreach ($options as $id => $name) {
            $written .= '<option value="'.Html::e($id).'"'.($id === $chosen ? ' selected' : '').'>'.Html::e($name).'</option>';
        }
        $keep = array_filter(['show' => Html::text($this->query, 'show'), 'type' => Html::text($this->query, 'type')], fn (string $value): bool => $page === 'webhooks' && $value !== '');

        return '<form action="'.Html::e("{$this->path}/{$page}").'">'.Html::hidden($keep).($isLabelled ? '<label for="to">To this customer</label>' : '').'<select id="to" name="to" data-now'.($isLabelled ? '' : ' aria-label="Customer"').">{$written}</select><noscript><button>Show</button></noscript></form>";
    }

    /**
     * What comes next for a customer, or waits for them.
     *
     * @param  array<string, mixed>  $customer
     * @return list<Wait>
     */
    private function waits(array $customer): array
    {
        $id = Html::text($customer, 'id');
        $waits = [];
        foreach ($this->all('payment_intent') as [$payment]) {
            if (($payment['customer'] ?? null) !== ($id === self::NOBODY ? null : $id)) {
                continue;
            }
            $amount = Html::money(Html::number($payment, 'amount'), Html::text($payment, 'currency'));
            $with = ['id' => Html::text($payment, 'id')];
            if (Html::text($payment, 'status') === 'requires_action') {
                $waits[] = ['when' => 'Waits for the customer', 'text' => "{$amount} must be approved", 'link' => '', 'choices' => [self::choice('They approve', "They approve the payment of {$amount}", 'Now, as at their bank', 'approve', $with), self::choice('They refuse', "They refuse the payment of {$amount}", 'Now, as at their bank', 'refuse', $with)]];
            } elseif (Html::text($payment, 'status') === 'processing') {
                $waits[] = ['when' => 'Waits for the bank', 'text' => "{$amount} is on its way", 'link' => '', 'choices' => [self::choice('It arrives', "The {$amount} arrives", 'Now, instead of in some days', 'settle', $with), self::choice('The bank refuses', "The bank refuses the {$amount}", 'Now, instead of in some days', 'fail-to-settle', $with)]];
            }
        }
        foreach ($this->all('checkout.session') as [$session]) {
            if (Html::text($session, 'status') === 'open' && ($session['customer'] ?? null) === ($id === self::NOBODY ? null : $id)) {
                $url = Html::text($session, 'url');
                $with = ['id' => Html::text($session, 'id')];
                $what = ($session['amount_total'] ?? null) === null ? 'Checkout page' : 'Checkout page for '.Html::money(Html::number($session, 'amount_total'), Html::text($session, 'currency'));
                $waits[] = ['when' => 'Waits for the customer', 'text' => "{$what} is open", 'link' => $url !== '' && Html::opens($url) ? $url : '', 'choices' => [self::choice('They complete it', "They complete the {$what}", 'Now, with a card that works', 'pay-session', $with), self::choice('It expires', "The {$what} expires", 'Now', 'expire-session', $with)]];
            }
        }
        foreach ($id === self::NOBODY || Html::text($customer, 'test_clock') !== '' ? [] : $this->subscriptionsOf($id) as [$subscription, $account]) {
            $next = $this->nextOf($subscription);
            if ($next === null) {
                continue;
            }
            [$time, $kind, $amount] = $next;
            $plan = $this->planOf($subscription, $account);
            $day = gmdate('j M', $time);
            $note = "Skips time to {$day}";
            [$text, $paid, $declined] = match ($kind) {
                'retry' => ["Stripe tries the {$amount} again", "The next try for {$amount} is paid", "The next try for {$amount} is declined"],
                'trial' => ["The trial ends: {$plan}", 'Their trial ends, and they pay', 'Their trial ends, and the payment is declined'],
                default => ["Renewal: {$plan}", 'Their renewal is paid', 'Their renewal is declined'],
            };
            $with = ['id' => Html::text($subscription, 'id')];
            $waits[] = ['when' => "Comes next, {$day}", 'text' => $kind === 'end' ? "The subscription ends: {$plan}" : $text, 'link' => '', 'choices' => $kind === 'end'
                ? [self::choice('Skip to it', 'Their last period ends', $note, 'renew', $with + ['how' => 'as-is'])]
                : [self::choice('It is paid', $paid, $note, 'renew', $with + ['how' => 'paid']), self::choice('It is declined', $declined, $note, 'renew', $with + ['how' => 'declined'])]];
        }

        return $waits;
    }

    /**
     * What can happen to a customer at any moment.
     *
     * @param  array<string, mixed>  $customer
     * @return list<Choice>
     */
    private function now(array $customer): array
    {
        $id = Html::text($customer, 'id');
        $choices = [];
        foreach ($id === self::NOBODY ? [] : $this->subscriptionsOf($id) as [$subscription, $account]) {
            $with = ['id' => Html::text($subscription, 'id')];
            if (Html::text($subscription, 'status') === 'past_due') {
                $choices[] = self::choice('', 'They pay with another card', 'Now', 'pay-now', $with);
            }
            if (! in_array(Html::text($subscription, 'status'), ['canceled', 'incomplete_expired'], true)) {
                $choices[] = self::choice('', 'Their subscription ends', $this->planOf($subscription, $account), 'cancel', $with);
            }
        }
        foreach ($this->all('payment_intent') as [$payment, $account]) {
            $charge = $this->library->find('charge', Html::text($payment, 'latest_charge'), $account);
            $charge = $charge === null ? [] : $this->plain($charge);
            if (($payment['customer'] ?? null) === ($id === self::NOBODY ? null : $id) && Html::text($payment, 'status') === 'succeeded' && ($charge['refunded'] ?? null) !== true && ($charge['disputed'] ?? null) !== true) {
                $which = 'The last payment, '.Html::money(Html::number($payment, 'amount'), Html::text($payment, 'currency'));
                $with = ['id' => Html::text($payment, 'id')];
                array_push($choices, self::choice('', 'They get a refund', $which, 'refund', $with), self::choice('', 'They dispute a payment', $which, 'dispute', $with));
                break;
            }
        }
        if ($id !== self::NOBODY) {
            $choices[] = $this->isDeclining($id)
                ? self::choice('', 'Their card works again', 'For every later payment', 'mend-card', ['id' => $id])
                : self::choice('', 'Their card stops working', 'For every later payment', 'break-card', ['id' => $id]);
        }

        return $choices;
    }

    /**
     * @param  array<string, string>  $with
     * @return Choice
     */
    private static function choice(string $label, string $title, string $note, string $do, array $with): array
    {
        return ['label' => $label, 'title' => $title, 'note' => $note, 'do' => $do, 'with' => $with];
    }

    /**
     * What time does to a subscription next.
     *
     * @param  array<string, mixed>  $subscription
     * @return array{int, string, string}|null When, what, and the amount of a payment that is tried again.
     */
    private function nextOf(array $subscription): ?array
    {
        $status = Html::text($subscription, 'status');
        if ($status === 'past_due') {
            foreach ($this->all('invoice') as [$invoice]) {
                $at = Html::number($invoice, 'next_payment_attempt');
                if ($at > Clock::now() && Html::text($invoice, 'status') === 'open' && Html::text($invoice, 'parent.subscription_details.subscription') === Html::text($subscription, 'id')) {
                    return [$at, 'retry', Html::money(Html::number($invoice, 'amount_remaining'), Html::text($invoice, 'currency'))];
                }
            }
        }
        $end = Html::number($subscription, 'items.data.0.current_period_end');
        if (! in_array($status, ['active', 'trialing', 'past_due'], true) || $end <= Clock::now()) {
            return null;
        }

        $cancelAt = Html::number($subscription, 'cancel_at');
        if ($cancelAt > Clock::now() && $cancelAt <= $end) {
            return [$cancelAt, 'end', ''];
        }

        return [$end, ($subscription['cancel_at_period_end'] ?? null) === true ? 'end' : ($status === 'trialing' ? 'trial' : 'renewal'), ''];
    }

    /** Where webhooks go, and a form for another address. */
    private function destination(): string
    {
        $all = array_map(fn (string $url): string => '<li>'.Html::e($url).'</li>', $this->webhooks->addresses());
        foreach (['webhook_endpoint' => 'url', 'v2.core.event_destination' => 'webhook_endpoint.url'] as $kind => $field) {
            foreach ($this->library->everywhere($kind) as $endpoint) {
                $all[] = '<li>'.Html::e(Html::text($endpoint->values, $field)).' <span class="soft">made through the API, '.Html::e((string) $endpoint->text('status')).'</span></li>';
            }
        }
        $form = '<form method="post" class="to">'.$this->hiddenToken().'<div><label for="url">Where does your app take webhooks?</label><input id="url" name="url" type="url" placeholder="http://localhost:3000/stripe/webhook" required></div>'
            .'<div><label for="secret">Signing secret</label><input id="secret" name="secret" value="whsec_test" autocomplete="off" required></div><button class="main" name="do" value="forward">Send them there</button></form>';

        return $all === [] ? "<div class=\"hint\">{$form}</div>" : '<details><summary>Where they go</summary><ul class="plain">'.implode('', $all)."</ul>{$form}</details>";
    }

    /**
     * What belongs together: the events of one request, or of one thing that a button or time did, the newest first.
     *
     * @param  array<int, array<string, mixed>>  $events  By their number, in order.
     * @return list<Step>
     */
    private function steps(array $events): array
    {
        $steps = [];
        $last = null;
        foreach ($events as $at => $event) {
            $cause = Html::text($event, 'request.id');
            foreach ($this->deeds as $number => [$from, $to]) {
                $cause = $at >= $from && $at < $to ? "deed {$number}" : $cause;
            }
            $time = Html::number($event, 'created');
            $end = count($steps) - 1;
            if ($end >= 0 && $cause === $last && $time - $steps[$end]['time'] <= self::SAME_STEP) {
                $steps[$end] = ['time' => $time, 'events' => [...$steps[$end]['events'], $event]];
            } else {
                $steps[] = ['time' => $time, 'events' => [$event]];
            }
            $last = $cause;
        }

        return array_reverse($steps);
    }

    /**
     * The events of a step that say something new, or that went wrong, and the others.
     *
     * @param  list<array<string, mixed>>  $events
     * @param  array<string, list<Delivery>>  $sent
     * @return array{list<array<string, mixed>>, list<array<string, mixed>>}
     */
    private function sorted(array $events, array $sent): array
    {
        $main = $other = [];
        foreach ($events as $event) {
            if (self::isNews($event, $events) || self::state($sent[Html::text($event, 'id')] ?? [])[0] === 'bad') {
                $main[] = $event;
            } else {
                $other[] = $event;
            }
        }

        return [$main, $other];
    }

    /**
     * The payment of an invoice has events of its own, which say the same.
     *
     * @param  array<string, mixed>  $event
     * @param  list<array<string, mixed>>  $beside
     */
    private static function isNews(array $event, array $beside): bool
    {
        $type = Html::text($event, 'type');

        return isset(self::NEWS[$type]) && ! (str_starts_with($type, 'payment_intent.') && array_intersect(array_map(fn (array $one): string => Html::text($one, 'type'), $beside), ['invoice.paid', 'invoice.payment_failed', 'invoice.payment_action_required']) !== []);
    }

    /**
     * What a step comes down to, in words.
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<string>
     */
    private function newsOf(array $events): array
    {
        $lines = [];
        foreach ($events as $event) {
            $line = self::isNews($event, $events) ? $this->news($event) : null;
            if ($line !== null) {
                $lines[Html::text($event, 'type')] = $line;
            }
        }
        if (count($lines) > 1) {
            unset($lines['customer.subscription.updated']); // The others say how.
        }

        // Its first invoice has events before it.
        $first = array_intersect_key($lines, ['customer.subscription.created' => 1]);

        return array_slice(array_values(array_unique($first + $lines)), 0, 3);
    }

    /** @param  array<string, mixed>  $event */
    private function news(array $event): ?string
    {
        $type = Html::text($event, 'type');
        $object = Tree::map($event, 'data.object');
        $text = (Html::text($object, 'billing_reason') === 'subscription_cycle' ? self::RENEWAL_NEWS[$type] ?? null : null) ?? self::NEWS[$type] ?? null;
        if ($text === null) {
            return null;
        }
        if ($type === 'customer.subscription.updated' && Html::text($event, 'data.previous_attributes.status') !== '') {
            $text = 'The subscription of {who} is now '.self::words(Html::text($object, 'status'));
        }
        $amount = Html::text($object, 'object') === 'invoice' ? Html::number($object, 'amount_due') : Html::number($object, 'amount');
        if ($amount === 0 && str_contains($text, '{amount}')) {
            return null; // Such as the first invoice of a trial.
        }
        $customer = Html::text($object, 'object') === 'customer' ? $object : ($this->one('customer', $this->whose($event))[0] ?? []);
        $again = $type === 'invoice.payment_failed' && Html::number($object, 'attempt_count') > 1 ? ' again' : '';

        return ucfirst(strtr($text, ['{who}' => $customer === [] ? 'a customer' : self::nameOf(Library::named($customer)), '{amount}' => Html::money($amount, Html::text($object, 'currency') ?: 'usd')])).$again;
    }

    /**
     * The customer that an event is about, "none" for a payment without one, or nothing for what belongs to nobody.
     *
     * @param  array<string, mixed>  $event
     */
    private function whose(array $event): string
    {
        $object = Tree::map($event, 'data.object');
        $kind = Html::text($object, 'object');
        if ($kind === 'customer') {
            return Html::text($object, 'id');
        }
        $customer = Html::text($object, 'customer');
        if ($customer === '' && in_array($kind, ['dispute', 'refund'], true)) {
            $customer = Html::text($this->one('charge', Html::text($object, 'charge'))[0] ?? [], 'customer');
        } elseif ($customer === '' && $kind === 'invoice_payment') {
            $customer = Html::text($this->one('invoice', Html::text($object, 'invoice'))[0] ?? [], 'customer');
        }

        return $customer !== '' ? $customer : (in_array($kind, ['dispute', 'refund', 'charge', 'payment_intent', 'checkout.session'], true) ? self::NOBODY : '');
    }

    /** @return array<int, array<string, mixed>> The events of one customer, by their number. */
    private function eventsOf(string $customer): array
    {
        $found = [];
        foreach (array_slice($this->shownEvents(), -self::LOOKED_AT_FOR_ONE, null, true) as $at => $event) {
            // Only a few kinds are worth a closer look, because reading each takes time.
            if ($customer === self::NOBODY || str_contains($event->payload, $customer) || preg_match('/dispute|refund|^invoice_payment/', $event->type) === 1) {
                $found[$at] = $event;
            }
        }

        return array_filter(self::shown($found), fn (array $event): bool => $this->whose($event) === $customer);
    }

    /** @return array<int, array<string, mixed>> */
    private function recent(): array
    {
        return self::shown(array_slice($this->shownEvents(), -self::LOOKED_AT, null, true));
    }

    /**
     * @param  array<int, WebhookEvent>  $events
     * @return array<int, array<string, mixed>>
     */
    private static function shown(array $events): array
    {
        return array_map(fn (WebhookEvent $event): array => Library::named((array) json_decode($event->payload, true)), $events);
    }

    /** @return array<int, WebhookEvent> By their number, in order. */
    private function shownEvents(): array
    {
        return array_filter($this->events->sent, fn (WebhookEvent $event): bool => ! $event->isOnlyElsewhere());
    }

    private function find(string $id): ?WebhookEvent
    {
        foreach ($id === '' ? [] : $this->shownEvents() as $event) {
            if (str_contains($event->payload, "\"{$id}\"") && self::idOf($event) === $id) {
                return $event;
            }
        }

        return null;
    }

    private function eventOf(string $id): WebhookEvent
    {
        return $this->find($id) ?? throw new StripeFakeException("This Stripe has no {$id}.");
    }

    private static function idOf(WebhookEvent $event): string
    {
        return (string) (is_string($id = $event->decoded()->id ?? null) ? $id : '');
    }

    /** @return array<string, list<Delivery>> By event. */
    private function sent(): array
    {
        $sent = [];
        foreach ($this->webhooks->deliveries() as $delivery) {
            $sent[$delivery->eventId()][] = $delivery;
        }

        return $sent;
    }

    /**
     * How it went with one webhook, wherever it was sent.
     *
     * @param  list<Delivery>  $of
     * @return array{string, string}
     */
    private static function state(array $of): array
    {
        $failed = array_values(array_filter($of, self::hasFailed(...)));
        $times = array_sum(array_map(fn (Delivery $delivery): int => $delivery->attempts, $of));

        return match (true) {
            $of === [] => ['soft', 'Not sent'],
            array_filter($of, fn (Delivery $delivery): bool => ! $delivery->isOver) !== [] => ['wait', 'On its way'],
            $failed !== [] => ['bad', 'Failed, '.(Html::text($failed[0]->toArray(), 'status') ?: 'no answer')],
            default => ['good', $times > count(array_unique(array_map(fn (Delivery $delivery): string => $delivery->url, $of))) ? "OK, sent {$times}×" : 'OK'],
        };
    }

    /**
     * The customer to do something to: the one in the address, or else the newest.
     *
     * @return array<string, mixed>|null
     */
    private function chosen(string $id): ?array
    {
        $id = $id === '' ? Html::text($this->query, 'to') : $id;
        if ($id === self::NOBODY) {
            return ['id' => self::NOBODY, 'name' => 'Payments without a customer'];
        }
        if ($id !== '') {
            return $this->one('customer', $id)[0];
        }
        foreach ($this->all('customer') as [$customer]) {
            return $customer;
        }

        return $this->hasPaymentsOfNobody() ? $this->chosen(self::NOBODY) : null;
    }

    private function hasPaymentsOfNobody(): bool
    {
        foreach (['payment_intent', 'checkout.session'] as $kind) {
            foreach ($this->accounts() as $account) {
                foreach ($this->library->all($kind, $account) as $object) {
                    if (Html::text(Library::plain($object), 'customer') === '') {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /** @return list<array{array<string, mixed>, string|null}> */
    private function subscriptionsOf(string $customer): array
    {
        $found = [];
        foreach ($this->all('subscription') as [$subscription, $account]) {
            if (Html::text($subscription, 'customer') === $customer) {
                $found[] = [$subscription, $account];
            }
        }

        return $found;
    }

    private function pass(string $time): string
    {
        $this->fake->timePasses($time);

        return (str_starts_with($time, '1 ') ? rtrim($time, 's') : $time).' later';
    }

    /** Lets time pass until a subscription has its next payment, for everybody alike, with a card that ends it as asked. */
    private function renew(string $id, string $how): string
    {
        [$subscription] = $this->one('subscription', $id);
        $next = $subscription === null ? null : $this->nextOf($subscription);
        if ($subscription === null || $next === null) {
            throw new StripeFakeException('This subscription has no next step to go to.');
        }
        $customer = Html::text($subscription, 'customer');
        if ($how === 'declined') {
            $this->giveCard($customer, self::DECLINING, '');
        } elseif ($how === 'paid' && $this->isDeclining($customer)) {
            $this->giveCard($customer, 'pm_card_visa', '');
        }
        $left = $next[0] - Clock::now();
        $this->fake->timePasses(((int) ceil($left / 3600) + 2).' hours');
        $days = (int) ceil($left / 86400);

        return $days === 1 ? '1 day later' : "{$days} days later";
    }

    private function payNow(string $id): string
    {
        $this->giveCard(Html::text($this->one('subscription', $id)[0] ?? [], 'customer'), 'pm_card_visa', '');
        $this->fake->subscription($id)->retries();

        return 'They paid with another card';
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

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function plainly(array $object): array
    {
        $plain = json_decode($this->addresses->in((string) json_encode($object)), true);

        return is_array($plain) ? Library::named($plain) : [];
    }

    /** @param  array<string, mixed>  $customer */
    private static function nameOf(array $customer): string
    {
        return Html::text($customer, 'name') ?: Html::text($customer, 'email') ?: Html::text($customer, 'description') ?: Html::text($customer, 'id');
    }

    /** Whether a card that cannot be charged is what later payments of a customer use. */
    private function isDeclining(string $customer): bool
    {
        [$found, $account] = $this->one('customer', $customer);
        $id = Html::text($found, 'invoice_settings.default_payment_method');
        $card = $id === '' ? null : $this->library->find('payment_method', $id, $account);

        return $card instanceof PaymentMethod && $card->testCard === self::DECLINING;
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

    /** @param  array<string, string>  $with */
    private function link(string $page, array $with = []): string
    {
        $keep = [];
        foreach (str_starts_with($page, 'customers') ? [] : ['to', 'show', 'type'] as $name) {
            $keep[$name] = str_starts_with($page, 'requests') && $name !== 'to' ? '' : Html::text($this->query, $name);
        }
        $query = http_build_query(array_filter([...$keep, ...$with], fn (string $value): bool => $value !== ''));

        return "{$this->path}/{$page}".($query === '' ? '' : "?{$query}");
    }

    private static function rest(int $count): string
    {
        return $count > self::ROWS ? '<p class="note">Only the newest '.self::ROWS.' are shown.</p>' : '';
    }

    private static function nothing(string $title, string $text): string
    {
        return '<div class="nothing"><h2>'.Html::e($title).'</h2><p>'.Html::e($text).'</p></div>';
    }

    private static function hasFailed(Delivery $delivery): bool
    {
        return $delivery->isOver && ! $delivery->isDelivered();
    }

    private static function mark(string $kind, string $text): string
    {
        return "<span class=\"mark {$kind}\">".Html::e($text).'</span>';
    }

    private static function words(string $name): string
    {
        return strtolower((string) preg_replace('/(?<=[a-z])(?=[A-Z])|_/', ' ', $name));
    }

    private static function json(mixed $value): string
    {
        // Two spaces, because there is little room beside a list.
        return (string) preg_replace_callback('/^ +/m', fn (array $spaces): string => str_repeat(' ', intdiv(strlen($spaces[0]), 2)), (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** The beginning of a long text, and a way to the rest. */
    private static function code(string $text): string
    {
        $lines = explode("\n", $text);
        $count = count($lines);

        return $count <= self::LINES + 4 ? '<pre>'.Html::e($text).'</pre>'
            : '<pre class="short">'.Html::e(implode("\n", array_slice($lines, 0, self::LINES)))."\n…</pre><details class=\"whole\"><summary>Show all {$count} lines</summary><pre>".Html::e($text).'</pre></details>';
    }

    /**
     * @param  array<array-key, mixed>  $with
     * @param  string  $label  What it says to who cannot see what it belongs to.
     */
    private function button(string $text, string $do, array $with = [], string $class = '', string $label = ''): string
    {
        return '<form method="post">'.Html::hidden($with + ['token' => $this->token]).'<button name="do" value="'.$do.'"'.($class === '' ? '' : " class=\"{$class}\"").($label === '' ? '' : ' aria-label="'.Html::e($label).'"').'>'.Html::e($text).'</button></form>';
    }

    private function hiddenToken(): string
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
