<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Pages;

use Closure;
use JonoBuilds\StripeFake\Accounts;
use JonoBuilds\StripeFake\Billing;
use JonoBuilds\StripeFake\Browser;
use JonoBuilds\StripeFake\BrowserSetup;
use JonoBuilds\StripeFake\Checkout;
use JonoBuilds\StripeFake\Clock;
use JonoBuilds\StripeFake\Events;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\ExchangeRates;
use JonoBuilds\StripeFake\Inside;
use JonoBuilds\StripeFake\Library;
use JonoBuilds\StripeFake\Mandates;
use JonoBuilds\StripeFake\Onboarding;
use JonoBuilds\StripeFake\PageAddresses;
use JonoBuilds\StripeFake\PaymentIntent;
use JonoBuilds\StripeFake\PaymentIntents;
use JonoBuilds\StripeFake\PaymentLinks;
use JonoBuilds\StripeFake\Record;
use JonoBuilds\StripeFake\RedirectMethods;
use JonoBuilds\StripeFake\Server\Answer;
use JonoBuilds\StripeFake\Server\Asked;
use JonoBuilds\StripeFake\Server\Webhooks;
use JonoBuilds\StripeFake\SetupIntent;
use JonoBuilds\StripeFake\SetupIntents;
use JonoBuilds\StripeFake\StripeError;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\ThreeDSecureAuthentications;

/**
 * The pages that a person can open in a browser, for the local server. PageAddresses says where.
 *
 * @internal
 */
