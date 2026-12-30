<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Id;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Outcome;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\TestCards;
use JonoBuilds\StripeFake\Tree;

/**
 * Card readers that a connected account buys from Stripe, and its orders. No endpoint knows them. The prices and the days are the fake's own.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/supported-embedded-components/terminal-hardware-shop
 * @link https://docs.stripe.com/connect/supported-embedded-components/terminal-hardware-orders
 */
final readonly class HardwareShop
{
    public const COMPONENTS = ['terminal-hardware-shop', 'terminal-hardware-orders'];

    private const ORDER = '_hardware_order';

    private const PRODUCTS = [
        'reader_s700' => ['Stripe Reader S700', 'A reader with a screen, for the counter or the hand.', 34900],
        'reader_s710' => ['Stripe Reader S710', 'The same with a mobile connection.', 37900],
        'wisepos_e' => ['BBPOS WisePOS E', 'A reader with a small screen, for the counter.', 24900],
        'reader_m2' => ['Stripe Reader M2', 'A small reader that goes with a phone or tablet.', 5900],
        'dock' => ['Dock for a reader', 'Charges the reader and holds it on the counter.', 4900],
    ];

    private const DAY = 86400;

    private const MOST = 50;

    private const ON_A_PAGE = 10;

    private const STATES = ['preparing' => 'Being prepared', 'shipped' => 'On its way', 'delivered' => 'Delivered'];

    public function __construct(private Library $library) {}

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    public function act(Seller $seller, string $component, array $form): array
    {
        return match ("{$component} ".Html::text($form, 'do')) {
            'terminal-hardware-shop buy' => $this->buy($seller, $form),
            'terminal-hardware-orders return' => $this->claim($seller, $form, 'return'),
            'terminal-hardware-orders warranty' => $this->claim($seller, $form, 'warranty'),
            default => throw new Refused('stripe-fake does not know this button.'),
        };
    }

    public function show(Seller $seller, string $component): string
    {
        return $component === 'terminal-hardware-shop' ? $this->shop() : $this->orders($seller);
    }

    private function shop(): string
    {
        $written = '';
        foreach (self::PRODUCTS as $sku => [$name, $about, $price]) {
            $written .= '<div class="row"><span>'.Html::in($name).'<br><span class="soft">'.Html::in($about).'</span></span><span>'.Html::e(Html::money($price, 'usd')).'</span></div>'
                .Html::field(Words::in('How many: {name}', ['name' => Words::in($name)]), "items[{$sku}]", '0', ['type' => 'number', 'min' => 0, 'max' => self::MOST]);
        }

        return '<form method="post"><div class="box"><h2>'.Html::in('Card readers').'</h2>'.$written.'</div><div class="box"><h2>'.Html::in('Where to send it').'</h2>'.Html::field('Name', 'name', '', ['autocomplete' => 'name']).Html::address('address', [])
            .'</div><div class="box"><h2>'.Html::in('Pay by card').'</h2>'.Html::card([]).'<button class="main wide" name="do" value="buy">'.Html::in('Order').'</button></div></form>';
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function buy(Seller $seller, array $form): array
    {
        $items = [];
        $total = 0;
        foreach (self::PRODUCTS as $sku => [, , $price]) {
            $count = min(self::MOST, max(0, Html::number($form, "items.{$sku}")));
            if ($count > 0) {
                $items[$sku] = $count;
                $total += $count * $price;
            }
        }
        if ($items === []) {
            throw new Refused('Choose at least one reader.');
        }
        foreach (['name', 'address.country', 'address.line1', 'address.city', 'address.postal_code'] as $line) {
            if (Html::text($form, $line) === '') {
                throw new Refused('Fill in the name and the address to send it to.');
            }
        }
        $card = CardForm::read($form);
        if (TestCards::onPage($card, takesMoney: true)->outcome === Outcome::Declines) {
            throw new Refused('Your card was declined.');
        }
        $address = implode(', ', array_filter(array_map(fn (string $line): string => Html::text($form, "address.{$line}"), ['line1', 'line2', 'city', 'state', 'postal_code', 'country'])));
        $order = $this->library->add(new Record(self::ORDER, Id::make('thor'), $seller->account->id, [
            'items' => $items, 'total' => $total, 'to' => Html::text($form, 'name').", {$address}", 'card' => TestCards::details($card)[1], 'tracking' => 'FAKE'.random_int(100_000_000, 999_999_999),
        ]));

        return [Words::in('Thank you. Your order {number} is being prepared.', ['number' => $order->id]), Seller::call('OnCheckoutFinished')];
    }

    private static function state(Record $order): string
    {
        $age = Clock::now() - $order->created;

        return $age < self::DAY ? 'preparing' : ($age < 4 * self::DAY ? 'shipped' : 'delivered');
    }

    private function orders(Seller $seller): string
    {
        $orders = array_reverse($this->library->records(self::ORDER, $seller->account->id), true);
        $chosen = $orders[$seller->told('order')] ?? null;
        if ($chosen !== null) {
            return $this->order($seller, $chosen);
        }
        $state = $seller->told('state');
        $some = array_filter($orders, fn (Record $one): bool => ! isset(self::STATES[$state]) || self::state($one) === $state);
        $page = max(0, (int) $seller->told('page'));
        $written = '';
        foreach (array_slice($some, $page * self::ON_A_PAGE, self::ON_A_PAGE) as $one) {
            $written .= '<li><div class="row"><span>'.$seller->link($one->id, 'order', $one->id).'<br><span class="soft">'.Html::e(Html::date($one->created).', '.Words::within(self::STATES[self::state($one)])).'</span></span><span>'.Html::e(Html::money($one->number('total'), 'usd')).'</span></div></li>';
        }

        return ($orders === [] ? '' : '<form method="get" class="filters">'.Html::hidden(array_diff_key($seller->query, ['state' => 1, 'page' => 1, 'order' => 1])).Html::select('Show', 'state', Words::each(self::STATES), $state, false).'<button>'.Html::in('Show').'</button></form>')
            .Seller::list('Hardware orders', $written, 'There are no orders.')
            .'<p class="actions">'.($page > 0 ? $seller->link('Newer orders', 'page', (string) ($page - 1)) : '').(count($some) > ($page + 1) * self::ON_A_PAGE ? $seller->link('Older orders', 'page', (string) ($page + 1)) : '').'</p>';
    }

    private function order(Seller $seller, Record $order): string
    {
        $state = self::state($order);
        $items = '';
        foreach ($order->map('items') as $sku => $count) {
            $items .= Html::row((self::PRODUCTS[$sku][0] ?? (string) $sku), Html::text(['count' => $count], 'count'));
        }
        $claims = '';
        foreach ($order->map('claims') as $claim) {
            $claims .= '<li>'.Html::in(Html::text($claim, 'kind') === 'return' ? 'Return, started on {date}: {why}' : 'Warranty claim, started on {date}: {why}', ['date' => Html::date(Html::number($claim, 'at')), 'why' => Html::text($claim, 'why')]).'</li>';
        }
        $form = '';
        if ($state === 'delivered' && $claims === '') {
            $canReturn = Clock::now() < $order->created + 34 * self::DAY;
            $form = '<h2>'.Html::in('Something wrong?').'</h2><form method="post">'.Html::hidden(['id' => $order->id]).Html::field('What is the matter?', 'why').'<div class="actions">'.($canReturn ? '<button name="do" value="return">'.Html::in('Return it').'</button>' : '').'<button name="do" value="warranty">'.Html::in('Claim the warranty').'</button></div></form>';
        }

        return '<div class="box"><h2>'.Html::in('Order {number}', ['number' => $order->id]).'</h2><dl>'.$items.Html::row(Words::in('Paid with').' •••• '.$order->text('card'), Html::money($order->number('total'), 'usd'), true)
            .Html::row('Sent to', (string) $order->text('to')).Html::row('Status', Words::in(self::STATES[$state])).($state === 'preparing' ? '' : Html::row('Tracking number', (string) $order->text('tracking'))).'</dl>'
            .($claims === '' ? '' : '<h2>'.Html::in('Returns and claims')."</h2><ul class=\"rows\">{$claims}</ul>").$form.'<p>'.$seller->link('All orders', 'order', '').'</p></div>';
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function claim(Seller $seller, array $form, string $kind): array
    {
        $order = $this->library->record(self::ORDER, Html::text($form, 'id'), $seller->account->id);
        if ($order === null || self::state($order) !== 'delivered' || Tree::map($order->values, 'claims') !== [] || ($kind === 'return' && Clock::now() >= $order->created + 34 * self::DAY)) {
            throw new Refused('This is not possible for this order.');
        }
        $order->values['claims'] = [['kind' => $kind, 'at' => Clock::now(), 'why' => Html::text($form, 'why') ?: throw new Refused('Say what the matter is.')]];

        return [$kind === 'return' ? 'Your return has started.' : 'Your warranty claim has started.', ''];
    }
}
