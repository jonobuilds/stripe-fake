<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Accounts;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Events;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\ExchangeRates;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\Tree;

/**
 * What the owner of a connected account sees of it: the Express Dashboard, and its parts inside a page of the platform.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/express-dashboard
 * @link https://docs.stripe.com/connect/supported-embedded-components
 */
final readonly class DashboardScreen
{
    /** Everything that the owner may do in the Express Dashboard. */
    private const EXPRESS = ['standard_payouts' => true, 'instant_payouts' => true, 'edit_payout_schedule' => false, 'refund_management' => false, 'dispute_management' => false, 'capture_payments' => false];

    private const SECTIONS = ['balances' => 'Balance', 'payments' => 'Payments', 'payouts-list' => 'Payouts', 'account-management' => 'Account'];

    /** The parts that connect.js can show. Each one is in the components of an account session under the same name. */
    public const COMPONENTS = [
        'account-onboarding', 'account-management', 'notification-banner', 'balances', 'payments', 'payment-details', 'payment-disputes', 'disputes-list', 'payouts', 'payouts-list', 'payout-details',
        ...SellerReports::COMPONENTS, ...SellerSettings::COMPONENTS, ...SellerMoney::COMPONENTS, ...HardwareShop::COMPONENTS,
    ];

    /** What the browser calls a part, which only matters when it is opened by itself. */
    private const TITLES = [
        'notification-banner' => 'Add information', 'payment-details' => 'Payments', 'payment-disputes' => 'Disputes', 'disputes-list' => 'Disputes', 'payouts' => 'Payouts', 'payout-details' => 'Payouts', 'balance-report' => 'Balance summary',
        'payout-reconciliation-report' => 'Payout reconciliation', 'reporting-chart' => 'Payments', 'documents' => 'Documents', 'payment-method-settings' => 'Payment methods', 'tax-settings' => 'Tax settings',
        'tax-registrations' => 'Tax registrations', 'financial-account' => 'Financial account', 'financial-account-transactions' => 'Transactions', 'issuing-card' => 'Card', 'issuing-cards-list' => 'Cards',
        'instant-payouts-promotion' => 'Pay out instantly', 'terminal-hardware-shop' => 'Card readers', 'terminal-hardware-orders' => 'Hardware orders',
    ];

    private const INTERVALS = ['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month', 'manual' => 'When I ask for it'];

    private const DAYS = ['monday' => 'Monday', 'tuesday' => 'Tuesday', 'wednesday' => 'Wednesday', 'thursday' => 'Thursday', 'friday' => 'Friday'];

    private SellerReports $reports;

    private SellerSettings $settings;

    private SellerMoney $money;

    private HardwareShop $hardware;

    public function __construct(private Library $library, private Accounts $accounts, private Inside $inside, private Events $events, ExchangeRates $rates)
    {
        $this->reports = new SellerReports($library, $rates);
        $this->settings = new SellerSettings;
        $this->money = new SellerMoney($library);
        $this->hardware = new HardwareShop($library);
    }

    /**
     * A login link opens once. The pages behind it then carry the name of that visit.
     *
     * @link https://docs.stripe.com/api/accounts/login_link
     *
     * @param  array<array-key, mixed>  $query
     * @param  array<array-key, mixed>  $form
     */
    public function express(Record $link, string $method, array $query, array $form): Answer
    {
        Words::speakToSeller(null);
        $visit = $link->text('visit');
        $account = $this->library->onAnyAccount('account', $link->text('account') ?? '');
        if ($account === null || ($visit === null ? Clock::now() >= $link->number('expires_at') : ! hash_equals($visit, Html::text($query, 'visit')))) {
            return Html::say('This link does not work any more', 'It opens once, and within five minutes. Ask for a new one.');
        }
        if ($visit === null) {
            $visit = $link->values['visit'] = bin2hex(random_bytes(12));

            return Html::go("?visit={$visit}");
        }
        $section = Html::text($query, 'section');
        $section = isset(self::SECTIONS[$section]) ? $section : 'balances';
        $name = Html::text($account->values, 'business_profile.name') ?: Html::text($account->values, 'email') ?: $account->id;
        $links = '';
        foreach (self::SECTIONS as $one => $title) {
            $links .= '<a class="button'.($one === $section ? ' main" aria-current="page' : '')."\" href=\"?visit={$visit}&amp;section={$one}\">".Html::in($title).'</a>';
        }

        return $this->section($account, $section, self::EXPRESS, $method, $form, $query, '<h1>'.Html::e($name).'</h1><nav class="actions" aria-label="'.Html::in('Dashboard').'">'.$links.'</nav>'.($section === 'balances' ? $this->news($account) : ''), ($link->kind === 'login_link' ? '/express/' : '/setup/c/')."{$account->id}/{$link->id}?visit={$visit}&section={$section}");
    }

    /**
     * A part of the dashboard inside a page of the platform.
     *
     * @param  array<array-key, mixed>  $query
     * @param  array<array-key, mixed>  $form
     */
    public function component(Record $session, string $component, string $method, array $query, array $form): Answer
    {
        $locale = Html::text($query, 'locale');
        Words::speakToSeller($locale);
        $here = "/connect/{$session->id}/{$component}".($locale === '' ? '' : '?locale='.rawurlencode($locale));
        $account = $this->library->onAnyAccount('account', $session->text('account') ?? '');
        $settings = Tree::map($session->map('components'), str_replace('-', '_', $component));
        $problem = match (true) {
            $account === null => 'The account of this session is gone.',
            Clock::now() >= $session->number('expires_at') => 'This account session has expired.',
            ($settings['enabled'] ?? null) !== true => 'The account session was made without components['.str_replace('-', '_', $component).'][enabled].',
            default => null,
        };
        if ($account === null || $problem !== null) {
            return Html::inFrame(Html::page('This does not work', Seller::tell(['error' => $problem]).Html::problem($problem), isNarrow: true));
        }
        if ($component === 'account-onboarding') {
            return Html::inFrame(Html::text($query, 'left') === '' ? $this->openForm($account, 'account_onboarding', $here.($locale === '' ? '?' : '&').'left=1', $locale) : Html::page('Thank you', Seller::tell(['event' => 'exit']).'<div class="box"><h1>'.Html::in('Thank you').'</h1><p>'.Html::in('You have left the form.').'</p></div>', isNarrow: true));
        }
        if ($component === 'notification-banner') {
            $due = count(Tree::map($account->values, 'requirements.currently_due'));
            if ($method === 'POST') {
                return Html::inFrame($this->openForm($account, 'account_onboarding', $here, $locale));
            }

            return Html::inFrame(Html::page(self::TITLES[$component], Seller::tell(['event' => 'notifications', 'total' => $due === 0 ? 0 : 1, 'actionRequired' => $due === 0 ? 0 : 1]).$this->news($account)));
        }
        $can = array_map(fn (mixed $is): bool => $is === true, Tree::map($settings, 'features'));

        return Html::inFrame($this->section($account, $component, $can, $method, $form, $query, '', $here));
    }

    /** The page of an account link, which comes back here. */
    private function openForm(Record $account, string $type, string $back, string $locale): Answer
    {
        $link = $this->accounts->addLink($account->id, ['return_url' => $back, 'refresh_url' => $back], $type);
        $link->values = ['is_framed' => true, 'locale' => $locale === '' ? null : $locale] + $link->values;

        return Html::go("/setup/c/{$account->id}/{$link->id}");
    }

    private function news(Record $account): string
    {
        $due = Tree::words($account->values, 'requirements.currently_due');

        return $due === [] ? '' : '<div class="notice"><p>'.Html::in('Stripe needs more information from you before it can pay you.').'</p>'.Html::button('Add information', 'form', isMain: true).'</div>';
    }

    /**
     * @param  array<array-key, bool>  $can
     * @param  array<array-key, mixed>  $form
     * @param  array<array-key, mixed>  $query
     */
    private function section(Record $account, string $section, array $can, string $method, array $form, array $query, string $head, string $here): Answer
    {
        $seller = new Seller($account, $can, $query, $this->inside, $this->events->version());
        $part = match (true) {
            in_array($section, SellerReports::COMPONENTS, true) => $this->reports,
            in_array($section, SellerSettings::COMPONENTS, true) => $this->settings,
            in_array($section, SellerMoney::COMPONENTS, true) => $this->money,
            in_array($section, HardwareShop::COMPONENTS, true) => $this->hardware,
            default => null,
        };
        $problem = $notice = null;
        $told = '';
        if ($method === 'POST') {
            try {
                if (in_array(Html::text($form, 'do'), ['form', 'edit'], true)) {
                    return $this->openForm($account, Html::text($form, 'do') === 'form' ? 'account_onboarding' : 'account_update', $here, $seller->told('locale'));
                }
                [$notice, $told] = $part === null ? [$this->act($seller, $form), ''] : $part->act($seller, $section, $form);
            } catch (Refused|StripeFakeException|StripeError $refusal) {
                $problem = $refusal->getMessage();
            }
        }
        if ($part !== null) {
            try {
                $body = $part->show($seller, $section);
            } catch (Refused|StripeFakeException|StripeError $refusal) {
                $body = Seller::tell(['error' => $refusal->getMessage()]).Html::problem($refusal->getMessage());
            }
        } else {
            $body = $this->own($seller, $section);
        }

        if ($body instanceof Answer) {
            return $body;
        }

        return Html::page(self::SECTIONS[$section] ?? self::TITLES[$section] ?? 'Account', $head.Html::problem($problem).($notice === null ? '' : '<p class="notice" role="status">'.Html::in($notice).'</p>').$told.$body);
    }

    private function own(Seller $seller, string $section): string
    {
        return match ($section) {
            'account-management' => $this->details($seller),
            'balances' => $this->balance($seller),
            'payouts' => $this->balance($seller).$this->payouts($seller),
            'payouts-list' => $this->payouts($seller),
            'payout-details' => $this->payouts($seller, $seller->told('id')),
            'payment-details' => $this->payments($seller, $seller->told('id')),
            'payment-disputes' => $this->disputes($seller, $seller->told('id')),
            'disputes-list' => $this->disputes($seller),
            default => $this->payments($seller),
        };
    }

    /** @param  array<array-key, mixed>  $form */
    private function act(Seller $seller, array $form): string
    {
        $do = Html::text($form, 'do');
        $needed = ['payout' => 'standard_payouts', 'instant' => 'instant_payouts', 'schedule' => 'edit_payout_schedule', 'refund' => 'refund_management', 'capture' => 'capture_payments', 'accept' => 'dispute_management', 'counter' => 'dispute_management'][$do] ?? throw new Refused('stripe-fake does not know this button.');
        $seller->ensure($needed);
        $id = Html::text($form, 'id');
        switch ($do) {
            case 'payout':
            case 'instant':
                $currency = Html::text($form, 'currency');
                $seller->ask('POST /v1/payouts', ['amount' => Seller::sum($form, $currency, Html::number($form, 'all')), 'currency' => $currency, 'method' => $do === 'instant' ? 'instant' : 'standard']);

                return 'The money is on its way to your bank account.';
            case 'schedule':
                $interval = Html::text($form, 'interval');
                $seller->askAsPlatform('POST /v1/accounts/{id}', ['settings' => ['payouts' => ['schedule' => ['interval' => isset(self::INTERVALS[$interval]) ? $interval : throw new Refused('Choose how often you get payouts.')] + match ($interval) {
                    'weekly' => ['weekly_anchor' => Html::text($form, 'day')],
                    'monthly' => ['monthly_anchor' => Html::text($form, 'date')],
                    default => [],
                }]]], $seller->account->id);

                return 'Your payout schedule was changed.';
            case 'refund':
                $seller->ask('POST /v1/refunds', ['charge' => $id]);

                return 'The payment was refunded.';
            case 'capture':
                $seller->ask('POST /v1/payment_intents/{id}/capture', [], $id);

                return 'The payment was captured.';
            case 'accept':
                $seller->ask('POST /v1/disputes/{id}/close', [], $id);

                return 'You accepted the dispute.';
            default:
                $text = Html::text($form, 'evidence');
                $seller->ask('POST /v1/disputes/{id}', ['evidence' => ['uncategorized_text' => $text === '' ? throw new Refused('Say why the payment is right.') : $text], 'submit' => 'true'], $id);

                return 'Your evidence was sent.';
        }
    }

    private function balance(Seller $seller): string
    {
        $balance = $seller->ask('GET /v1/balance');
        $sums = [];
        foreach (['available', 'pending'] as $kind) {
            foreach (Tree::map($balance, $kind) as $sum) {
                $sums[Html::text($sum, 'currency')][$kind] = Html::number($sum, 'amount');
            }
        }
        $written = '<div class="box"><h2>'.Html::in('Your balance').'</h2>';
        foreach ($sums as $currency => $sum) {
            $available = $sum['available'] ?? 0;
            $written .= '<dl>'.Html::row('On its way to your balance', Html::money($sum['pending'] ?? 0, $currency)).Html::row('Available', Html::money($available, $currency), true).'</dl>';
            if ($available > 0 && ($seller->may('standard_payouts') || $seller->may('instant_payouts'))) {
                $written .= '<form method="post">'.Html::hidden(['currency' => $currency, 'all' => $available])
                    .Html::field(Words::in('How much, or empty for all of it ({currency})', ['currency' => strtoupper($currency)]), 'amount', '', ['inputmode' => 'decimal'], false).'<div class="actions">'
                    .($seller->may('standard_payouts') ? '<button class="main" name="do" value="payout">'.Html::in('Pay out').'</button>' : '').($seller->may('instant_payouts') ? '<button name="do" value="instant">'.Html::in('Pay out instantly').'</button>' : '').'</div></form>';
            }
        }
        $schedule = Tree::map($seller->account->values, 'settings.payouts.schedule');
        $interval = Html::text($schedule, 'interval');
        if ($seller->may('edit_payout_schedule')) {
            $written .= '<form method="post">'.Html::select('Payouts', 'interval', Words::each(self::INTERVALS), $interval).Html::select('Day, for every week', 'day', Words::each(self::DAYS), Html::text($schedule, 'weekly_anchor') ?: 'monday')
                .Html::field('Date, for every month', 'date', Html::text($schedule, 'monthly_anchor') ?: '1', ['type' => 'number', 'min' => 1, 'max' => 31], false).'<button name="do" value="schedule">'.Html::in('Save the schedule').'</button></form>';
        } else {
            $written .= '<p>'.Html::in('Payouts').': '.Html::e(Words::within(self::INTERVALS[$interval] ?? $interval)).'</p>';
        }

        return "{$written}</div>";
    }

    private function payments(Seller $seller, ?string $id = null): string
    {
        $written = '';
        $filters = $id === null ? (array) json_decode($seller->told('DefaultFilters') ?: '[]', true) : [];
        foreach ($seller->all('GET /v1/charges') as $charge) {
            if ($id !== null && ! in_array($id, [Html::text($charge, 'id'), Html::text($charge, 'payment_intent')], true)) {
                continue;
            }
            [$amount, $back, $currency] = [Html::number($charge, 'amount'), Html::number($charge, 'amount_refunded'), Html::text($charge, 'currency')];
            $isWaiting = Html::text($charge, 'status') === 'succeeded' && Html::text($charge, 'captured') === '';
            if (! self::isWanted($filters, $charge, array_filter([
                'successful' => Html::text($charge, 'status') === 'succeeded' && $back === 0 && ! $isWaiting, 'refunded' => $back > 0 && $back === $amount, 'partially_refunded' => $back > 0 && $back < $amount,
                'uncaptured' => $isWaiting, 'pending' => Html::text($charge, 'status') === 'pending', 'disputed' => Html::text($charge, 'disputed') === '1',
                'failed' => Html::text($charge, 'status') === 'failed', 'blocked' => Html::text($charge, 'outcome.type') === 'blocked',
            ]))) {
                continue;
            }
            $written .= Seller::line($charge, Html::text($charge, 'description') ?: Words::in('Payment'), $amount, $currency, match (true) {
                Html::text($charge, 'refunded') === '1' => 'refunded',
                $back > 0 => Words::in('{amount} refunded', ['amount' => Html::money($back, $currency)]),
                $isWaiting => 'waits to be captured',
                default => Html::text($charge, 'status'),
            }, ($isWaiting && $seller->may('capture_payments') ? Html::button('Capture', 'capture', ['id' => Html::text($charge, 'payment_intent')]) : '')
                .(! $isWaiting && Html::text($charge, 'status') === 'succeeded' && $back < $amount && $seller->may('refund_management') ? Html::button('Refund it', 'refund', ['id' => Html::text($charge, 'id')]) : ''));
        }
        $transfers = $seller->askAsPlatform('GET /v1/transfers', ['destination' => $seller->account->id, 'limit' => 100]);
        foreach (Tree::map($transfers, 'data') as $transfer) {
            if (is_array($transfer) && ($id === null || in_array($id, [Html::text($transfer, 'id'), Html::text($transfer, 'destination_payment')], true)) && self::isWanted($filters, $transfer, ['successful' => true])) {
                $written .= Seller::line($transfer, Html::text($transfer, 'description') ?: Words::in('From the platform'), Html::number($transfer, 'amount'), Html::text($transfer, 'currency'), Html::text($transfer, 'reversed') === '1' ? 'taken back' : 'paid');
            }
        }

        return Seller::list('Payments', $written, 'There are no payments yet.');
    }

    /**
     * Whether the filters of setDefaultFilters() leave a payment in the list. Its amounts are taken in the smallest unit.
     *
     * @link https://docs.stripe.com/connect/supported-embedded-components/payments
     *
     * @param  array<array-key, mixed>  $filters
     * @param  array<array-key, mixed>  $payment
     * @param  array<string, bool>  $states  What is true about it.
     */
    private static function isWanted(array $filters, array $payment, array $states): bool
    {
        $isBetween = fn (int $value, ?int $least, ?int $most): bool => ($least === null || $value >= $least) && ($most === null || $value <= $most);
        $number = fn (string $path): ?int => Html::text($filters, $path) === '' ? null : Html::number($filters, $path);
        $time = fn (string $path): ?int => ($moment = strtotime(Html::text($filters, $path))) === false ? null : $moment;
        [$amount, $created, $more, $less] = [Html::number($payment, 'amount'), Html::number($payment, 'created'), $number('amount.greaterThan'), $number('amount.lessThan')];
        $wanted = Tree::words($filters, 'status');
        $method = Html::text($filters, 'paymentMethod');

        return $isBetween($amount, $number('amount.equals'), $number('amount.equals'))
            && $isBetween($amount, $more === null ? null : $more + 1, $less === null ? null : $less - 1)
            && $isBetween($amount, $number('amount.between.lowerBound'), $number('amount.between.upperBound'))
            && $isBetween($created, $time('date.after'), $time('date.before'))
            && $isBetween($created, $time('date.between.start'), $time('date.between.end'))
            && ($wanted === [] || array_intersect($wanted, array_keys($states)) !== [])
            && ($method === '' || $method === Html::text($payment, 'payment_method_details.type') || $method === Html::text($payment, 'payment_method_details.card.wallet.type'));
    }

    private function payouts(Seller $seller, ?string $id = null): string
    {
        $written = '';
        foreach ($seller->all('GET /v1/payouts') as $payout) {
            if ($id === null || $id === Html::text($payout, 'id')) {
                $written .= Seller::line($payout, Words::in('Arrives on {date}', ['date' => Html::date(Html::number($payout, 'arrival_date'))]), Html::number($payout, 'amount'), Html::text($payout, 'currency'), str_replace('_', ' ', Html::text($payout, 'status')));
            }
        }

        return Seller::list('Payouts', $written, 'There are no payouts yet.');
    }

    private function disputes(Seller $seller, ?string $payment = null): string
    {
        $written = '';
        foreach ($seller->all('GET /v1/disputes') as $dispute) {
            if ($payment !== null && ! in_array($payment, [Html::text($dispute, 'charge'), Html::text($dispute, 'payment_intent')], true)) {
                continue;
            }
            $id = ['id' => Html::text($dispute, 'id')];
            $written .= Seller::line($dispute, Seller::words(Html::text($dispute, 'reason')), Html::number($dispute, 'amount'), Html::text($dispute, 'currency'), str_replace('_', ' ', Html::text($dispute, 'status')),
                Html::text($dispute, 'status') === 'needs_response' && $seller->may('dispute_management')
                    ? '<form method="post">'.Html::hidden($id).Html::field('Why the payment is right', 'evidence', '', [], false).'<div class="actions"><button name="do" value="counter">'.Html::in('Send evidence').'</button><button name="do" value="accept">'.Html::in('Accept the dispute').'</button></div></form>' : '');
        }

        return Seller::tell(['event' => 'disputes', 'total' => substr_count($written, '<li>')]).Seller::list('Disputes', $written, 'There are no disputes.');
    }

    private function details(Seller $seller): string
    {
        $banks = '';
        foreach ($seller->all('GET /v1/accounts/{id}/external_accounts', $seller->account->id) as $bank) {
            $banks .= Html::row(Html::text($bank, 'bank_name').' ('.strtoupper(Html::text($bank, 'currency')).')', '•••• '.Html::text($bank, 'last4'));
        }
        $rows = '';
        foreach (['Business' => 'business_profile.name', 'Website' => 'business_profile.url', 'Email' => 'email', 'Country' => 'country', 'Name' => 'company.name'] as $name => $path) {
            $value = Html::text($seller->account->values, $path);
            $rows .= $value === '' ? '' : Html::row($name, $value);
        }

        return '<div class="box"><h2>'.Html::in('Your account')."</h2><dl>{$rows}</dl><h2>".Html::in('Bank accounts').'</h2>'.($banks === '' ? '<p>'.Html::in('There is none yet.').'</p>' : "<dl>{$banks}</dl>").Html::button('Change these details', 'edit').'</div>';
    }
}