final readonly class Pages
{
    private const SHOWN = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'pdf' => 'application/pdf'];

    private BankScreen $banks;

    private CheckoutScreen $checkoutScreen;

    private DashboardScreen $dashboard;

    private InvoiceScreen $invoices;

    private OnboardingScreen $onboarding;

    private PortalScreen $portal;

    public function __construct(
        private Library $library,
        private Billing $billing,
        private Checkout $checkout,
        private PaymentLinks $links,
        private PaymentIntents $payments,
        private SetupIntents $setups,
        private Events $events,
        private Inside $inside,
        Onboarding $onboarding,
        Accounts $accounts,
        ExchangeRates $rates,
        private Mandates $mandates,
        private ThreeDSecureAuthentications $authentications,
    ) {
        $this->banks = new BankScreen($inside);
        $this->dashboard = new DashboardScreen($library, $accounts, $inside, $events, $rates);
        $this->checkoutScreen = new CheckoutScreen($library, $checkout);
        $this->invoices = new InvoiceScreen($library, $payments);
        $this->onboarding = new OnboardingScreen($onboarding);
        $this->portal = new PortalScreen($library, $inside, $setups, $billing);
    }

    /**
     * What answers at a path, or null when this fake has no such object. The IDs in the paths are random, so nobody finds the page of another key.
     *
     * @return (Closure(string, array<array-key, mixed>, array<array-key, mixed>): Answer)|null With the method, the query and the form.
     */
    public function at(string $path): ?Closure
    {
        if (preg_match('#^/c/pay/([^/]+)(/thanks)?$#', $path, $match) === 1) {
            $session = $this->library->onAnyAccount('checkout.session', $match[1]);

            return $session === null ? null : fn (string $method, array $query, array $form): Answer => isset($match[2]) ? $this->checkoutScreen->thanks($session) : $this->checkoutScreen->answer($session, $method, $form);
        }
        if (preg_match('#^/i/([^/]+)$#', $path, $match) === 1) {
            $invoice = $this->billing->invoiceAnywhere($match[1]);

            return $invoice === null ? null : fn (string $method, array $query, array $form): Answer => $this->invoices->answer($invoice, $method, $form);
        }
        if (preg_match('#^/invoice/([^/]+)/pdf$#', $path, $match) === 1) {
            $invoice = $this->billing->invoiceAnywhere($match[1]);

            return $invoice === null ? null : fn (): Answer => $this->invoices->file($invoice);
        }
        if (preg_match('#^/credit_notes/([^/]+)/pdf$#', $path, $match) === 1) {
            $note = $this->library->onAnyAccount('credit_note', $match[1]);

            return $note === null ? null : fn (): Answer => $this->invoices->creditNote($note);
        }
        if (preg_match('#^/receipts/payment/([^/]+)$#', $path, $match) === 1) {
            $payment = $this->payments->withChargeAnywhere($match[1]);

            return $payment === null ? null : fn (): Answer => $this->invoices->receipt($payment, $match[1]);
        }
        if (preg_match('#^/setup/c/([^/]+)/([^/]+)$#', $path, $match) === 1) {
            $link = $this->library->onAnyAccount('account_link', $match[2]);

            return $link === null || $link->text('account') !== $match[1] ? null : fn (string $method, array $query, array $form): Answer => match (true) {
                $link->text('type') === 'account_dashboard' => $this->dashboard->express($link, $method, $query, $form),
                $link->is('is_framed') => Html::inFrame($this->onboarding->answer($link, $method, $form)),
                default => $this->onboarding->answer($link, $method, $form),
            };
        }
        if (preg_match('#^/express/([^/]+)/([^/]+)$#', $path, $match) === 1) {
            $link = $this->library->onAnyAccount('login_link', $match[2]);

            return $link === null || $link->text('account') !== $match[1] ? null : fn (string $method, array $query, array $form): Answer => $this->dashboard->express($link, $method, $query, $form);
        }
        if (preg_match('#^/connect/([^/]+)/([^/]+)$#', $path, $match) === 1) {
            $session = $this->library->onAnyAccount('account_session', $match[1]);

            return $session === null || ! in_array($match[2], DashboardScreen::COMPONENTS, true) ? null : fn (string $method, array $query, array $form): Answer => $this->dashboard->component($session, $match[2], $method, $query, $form);
        }
        if (preg_match('#^/(authenticate|fingerprint)/(tdsa_[^/]+)$#', $path, $match) === 1) {
            $one = $this->library->onAnyAccount(ThreeDSecureAuthentications::KIND, $match[2]);

            return $one === null ? null : fn (string $method, array $query, array $form): Answer => $match[1] === 'fingerprint' ? new Answer(200, '<!doctype html><title>3D Secure</title>', ['Content-Type' => 'text/html; charset=utf-8']) : $this->challenge($one, $method, $form);
        }
        if (preg_match('#^/authenticate/([^/]+)$#', $path, $match) === 1) {
            $one = $this->payments->onAnyAccount($match[1]) ?? $this->setups->onAnyAccount($match[1]);

            return $one === null ? null : fn (string $method, array $query, array $form): Answer => $this->authenticate($one, $method, $form);
        }
        if (preg_match('#^/microdeposits/([^/]+)$#', $path, $match) === 1) {
            $one = $this->payments->onAnyAccount($match[1]) ?? $this->setups->onAnyAccount($match[1]);

            return $one === null ? null : fn (string $method, array $query, array $form): Answer => $this->banks->microdeposits($one, $method, $form, $this->events->version());
        }
        if (preg_match('#^/bank_transfers/([^/]+)$#', $path, $match) === 1) {
            $payment = $this->payments->onAnyAccount($match[1]);

            return $payment === null ? null : fn (string $method, array $query, array $form): Answer => $this->banks->transfer($payment, $method, $form, $this->events->version());
        }
        if (preg_match('#^/mandates/([^/]+)$#', $path, $match) === 1) {
            $mandate = $this->mandates->onAnyAccount($match[1]);

            return $mandate === null ? null : fn (): Answer => $this->banks->mandate($mandate);
        }
        if (str_starts_with($path, '/b/')) {
            $link = $this->withAddress('payment_link', 'url', 'https://buy.stripe.com/'.substr($path, 3));

            return $link === null ? null : fn (): Answer => $this->openLink($link->id);
        }
        if (str_starts_with($path, '/links/')) {
            $link = $this->withAddress('file_link', 'url', "https://files.stripe.com{$path}");
            $ends = $link?->number('expires_at') ?? 0;

            return $link === null || ($ends !== 0 && $ends <= Clock::now()) ? null : fn (): Answer => $this->file($link->text('file') ?? '', $link->account);
        }
        $portal = $this->withAddress('billing_portal.session', 'url', "https://billing.stripe.com{$path}");
        if ($portal !== null) {
            return function (string $method, array $query, array $form) use ($portal): Answer {
                // "New portal sessions expire after a 5 minute period. If a customer uses it within that time period, the session expires within 1
                // hour of the most recent activity." https://docs.stripe.com/customer-management
                $used = is_int($portal->values['_used'] ?? null) ? $portal->values['_used'] : null;
                if (Clock::now() > ($used === null ? $portal->created + 300 : $used + 3600)) {
                    return Html::say('This link has expired', 'A session of the customer portal ends after 5 minutes if nobody opens it, and an hour after it was last used. Ask for a new one.', $portal->text('return_url'), 'Go back', status: 410);
                }
                $portal->values = ['_used' => Clock::now()] + $portal->values;

                return $this->portal->answer($portal, $method, $query, $form);
            };
        }
        $login = $this->withAddress('billing_portal.configuration', 'login_page.url', "https://billing.stripe.com{$path}");

        return $login === null ? null : fn (string $method, array $query, array $form): Answer => $this->portal->signIn($login, $method, $form);
    }

    /**
     * The control panel, which is not for customers but for the developer.
     *
     * @param  array<array-key, mixed>  $query
     * @param  list<array{int, int}>  $deeds
     * @param  list<Asked>  $asked
     */
    public function panel(StripeFake $fake, Webhooks $webhooks, string $address, string $path, string $token, array $query = [], array $deeds = [], array $asked = [], string $arrival = 'in_order', bool $isExample = false): PanelScreen
    {
        return new PanelScreen($fake, $this->library, $this->inside, $this->events, $this->payments->confirmations, new PageAddresses($address), $webhooks, $path, $token, $query, $deeds, $asked, $arrival, $isExample);
    }

    /** What is in a file. A browser only shows those that cannot run anything, because the server shares its address with this page. */
    public function file(string $id, ?string $account): Answer
    {
        $file = $this->library->record('file', $id, $account) ?? throw StripeError::noSuch(404, 'file', $id, 'file');
        $content = $file->values['_content'] ?? null;
        if (! is_string($content)) {
            throw new StripeFakeException("The content of the file {$id} was removed.");
        }
        $type = self::SHOWN[$file->text('type') ?? ''] ?? null;
        $name = (string) preg_replace('/[^\w.-]+/', '_', $file->text('filename') ?? $id);

        return new Answer(200, $content, [
            'Content-Type' => $type ?? 'application/octet-stream', 'Content-Disposition' => ($type === null ? 'attachment' : 'inline')."; filename=\"{$name}\"", 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function withAddress(string $kind, string $field, string $address): ?Record
    {
        foreach ($this->library->everywhere($kind) as $record) {
            if (Html::text($record->values, $field) === $address) {
                return $record;
            }
        }

        return null;
    }

    /** Everybody who opens a payment link gets a Checkout Session of their own. */
    private function openLink(string $id): Answer
    {
        try {
            return Html::go('/c/pay/'.$this->links->open($id, $this->events->version()));
        } catch (StripeFakeException|StripeError $problem) {
            return Html::say('This link does not work', $problem->getMessage(), status: 404);
        }
    }

    /**
     * The page of the bank for 3D Secure without a payment, which an application shows in a frame.
     *
     * @link https://docs.stripe.com/payments/3d-secure/standalone-three-d-secure
     *
     * @param  array<array-key, mixed>  $form
     */
    private function challenge(Record $one, string $method, array $form): Answer
    {
        Words::speak('auto');
        if ($one->text('status') !== 'requires_challenge') {
            return Html::inFrame(Html::say('There is nothing to approve', Words::in('The status is {status}.', ['status' => $one->text('status') ?? ''])));
        }
        if ($method !== 'POST') {
            $this->authentications->open($one);

            return Html::inFrame(CardForm::approve('card', ! isset($one->values['amount']) ? '' : Words::in('To pay: {amount}', ['amount' => Html::money($one->number('amount'), $one->text('currency') ?? '')])));
        }
        $isApproved = Html::text($form, 'do') === 'approve';
        $this->authentications->answer($one->id, $isApproved);

        return Html::inFrame(Html::say($isApproved ? 'Approved' : 'Refused', 'Your application learns it from a webhook, or when it looks the payment up.'));
    }

    /**
     * The page of the bank, or of a provider such as Klarna, for a payment that your own page began. It sends the customer back.
     *
     * @link https://docs.stripe.com/payments/3d-secure/authentication-flow#when-to-use-3d-secure
     *
     * @param  array<array-key, mixed>  $form
     */
    private function authenticate(PaymentIntent|SetupIntent $of, string $method, array $form): Answer
    {
        $name = $of instanceof PaymentIntent ? 'payment_intent' : 'setup_intent';
        Words::speak('auto');
        $shown = $of->toArray($this->events->version());
        $type = $of instanceof PaymentIntent ? $this->payments->methodOf($of)?->type() ?? 'card' : $this->setups->typeOf($of);
        $back = Html::text($shown, 'next_action.redirect_to_url.return_url');
        $back = $back === '' ? Html::text($shown, 'next_action.alipay_handle_redirect.return_url') : $back;
        if ($of->status !== 'requires_action' || ($back === '' && ! RedirectMethods::isKnown($type))) {
            return Html::say('There is nothing to approve', Words::in('The status is {status}.', ['status' => $of->status]));
        }
        if ($method !== 'POST') {
            return CardForm::approve(RedirectMethods::isKnown($type) ? $type : 'card', $of instanceof PaymentIntent ? Words::in('To pay: {amount}', ['amount' => Html::money($of->amount, $of->currency)]) : Words::in('To save it for later payments.'), takesMoney: $of instanceof PaymentIntent);
        }
        $browser = $of instanceof PaymentIntent ? new Browser($this->payments, $of->id) : new BrowserSetup($this->setups, $of->id);
        try {
            Html::text($form, 'do') === 'approve' ? $browser->completesAuthentication() : $browser->failsAuthentication();
        } catch (StripeFakeException $problem) {
            return Html::say('This does not work', $problem->getMessage());
        }
        if ($back === '') { // The customer paid in an app or with a code, so there is no page to go back to.
            return Html::say(Html::text($form, 'do') === 'approve' ? 'Approved' : 'Refused', 'Your application learns it from a webhook, or when it looks the payment up.');
        }
        $address = explode('#', $back, 2)[0];
        $fragment = substr($back, strlen($address));

        return Html::go($address.(str_contains($address, '?') ? '&' : '?').http_build_query([
            $name => $of->id, "{$name}_client_secret" => Html::text($shown, 'client_secret'), 'redirect_status' => Html::text($form, 'do') === 'approve' ? 'succeeded' : 'failed',
        ]).$fragment);
    }
}
