<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Tree;

/**
 * The financial accounts and the issued cards of a connected account, and an instant payout in between.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/supported-embedded-components/financial-account
 * @link https://docs.stripe.com/connect/supported-embedded-components/financial-account-transactions
 * @link https://docs.stripe.com/connect/supported-embedded-components/issuing-card
 * @link https://docs.stripe.com/connect/supported-embedded-components/issuing-cards-list
 * @link https://docs.stripe.com/connect/supported-embedded-components/instant-payouts-promotion
 */
final readonly class SellerMoney
{
    public const COMPONENTS = ['financial-account', 'financial-account-transactions', 'issuing-card', 'issuing-cards-list', 'instant-payouts-promotion'];

    private const CARDS = '/v1/issuing/cards';

    private const HOLDERS = '/v1/issuing/cardholders';

    private const INTERVALS = ['per_authorization' => 'Each payment', 'daily' => 'A day', 'weekly' => 'A week', 'monthly' => 'A month', 'yearly' => 'A year', 'all_time' => 'In all'];

    private const REASONS = ['fraudulent' => 'I did not pay this', 'not_received' => 'It never came', 'merchandise_not_as_described' => 'It was not what I ordered', 'duplicate' => 'I paid twice', 'other' => 'Something else'];

    public function __construct(private Library $library) {}

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    public function act(Seller $seller, string $component, array $form): array
    {
        $do = Html::text($form, 'do');
        $buttons = match ($component) {
            'financial-account' => ['send' => 'send_money', 'transfer' => 'transfer_balance'],
            'financial-account-transactions' => ['dispute' => 'card_spend_dispute_management'],
            'instant-payouts-promotion' => ['instant' => 'instant_payouts'],
            default => ['status' => 'card_management', 'issue' => 'card_management', 'holder' => 'cardholder_management', 'limit' => 'spend_control_management', 'dispute' => 'card_spend_dispute_management', 'numbers' => null],
        };
        if (! array_key_exists($do, $buttons)) {
            throw new Refused('stripe-fake does not know this button.');
        }
        if ($buttons[$do] !== null) {
            $seller->ensure($buttons[$do]);
        }

        return match ($do) {
            'send' => $this->send($seller, $form),
            'transfer' => $this->transfer($seller, $form),
            'dispute' => $this->dispute($seller, $form),
            'instant' => $this->payOut($seller, $form),
            'status' => $this->changeStatus($seller, $form),
            'issue' => $this->issue($seller, $form),
            'holder' => $this->addHolder($seller, $form),
            'limit' => $this->limit($seller, $form),
            default => ['These are the numbers of the card.', $this->numbers($seller, $form)],
        };
    }

    public function show(Seller $seller, string $component): string
    {
        return match ($component) {
            'financial-account' => $this->account($seller),
            'financial-account-transactions' => $this->transactions($seller),
            'instant-payouts-promotion' => $this->promotion($seller),
            'issuing-card' => $this->oneCard($seller),
            default => $this->cards($seller),
        };
    }

    /** It shows nothing at all when there is no money for it. */
    private function promotion(Seller $seller): string
    {
        $offers = '';
        foreach (Tree::map($seller->ask('GET /v1/balance'), 'available') as $sum) {
            $amount = Html::number($sum, 'amount');
            if ($amount > 0 && $seller->may('instant_payouts')) {
                $currency = Html::text($sum, 'currency');
                $offers .= '<p class="big">'.Html::e(Html::money($amount, $currency)).'</p>'.Html::button('Pay out now', 'instant', ['currency' => $currency], isMain: true);
            }
        }

        return Seller::call('OnInstantPayoutsPromotionLoaded', ['promotionShown' => $offers !== '']).($offers === '' ? Seller::tell(['event' => 'nothing']) : '<div class="box"><h2>'.Html::in('Get your money within minutes')."</h2>{$offers}</div>");
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function payOut(Seller $seller, array $form): array
    {
        foreach (Tree::map($seller->ask('GET /v1/balance'), 'available') as $sum) {
            if (Html::text($sum, 'currency') === Html::text($form, 'currency') && Html::number($sum, 'amount') > 0) {
                $payout = $seller->ask('POST /v1/payouts', ['amount' => Html::number($sum, 'amount'), 'currency' => Html::text($sum, 'currency'), 'method' => 'instant']);

                return ['The money is on its way to your bank account.', Seller::call('OnInstantPayoutCreated', ['payoutId' => Html::text($payout, 'id')])];
            }
        }
        throw new Refused('There is no money to pay out.');
    }

    private function account(Seller $seller): string
    {
        $account = $seller->ask('GET /v1/treasury/financial_accounts/{id}', id: $seller->told('FinancialAccount'));
        $isOpen = Html::text($account, 'status') === 'open';
        $rows = Html::row('Available', Html::money(Html::number($account, 'balance.cash.usd'), 'usd'), true).Html::row('On its way in', Html::money(Html::number($account, 'balance.inbound_pending.usd'), 'usd')).Html::row('On its way out', Html::money(Html::number($account, 'balance.outbound_pending.usd'), 'usd'));
        foreach (Tree::map($account, 'financial_addresses') as $address) {
            $rows .= Html::row('Routing number', Html::text($address, 'aba.routing_number')).Html::row('Account number', '•••• '.Html::text($address, 'aba.account_number_last4'));
        }
        $written = '<div class="box"><h2>'.Html::e(Html::text($account, 'nickname') ?: Words::in('Financial account'))."</h2><dl>{$rows}".Html::row('Status', Seller::words(Html::text($account, 'status'))).'</dl></div>';
        $bank = Html::field('Account number', 'account_number', '', ['inputmode' => 'numeric', 'placeholder' => '000123456789']);
        if ($isOpen && $seller->may('send_money')) {
            $written .= '<div class="box"><h2>'.Html::in('Send money').'</h2><form method="post">'.Html::field('To whom', 'name').Html::field('Routing number', 'routing_number', '', ['inputmode' => 'numeric', 'placeholder' => '110000000']).$bank.Html::field(Words::in('How much ({currency})', ['currency' => 'USD']), 'amount', '', ['inputmode' => 'decimal'])
                .Html::select('How', 'network', Words::each(['ach' => 'ACH, in a few days', 'us_domestic_wire' => 'Wire, the same day']), 'ach').'<button class="main" name="do" value="send">'.Html::in('Send').'</button></form></div>';
        }
        if ($isOpen && $seller->may('transfer_balance')) {
            $written .= '<div class="box"><h2>'.Html::in('Move money to your bank account').'</h2><form method="post">'.($seller->may('external_account_collection') ? str_replace('f-account-number', 'f-own-account-number', $bank) : '').str_replace('f-amount', 'f-own-amount', Html::field(Words::in('How much ({currency})', ['currency' => 'USD']), 'amount', '', ['inputmode' => 'decimal']))
                .'<button class="main" name="do" value="transfer">'.Html::in('Move').'</button></form></div>';
        }

        return $written;
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function send(Seller $seller, array $form): array
    {
        $this->needs($form, ['name', 'routing_number', 'account_number', 'network']);
        $seller->ask('POST /v1/treasury/outbound_payments', [
            'financial_account' => $seller->told('FinancialAccount'), 'amount' => Seller::sum($form, 'usd'), 'currency' => 'usd',
            'destination_payment_method_data' => ['type' => 'us_bank_account', 'billing_details' => ['name' => Html::text($form, 'name')], 'us_bank_account' => [
                'account_holder_type' => 'individual', 'routing_number' => Html::text($form, 'routing_number'), 'account_number' => Html::text($form, 'account_number'),
            ]],
            'destination_payment_method_options' => ['us_bank_account' => ['network' => Html::text($form, 'network')]],
        ]);

        return ['Your payment is on its way.', ''];
    }

    /**
     * A transfer goes to a bank account that the owner saved. Without external_account_collection it is the first test account of Stripe.
     *
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function transfer(Seller $seller, array $form): array
    {
        $method = 'pm_usBankAccount';
        if ($seller->may('external_account_collection')) {
            $this->needs($form, ['account_number']);
            $method = Html::text($seller->ask('POST /v1/payment_methods', ['type' => 'us_bank_account', 'billing_details' => ['name' => Html::text($seller->account->values, 'business_profile.name') ?: 'The owner'], 'us_bank_account' => [
                'account_holder_type' => 'company', 'account_number' => Html::text($form, 'account_number'), 'routing_number' => '110000000',
            ]]), 'id');
        }
        $seller->ask('POST /v1/treasury/outbound_transfers', ['financial_account' => $seller->told('FinancialAccount'), 'amount' => Seller::sum($form, 'usd'), 'currency' => 'usd', 'destination_payment_method' => $method]);

        return ['Your money is on its way to your bank account.', ''];
    }

    private function transactions(Seller $seller): string
    {
        $bought = [];
        foreach ($seller->all('GET /v1/issuing/transactions') as $purchase) {
            $bought[Html::text($purchase, 'treasury.received_debit')] = $purchase;
        }
        $written = '';
        foreach ($seller->all('GET /v1/treasury/transactions', params: ['financial_account' => $seller->told('FinancialAccount')]) as $one) {
            $written .= Seller::line($one, Html::text($one, 'description') ?: Seller::words(Html::text($one, 'flow_type')), Html::number($one, 'amount'), Html::text($one, 'currency'), Html::text($one, 'status'), $this->disputeForm($seller, $bought[Html::text($one, 'flow')] ?? []));
        }

        return Seller::list('Transactions', $written, 'There are no transactions yet.');
    }

    /** @param  array<array-key, mixed>  $purchase */
    private function disputeForm(Seller $seller, array $purchase): string
    {
        $id = Html::text($purchase, 'id');
        if (Html::text($purchase, 'dispute') !== '') {
            return '<p class="soft">'.Html::in('You disputed this.').'</p>';
        }
        if ($id === '' || Html::text($purchase, 'type') !== 'capture' || ! $seller->may('card_spend_dispute_management')) {
            return '';
        }

        return '<details><summary>'.Html::in('Dispute').'</summary><form method="post">'.Html::hidden(['id' => $id]).str_replace('f-reason', "f-reason-{$id}", Html::select('Why', 'reason', Words::each(self::REASONS), '')).str_replace('f-explanation', "f-explanation-{$id}", Html::field('What happened', 'explanation')).'<button name="do" value="dispute">'.Html::in('Dispute it').'</button></form></details>';
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function dispute(Seller $seller, array $form): array
    {
        $this->needs($form, ['reason', 'explanation']);
        $reason = Html::text($form, 'reason');
        $about = isset(self::REASONS[$reason]) ? ['explanation' => Html::text($form, 'explanation')] : throw new Refused('Choose why you dispute it.');
        $goods = ['product_description' => 'As described above', 'product_type' => 'merchandise'];
        $dispute = $seller->ask('POST /v1/issuing/disputes', ['transaction' => Html::text($form, 'id'), 'evidence' => ['reason' => $reason, $reason => $about + match ($reason) {
            'not_received' => ['expected_at' => Clock::now() - 86400] + $goods,
            'merchandise_not_as_described' => ['received_at' => Clock::now() - 86400, 'return_status' => 'merchant_rejected', 'return_description' => 'As described above', 'returned_at' => Clock::now()],
            'other' => $goods,
            default => [],
        }]]);
        $seller->ask('POST /v1/issuing/disputes/{id}/submit', id: Html::text($dispute, 'id'));

        return ['Your dispute was sent.', ''];
    }

    private function cards(Seller $seller): string
    {
        $chosen = $seller->told('card');
        if ($chosen !== '') {
            return $this->card($seller, $chosen).'<p>'.$seller->link('All cards', 'card', '').'</p>';
        }
        $written = '';
        foreach ($seller->all('GET '.self::CARDS) as $card) {
            $written .= '<li><div class="row"><span>'.$seller->link(self::name($card), 'card', Html::text($card, 'id')).'<br><span class="soft">'.Html::e(Html::text($card, 'cardholder.name')).'</span></span><span>'.Html::e(self::status($card)).'</span></div></li>';
        }
        $written = Seller::list('Cards', $written, 'There are no cards yet.');
        if ($seller->may('card_management')) {
            $holders = [];
            foreach ($seller->all('GET '.self::HOLDERS) as $holder) {
                $holders[Html::text($holder, 'id')] = Html::text($holder, 'name');
            }
            $written .= '<div class="box"><h2>'.Html::in('New card').'</h2>'.($holders === [] ? '<p>'.Html::in('Add a cardholder first.').'</p>' : '<form method="post">'.Html::select('Who uses it', 'cardholder', $holders, '').Html::field('Currency', 'currency', Html::text($seller->account->values, 'default_currency') ?: 'usd', ['maxlength' => 3]).'<button class="main" name="do" value="issue">'.Html::in('Create a virtual card').'</button></form>').'</div>';
        }

        return $written.($seller->may('cardholder_management') ? '<div class="box"><h2>'.Html::in('New cardholder').'</h2><form method="post">'.Html::field('Name', 'name').Html::field('Email', 'email', '', ['type' => 'email'], false).Html::address('address', []).'<button name="do" value="holder">'.Html::in('Add').'</button></form></div>' : '');
    }

    private function oneCard(Seller $seller): string
    {
        $names = [];
        foreach ($seller->all('GET '.self::CARDS) as $card) {
            $names[Html::text($card, 'id')] = self::name($card).', '.Html::text($card, 'cardholder.name');
        }
        $canSwitch = ! in_array($seller->told('CardSwitching'), ['0', 'false'], true);
        $chosen = ($canSwitch ? $seller->told('card') : '') ?: $seller->told('DefaultCard') ?: (string) array_key_first($names);
        if ($chosen === '') {
            return Seller::list('Card', '', 'There are no cards yet.');
        }

        return ($canSwitch && count($names) > 1 ? '<form method="get" class="filters">'.Html::hidden(array_diff_key($seller->query, ['card' => 1])).Html::select('Card', 'card', $names, $chosen).'<button>'.Html::in('Show').'</button></form>' : '').$this->card($seller, $chosen);
    }

    /** @param  array<array-key, mixed>  $card */
    private static function name(array $card): string
    {
        return Words::in('{name} ending in {digits}', ['name' => Html::text($card, 'brand'), 'digits' => Html::text($card, 'last4')]);
    }

    /** @param  array<array-key, mixed>  $card */
    private static function status(array $card): string
    {
        return Words::in(['active' => 'Active', 'inactive' => 'Frozen', 'canceled' => 'Canceled'][Html::text($card, 'status')] ?? Html::text($card, 'status'));
    }

    private function card(Seller $seller, string $id): string
    {
        $card = $seller->ask('GET '.self::CARDS.'/{id}', id: $id);
        $status = Html::text($card, 'status');
        $currency = Html::text($card, 'currency');
        $rows = Html::row('Cardholder', Html::text($card, 'cardholder.name')).Html::row('Kind', Seller::words(Html::text($card, 'type'))).Html::row('Expires', sprintf('%02d/%d', Html::number($card, 'exp_month'), Html::number($card, 'exp_year'))).Html::row('Status', self::status($card));
        $written = Seller::tell(['event' => 'card', 'card' => $id]).'<div class="box"><h2>'.Html::e(self::name($card))."</h2><dl>{$rows}</dl>"
            .'<form method="post" data-key="'.Html::e($id).'" hidden>'.Html::hidden(['id' => $id, 'secret' => '', 'nonce' => '']).'<button name="do" value="numbers">'.Html::in('Show numbers').'</button></form>';
        if ($status !== 'canceled' && $seller->may('card_management')) {
            $written .= '<div class="actions">'.($status === 'active' ? Html::button('Freeze', 'status', ['id' => $id, 'status' => 'inactive']) : Html::button('Activate', 'status', ['id' => $id, 'status' => 'active'])).Html::button('Cancel the card', 'status', ['id' => $id, 'status' => 'canceled']).'</div>';
        }
        $written .= '</div>';
        if (in_array($seller->told('ShowSpendControls'), ['1', 'true'], true)) {
            $limits = '';
            foreach (Tree::map($card, 'spending_controls.spending_limits') as $limit) {
                $limits .= Html::row(self::INTERVALS[Html::text($limit, 'interval')] ?? Html::text($limit, 'interval'), Html::money(Html::number($limit, 'amount'), $currency));
            }
            $written .= '<div class="box"><h2>'.Html::in('Spending limits').'</h2>'.($limits === '' ? '<p>'.Html::in('There are none.').'</p>' : "<dl>{$limits}</dl>").($status !== 'canceled' && $seller->may('spend_control_management')
                ? '<form method="post">'.Html::hidden(['id' => $id]).Html::field(Words::in('At most ({currency})', ['currency' => strtoupper($currency)]), 'amount', '', ['inputmode' => 'decimal']).Html::select('For', 'interval', Words::each(self::INTERVALS), 'daily').'<button name="do" value="limit">'.Html::in('Set this limit').'</button></form>' : '').'</div>';
        }
        $spent = '';
        foreach ($seller->all('GET /v1/issuing/transactions', params: ['card' => $id]) as $one) {
            $spent .= Seller::line($one, Html::text($one, 'merchant_data.name') ?: Words::in('Payment'), Html::number($one, 'amount'), Html::text($one, 'currency'), Html::text($one, 'type') === 'refund' ? 'refund' : 'paid', $this->disputeForm($seller, $one));
        }

        return $written.Seller::list('Transactions', $spent, 'There are no transactions yet.');
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function changeStatus(Seller $seller, array $form): array
    {
        $status = Html::text($form, 'status');
        $seller->ask('POST '.self::CARDS.'/{id}', ['status' => $status], Html::text($form, 'id'));

        return [['active' => 'The card is active.', 'inactive' => 'The card is frozen.'][$status] ?? 'The card was canceled.', ''];
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function issue(Seller $seller, array $form): array
    {
        $this->needs($form, ['cardholder', 'currency']);
        $from = [];
        foreach ($seller->all('GET /v1/treasury/financial_accounts') as $account) {
            $from = $from === [] && Html::text($account, 'status') === 'open' && in_array('card_issuing', Tree::map($account, 'active_features'), true) ? ['financial_account' => Html::text($account, 'id')] : $from;
        }
        $card = $seller->ask('POST '.self::CARDS, $from + ['cardholder' => Html::text($form, 'cardholder'), 'currency' => strtolower(Html::text($form, 'currency')), 'type' => 'virtual', 'status' => 'active']);

        return [Words::in('{card} is ready.', ['card' => self::name($card)]), ''];
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function addHolder(Seller $seller, array $form): array
    {
        $this->needs($form, ['name', 'address.country', 'address.line1', 'address.city', 'address.postal_code']);
        $address = [];
        foreach (['country', 'line1', 'line2', 'city', 'state', 'postal_code'] as $line) {
            $address[$line] = Html::text($form, "address.{$line}");
        }
        $seller->ask('POST '.self::HOLDERS, array_filter(['type' => 'individual', 'name' => Html::text($form, 'name'), 'email' => Html::text($form, 'email'), 'billing' => ['address' => array_filter($address)]]));

        return [Words::in('{name} can have cards now.', ['name' => Html::text($form, 'name')]), ''];
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array{string, string}
     */
    private function limit(Seller $seller, array $form): array
    {
        $id = Html::text($form, 'id');
        $interval = Html::text($form, 'interval');
        $card = $seller->ask('GET '.self::CARDS.'/{id}', id: $id);
        $limits = [];
        foreach (Tree::map($card, 'spending_controls.spending_limits') as $limit) { // One for each period.
            if (is_array($limit) && Html::text($limit, 'interval') !== $interval) {
                $limits[] = array_filter(['amount' => Html::number($limit, 'amount'), 'interval' => Html::text($limit, 'interval'), 'categories' => Tree::map($limit, 'categories')]);
            }
        }
        $limits[] = ['amount' => Seller::sum($form, Html::text($card, 'currency')), 'interval' => isset(self::INTERVALS[$interval]) ? $interval : throw new Refused('Choose the period of the limit.')];
        $seller->ask('POST '.self::CARDS.'/{id}', ['spending_controls' => ['spending_limits' => $limits]], $id);

        return ['The limit was set.', ''];
    }

    /**
     * Only with an ephemeral key that the platform made for this card and this page.
     *
     * @link https://docs.stripe.com/connect/supported-embedded-components/issuing-card#sensitive-data-display
     *
     * @param  array<array-key, mixed>  $form
     */
    private function numbers(Seller $seller, array $form): string
    {
        $id = Html::text($form, 'id');
        $key = null;
        foreach ($this->library->records('ephemeral_key', $seller->account->id) as $one) {
            $key = hash_equals((string) $one->text('_secret'), Html::text($form, 'secret')) ? $one : $key;
        }
        $card = $key === null || $key->text('_issuing_card') !== $id || $key->text('_nonce') !== Html::text($form, 'nonce') || $key->number('expires') < Clock::now() ? null : $this->library->record('issuing.card', $id, $seller->account->id);
        if (! $card instanceof Record) {
            throw new Refused('The ephemeral key does not belong to this card, or it has expired.');
        }
        $number = $card->text('number') ?? throw new Refused('The number of a physical card stands on the card itself.');

        return '<div class="box"><dl>'.Html::row('Card number', trim(chunk_split($number, 4, ' '))).Html::row('Security code', (string) $card->text('cvc')).'</dl></div>';
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @param  list<string>  $fields
     */
    private function needs(array $form, array $fields): void
    {
        foreach ($fields as $field) {
            if (Html::text($form, $field) === '') {
                throw new Refused('Fill in every field.');
            }
        }
    }
}
