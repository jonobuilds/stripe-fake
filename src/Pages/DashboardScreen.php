<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\Accounts;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Events;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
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
    ];

    private const INTERVALS = ['daily' => 'Every day', 'weekly' => 'Every week', 'monthly' => 'Every month', 'manual' => 'When I ask for it'];

    private const DAYS = ['monday' => 'Monday', 'tuesday' => 'Tuesday', 'wednesday' => 'Wednesday', 'thursday' => 'Thursday', 'friday' => 'Friday'];

    public function __construct(private Library $library, private Accounts $accounts, private Inside $inside, private Events $events) {}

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
            $links .= '<a class="button'.($one === $section ? ' main" aria-current="page' : '')."\" href=\"?visit={$visit}&amp;section={$one}\">{$title}</a>";
        }

        return $this->section($account, $section, self::EXPRESS, $method, $form, $query, '<h1>'.Html::e($name).'</h1><nav class="actions" aria-label="Dashboard">'.$links.'</nav>'.($section === 'balances' ? $this->news($account) : ''), ($link->kind === 'login_link' ? '/express/' : '/setup/c/')."{$account->id}/{$link->id}?visit={$visit}&section={$section}");
    }

    /**
     * A part of the dashboard inside a page of the platform.
     *
     * @param  array<array-key, mixed>  $query
     * @param  array<array-key, mixed>  $form
     */
    public function component(Record $session, string $component, string $method, array $query, array $form): Answer
    {
        $account = $this->library->onAnyAccount('account', $session->text('account') ?? '');
        $settings = Tree::map($session->map('components'), str_replace('-', '_', $component));
        $problem = match (true) {
            $account === null => 'The account of this session is gone.',
            Clock::now() >= $session->number('expires_at') => 'This account session has expired.',
            ($settings['enabled'] ?? null) !== true => 'The account session was made without components['.str_replace('-', '_', $component).'][enabled].',
            default => null,
        };
        if ($account === null || $problem !== null) {
            return Html::inFrame(Html::page('This does not work', self::tell(['error' => $problem]).Html::problem($problem), isNarrow: true));
        }
        if ($component === 'account-onboarding') {
            return Html::inFrame(Html::text($query, 'left') === '' ? $this->openForm($account, 'account_onboarding', "/connect/{$session->id}/{$component}?left=1") : Html::page('Thank you', self::tell(['event' => 'exit']).'<div class="box"><h1>Thank you</h1><p>You have left the form.</p></div>', isNarrow: true));
        }
        if ($component === 'notification-banner') {
            $due = count(Tree::map($account->values, 'requirements.currently_due'));
            if ($method === 'POST') {
                return Html::inFrame($this->openForm($account, 'account_onboarding', "/connect/{$session->id}/{$component}"));
            }

            return Html::inFrame(Html::page('News', self::tell(['event' => 'notifications', 'total' => $due === 0 ? 0 : 1, 'actionRequired' => $due === 0 ? 0 : 1]).$this->news($account)));
        }
        $can = array_map(fn (mixed $is): bool => $is === true, Tree::map($settings, 'features'));

        return Html::inFrame($this->section($account, $component, $can, $method, $form, $query, '', "/connect/{$session->id}/{$component}"));
    }

    /**
     * What connect.js hears from the page.
     *
     * @param  array<string, string|int|null>  $what
     */
    private static function tell(array $what): string
    {
        return '<div data-tell="'.Html::e(json_encode($what, JSON_THROW_ON_ERROR)).'"></div>';
    }

    /** The page of an account link, which comes back here. */
    private function openForm(Record $account, string $type, string $back): Answer
    {
        $link = $this->accounts->addLink($account->id, ['return_url' => $back, 'refresh_url' => $back], $type);
        $link->values['is_framed'] = true;

        return Html::go("/setup/c/{$account->id}/{$link->id}");
    }

    private function news(Record $account): string
    {
        $due = Tree::words($account->values, 'requirements.currently_due');

        return $due === [] ? '' : '<div class="notice"><p>Stripe needs more information from you before it can pay you.</p>'.Html::button('Add information', 'form', isMain: true).'</div>';
    }

    /**
     * @param  array<array-key, bool>  $can
     * @param  array<array-key, mixed>  $form
     * @param  array<array-key, mixed>  $query
     */
    private function section(Record $account, string $section, array $can, string $method, array $form, array $query, string $head, string $here): Answer
    {
        $problem = $notice = null;
        if ($method === 'POST') {
            try {
                if (in_array(Html::text($form, 'do'), ['form', 'edit'], true)) {
                    return $this->openForm($account, Html::text($form, 'do') === 'form' ? 'account_onboarding' : 'account_update', $here);
                }
                $notice = $this->act($account, $can, $form);
            } catch (Refused|StripeFakeException|StripeError $refusal) {
                $problem = $refusal->getMessage();
            }
        }
        $body = match ($section) {
            'account-management' => $this->details($account),
            'balances' => $this->balance($account, $can),
            'payouts' => $this->balance($account, $can).$this->payouts($account),
            'payouts-list' => $this->payouts($account),
            'payout-details' => $this->payouts($account, Html::text($query, 'id')),
            'payment-details' => $this->payments($account, $can, Html::text($query, 'id')),
            'payment-disputes' => $this->disputes($account, $can, Html::text($query, 'id')),
            'disputes-list' => $this->disputes($account, $can),
            default => $this->payments($account, $can),
        };

        return Html::page(self::SECTIONS[$section] ?? ucfirst(str_replace('-', ' ', $section)), $head.Html::problem($problem).($notice === null ? '' : '<p class="notice" role="status">'.Html::e($notice).'</p>').$body);
    }

    /**
     * @param  array<array-key, bool>  $can
     * @param  array<array-key, mixed>  $form
     */
    private function act(Record $account, array $can, array $form): string
    {
        $do = Html::text($form, 'do');
        $needed = ['payout' => 'standard_payouts', 'instant' => 'instant_payouts', 'schedule' => 'edit_payout_schedule', 'refund' => 'refund_management', 'capture' => 'capture_payments', 'accept' => 'dispute_management', 'counter' => 'dispute_management'][$do] ?? throw new Refused('stripe-fake does not know this button.');
        if (($can[$needed] ?? false) !== true) {
            throw new Refused("The platform does not allow this here. It takes features[{$needed}] of the account session.");
        }
        $id = Html::text($form, 'id');
        switch ($do) {
            case 'payout':
            case 'instant':
                $currency = Html::text($form, 'currency');
                $this->ask($account, 'POST /v1/payouts', ['amount' => $this->sum($form), 'currency' => $currency, 'method' => $do === 'instant' ? 'instant' : 'standard']);

                return 'The money is on its way to your bank account.';
            case 'schedule':
                $interval = Html::text($form, 'interval');
                $this->ask(null, 'POST /v1/accounts/{id}', ['settings' => ['payouts' => ['schedule' => ['interval' => isset(self::INTERVALS[$interval]) ? $interval : throw new Refused('Choose how often you get payouts.')] + match ($interval) {
                    'weekly' => ['weekly_anchor' => Html::text($form, 'day')],
                    'monthly' => ['monthly_anchor' => Html::text($form, 'date')],
                    default => [],
                }]]], $account->id);

                return 'Your payout schedule was changed.';
            case 'refund':
                $this->ask($account, 'POST /v1/refunds', ['charge' => $id]);

                return 'The payment was refunded.';
            case 'capture':
                $this->ask($account, 'POST /v1/payment_intents/{id}/capture', [], $id);

                return 'The payment was captured.';
            case 'accept':
                $this->ask($account, 'POST /v1/disputes/{id}/close', [], $id);

                return 'You accepted the dispute.';
            default:
                $text = Html::text($form, 'evidence');
                $this->ask($account, 'POST /v1/disputes/{id}', ['evidence' => ['uncategorized_text' => $text === '' ? throw new Refused('Say why the payment is right.') : $text], 'submit' => 'true'], $id);

                return 'Your evidence was sent.';
        }
    }

    /**
     * In the smallest unit, as the hidden field has what is there. An empty field means all of it.
     *
     * @param  array<array-key, mixed>  $form
     */
    private function sum(array $form): int
    {
        $typed = str_replace(',', '', Html::text($form, 'amount'));
        if ($typed === '') {
            return Html::number($form, 'all');
        }
        $places = Html::number($form, 'places');

        return preg_match('/^\d{1,9}(\.\d{1,3})?$/', $typed) === 1 ? (int) round((float) $typed * 10 ** $places) : throw new Refused('Type how much, such as 25.50.');
    }

    /** @param  array<array-key, bool>  $can */
    private function balance(Record $account, array $can): string
    {
        $balance = $this->ask($account, 'GET /v1/balance');
        $sums = [];
        foreach (['available', 'pending'] as $kind) {
            foreach (Tree::map($balance, $kind) as $sum) {
                $sums[Html::text($sum, 'currency')][$kind] = Html::number($sum, 'amount');
            }
        }
        $written = '<div class="box"><h2>Your balance</h2>';
        foreach ($sums as $currency => $sum) {
            $available = $sum['available'] ?? 0;
            $written .= '<dl>'.Html::row('On its way to your balance', Html::money($sum['pending'] ?? 0, $currency)).Html::row('Available', Html::money($available, $currency), true).'</dl>';
            if ($available > 0 && (($can['standard_payouts'] ?? false) || ($can['instant_payouts'] ?? false))) {
                $written .= '<form method="post">'.Html::hidden(['currency' => $currency, 'all' => $available, 'places' => self::places($currency)])
                    .Html::field('How much, or empty for all of it ('.strtoupper($currency).')', 'amount', '', ['inputmode' => 'decimal'], false).'<div class="actions">'
                    .(($can['standard_payouts'] ?? false) ? '<button class="main" name="do" value="payout">Pay out</button>' : '').(($can['instant_payouts'] ?? false) ? '<button name="do" value="instant">Pay out instantly</button>' : '').'</div></form>';
            }
        }
        $schedule = Tree::map($account->values, 'settings.payouts.schedule');
        $interval = Html::text($schedule, 'interval');
        if ($can['edit_payout_schedule'] ?? false) {
            $written .= '<form method="post">'.Html::select('Payouts', 'interval', self::INTERVALS, $interval).Html::select('Day, for every week', 'day', self::DAYS, Html::text($schedule, 'weekly_anchor') ?: 'monday')
                .Html::field('Date, for every month', 'date', Html::text($schedule, 'monthly_anchor') ?: '1', ['type' => 'number', 'min' => 1, 'max' => 31], false).'<button name="do" value="schedule">Save the schedule</button></form>';
        } else {
            $written .= '<p>Payouts: '.strtolower(self::INTERVALS[$interval] ?? $interval).'.</p>';
        }

        return "{$written}</div>";
    }

    private static function places(string $currency): int
    {
        return strlen(explode('.', (string) preg_replace('/[^\d.]/', '', Html::money(1000000, $currency)), 2)[1] ?? '');
    }

    /** @param  array<array-key, bool>  $can */
    private function payments(Record $account, array $can, ?string $id = null): string
    {
        $written = '';
        foreach ($this->all($account, 'GET /v1/charges') as $charge) {
            if ($id !== null && ! in_array($id, [Html::text($charge, 'id'), Html::text($charge, 'payment_intent')], true)) {
                continue;
            }
            [$amount, $back, $currency] = [Html::number($charge, 'amount'), Html::number($charge, 'amount_refunded'), Html::text($charge, 'currency')];
            $isWaiting = Html::text($charge, 'status') === 'succeeded' && Html::text($charge, 'captured') === '';
            $written .= $this->line($charge, Html::text($charge, 'description') ?: 'Payment', $amount, $currency, match (true) {
                Html::text($charge, 'refunded') === '1' => 'refunded',
                $back > 0 => Html::money($back, $currency).' refunded',
                $isWaiting => 'waits to be captured',
                default => Html::text($charge, 'status'),
            }, ($isWaiting && ($can['capture_payments'] ?? false) ? Html::button('Capture', 'capture', ['id' => Html::text($charge, 'payment_intent')]) : '')
                .(! $isWaiting && Html::text($charge, 'status') === 'succeeded' && $back < $amount && ($can['refund_management'] ?? false) ? Html::button('Refund', 'refund', ['id' => Html::text($charge, 'id')]) : ''));
        }
        $transfers = $this->ask(null, 'GET /v1/transfers', ['destination' => $account->id, 'limit' => 100]);
        foreach (Tree::map($transfers, 'data') as $transfer) {
            if (is_array($transfer) && ($id === null || in_array($id, [Html::text($transfer, 'id'), Html::text($transfer, 'destination_payment')], true))) {
                $written .= $this->line($transfer, Html::text($transfer, 'description') ?: 'From the platform', Html::number($transfer, 'amount'), Html::text($transfer, 'currency'), Html::text($transfer, 'reversed') === '1' ? 'taken back' : 'paid');
            }
        }

        return $this->list('Payments', $written, 'There are no payments yet.');
    }

    private function payouts(Record $account, ?string $id = null): string
    {
        $written = '';
        foreach ($this->all($account, 'GET /v1/payouts') as $payout) {
            if ($id === null || $id === Html::text($payout, 'id')) {
                $written .= $this->line($payout, 'Arrives on '.Html::date(Html::number($payout, 'arrival_date')), Html::number($payout, 'amount'), Html::text($payout, 'currency'), str_replace('_', ' ', Html::text($payout, 'status')));
            }
        }

        return $this->list('Payouts', $written, 'There are no payouts yet.');
    }

    /** @param  array<array-key, bool>  $can */
    private function disputes(Record $account, array $can, ?string $payment = null): string
    {
        $written = '';
        foreach ($this->all($account, 'GET /v1/disputes') as $dispute) {
            if ($payment !== null && ! in_array($payment, [Html::text($dispute, 'charge'), Html::text($dispute, 'payment_intent')], true)) {
                continue;
            }
            $id = ['id' => Html::text($dispute, 'id')];
            $written .= $this->line($dispute, ucfirst(str_replace('_', ' ', Html::text($dispute, 'reason'))), Html::number($dispute, 'amount'), Html::text($dispute, 'currency'), str_replace('_', ' ', Html::text($dispute, 'status')),
                Html::text($dispute, 'status') === 'needs_response' && ($can['dispute_management'] ?? false)
                    ? '<form method="post">'.Html::hidden($id).Html::field('Why the payment is right', 'evidence', '', [], false).'<div class="actions"><button name="do" value="counter">Send evidence</button><button name="do" value="accept">Accept the dispute</button></div></form>' : '');
        }

        return self::tell(['event' => 'disputes', 'total' => substr_count($written, '<li>')]).$this->list('Disputes', $written, 'There are no disputes.');
    }

    private function details(Record $account): string
    {
        $banks = '';
        foreach ($this->all($account, 'GET /v1/accounts/{id}/external_accounts', $account->id) as $bank) {
            $banks .= Html::row(Html::text($bank, 'bank_name').' ('.strtoupper(Html::text($bank, 'currency')).')', 'ending in '.Html::text($bank, 'last4'));
        }
        $rows = '';
        foreach (['Business' => 'business_profile.name', 'Website' => 'business_profile.url', 'Email' => 'email', 'Country' => 'country', 'Name' => 'company.name'] as $name => $path) {
            $value = Html::text($account->values, $path);
            $rows .= $value === '' ? '' : Html::row($name, $value);
        }

        return "<div class=\"box\"><h2>Your account</h2><dl>{$rows}</dl><h2>Bank accounts</h2>".($banks === '' ? '<p>There is none yet.</p>' : "<dl>{$banks}</dl>").Html::button('Change these details', 'edit').'</div>';
    }

    /** @param  array<array-key, mixed>  $of */
    private function line(array $of, string $name, int $amount, string $currency, string $status, string $more = ''): string
    {
        return '<li><div class="row"><span>'.Html::e($name).'<br><span class="soft">'.Html::e(Html::date(Html::number($of, 'created')).', '.$status).'</span></span><span>'.Html::e(Html::money($amount, $currency))."</span></div>{$more}</li>";
    }

    private function list(string $title, string $lines, string $nothing): string
    {
        return "<div class=\"box\"><h2>{$title}</h2>".($lines === '' ? "<p>{$nothing}</p>" : "<ul class=\"rows\">{$lines}</ul>").'</div>';
    }

    /** @return list<array<array-key, mixed>> The newest hundred. */
    private function all(Record $account, string $endpoint, string $id = ''): array
    {
        return array_values(array_filter(Tree::map($this->ask($account, $endpoint, ['limit' => 100], $id), 'data'), is_array(...)));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function ask(?Record $account, string $endpoint, array $params = [], string $id = ''): array
    {
        return Library::named((array) json_decode((string) json_encode($this->inside->call($endpoint, $params, $account?->id, $this->events->version(), $id)), true));
    }
}
