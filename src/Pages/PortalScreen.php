<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use JonoBuilds\StripeFake\ApiVersion;
use JonoBuilds\StripeFake\Billing;
use JonoBuilds\StripeFake\BrowserSetup;
use JonoBuilds\StripeFake\Discount;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Price;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\SetupIntents;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\Tree;

/**
 * The customer portal. Everything that a customer changes goes through Stripe's own endpoints, so it follows the same rules and sends the
 * same events. What the portal does with them follows the documentation.
 *
 * @internal
 *
 * @link https://docs.stripe.com/customer-management
 */
final readonly class PortalScreen
{
    private const REASONS = [
        'too_expensive' => 'It is too expensive', 'missing_features' => 'I need more features', 'switched_service' => 'I found another service', 'unused' => 'I do not use it enough',
        'customer_service' => 'The customer service was not good enough', 'too_complex' => 'It is too hard to use', 'low_quality' => 'The quality was not good enough', 'other' => 'Another reason',
    ];

    public function __construct(private Library $library, private Inside $inside, private SetupIntents $setups, private Billing $billing) {}

    /**
     * @param  array<array-key, mixed>  $query
     * @param  array<array-key, mixed>  $form
     */
    public function answer(Record $session, string $method, array $query, array $form): Answer
    {
        self::speak($session->text('locale'));
        try {
            return $method === 'POST' ? $this->act($session, $form) : $this->show($session, $query);
        } catch (Refused|StripeFakeException|StripeError $problem) {
            try {
                return $this->show($session, $method === 'POST' ? $form : [], $problem->getMessage());
            } catch (Refused $again) {
                return Html::say('This cannot be done here', $method === 'POST' ? $problem->getMessage() : $again->getMessage(), $this->path($session).'?view=home', 'To the start of the portal');
            }
        }
    }

    private static function speak(?string $locale): void
    {
        Words::speak($locale);
        if (Words::isFromRight()) {
            Words::speak('en'); // The portal of Stripe has neither Arabic nor Hebrew.
        }
    }

    /**
     * The page on which a customer signs in. Stripe sends them an email with a link then.
     *
     * @link https://docs.stripe.com/customer-management/activate-no-code-customer-portal
     *
     * @param  array<array-key, mixed>  $form
     */
    public function signIn(Record $configuration, string $method, array $form): Answer
    {
        self::speak('auto');
        $problem = null;
        if ($method === 'POST') {
            $email = strtolower(Html::text($form, 'email'));
            foreach (array_reverse(Tree::map($this->inside->call('GET /v1/customers', ['limit' => 100, 'email' => Html::text($form, 'email')], $configuration->account, ApiVersion::newest()), 'data')) as $customer) {
                if ($email !== '' && strtolower(Html::text($customer, 'email')) === $email) {
                    $session = $this->inside->call('POST /v1/billing_portal/sessions', ['customer' => Html::text($customer, 'id'), 'configuration' => $configuration->id], $configuration->account, ApiVersion::newest());

                    return Html::go((string) parse_url(Html::text($session, 'url'), PHP_URL_PATH));
                }
            }
            $problem = 'There is no customer with this email address.';
        }

        return Html::page('Sign in', '<div class="box"><h1>'.Html::in('Manage your billing').'</h1><p>'.Html::in('Stripe sends a link to this address. Here the portal opens at once.').'</p>'.Html::problem($problem)
            .'<form method="post">'.Html::field('Email', 'email', Html::text($form, 'email'), ['type' => 'email']).'<button class="main wide">'.Html::in('Sign in').'</button></form></div>', isNarrow: true);
    }

    /**
     * @param  array<array-key, mixed>  $query
     */
    private function show(Record $session, array $query, ?string $problem = null): Answer
    {
        $flow = $session->map('flow');
        $type = Html::text($flow, 'type');
        $view = Html::text($query, 'view');
        if ($view === '') {
            $view = ['payment_method_update' => 'card', 'subscription_cancel' => 'cancel', 'subscription_update' => 'update', 'subscription_update_confirm' => 'confirm', 'customer_update' => 'details', 'subscription_pause' => 'pause'][$type] ?? 'home';
            $query['subscription'] = Html::text($flow, "{$type}.subscription");
        }
        if ($view === 'done') {
            return $this->done($session);
        }

        return match ($view) {
            'card' => $this->cardPage($session, $query, $problem),
            'cancel' => $this->cancelPage($session, $this->subscription($session, $query), $problem),
            'update' => $this->updatePage($session, $this->subscription($session, $query), $query, $problem),
            'confirm' => $this->confirmPage($session, $this->subscription($session, $query), Html::text($query, 'price'), Html::text($query, 'quantity'), $problem, Html::text($query, 'code')),
            'details' => $this->detailsPage($session, $query, $problem),
            'pause' => $this->pausePage($session, $this->subscription($session, $query), $problem),
            default => $this->home($session, $problem),
        };
    }

    /** @param  array<array-key, mixed>  $form */
    private function act(Record $session, array $form): Answer
    {
        $customer = $session->text('customer') ?? '';
        $do = Html::text($form, 'do');
        switch ($do) {
            case 'card':
                $this->ensureEnabled($session, 'payment_method_update');

                return $this->saveCard($session, $form);
            case 'approve':
            case 'refuse':
                return $this->afterApproval($session, $do === 'approve', $form);
            case 'default':
                $this->ensureEnabled($session, 'payment_method_update');
                $this->ask($session, 'POST /v1/customers/{id}', ['invoice_settings' => ['default_payment_method' => Html::text($this->ownCard($session, $form), 'id')]], $customer);

                return $this->home($session, notice: 'This is your default payment method now.');
            case 'remove':
                $this->ensureEnabled($session, 'payment_method_update');
                $this->ask($session, 'POST /v1/payment_methods/{id}/detach', [], Html::text($this->ownCard($session, $form), 'id'));

                return $this->home($session, notice: 'The payment method was removed.');
            case 'use-default':
                $this->ensureEnabled($session, 'payment_method_update');
                $this->ask($session, 'POST /v1/subscriptions/{id}', ['default_payment_method' => ''], Html::text($this->subscription($session, $form), 'id'));

                return $this->home($session, notice: 'This subscription uses your default payment method now.');
            case 'details':
                $this->ensureEnabled($session, 'customer_update');
                $this->saveDetails($session, $form);

                return $this->finish($session, 'customer_update', 'Your details were saved.');
            case 'cancel':
                return $this->cancel($session, $this->subscription($session, $form), $form);
            case 'stay':
                return $this->takeOffer($session, $this->subscription($session, $form));
            case 'renew':
                $this->ensureEnabled($session, 'subscription_cancel');
                $this->ask($session, 'POST /v1/subscriptions/{id}', Tree::get($subscription = $this->subscription($session, $form), 'cancel_at_period_end') === true ? ['cancel_at_period_end' => 'false'] : ['cancel_at' => ''], Html::text($subscription, 'id'));

                return $this->home($session, notice: 'Your subscription goes on.');
            case 'keep':
                $this->ensureEnabled($session, 'subscription_update');
                $schedule = Html::text($this->subscription($session, $form), 'schedule');
                if ($this->comingChange($session, $schedule) === null) {
                    throw new Refused('There is no change to take back.');
                }
                $this->ask($session, 'POST /v1/subscription_schedules/{id}/release', [], $schedule);

                return $this->home($session, notice: 'Your plan stays as it is.');
            case 'pause':
                return $this->pause($session, $this->subscription($session, $form), $form);
            case 'unpause':
                return $this->dropPause($session, $this->subscription($session, $form));
            case 'resume':
                return $this->resume($session, $this->subscription($session, $form));
            case 'review':
                $this->ensureChanged($this->subscription($session, $form), $form);

                return $this->confirmPage($session, $this->subscription($session, $form), Html::text($form, 'price'), Html::text($form, 'quantity'), null, Html::text($form, 'code'));
            case 'confirm':
                return $this->update($session, $this->subscription($session, $form), $form);
            default:
                return $this->home($session);
        }
    }

    private function home(Record $session, ?string $problem = null, ?string $notice = null): Answer
    {
        $customer = $this->ask($session, 'GET /v1/customers/{id}', [], $session->text('customer') ?? '');
        $cards = $this->cards($session);
        $default = Html::text($customer, 'invoice_settings.default_payment_method');
        $subscriptions = $this->subscriptions($session);
        $written = $this->top($session).Html::problem($problem).($notice === null ? '' : '<p class="notice" role="status">'.Html::e(Words::in($notice)).'</p>').'<h2>'.Html::e(Words::in('Subscriptions')).'</h2>';
        foreach ($subscriptions as $subscription) {
            $written .= $this->subscriptionBox($session, $subscription, $cards);
        }
        $written .= $subscriptions === [] ? '<p class="soft">'.Html::e(Words::in('There is no subscription.')).'</p>' : '';
        if ($this->isEnabled($session, 'payment_method_update')) {
            $written .= '<h2>'.Html::e(Words::in('Payment methods')).'</h2><div class="box">'.($cards === [] ? '<p class="soft">'.Html::e(Words::in('None is saved.')).'</p>' : '<ul class="rows">');
            foreach ($cards as $id => $card) {
                $buttons = $id === $default ? '<span class="soft">'.Html::e(Words::in('Default')).'</span>' : Html::button('Make default', 'default', ['card' => $id]);
                $buttons .= $id === $default && $subscriptions !== [] ? '' : Html::button('Remove', 'remove', ['card' => $id]);
                $written .= '<li class="row"><span>'.Html::e(self::cardName($card)).'</span><span class="actions">'.$buttons.'</span></li>';
            }
            $written .= ($cards === [] ? '' : '</ul>').'<a class="button" href="?view=card">'.Html::e(Words::in('Add a payment method')).'</a></div>';
        }
        if ($this->isEnabled($session, 'customer_update')) {
            $written .= '<h2>'.Html::e(Words::in('Billing details')).'</h2><div class="box"><dl>';
            foreach (['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone'] as $field => $name) {
                $written .= Html::text($customer, $field) === '' ? '' : Html::row($name, Html::text($customer, $field));
            }
            $address = implode(', ', array_filter(array_map(fn (string $line): string => Html::text($customer, "address.{$line}"), ['line1', 'line2', 'city', 'state', 'postal_code', 'country'])));
            $written .= ($address === '' ? '' : Html::row('Address', $address)).'</dl><div class="actions"><a class="button" href="?view=details">'.Html::e(Words::in('Change details')).'</a></div></div>';
        }
        if ($this->isEnabled($session, 'invoice_history')) {
            $written .= $this->invoices($session);
        }

        return Html::page('Your billing', $written, isNarrow: true);
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @param  array<string, array<array-key, mixed>>  $cards
     */
    private function subscriptionBox(Record $session, array $subscription, array $cards): string
    {
        $id = Html::text($subscription, 'id');
        $written = '<div class="box field">';
        foreach (Tree::map($subscription, 'items.data') as $item) {
            $written .= '<p class="total">'.Html::e($this->nameOf($session, $item)).'<br><span class="soft">'.Html::e($this->priceOf(is_array($item) ? Tree::get($item, 'price') : null, Html::number($item, 'quantity'))).'</span></p>';
        }
        $isEnding = Tree::get($subscription, 'cancel_at_period_end') === true || Html::number($subscription, 'cancel_at') > 0;
        $end = Html::number($subscription, 'items.data.0.current_period_end');
        $written .= '<p>'.Html::e(match (true) {
            $isEnding => Words::in('Ends on {date}', ['date' => Html::date(Html::number($subscription, 'cancel_at') ?: $end)]),
            Html::text($subscription, 'status') === 'trialing' => Words::in('Free until {date}', ['date' => Html::date(Html::number($subscription, 'trial_end'))]),
            Html::text($subscription, 'status') === 'active' => Words::in('Renews on {date}', ['date' => Html::date($end)]),
            Html::text($subscription, 'status') === 'paused' => Words::in('Paused since {date}', ['date' => Html::date(Html::number($subscription, 'status_details.paused.transitioned_at'))]),
            default => Words::in('Status').': '.str_replace('_', ' ', Html::text($subscription, 'status')),
        }).'</p>';
        $own = Html::text($subscription, 'default_payment_method');
        if ($own !== '' && isset($cards[$own]) && $this->isEnabled($session, 'payment_method_update')) {
            $written .= '<p class="soft">'.Html::e(Words::language() === 'en' ? 'Paid with '.self::cardName($cards[$own]).', whatever your default payment method is.' : Words::in('Paid with').' '.self::cardName($cards[$own])).'</p>';
        }
        $written .= '<div class="actions">';
        if ($own !== '' && $this->isEnabled($session, 'payment_method_update')) {
            $written .= Html::button('Use my default payment method', 'use-default', ['subscription' => $id]);
        }
        $canChange = Html::text($subscription, 'schedule') === '';
        $coming = $canChange ? null : $this->comingChange($session, Html::text($subscription, 'schedule'));
        if ($coming !== null) {
            $written = str_replace('<div class="actions">', '<p>'.Html::e($coming).'</p><div class="actions">', $written).Html::button('Keep my current plan', 'keep', ['subscription' => $id]);
        }
        $written = str_replace('<div class="actions">', $this->aboutPause($session, $subscription).'<div class="actions">', $written).$this->pauseButtons($session, $subscription);
        $isPaused = Html::text($subscription, 'status') === 'paused';
        if ($this->isEnabled($session, 'subscription_update') && $canChange && ! $isPaused && ! $isEnding && self::whyNoUpdate($subscription) === null) {
            $written .= '<a class="button" href="?view=update&amp;subscription='.$id.'">'.Html::e(Words::in('Change plan')).'</a>';
        }
        if ($this->isEnabled($session, 'subscription_cancel') && ($canChange || $isPaused)) {
            $written .= $isEnding ? Html::button('Do not cancel', 'renew', ['subscription' => $id]) : '<a class="button" href="?view=cancel&amp;subscription='.$id.'">'.Html::e(Words::in('Cancel subscription')).'</a>';
        }

        return "{$written}</div></div>";
    }

    private function invoices(Record $session): string
    {
        $written = '';
        foreach (Tree::map($this->ask($session, 'GET /v1/invoices', ['customer' => $session->text('customer'), 'limit' => 100]), 'data') as $invoice) {
            if (Html::text($invoice, 'hosted_invoice_url') !== '') {
                $written .= '<li class="row"><a href="/i/'.Html::e(Html::text($invoice, 'id')).'">'.Html::e(Html::date(Html::number($invoice, 'created'))).'</a><span>'
                    .Html::e(Html::money(Html::number($invoice, 'total'), Html::text($invoice, 'currency')).', '.(Words::language() === 'en' ? Html::text($invoice, 'status') : Words::in(match (Html::text($invoice, 'status')) {
                        'paid' => 'Paid',
                        'void' => 'Void',
                        default => 'Not paid yet',
                    }))).'</span></li>';
            }
        }

        return '<h2>'.Html::e(Words::in('Invoices')).'</h2><div class="box">'.($written === '' ? '<p class="soft">'.Html::e(Words::in('There is none yet.')).'</p>' : "<ul class=\"rows\">{$written}</ul>").'</div>';
    }

    /** @param  array<array-key, mixed>  $form */
    private function cardPage(Record $session, array $form, ?string $problem): Answer
    {
        $this->ensureEnabled($session, 'payment_method_update');

        return $this->form($session, 'Add a payment method', 'card', Html::problem($problem).'<div>'.Html::card($form).Html::field('Name on the card', 'name', Html::text($form, 'name'), [], false).'</div><p class="soft">'.Html::in('It becomes your default payment method.').'</p>', 'Save');
    }

    /** @param  array<array-key, mixed>  $form */
    private function saveCard(Record $session, array $form): Answer
    {
        $card = CardForm::read($form);
        $setup = $this->ask($session, 'POST /v1/setup_intents', [
            'customer' => $session->text('customer'), 'payment_method' => $card, 'automatic_payment_methods' => ['enabled' => 'true', 'allow_redirects' => 'never'], 'usage' => 'off_session', 'confirm' => 'true',
        ]);
        if (Html::text($setup, 'status') === 'requires_action') {
            return CardForm::approve($card, Words::in('To save it for later payments.'), Html::hidden(['view' => 'card', 'setup' => Html::text($setup, 'id'), 'name' => Html::text($form, 'name')]));
        }

        return $this->useCard($session, $setup, Html::text($form, 'name'));
    }

    /** @param  array<array-key, mixed>  $form */
    private function afterApproval(Record $session, bool $isApproved, array $form): Answer
    {
        $setup = $this->ask($session, 'GET /v1/setup_intents/{id}', [], Html::text($form, 'setup'));
        if (Html::text($setup, 'customer') !== $session->text('customer')) {
            throw new Refused('This card belongs to somebody else.');
        }
        $browser = new BrowserSetup($this->setups, Html::text($setup, 'id'));
        if (! $isApproved) {
            $browser->failsAuthentication();

            throw new Refused('We could not authenticate your card. Try again, or use another one.');
        }
        $browser->completesAuthentication();

        return $this->useCard($session, $setup, Html::text($form, 'name'));
    }

    /** @param  array<array-key, mixed>  $setup */
    private function useCard(Record $session, array $setup, string $name): Answer
    {
        $card = Html::text($setup, 'payment_method');
        if ($name !== '') {
            $this->ask($session, 'POST /v1/payment_methods/{id}', ['billing_details' => ['name' => $name]], $card);
        }
        $this->ask($session, 'POST /v1/customers/{id}', ['invoice_settings' => ['default_payment_method' => $card]], $session->text('customer') ?? '');

        return $this->finish($session, 'payment_method_update', 'Your payment method was saved.');
    }

    /** @param  array<array-key, mixed>  $form */
    private function detailsPage(Record $session, array $form, ?string $problem): Answer
    {
        $this->ensureEnabled($session, 'customer_update');
        $allowed = Tree::words($this->features($session), 'customer_update.allowed_updates');
        $known = Html::text($form, 'do') === 'details' ? $form : $this->ask($session, 'GET /v1/customers/{id}', [], $session->text('customer') ?? '');
        $written = Html::problem($problem);
        foreach (['name' => 'Name', 'email' => 'Email', 'phone' => 'Phone'] as $field => $name) {
            $written .= in_array($field, $allowed, true) ? Html::field($name, $field, Html::text($known, $field), $field === 'email' ? ['type' => 'email'] : [], $field === 'email') : '';
        }
        $written .= in_array('address', $allowed, true) ? '<h2>'.Html::e(Words::in('Billing address')).'</h2>'.Html::address('address', Tree::map($known, 'address')) : '';
        $written .= in_array('shipping', $allowed, true) ? '<h2>'.Html::e(Words::in('Delivery address')).'</h2>'.Html::field('Name', 'shipping[name]', Html::text($known, 'shipping.name')).Html::address('shipping[address]', Tree::map($known, 'shipping.address')) : '';
        if (in_array('tax_id', $allowed, true)) {
            $written .= '<h2>'.Html::in('Tax IDs').'</h2>';
            foreach ($this->taxIds($session) as $id => $taxId) {
                $written .= '<label class="choice"><input type="checkbox" name="remove_tax[]" value="'.Html::e($id).'"><span>'.Html::e(Words::in('Remove').' '.TaxIdForm::nameOf(Html::text($taxId, 'type')).' '.Html::text($taxId, 'value')).'</span></label>';
            }
            $written .= TaxIdForm::fields(Html::text($form, 'tax_id.type'), Html::text($form, 'tax_id.value'), false);
        }

        return $this->form($session, 'Billing details', 'details', $written, 'Save');
    }

    /** @param  array<array-key, mixed>  $form */
    private function saveDetails(Record $session, array $form): void
    {
        if (in_array('tax_id', Tree::words($this->features($session), 'customer_update.allowed_updates'), true)) {
            $added = TaxIdForm::read(Html::text($form, 'tax_id.type'), Html::text($form, 'tax_id.value'));
            foreach (array_intersect(Tree::words($form, 'remove_tax'), array_keys($this->taxIds($session))) as $id) {
                $this->ask($session, 'DELETE /v1/tax_ids/{id}', [], $id);
            }
            if ($added !== null) {
                $this->ask($session, 'POST /v1/customers/{id}/tax_ids', $added, $session->text('customer') ?? '');
            }
        }
        $new = array_intersect_key($form, array_flip(array_diff(Tree::words($this->features($session), 'customer_update.allowed_updates'), ['tax_id'])));
        if ($new !== []) {
            $this->ask($session, 'POST /v1/customers/{id}', Library::named($new), $session->text('customer') ?? '');
        }
    }

    /** @return array<string, array<array-key, mixed>> By ID. */
    private function taxIds(Record $session): array
    {
        $ids = [];
        foreach (Tree::map($this->ask($session, 'GET /v1/customers/{id}/tax_ids', [], $session->text('customer') ?? ''), 'data') as $one) {
            $ids[Html::text($one, 'id')] = is_array($one) ? $one : [];
        }

        return $ids;
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function cancelPage(Record $session, array $subscription, ?string $problem): Answer
    {
        $this->ensureEnabled($session, 'subscription_cancel');
        $features = Tree::map($this->features($session), 'subscription_cancel');
        $isAtEnd = Html::text($features, 'mode') !== 'immediately' && Html::text($subscription, 'status') !== 'paused'; // A paused one has no period left.
        $written = Html::problem($problem).'<p>'.Html::e($this->namesOf($session, $subscription)).'</p><p>'.($isAtEnd ? Html::e(Words::in('You can use it until {date}.', ['date' => Html::date(Html::number($subscription, 'items.data.0.current_period_end'))])) : Html::e(Words::in('It ends at once.'))).'</p>';
        if (Tree::get($features, 'cancellation_reason.enabled') === true) {
            $written .= '<fieldset><legend>'.Html::e(Words::in('Why are you cancelling?')).' <span class="soft">('.Html::e(Words::in('optional')).')</span></legend>';
            foreach (Tree::words($features, 'cancellation_reason.options') as $reason) {
                $written .= '<label class="choice"><input type="radio" name="feedback" value="'.Html::e($reason).'"><span>'.Html::e(Words::in(self::REASONS[$reason] ?? $reason)).'</span></label>';
            }
            $written .= '</fieldset><div class="field"><label for="comment">'.Html::e(Words::in('Anything else?')).' <span class="soft">('.Html::e(Words::in('optional')).')</span></label><textarea id="comment" name="comment" rows="3"></textarea></div>';
        }
        $offer = $this->offer($session, $subscription);

        return $this->form($session, 'Cancel your subscription', 'cancel', Html::hidden(['subscription' => Html::text($subscription, 'id')]).$written
            .($offer === null ? '' : '<p class="notice">'.Html::e(Words::language() === 'en' ? "Stay, and get {$offer}." : Words::in('Discount').": {$offer}").' <button name="do" value="stay">'.Html::e(Words::in('Keep my subscription')).'</button></p>'), 'Cancel subscription');
    }

    /**
     * Who may pause follows the documentation, and so does what the portal makes of it.
     *
     * @link https://docs.stripe.com/customer-management/pause-subscriptions
     *
     * @param  array<array-key, mixed>  $subscription
     * @return string|null Why this subscription cannot be paused here. Null when it can.
     */
    private static function whyNoPause(array $subscription): ?string
    {
        return match (true) {
            Html::text($subscription, 'status') === 'paused' => 'This subscription is paused already.',
            Html::text($subscription, 'billing_mode.type') !== 'flexible' => 'Only a subscription with billing_mode[type]=flexible can be paused.',
            Html::text($subscription, 'collection_method') !== 'charge_automatically' => 'A subscription with collection_method=send_invoice cannot be paused.',
            ! in_array(Html::text($subscription, 'status'), ['active', 'past_due'], true) => 'Only a subscription that is active or past due can be paused.',
            Tree::get($subscription, 'cancel_at_period_end') === true || Html::number($subscription, 'cancel_at') > 0 => 'This subscription is set to end, so it cannot be paused.',
            Html::text($subscription, 'schedule') !== '' => 'This subscription has a schedule, so it cannot be paused here.',
            default => null,
        };
    }

    /**
     * The one entry in the pause_schedules of its schedule.
     *
     * @param  array<array-key, mixed>  $subscription
     * @return array<array-key, mixed>
     */
    private function plannedPause(Record $session, array $subscription): array
    {
        $schedule = Html::text($subscription, 'schedule');

        return $schedule === '' ? [] : Tree::map($this->ask($session, 'GET /v1/subscription_schedules/{id}', [], $schedule), 'pause_schedules.0');
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function aboutPause(Record $session, array $subscription): string
    {
        $entry = $this->plannedPause($session, $subscription);
        $isPaused = Html::text($subscription, 'status') === 'paused';
        if ($isPaused && Tree::map($subscription, 'pending_update') !== []) {
            return '<p><a href="/i/'.Html::e(Html::text($subscription, 'latest_invoice')).'">'.Html::in('It goes on once this invoice is paid.').'</a></p>';
        }
        $resumesAt = Html::text($entry, 'resume.status.type') === 'scheduled' ? Words::in('Goes on again on {date}.', ['date' => Html::date(Html::number($entry, 'resume.resume_at'))]) : '';
        $pausesAt = Html::text($entry, 'pause.status.type') === 'scheduled' ? Words::in('Pauses on {date}.', ['date' => Html::date(Html::number($entry, 'pause.pause_at'))]) : '';

        return $resumesAt.$pausesAt === '' ? '' : '<p>'.Html::e(trim("{$pausesAt} {$resumesAt}")).'</p>';
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function pauseButtons(Record $session, array $subscription): string
    {
        $id = Html::text($subscription, 'id');

        return match (true) {
            ! $this->isEnabled($session, 'subscription_pause') => '',
            self::whyNoPause($subscription) === null => '<a class="button" href="?view=pause&amp;subscription='.$id.'">'.Html::e(Words::in('Pause subscription')).'</a>',
            self::canResume($subscription) => Html::button('Resume now', 'resume', ['subscription' => $id]),
            Html::text($this->plannedPause($session, $subscription), 'pause.status.type') === 'scheduled' => Html::button('Remove upcoming pause', 'unpause', ['subscription' => $id]),
            default => '',
        };
    }

    /** @param  array<array-key, mixed>  $subscription */
    private static function canResume(array $subscription): bool
    {
        return Html::text($subscription, 'status_details.paused.subscription.type') === 'pause_requested' && Tree::map($subscription, 'pending_update') === [];
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function pausePage(Record $session, array $subscription, ?string $problem): Answer
    {
        $this->ensureEnabled($session, 'subscription_pause');
        $why = self::whyNoPause($subscription);
        if ($why !== null) {
            throw new Refused($why);
        }
        $end = Html::number($subscription, 'items.data.0.current_period_end');
        $written = Html::problem($problem).'<p>'.Html::e($this->namesOf($session, $subscription)).'</p><p>'.Html::e(Words::language() === 'en' ? 'It pauses on '.Html::date($end).', at the end of what you have paid for.' : Words::in('Pauses on {date}.', ['date' => Html::date($end)])).'</p>';
        $durations = $this->durations($session);
        if ($durations === null) {
            $written .= '<p>'.Html::e(Words::in('It stays paused until you resume it.')).'</p>';
        } else {
            $written .= '<fieldset><legend>'.Html::e(Words::in('For how long?')).'</legend>';
            foreach ($durations as $place => [$interval, $count]) {
                $written .= '<label class="choice"><input type="radio" name="duration" value="'.$place.'"'.($place === 0 ? ' checked' : '').'><span>'.Html::e(Words::language() !== 'en' ? '' : ($count === 1 ? "1 {$interval}" : "{$count} {$interval}s")).'</span><span>'.Html::e(Words::in('until {date}', ['date' => Html::date(Price::after($end, $interval, $count))])).'</span></label>';
            }
            $written .= '</fieldset>'.'<p class="soft">'.Html::in('On that day we charge your default payment method, and your subscription goes on.').'</p>';
        }

        return $this->form($session, 'Pause your subscription', 'pause', Html::hidden(['subscription' => Html::text($subscription, 'id')]).$written, 'Pause subscription');
    }

    /** @return list<array{string, int}>|null What the customer may choose. Null when a pause has no end. */
    private function durations(Record $session): ?array
    {
        $duration = Tree::map($this->features($session), 'subscription_pause.duration');

        return Html::text($duration, 'type') === 'indefinite' ? null : array_values(array_map(fn (mixed $one): array => [Html::text($one, 'interval'), max(1, Html::number($one, 'interval_count'))], Tree::map($duration, 'interval_options')));
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @param  array<array-key, mixed>  $form
     */
    private function pause(Record $session, array $subscription, array $form): Answer
    {
        $this->ensureEnabled($session, 'subscription_pause');
        $why = self::whyNoPause($subscription);
        if ($why !== null) {
            throw new Refused($why);
        }
        $durations = $this->durations($session);
        $resume = [];
        if ($durations !== null) {
            [$interval, $count] = $durations[Html::number($form, 'duration')] ?? throw new Refused('Choose how long it is to be paused.');
            $resume = ['resume' => [
                'resume_at' => ['type' => 'duration', 'duration' => ['interval' => $interval, 'interval_count' => $count]],
                'settings' => ['billing_cycle_anchor' => 'resume_at', 'payment_behavior' => 'resume_on_payment_success', 'proration_behavior' => 'create_prorations'],
            ]];
        }
        $this->ask($session, 'POST /v1/subscription_schedules', ['from_subscription' => Html::text($subscription, 'id'), 'pause_schedules' => [
            ['pause' => ['pause_at' => ['type' => 'timestamp', 'timestamp' => Html::number($subscription, 'items.data.0.current_period_end')]]] + $resume,
        ]]);

        return $this->finish($session, 'subscription_pause', 'Your subscription will be paused.');
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function dropPause(Record $session, array $subscription): Answer
    {
        $this->ensureEnabled($session, 'subscription_pause');
        if (Html::text($this->plannedPause($session, $subscription), 'pause.status.type') !== 'scheduled') {
            throw new Refused('There is no pause to remove.');
        }
        $schedule = Html::text($subscription, 'schedule');
        if (count(Tree::map($this->ask($session, 'GET /v1/subscription_schedules/{id}', [], $schedule), 'phases')) === 1) {
            $this->ask($session, 'POST /v1/subscription_schedules/{id}/release', [], $schedule);
        } else { // Your application planned more with it.
            $this->ask($session, 'POST /v1/subscription_schedules/{id}', ['pause_schedules' => ''], $schedule);
        }

        return $this->home($session, notice: 'Your subscription will not be paused.');
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function resume(Record $session, array $subscription): Answer
    {
        $this->ensureEnabled($session, 'subscription_pause');
        if (! self::canResume($subscription)) {
            throw new Refused('This subscription cannot be resumed here.');
        }
        $id = Html::text($subscription, 'id');
        $key = Html::text($this->plannedPause($session, $subscription), 'key');
        if ($key === '') {
            $this->ask($session, 'POST /v1/subscriptions/{id}/resume', ['payment_behavior' => 'resume_on_payment_success'], $id);
        } else {
            $this->ask($session, 'POST /v1/subscription_schedules/{id}', ['pause_schedules' => [['key' => $key, 'resume' => ['resume_at' => ['type' => 'now'], 'settings' => ['payment_behavior' => 'resume_on_payment_success']]]]], Html::text($subscription, 'schedule'));
        }

        return Html::text($this->subscription($session, ['subscription' => $id]), 'status') === 'paused'
            ? $this->home($session, 'We could not charge your payment method, so your subscription stays paused.')
            : $this->home($session, notice: 'Your subscription goes on.');
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @return list<string>
     */
    private function couponsOf(array $subscription): array
    {
        return array_map(fn (Discount $discount): string => $discount->coupon->id, $this->billing->onAnyAccount(Html::text($subscription, 'id'))->discounts ?? []);
    }

    /**
     * What a flow offers to a customer who wants to cancel. Compared with Stripe's portal on 2026-12-31.
     *
     * @param  array<array-key, mixed>  $subscription
     */
    private function offer(Record $session, array $subscription): ?string
    {
        $coupon = Html::text($session->map('flow'), 'subscription_cancel.retention.coupon_offer.coupon');
        if ($coupon === '' || Html::text($subscription, 'id') !== Html::text($session->map('flow'), 'subscription_cancel.subscription') || in_array($coupon, $this->couponsOf($subscription), true)) {
            return null; // Somebody who took it is not offered it again.
        }
        $found = $this->ask($session, 'GET /v1/coupons/{id}', [], $coupon);

        return Html::text($found, 'percent_off') !== '' ? Html::text($found, 'percent_off').'%'.(Words::language() === 'en' ? ' off' : '') : Html::money(Html::number($found, 'amount_off'), Html::text($found, 'currency')).(Words::language() === 'en' ? ' off' : '');
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function takeOffer(Record $session, array $subscription): Answer
    {
        if ($this->offer($session, $subscription) === null) {
            throw new Refused('There is no offer.');
        }
        $this->ask($session, 'POST /v1/subscriptions/{id}', ['discounts' => [['coupon' => Html::text($session->map('flow'), 'subscription_cancel.retention.coupon_offer.coupon')]]], Html::text($subscription, 'id'));

        return $this->finish($session, 'subscription_cancel', 'Your subscription goes on, for less.');
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function end(array $subscription): int
    {
        return Html::number($subscription, 'items.data.0.current_period_end') ?: Html::number($subscription, 'current_period_end');
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @param  array<array-key, mixed>  $form
     */
    private function cancel(Record $session, array $subscription, array $form): Answer
    {
        $this->ensureEnabled($session, 'subscription_cancel');
        $features = Tree::map($this->features($session), 'subscription_cancel');
        $said = array_filter(['feedback' => Html::text($form, 'feedback'), 'comment' => Html::text($form, 'comment')], fn (string $text): bool => $text !== '');
        $details = $said === [] ? [] : ['cancellation_details' => $said];
        if (Html::text($subscription, 'status') === 'paused') {
            $this->ask($session, 'DELETE /v1/subscriptions/{id}', $details, Html::text($subscription, 'id'));
        } elseif (Html::text($features, 'mode') === 'immediately') {
            $proration = Html::text($features, 'proration_behavior');
            $this->ask($session, 'DELETE /v1/subscriptions/{id}', $details + ($proration === 'none' ? [] : ['prorate' => 'true', 'invoice_now' => 'true']), Html::text($subscription, 'id'));
        } else {
            // Two steps, compared with Stripe's portal on 2026-12-30.
            $isFlexible = Html::text($subscription, 'billing_mode.type') === 'flexible';
            $this->ask($session, 'POST /v1/subscriptions/{id}', $isFlexible ? ['cancel_at' => $this->end($subscription)] : ['cancel_at_period_end' => 'true'], Html::text($subscription, 'id'));
            if ($details !== []) {
                $this->ask($session, 'POST /v1/subscriptions/{id}', $details, Html::text($subscription, 'id'));
            }
        }

        return $this->finish($session, 'subscription_cancel', 'Your subscription was cancelled.');
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @param  array<array-key, mixed>  $form
     */
    private function updatePage(Record $session, array $subscription, array $form, ?string $problem): Answer
    {
        $this->ensureCanUpdate($session, $subscription);
        $allowed = Tree::words($this->features($session), 'subscription_update.default_allowed_updates');
        $now = Html::text($subscription, 'items.data.0.price.id');
        $chosen = Html::text($form, 'price') === '' ? $now : Html::text($form, 'price');
        $written = Html::problem($problem);
        if (in_array('price', $allowed, true)) {
            $written .= '<fieldset><legend>'.Html::e(Words::in('Choose a plan')).'</legend>';
            foreach ($this->offered($session) as $id => [$product, $price]) {
                $written .= '<label class="choice"><input type="radio" name="price" value="'.Html::e($id).'"'.($id === $chosen ? ' checked' : '').'><span>'.Html::e($product).($id === $now ? ' <span class="soft">('.Html::e(Words::in('current')).')</span>' : '').'</span><span>'.Html::e($this->priceOf($price, 1)).'</span></label>';
            }
            $written .= '</fieldset>';
        }
        $quantity = Html::text($form, 'quantity') === '' ? Html::text($subscription, 'items.data.0.quantity') : Html::text($form, 'quantity');
        $written .= in_array('quantity', $allowed, true) ? Html::field('Quantity', 'quantity', $quantity, ['type' => 'number', 'min' => 1]) : '';
        $written .= in_array('promotion_code', $allowed, true) ? Html::field('Promotion code', 'code', Html::text($form, 'code'), ['autocomplete' => 'off'], false) : '';

        return $this->form($session, 'Change your plan', 'review', Html::hidden(['subscription' => Html::text($subscription, 'id')]).$written, 'Continue');
    }

    /**
     * Compared with Stripe's portal on 2026-12-31.
     *
     * @link https://docs.stripe.com/customer-management#limitations
     *
     * @param  array<array-key, mixed>  $subscription
     */
    private static function whyNoUpdate(array $subscription): ?string
    {
        $items = Tree::map($subscription, 'items.data');

        return match (true) {
            count($items) !== 1 => 'The portal cannot change a subscription with several products.',
            Html::text($subscription, 'collection_method') === 'send_invoice' => 'The portal cannot change a subscription that is paid by invoice.',
            Html::text($items[0], 'price.recurring.usage_type') === 'metered' => 'The portal cannot change a subscription that is billed by use.',
            default => null,
        };
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function ensureCanUpdate(Record $session, array $subscription): void
    {
        $this->ensureEnabled($session, 'subscription_update');
        $why = self::whyNoUpdate($subscription);
        if ($why !== null) {
            throw new Refused($why);
        }
    }

    /**
     * Whether the configuration allows this many of a product.
     */
    private function ensureQuantity(Record $session, string $product, int $quantity): void
    {
        $rule = [];
        foreach (Tree::map($this->features($session), 'subscription_update.products') as $one) {
            $rule = Html::text($one, 'product') === $product ? Tree::map(is_array($one) ? $one : [], 'adjustable_quantity') : $rule;
        }
        if (Tree::get($rule, 'enabled') !== true) {
            throw new Refused('The configuration of the portal does not let customers change the quantity of this product.');
        }
        $least = Html::number($rule, 'minimum');
        $most = Html::number($rule, 'maximum');
        if ($quantity < $least || ($most > 0 && $quantity > $most)) {
            throw new Refused($most > 0 ? "Enter a quantity between {$least} and {$most}." : "Enter a quantity of {$least} or more.");
        }
    }

    /**
     * What the customer may choose.
     *
     * @return array<string, array{string, array<array-key, mixed>}> The name of the product and the price, by the ID of the price.
     */
    private function offered(Record $session): array
    {
        $offered = [];
        foreach (Tree::map($this->features($session), 'subscription_update.products') as $product) {
            foreach (Tree::words(is_array($product) ? $product : [], 'prices') as $id) {
                $price = $this->ask($session, 'GET /v1/prices/{id}', [], $id);
                if (Tree::get($price, 'active') === true) {
                    $offered[$id] = [$this->product($session, Html::text($product, 'product')), $price];
                }
            }
        }

        return $offered;
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @param  array<array-key, mixed>  $form
     */
    private function ensureChanged(array $subscription, array $form): void
    {
        $price = Html::text($form, 'price');
        $quantity = Html::text($form, 'quantity');
        if (($price === '' || $price === Html::text($subscription, 'items.data.0.price.id')) && ($quantity === '' || $quantity === Html::text($subscription, 'items.data.0.quantity'))) {
            throw new Refused('Choose something else than what you have now.');
        }
    }

    /**
     * What the customer agrees to, with what it costs.
     *
     * @param  array<array-key, mixed>  $subscription
     */
    private function confirmPage(Record $session, array $subscription, string $price, string $quantity, ?string $problem, string $code = ''): Answer
    {
        $this->ensureCanUpdate($session, $subscription);
        $change = $this->change($session, $subscription, $price, $quantity, $code);
        $isLater = $this->waits($session, $subscription, $change);
        $item = Tree::map($change, 'items.0');
        $found = $this->ask($session, 'GET /v1/prices/{id}', [], Html::text($item, 'price'));
        $written = Html::problem($problem).'<dl>'.Html::row('Now', $this->namesOf($session, $subscription).', '.$this->priceOf(Tree::get($subscription, 'items.data.0.price'), Html::number($subscription, 'items.data.0.quantity')))
            .Html::row($isLater ? Words::in('From {date}', ['date' => Html::date(Html::number($subscription, 'items.data.0.current_period_end'))]) : 'From now on', $this->product($session, Html::text($found, 'product')).', '.$this->priceOf($found, Html::number($item, 'quantity')));
        try {
            $preview = $isLater ? ['amount_due' => 0, 'currency' => Html::text($found, 'currency')] : $this->ask($session, 'POST /v1/invoices/create_preview', [
                'customer' => $session->text('customer'), 'subscription' => Html::text($subscription, 'id'), 'subscription_details' => array_intersect_key($change, ['items' => 1, 'proration_behavior' => 1, 'billing_cycle_anchor' => 1, 'trial_end' => 1]),
                ...(isset($change['discounts']) ? ['discounts' => $change['discounts']] : []),
            ]);
            $isNow = $isLater || ($change['proration_behavior'] ?? null) === 'always_invoice' || isset($change['billing_cycle_anchor']) || isset($change['trial_end']);
            $written .= Html::row($isNow ? 'To pay now' : 'Your next invoice', Html::money(Html::number($preview, 'amount_due'), Html::text($preview, 'currency')), true);
        } catch (StripeFakeException|StripeError) {
            // Without a sum, because the fake cannot preview this change.
        }

        return $this->form($session, 'Confirm the change', 'confirm', Html::hidden(['subscription' => Html::text($subscription, 'id'), 'price' => $price, 'quantity' => $quantity, 'code' => $code]).$written.'</dl>', 'Confirm');
    }

    /**
     * What the change sends to Stripe.
     *
     * @param  array<array-key, mixed>  $subscription
     * @return array<string, mixed>
     */
    private function change(Record $session, array $subscription, string $price, string $quantity, string $code = ''): array
    {
        $features = Tree::map($this->features($session), 'subscription_update');
        $flow = Tree::map($session->map('flow'), 'subscription_update_confirm');
        $isFromFlow = $price === '' && $quantity === '' && Html::text($flow, 'subscription') === Html::text($subscription, 'id');
        $old = Html::text($subscription, 'items.data.0.price.id');
        if ($isFromFlow) {
            [$price, $quantity] = [Html::text($flow, 'items.0.price'), Html::text($flow, 'items.0.quantity')];
        }
        $price = $price === '' ? $old : $price;
        if ($price !== $old && ! isset($this->offered($session)[$price])) {
            throw new Refused("The configuration of the portal does not offer the price {$price}.");
        }
        foreach (['price' => $price !== $old, 'quantity' => $quantity !== '' && $quantity !== Html::text($subscription, 'items.data.0.quantity')] as $what => $isChanged) {
            if ($isChanged && ! $isFromFlow && ! in_array($what, Tree::words($features, 'default_allowed_updates'), true)) {
                throw new Refused("The configuration of the portal does not let customers change the {$what}.");
            }
        }
        if ($quantity !== '' && preg_match('/^[1-9]\d{0,8}$/', $quantity) !== 1) {
            throw new Refused('Type a quantity of 1 or more.');
        }
        if (! $isFromFlow && $quantity !== '' && $quantity !== Html::text($subscription, 'items.data.0.quantity')) {
            $this->ensureQuantity($session, Html::text($this->ask($session, 'GET /v1/prices/{id}', [], $price), 'product'), (int) $quantity);
        }
        $promotion = $code === '' ? null : $this->promotion($session, $code);
        $isTrial = Html::text($subscription, 'status') === 'trialing';
        $count = $quantity === '' ? Html::text($subscription, 'items.data.0.quantity') : $quantity;

        return [
            'items' => [['id' => Html::text($subscription, 'items.data.0.id'), 'price' => $price, ...($count === '' ? [] : ['quantity' => $count])]],
            'proration_behavior' => Html::text($features, 'proration_behavior') ?: 'none',
            ...(Html::text($features, 'billing_cycle_anchor') === 'now' ? ['billing_cycle_anchor' => 'now'] : []),
            ...($isTrial && Html::text($features, 'trial_update_behavior') !== 'continue_trial' ? ['trial_end' => 'now'] : []),
            ...($promotion === null ? [] : ['discounts' => [['promotion_code' => $promotion]]]),
            ...($isFromFlow && Tree::map($flow, 'discounts') !== [] ? ['discounts' => array_map(fn (mixed $one): array => array_filter(is_array($one) ? $one : []), Tree::map($flow, 'discounts'))] : []),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $subscription
     * @param  array<array-key, mixed>  $form
     */
    private function update(Record $session, array $subscription, array $form): Answer
    {
        $this->ensureCanUpdate($session, $subscription);
        $change = $this->change($session, $subscription, Html::text($form, 'price'), Html::text($form, 'quantity'), Html::text($form, 'code'));
        if ($this->waits($session, $subscription, $change)) {
            $this->schedule($session, $subscription, $change);
        } else {
            $this->ask($session, 'POST /v1/subscriptions/{id}', $change, Html::text($subscription, 'id'));
        }

        return $this->finish($session, Html::text($session->map('flow'), 'type') === 'subscription_update' ? 'subscription_update' : 'subscription_update_confirm', 'Your subscription was changed.');
    }

    private function promotion(Record $session, string $code): string
    {
        if (! in_array('promotion_code', Tree::words($this->features($session), 'subscription_update.default_allowed_updates'), true)) {
            throw new Refused('The configuration of the portal does not let customers use promotion codes.');
        }
        $found = Html::text($this->ask($session, 'GET /v1/promotion_codes', ['code' => $code, 'active' => 'true', 'limit' => 1]), 'data.0.id');

        return $found !== '' ? $found : throw new Refused(Words::in('The promotion code {code} does not exist or has ended.', ['code' => $code]));
    }

    /**
     * Whether the configuration keeps this change until the end of the period.
     *
     * @link https://docs.stripe.com/api/customer_portal/configurations/object#portal_configuration_object-features-subscription_update-schedule_at_period_end-conditions-type
     *
     * @param  array<array-key, mixed>  $subscription
     * @param  array<string, mixed>  $change
     */
    private function waits(Record $session, array $subscription, array $change): bool
    {
        $old = Tree::map($subscription, 'items.data.0.price');
        $new = $this->ask($session, 'GET /v1/prices/{id}', [], Html::text($change, 'items.0.price'));
        $count = fn (mixed $of, string $path): int => max(1, Html::number($of, $path));
        $days = fn (array $price): int => ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 365][Html::text($price, 'recurring.interval')] * $count($price, 'recurring.interval_count');
        foreach (Tree::map($this->features($session), 'subscription_update.schedule_at_period_end.conditions') as $condition) {
            $isMet = match (Html::text($condition, 'type')) {
                'decreasing_item_amount' => Html::number($new, 'unit_amount') * $count($change, 'items.0.quantity') < Html::number($old, 'unit_amount') * $count($subscription, 'items.data.0.quantity'),
                'shortening_interval' => $days($new) < $days($old),
                default => false,
            };
            if ($isMet) {
                return true;
            }
        }

        return false;
    }

    /**
     * Stripe's portal makes a schedule then.
     *
     * @link https://docs.stripe.com/customer-management/configure-portal#downgrades
     *
     * @param  array<array-key, mixed>  $subscription
     * @param  array<string, mixed>  $change
     */
    private function schedule(Record $session, array $subscription, array $change): void
    {
        $schedule = $this->ask($session, 'POST /v1/subscription_schedules', ['from_subscription' => Html::text($subscription, 'id')]);
        $first = Tree::map($schedule, 'phases.0');
        $ids = fn (mixed $given, string $list): array => array_values(array_map(fn (mixed $one): string => is_string($one) ? $one : Html::text($one, 'id'), Tree::map(is_array($given) ? $given : [], $list)));
        $discounts = fn (mixed $given): array => array_values(array_map(fn (mixed $one): array => array_filter(is_array($one) ? $one : []), Tree::map(is_array($given) ? $given : [], 'discounts')));
        $item = Tree::map($first, 'items.0');
        // The new plan keeps the discounts and the tax of the old one. Compared with Stripe's portal on 2026-12-31.
        $kept = array_filter(['discounts' => $discounts($first), 'default_tax_rates' => $ids($first, 'default_tax_rates')]);
        $keptOfItem = array_filter(['discounts' => $discounts($item), 'tax_rates' => $ids($item, 'tax_rates')]);
        $items = fn (mixed $given): array => [array_filter(['price' => Html::text($given, 'items.0.price'), 'quantity' => Html::text($given, 'items.0.quantity')], fn (string $text): bool => $text !== '') + $keptOfItem];
        $this->ask($session, 'POST /v1/subscription_schedules/{id}', ['end_behavior' => 'release', 'phases' => [
            ['items' => $items($first), ...$kept, 'start_date' => Html::number($first, 'start_date'), 'end_date' => Html::number($first, 'end_date')],
            ['items' => $items($change), ...$kept, ...(isset($change['discounts']) ? ['discounts' => $change['discounts']] : [])],
        ]], Html::text($schedule, 'id'));
        // The second phase ends as it begins, so the schedule lets go of the subscription at once. Compared with Stripe's portal on 2026-12-30.
        $made = $this->library->onAnyAccount('subscription_schedule', Html::text($schedule, 'id'));
        if ($made !== null && is_array($phases = $made->values['phases'] ?? null) && is_array($phases[1] ?? null)) {
            $phases[1]['end_date'] = $phases[1]['start_date'] ?? null;
            $made->values['phases'] = $phases;
        }
    }

    /** What changes at the end of the period, or null when no schedule of the portal says so. */
    private function comingChange(Record $session, string $schedule): ?string
    {
        if ($schedule === '') {
            return null;
        }
        $phases = Tree::map($this->ask($session, 'GET /v1/subscription_schedules/{id}', [], $schedule), 'phases');
        if (count($phases) !== 2) {
            return null;
        }
        $price = $this->ask($session, 'GET /v1/prices/{id}', [], Html::text($phases[1] ?? null, 'items.0.price'));

        return (Words::language() === 'en' ? 'Changes to ' : '').$this->product($session, Html::text($price, 'product')).', '.$this->priceOf($price, Html::number($phases[1] ?? null, 'items.0.quantity')).', '.(Words::language() === 'en' ? 'on '.Html::date(Html::number($phases[1] ?? null, 'start_date')).'.' : Words::in('From {date}', ['date' => Html::date(Html::number($phases[1] ?? null, 'start_date'))]));
    }

    /** After what a flow was for, the customer goes where the application wants them. */
    private function finish(Record $session, string $type, string $notice): Answer
    {
        $flow = $session->map('flow');
        if (Html::text($flow, 'type') !== $type) {
            return $this->home($session, notice: $notice);
        }

        return match (Html::text($flow, 'after_completion.type')) {
            'redirect' => Html::go(Html::text($flow, 'after_completion.redirect.return_url')),
            'portal_homepage' => Html::go($this->path($session).'?view=home'),
            default => Html::go($this->path($session).'?view=done'),
        };
    }

    private function done(Record $session): Answer
    {
        $own = Html::text($session->map('flow'), 'after_completion.hosted_confirmation.custom_message');

        return Html::say('Done', $own === '' ? 'Your change was saved.' : $own, $this->returnTo($session), 'Go back');
    }

    private function form(Record $session, string $title, string $do, string $fields, string $button): Answer
    {
        $isFlow = Html::text($session->map('flow'), 'type') !== '';
        $return = $this->returnTo($session);
        $back = $isFlow ? ($return !== null && Html::opens($return) ? '<p><a href="'.Html::e($return).'">'.Html::e(Words::in('Back')).'</a></p>' : '') : '<p><a href="?view=home">'.Html::e(Words::in('Back')).'</a></p>';

        return Html::page($title, "{$back}<div class=\"box\"><h1>".Html::e(Words::in($title)).'</h1><form method="post" action="'.$this->path($session).'">'.Html::hidden(['view' => $do === 'review' ? 'update' : $do])."{$fields}<button class=\"main wide\" name=\"do\" value=\"{$do}\">".Html::e(Words::in($button)).'</button></form></div>', isNarrow: true);
    }

    private function top(Record $session): string
    {
        $return = $this->returnTo($session);
        $headline = Html::text($this->configuration($session)->map('business_profile'), 'headline');

        return ($return !== null && Html::opens($return) ? '<p><a href="'.Html::e($return).'">'.Html::e(Words::in('Back')).'</a></p>' : '').'<h1>'.Html::e($headline === '' ? Words::in('Your billing') : $headline).'</h1>';
    }

    private function returnTo(Record $session): ?string
    {
        return $session->text('return_url') ?? $this->configuration($session)->text('default_return_url');
    }

    private function path(Record $session): string
    {
        return (string) parse_url($session->text('url') ?? '', PHP_URL_PATH);
    }

    private function configuration(Record $session): Record
    {
        return $this->library->record('billing_portal.configuration', $session->text('configuration') ?? '', $session->account) ?? throw new Refused('The configuration of this portal is gone.');
    }

    /** @return array<array-key, mixed> */
    private function features(Record $session): array
    {
        $configuration = $this->configuration($session);

        return Tree::set($configuration->map('features'), 'subscription_update.products', $configuration->values['features.subscription_update.products'] ?? []);
    }

    private function isEnabled(Record $session, string $feature): bool
    {
        return Tree::get($this->features($session), "{$feature}.enabled") === true;
    }

    private function ensureEnabled(Record $session, string $feature): void
    {
        if (! $this->isEnabled($session, $feature)) {
            throw new Refused("The configuration of the portal does not have {$feature}. Turn it on with features[{$feature}][enabled] of /v1/billing_portal/configurations.");
        }
    }

    /** @return list<array<array-key, mixed>> */
    private function subscriptions(Record $session): array
    {
        return array_values(array_filter(
            Tree::map($this->ask($session, 'GET /v1/subscriptions', ['customer' => $session->text('customer'), 'limit' => 100]), 'data'),
            fn (mixed $one): bool => is_array($one) && ! in_array($one['status'] ?? '', ['incomplete', 'incomplete_expired', 'canceled'], true),
        ));
    }

    /**
     * @param  array<array-key, mixed>  $given
     * @return array<array-key, mixed>
     */
    private function subscription(Record $session, array $given): array
    {
        foreach ($this->subscriptions($session) as $one) {
            if ($one['id'] === Html::text($given, 'subscription')) {
                return $one;
            }
        }

        throw new Refused('This customer has no such subscription, or it has ended.');
    }

    /** @return array<string, array<array-key, mixed>> By ID. */
    private function cards(Record $session): array
    {
        $cards = [];
        foreach (Tree::map($this->ask($session, 'GET /v1/customers/{id}/payment_methods', ['limit' => 100], $session->text('customer') ?? ''), 'data') as $card) {
            $cards[Html::text($card, 'id')] = is_array($card) ? $card : [];
        }

        return $cards;
    }

    /**
     * @param  array<array-key, mixed>  $form
     * @return array<array-key, mixed>
     */
    private function ownCard(Record $session, array $form): array
    {
        return $this->cards($session)[Html::text($form, 'card')] ?? throw new Refused('This customer has no such payment method.');
    }

    /** @param  array<array-key, mixed>  $card */
    private static function cardName(array $card): string
    {
        $type = Html::text($card, 'type');
        $last4 = Html::text($card, "{$type}.last4");
        $name = $type === 'card' ? ucfirst(Html::text($card, 'card.brand')) : CardForm::nameOf($type);

        return $last4 === '' ? $name : Words::in('{name} ending in {digits}', ['name' => $name, 'digits' => $last4]);
    }

    /** @param  array<array-key, mixed>  $subscription */
    private function namesOf(Record $session, array $subscription): string
    {
        return implode(Words::language() === 'en' ? ' and ' : ', ', array_map(fn (mixed $item): string => $this->nameOf($session, $item), Tree::map($subscription, 'items.data')));
    }

    private function nameOf(Record $session, mixed $item): string
    {
        return $this->product($session, Html::text($item, 'price.product'));
    }

    private function product(Record $session, string $id): string
    {
        try {
            return Html::text($this->ask($session, 'GET /v1/products/{id}', [], $id), 'name');
        } catch (StripeError) {
            return $id; // It was deleted.
        }
    }

    private function priceOf(mixed $price, int $quantity): string
    {
        $currency = Html::text($price, 'currency');
        $interval = Html::interval(is_array($price) ? $price['recurring'] ?? null : null);
        if (Html::text($price, 'unit_amount') === '') {
            return Words::language() === 'en' ? "Billed {$interval}" : "{$interval}, ".Words::in('by usage');
        }

        $written = Html::money(Html::number($price, 'unit_amount') * max(1, $quantity), $currency)." {$interval}";

        return $quantity > 1 ? Words::in('{price} for {count}', ['price' => $written, 'count' => $quantity]) : $written;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function ask(Record $session, string $endpoint, array $params = [], string $id = ''): array
    {
        return $this->inside->call($endpoint, $params, $session->account, ApiVersion::newest(), $id);
    }
}
