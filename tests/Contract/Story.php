<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\CheckoutPage;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\RedirectMethods;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\TestCards;
use JonoBuilds\StripeFake\Tests\OpenApi;
use JonoBuilds\StripeFake\Tests\Version;
use JonoBuilds\StripeFake\WebhookEvent;
use RuntimeException;
use Stripe\ApiResource;
use Stripe\BillingPortal\Session as PortalSession;
use Stripe\Checkout\Session;
use Stripe\Collection;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\RateLimitException;
use Stripe\PaymentIntent;
use Stripe\PaymentLink;
use Stripe\Refund;
use Stripe\SearchResult;
use Stripe\SetupIntent;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * Steps that an application takes, with the whole of every answer. The fake and Stripe have to tell the same story.
 *
 * IDs become the kind of object that they name, and times the hours since the story began, so that two runs can be compared.
 */
final class Story
{
    /** What the fake says in its own words, or what only Stripe knows. */
    private const OWN_WORDS = ['bank_name', 'challenge_url', 'client_secret', 'expires_after', 'fingerprint', 'fingerprinting_url', 'hosted_voucher_url', 'hosted_instructions_url', 'hosted_verification_url', 'mobile_auth_url', 'hosted_invoice_url', 'invoice_pdf', 'invoice_prefix', 'message', 'number', 'pdf', 'receipt_url', 'url'];

    /** What a page or an app shows. */
    private const SHOWN = ['data', 'image_data_url', 'image_url_png', 'image_url_svg', 'native_data', 'native_url', 'order_id', 'payer_id', 'transaction_id'];

    /** What depends on the settings of the account, on the clock of the test or on when Stripe gets round to it. */
    private const LEFT_OUT = [
        'account_country', 'account_name', 'advice_code', 'authorization_code', 'available_on', 'balance_type', 'calculated_statement_descriptor', 'allowed_payment_method_types', 'amount_paid_off_stripe', 'doc_url', 'client_ip', 'size', 'exchange_rate', 'expected_availability_date', 'expected_debit_date', 'financial_addresses', 'fee', 'fee_details', 'managed_payments', 'adaptive_pricing', 'branding_settings', 'net', 'network_transaction_id', 'outcome', 'network_decline_code', 'next_invoice_sequence', 'next_payment_attempt', 'payment_details',
        'payment_method_configuration_details', 'payment_method_options', 'payment_method_type', 'reference', 'reference_status', 'payment_method_types', 'rendering', 'test_clock', 'use_stripe_sdk',
        'last_seen_at', 'serial_number', // Of a reader.
    ];

    /** Stripe writes its events in the version of the account, which names these in another way. */
    private const NAMED_OTHERWISE = ['amount_paid', 'application_fee_amount', 'amount_remaining', 'automatically_finalizes_at', 'charge', 'coupon', 'current_period_end', 'current_period_start', 'discount', 'discounts', 'items', 'paid_out_of_band', 'payment_intent', 'source', 'starting_balance', 'status_details', 'tax', 'total_pretax_credit_amounts', 'total_tax_amounts', 'total_taxes', 'transfer_data'];

    /** Stripe sends these by itself some days before, which the fake only does with a test clock of its own. */
    private const EARLY = ['customer.subscription.trial_will_end', 'invoice.upcoming'];

    public readonly int $start;

    private ?string $clock = null;

    private string $customer = '';

    private bool $followsCharges = false;

    private bool $hasRetries = false;

    /** @var array<string, string> What the answers were about, by ID. */
    private array $met = [];

    private bool $hasTimes = true;

    private bool $hasEvents = true;

    /** The connected account whose events are compared. */
    private ?string $account = null;

    /** @var list<Closure(): mixed> What to remove from Stripe at the end. */
    private array $toRemove = [];

    /** @var array<string, mixed> */
    private array $told = [];

    /** @var list<array{string, array<array-key, mixed>}> Every answer as it came, with its step. */
    public static array $answers = [];

    /** @param  StripeFake|null  $fake  Null for Stripe itself. */
    public function __construct(public readonly StripeClient $stripe, private readonly ?StripeFake $fake)
    {
        $this->start = time();
    }

    /** @return array<string, Closure(self): void> */
    public static function all(): array
    {
        return [...PlanStories::all(), ...InvoiceStories::all(), ...ChargeStories::all(), ...AuthenticationStories::all(), ...LateStories::all(), ...ListStories::all(), ...DiscountStories::all(), ...TaxStories::all(), ...CheckoutStories::all(), ...PauseStories::all(), ...PausingStories::all(), ...CreditStories::all(), ...BillingCreditStories::all(), ...QuoteStories::all(), ...PageStories::all(), ...BrowserStories::all(), ...CurrencyStories::all(), ...ScheduleStories::all(), ...PhasePreviewStories::all(), ...TierStories::all(), ...OtherStories::all(), ...PaymentStories::all(), ...ModeStories::all(), ...SmallAmountStories::all(), ...HoldStories::all(), ...UnpaidStories::all(), ...EndingStories::all(), ...ChangeStories::all(), ...DebitStories::all(), ...AutomaticTaxStories::all(), ...SharedPaymentStories::all(), ...TerminalStories::all(), ...IdentityStories::all(), ...ClimateStories::all(), ...BankConnectionStories::all(), ...AfterPaymentStories::all(), ...PaymentRuleStories::all(), ...MixedIntervalStories::all(), ...SubscriptionDayStories::all(), ...CountryStories::all(), ...InvoiceDetailStories::all(), ...EarlyInvoiceStories::all(), ...CreditAndQuantityStories::all(), ...TrialOfferStories::all(), ...BillingScheduleStories::all(), ...SandboxStories::all(), ...PaymentRecordStories::all(), ...SourceStories::all(), ...SavedCardStories::all(), ...MorePaymentStories::all()];
    }

    /** @return array<string, mixed> The whole story. */
    public static function of(string $name, StripeClient $stripe, ?StripeFake $fake): array
    {
        $story = new self($stripe, $fake);
        self::$answers = [];
        try {
            self::all()[$name]($story);

            return $story->told();
        } finally {
            $story->end();
        }
    }

    /**
     * A customer whose time can pass.
     *
     * @param  bool  $isClockOfBoth  Whether the fake gets a test clock too, which then does everything by itself.
     */
    public function customer(?string $card = 'pm_card_visa', bool $hasClock = false, bool $isClockOfBoth = false): string
    {
        if ($hasClock && ($this->fake === null || $isClockOfBoth)) {
            $this->clock = $this->stripe->testHelpers->testClocks->create(['frozen_time' => $this->start, 'name' => 'stripe-fake contract test'])->id;
        }
        $this->customer = $this->stripe->customers->create(['description' => 'stripe-fake contract test', 'email' => 'sam@example.com', 'name' => 'Sam'] + ($this->clock === null ? [] : ['test_clock' => $this->clock]))->id;
        if ($card !== null) {
            $this->chooseCard($card);
        }

        return $this->customer;
    }

    public function customerId(): string
    {
        return $this->customer;
    }

    /** @param  array<string, mixed>  $params */
    public function coupon(array $params): string
    {
        $id = $this->stripe->coupons->create($params + ['duration' => 'forever', 'name' => 'stripe-fake contract test'])->id;
        $this->met[$id] = 'coupon';
        $this->toRemove[] = fn () => $this->stripe->coupons->delete($id);

        return $id;
    }

    /** @param  array<string, mixed>  $params */
    public function taxRate(array $params = []): string
    {
        $id = $this->stripe->taxRates->create($params + ['display_name' => 'stripe-fake contract test', 'percentage' => 20, 'inclusive' => false])->id;
        $this->met[$id] = 'tax_rate';
        $this->toRemove[] = fn () => $this->stripe->taxRates->update($id, ['active' => false]);

        return $id;
    }

    /**
     * Asks until Stripe has done what it does a moment later. The fake does it at once.
     *
     * @template T
     *
     * @param  Closure(): T  $ask
     * @param  Closure(T): bool  $isReady
     * @return T
     */
    public function soon(Closure $ask, Closure $isReady, int $most = 10): mixed
    {
        for ($tries = 0; $tries < $most; $tries++) {
            $answer = $ask();
            if ($this->fake !== null || $isReady($answer)) {
                break;
            }
            sleep(2);
        }

        return $answer;
    }

    /** Until Stripe has told about what it changes a moment after a request. Otherwise it may tell about the next change together with it. */
    public function pause(): void
    {
        $this->fake ?? sleep(4);
    }

    /** The bank or the provider has given the money back. */
    public function refundArrives(Refund $refund): Refund
    {
        $this->fake?->timePasses('10 seconds');
        $ask = fn (): Refund => $this->stripe->refunds->retrieve($refund->id);
        for ($tries = 0; $this->fake === null && $tries < 30 && $ask()->status === 'pending'; $tries++) {
            sleep(3);
        }
        $this->fake ?? sleep(3); // Until its reference is there.

        return $ask();
    }

    /**
     * A connected account that can take money. Stripe needs a minute to check one, so the sandbox keeps it for the next story.
     *
     * @param  'custom'|'standard'  $type  Only a standard one can take payments of its own in a new account.
     */
    public function seller(string $type = 'custom'): string
    {
        if ($this->fake !== null) {
            return $this->fake->connectAccount(country: 'US')->id;
        }
        $name = "stripe-fake {$type} seller";
        foreach ($this->stripe->accounts->all(['limit' => 100])->autoPagingIterator() as $account) {
            if (($account->metadata['name'] ?? null) === $name && ($type === 'standard' || $account->charges_enabled)) {
                return $account->id;
            }
        }
        $address = ['line1' => 'address_full_match', 'city' => 'Oakland', 'state' => 'CA', 'postal_code' => '94612'];
        $both = ['capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]];
        $account = $this->stripe->accounts->create(['country' => 'US', 'type' => $type, 'metadata' => ['name' => $name]] + ($type === 'standard' ? [] : $both + [
            'business_type' => 'individual',
            'business_profile' => ['mcc' => '5734', 'url' => 'https://accessible.stripe.com'],
            'external_account' => 'btok_us_verified',
            'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'email' => 'jenny@example.com', 'phone' => '0000000000', 'dob' => ['day' => 1, 'month' => 1, 'year' => 1901], 'address' => $address, 'id_number' => '000000000'],
            'tos_acceptance' => ['date' => time(), 'ip' => '8.8.8.8'],
        ]));
        for ($tries = 0; $type === 'custom' && $tries < 60 && ! $account->charges_enabled; $tries++) {
            sleep(5);
            $account = $this->stripe->accounts->retrieve($account->id);
        }

        return $account->id;
    }

    /** What the events at the end are about, when a step made the customer. */
    public function follow(string $customer, ?string $account = null): void
    {
        $this->account = $account;
        $this->customer = $customer;
    }

    /** Until something that Stripe does later has happened, without telling when. The fake does it at once. */
    public function waits(int $seconds): void
    {
        if ($this->fake === null) {
            sleep($seconds);
        }
    }

    /** What Stripe test mode does within seconds takes days in the fake. */
    public function passes(string $time): void
    {
        $this->fake?->timePasses($time);
    }

    /** @param  Closure(): mixed  $remove */
    public function remove(Closure $remove): void
    {
        $this->toRemove[] = $remove;
    }

    /**
     * The customer fills in the page of Checkout. Stripe's own command line tool does it like this in test mode, and only the error is kept.
     *
     * @param  string|null  $card  A test token without "tok_". Null when nothing has to be paid.
     * @param  array<string, mixed>|null  $shipping
     * @param  int|null  $later  What the page says is due on the billing date, when nothing is before that.
     */
    public function completes(string $session, ?string $card = 'visa', ?array $shipping = null, ?int $later = null): void
    {
        $details = ['name' => 'Sam', 'email' => 'sam@example.com', 'address' => ['country' => 'GB', 'postal_code' => 'LS1 1AA']];
        if ($this->fake !== null) {
            $page = $this->fake->checkout($session);
            $card !== null && str_contains($card, 'Declined') ? $page->declines() : $page->completes($card === null ? null : "pm_card_{$card}", $details + ($shipping === null ? [] : ['shipping' => $shipping]));

            return;
        }
        $params = $card === null ? ['customer_data' => ['email' => $details['email'], 'name' => $details['name']]] : ['payment_method' => $this->stripe->paymentMethods->create(['type' => 'card', 'card' => ['token' => "tok_{$card}"], 'billing_details' => $details])->id];
        $params += $shipping === null ? [] : ['shipping' => $shipping];
        $total = $this->stripe->checkout->sessions->retrieve($session)->amount_total;
        if ($total !== null) { // With a promotion code only the page itself knows it in older API versions.
            $summary = $this->stripe->request('get', "/v1/payment_pages/{$session}", [], [])->toArray()['total_summary'] ?? null;
            $total = is_array($summary) ? $summary['due'] ?? $total : $total;
        }
        if ($later !== null) {
            [$total, $params] = [0, $params + ['expected_amount_on_bca' => $later]];
        }
        try {
            $this->stripe->request('post', "/v1/payment_pages/{$session}/confirm", $params + ($total === null ? [] : ['expected_amount' => $total]), []);
        } catch (CardException) {
            // The page shows the error, and the customer can try again.
        }
    }

    /** The customer chooses a bank debit on the page of Checkout. */
    public function completesFromBank(string $session, string $account, ?int $total): void
    {
        if ($this->fake !== null) {
            $this->fake->checkout($session)->completes($account, ['name' => 'Sam', 'email' => 'sam@example.com', 'address' => ['city' => 'city', 'country' => 'GB', 'line1' => 'Test line1', 'postal_code' => 'AB12 3CD']]);

            return;
        }
        $params = ['payment_method' => $this->stripe->paymentMethods->retrieve($account)->id, 'return_url' => 'https://example.com'] + ($total === null ? [] : ['expected_amount' => $total]);
        for ($tries = 0; $tries < 5 && $this->stripe->checkout->sessions->retrieve($session)->status === 'open'; $tries++) {
            try {
                $this->stripe->request('post', "/v1/payment_pages/{$session}/confirm", $params, []);
            } catch (RateLimitException) { // Another part of Stripe has the subscription, and the page tries again.
                sleep(3);
            }
        }
    }

    /** The customer approves or refuses a payment or a setup on the test page of Stripe to which it sends them. */
    public function answersPage(PaymentIntent|SetupIntent $intent, bool $approves = true): void
    {
        if ($this->fake !== null) {
            $browser = $intent instanceof PaymentIntent ? $this->fake->browser($intent->id) : $this->fake->browserSetup($intent->id);
            $approves ? $browser->completesAuthentication() : $browser->failsAuthentication();

            return;
        }
        $action = $intent->next_action?->toArray() ?? [];
        $details = $action[$action['type']];
        $address = (string) ($details['url'] ?? $details['mobile_auth_url'] ?? $details['hosted_instructions_url'] ?? $details['data']);
        if (array_intersect(['klarna', 'pay_by_bank'], $intent->payment_method_types) !== []) { // They have pages of their own.
            self::inBrowser('approve.mjs', $address, $approves ? 'approve' : 'refuse');
        } else {
            $links = self::linksOf($address);
            $scanned = $links['testmode_simulate_scan_url'] ?? $links['testmode_url'] ?? null;
            if (is_string($scanned)) { // The page shows a code to scan first.
                $links = self::linksOf($scanned);
            }
            self::open((string) ($links[$approves ? 'redirect_url_success' : 'redirect_url_failure'] ?? $links[$approves ? 'notify_url_success' : 'notify_url_failure']));
        }
        $service = $intent instanceof PaymentIntent ? $this->stripe->paymentIntents : $this->stripe->setupIntents;
        $this->soon(fn () => $service->retrieve($intent->id), fn ($now): bool => ! in_array($now->status, ['processing', 'requires_action'], true));
        sleep(2); // Until the rest has followed.
    }

    /** The customer approves a payment in an app or pays a voucher. In test mode that happens by itself for some details of the customer. */
    public function paysElsewhere(PaymentIntent $payment, bool $pays = true): void
    {
        if ($this->fake !== null) {
            $pays ? $this->fake->browser($payment->id)->completesAuthentication() : $this->fake->browser($payment->id)->failsAuthentication();

            return;
        }
        for ($tries = 0; $tries < 60 && in_array($this->stripe->paymentIntents->retrieve($payment->id)->status, ['processing', 'requires_action'], true); $tries++) {
            sleep(3);
        }
        sleep(2); // Until the rest has followed.
    }

    /**
     * The customer answers the test page of their bank, in a real browser. This needs the packages of tests/Browser.
     */
    public function authenticates(PaymentIntent|SetupIntent $intent, bool $succeeds = true): void
    {
        if ($this->fake !== null) {
            $browser = $intent instanceof PaymentIntent ? $this->fake->browser($intent->id) : $this->fake->browserSetup($intent->id);
            $succeeds ? $browser->completesAuthentication() : $browser->failsAuthentication();

            return;
        }
        self::inBrowser('authenticate.mjs', (string) $intent->next_action?->redirect_to_url?->url, $succeeds ? 'complete' : 'fail');
        sleep(2); // Until the rest has followed.
    }

    /** The same for 3D Secure without a payment. */
    public function answersBank(string $authentication, string $address, bool $succeeds = true): void
    {
        if ($this->fake !== null) {
            $browser = $this->fake->browserAuthentication($authentication);
            $succeeds ? $browser->completes() : $browser->fails();

            return;
        }
        self::inBrowser('authenticate.mjs', $address, $succeeds ? 'complete' : 'fail');
        sleep(3); // Until the rest has followed.
    }

    /**
     * The customer types one card after the other on the page of Checkout or of a payment link, in a real browser. This needs the packages of tests/Browser.
     *
     * @param  list<array{string, 'complete'|'fail'|null}>  $cards  The numbers, and what the customer answers when their bank asks.
     */
    public function paysOnPage(Session|PaymentLink $of, array $cards): void
    {
        if ($this->fake === null) {
            self::inBrowser('pay.mjs', (string) $of->url, json_encode($cards, JSON_THROW_ON_ERROR));
            sleep(3); // Until the rest has followed.

            return;
        }
        $id = $of instanceof PaymentLink ? $this->fake->openPaymentLink($of->id)->id : $of->id;
        $page = $this->fake->pages()->at("/c/pay/{$id}") ?? throw new RuntimeException("The fake has no page for {$id}.");
        $form = ['way' => 'card', 'expiry' => '12/34', 'cvc' => '123', 'name' => 'Sam', 'email' => 'sam@example.com', 'address' => ['country' => 'IE']];
        foreach ($cards as [$number, $answer]) {
            $page('POST', [], ['do' => 'pay', 'number' => $number] + $form);
            if ($answer !== null) {
                $page('POST', [], ['do' => $answer === 'fail' ? 'refuse' : 'approve', 'method' => (string) TestCards::fromNumber($number)] + $form);
            }
        }
    }

    /**
     * The customer goes through one flow of the customer portal, in a real browser. This needs the packages of tests/Browser.
     *
     * @param  array{feedback?: string, card?: array{string, 'complete'|null}}  $does  The reason for leaving in Stripe's words for the API, or the card.
     */
    public function usesPortal(PortalSession $session, array $does = []): void
    {
        if ($this->fake === null) {
            $words = ['too_expensive' => "It's too expensive"];
            self::inBrowser('portal.mjs', $session->url, json_encode(array_filter(['feedback' => $words[$does['feedback'] ?? ''] ?? null] + $does), JSON_THROW_ON_ERROR));
            sleep(3); // Until the rest has followed.

            return;
        }
        $page = $this->fake->pages()->at((string) parse_url($session->url, PHP_URL_PATH)) ?? throw new RuntimeException('The fake has no page for this session.');
        $page('POST', [], ['do' => str_contains((string) $session->flow?->type, 'cancel') ? 'cancel' : 'confirm', 'subscription' => $session->flow?->subscription_cancel->subscription ?? $session->flow?->subscription_update_confirm?->subscription, 'feedback' => $does['feedback'] ?? '']);
    }

    /** @return array<array-key, mixed> What a test page of Stripe can do. */
    private static function linksOf(string $address): array
    {
        preg_match('/ data-message="([^"]+)"/', self::open($address), $page);

        return (array) json_decode((string) base64_decode($page[1] ?? '', true), true);
    }

    private static function inBrowser(string $script, string $address, string $answer): void
    {
        $command = ['node', dirname(__DIR__).'/Browser/'.$script, $address, $answer];
        exec(implode(' ', array_map(escapeshellarg(...), $command)).' 2>&1', $output, $status);
        if ($status !== 0) {
            throw new RuntimeException('The page could not be answered: '.implode(PHP_EOL, $output));
        }
    }

    /** The customer approves a payment or a setup by blik, Pix or UPI, which Stripe test mode does by itself for the first two. */
    public function approves(PaymentIntent|SetupIntent $intent, string $type): void
    {
        if ($this->fake !== null) {
            $this->answersPage($intent);

            return;
        }
        if ($type === 'upi') {
            $kind = $intent instanceof PaymentIntent ? 'payment' : 'setup';
            preg_match('/ data-message="([^"]+)"/', self::open("https://payments.stripe.com/payment_methods/test_{$kind}?{$kind}_attempt=".($intent->latest_attempt ?? '')), $page);
            self::open((string) ((array) json_decode((string) base64_decode($page[1] ?? '', true), true))['redirect_url_success']);
        }
        $service = $intent instanceof PaymentIntent ? $this->stripe->paymentIntents : $this->stripe->setupIntents;
        $this->soon(fn () => $service->retrieve($intent->id), fn ($now): bool => $now->status !== 'requires_action');
        sleep(2);
    }

    /** Follows a link as far as Stripe goes, and not back to the shop. */
    private static function open(string $url): string
    {
        for ($hops = 0; $hops < 5; $hops++) {
            $curl = curl_init($url);
            curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
            $body = (string) curl_exec($curl);
            $next = (string) curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            if (! str_ends_with((string) parse_url($next, PHP_URL_HOST), '.stripe.com')) {
                return $body;
            }
            $url = $next;
        }

        return '';
    }

    /** Whether the money of a bank debit came. In Stripe test mode that takes some seconds. */
    public function bankAnswers(string $payment, bool $pays = true): void
    {
        if ($this->fake !== null) {
            $pays ? $this->fake->lastPayment($payment)->settles() : $this->fake->lastPayment($payment)->failsToSettle();

            return;
        }
        for ($tries = 0; $tries < 60 && $this->stripe->paymentIntents->retrieve($payment)->status === 'processing'; $tries++) {
            sleep(2);
        }
        sleep(3); // Until the invoice and the subscription have followed.
    }

    /**
     * The customer changes something on the page of Checkout before they pay, as the page itself does it. Kept is whether it was possible.
     *
     * @param  array<string, string|array<string, int|string>>  $change  Such as a promotion_code.
     * @param  Closure(CheckoutPage): void  $inTheFake
     */
    public function changesPage(string $step, string $session, array $change, Closure $inTheFake): void
    {
        try {
            $this->fake === null ? $this->stripe->request('post', "/v1/payment_pages/{$session}", $change, []) : $inTheFake($this->fake->checkout($session));
            $this->told[$step] = 'done';
        } catch (InvalidRequestException|StripeFakeException) {
            $this->told[$step] = 'refused';
        }
    }

    public function entersCode(string $step, string $session, string $code): void
    {
        $this->changesPage($step, $session, ['promotion_code' => $code], fn (CheckoutPage $page) => $page->entersPromotionCode($code));
    }

    public function chooseCard(string $card): string
    {
        $saved = $this->stripe->paymentMethods->attach($card, ['customer' => $this->customer])->id;
        $this->stripe->customers->update($this->customer, ['invoice_settings' => ['default_payment_method' => $saved]]);

        return $saved;
    }

    /** @param  Closure(StripeFake): mixed  $do  What a test says to the fake, and an account of Stripe knows. */
    public function inTheFake(Closure $do): void
    {
        if ($this->fake !== null) {
            $do($this->fake);
        }
    }

    public function isReal(): bool
    {
        return $this->fake === null;
    }

    /** Compares the events of charges too. Stripe adds some details a moment later, and those events are left out. */
    public function followCharges(): void
    {
        $this->followsCharges = true;
    }

    /** One step, and what Stripe answers. */
    public function tell(string $step, Closure $call): mixed
    {
        try {
            $answer = $call();
            $this->told[$step] = $answer instanceof StripeObject ? $this->picture($answer) : $answer;
            if ($this->fake !== null && $answer instanceof ApiResource && $answer->getLastResponse() !== null) {
                self::$answers[] = [$step, (array) $answer->getLastResponse()->json];
            }

            return $answer;
        } catch (ApiErrorException $e) {
            $error = $e->getError()?->toArray() ?? [];
            unset($error['doc_url'], $error['request_log_url'], $error['payment_intent'], $error['payment_method'], $error['source'], $error['setup_intent']);
            $this->told[$step] = ['refused' => $e::class, 'status' => $e->getHttpStatus()] + $this->comparable(array_filter($error, fn (mixed $value): bool => $value !== null));

            return null;
        }
    }

    /** @param  Closure|null  $inTheFake  When something happens in that time. */
    public function daysPass(int $days, string $subscription, ?Closure $inTheFake = null): void
    {
        $this->goTo(fn (int $now): int => $now + $days * 86400, fn (StripeFake $fake) => $inTheFake === null ? $fake->subscription($subscription)->daysPass($days) : $inTheFake($fake->subscription($subscription)));
    }

    /** The time of the customer's test clock. */
    public function now(): int
    {
        return (int) $this->stripe->testHelpers->testClocks->retrieve((string) $this->clock)->frozen_time;
    }

    /** Whatever Stripe does in these days happens by itself. The fake needs a test clock too. */
    public function goesOn(int $days): void
    {
        $this->advance($this->now() + $days * 86400);
    }

    /** Every retry of the next renewal fails too. Stripe chooses when it tries again, so equal events count once. */
    public function retriesFail(string $subscription): void
    {
        $this->hasRetries = true;
        $now = $this->stripe->subscriptions->retrieve($subscription);
        $this->advance((int) ($now->items->data[0]->current_period_end ?? $now->current_period_end) + 16 * 86400);
    }

    /** The period is over, and so is the hour after which Stripe collects the money. */
    public function periodEnds(string $subscription, Closure $inTheFake, int $hoursLater = 2, int $item = 0): void
    {
        $now = $this->stripe->subscriptions->retrieve($subscription);
        $this->goTo(fn (): int => (int) ($now->items->data[$item]->current_period_end ?? $now->current_period_end) + $hoursLater * 3600, fn (StripeFake $fake) => $inTheFake($fake->subscription($subscription)));
    }

    /** The current phase of a schedule is over, and so is the hour after which Stripe collects the money. */
    public function phaseEnds(string $schedule, Closure $inTheFake): void
    {
        $this->timeReaches((int) $this->stripe->subscriptionSchedules->retrieve($schedule)->current_phase?->end_date + 7200, $schedule, $inTheFake);
    }

    public function timeReaches(int $time, string $schedule, Closure $inTheFake): void
    {
        $this->goTo(fn (): int => $time, fn (StripeFake $fake) => $inTheFake($fake->subscriptionSchedule($schedule)));
    }

    /**
     * The whole story, with every event about the customer whatever its order.
     *
     * @return array<string, mixed>
     */
    public function told(): array
    {
        return $this->told + ($this->hasEvents ? ['events' => $this->events()] : []);
    }

    /** Stripe test mode does at once what the fake does when the time comes. */
    public function leavesOutTimes(): void
    {
        $this->hasTimes = false;
    }

    /** How often Stripe tells of a connected account while it looks at one is chance. */
    public function leavesOutEvents(): void
    {
        $this->hasEvents = false;
    }

    /** Deleting a clock deletes its customer. */
    public function end(): void
    {
        if ($this->fake !== null) {
            return;
        }
        // The newest first, because Stripe keeps a location that still has a reader.
        foreach (array_reverse($this->toRemove) as $remove) {
            Scenarios::observe(fn () => [$remove()]);
        }
        if ($this->clock !== null) {
            $this->stripe->testHelpers->testClocks->delete($this->clock);
        } elseif ($this->customer !== '') {
            Scenarios::observe(fn () => [$this->stripe->customers->delete($this->customer)]);
        }
    }

    /** @return array<array-key, mixed> */
    private function picture(StripeObject $object): array
    {
        if (is_string($object->id ?? $object->object ?? null)) {
            $this->met[$object->id ?? $object->object] = (string) ($object->object ?? '');
        }
        if ($object instanceof SearchResult) {
            return ['has_more' => $object->has_more, 'data' => array_map($this->picture(...), $object->data)];
        }
        if ($object instanceof Collection) {
            return ['has_more' => $object->has_more, 'data' => array_map($this->picture(...), $object->data)];
        }
        $kind = (string) ($object->object ?? '');
        $name = $kind !== 'invoiceitem' && ($object->deleted ?? false) === true ? "deleted_{$kind}" : $kind;

        return $this->comparable(OpenApi::has($name) ? (array) OpenApi::documented($object->toArray(), $name) : $object->toArray());
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private function comparable(array $values): array
    {
        $seen = [];
        if (is_string($values['id'] ?? null) && is_string($values['object'] ?? null)) {
            $this->met[$values['id']] ??= $values['object'];
        }
        if (($values['object'] ?? null) === 'tax_rate' && ($values['jurisdiction'] ?? null) === 'United Kingdom') { // Stripe made it, perhaps long ago for another invoice.
            unset($values['created']);
        }
        if (($values['object'] ?? null) === 'price' && ($values['active'] ?? null) === false) { // Stripe uses the one that it made for the same amount on an earlier day.
            $values['created'] = max($this->start, $values['created'] ?? 0);
        }
        if (($values['object'] ?? null) === 'issuing.card') { // Stripe draws these.
            unset($values['cvc'], $values['exp_month'], $values['exp_year'], $values['last4'], $values['number']);
        }
        if (array_key_exists('reason_message', $values)) { // Purchases in test mode were always asked for in the same week of 2026.
            unset($values['requested_at']);
        }
        if (array_key_exists('eta', $values) && array_key_exists('tracking_number', $values)) { // Ends at midnight in California, so the hours differ by the time of day.
            $values['eta'] = is_int($values['eta']) ? 'a time' : $values['eta'];
        }
        if (is_string($values['hosted_regulatory_receipt_url'] ?? null)) {
            $values['hosted_regulatory_receipt_url'] = 'a page';
        }
        if (is_string($values['description'] ?? null)) {
            $values['description'] = preg_replace('/ ibt_\w+$/', ' ibt_id', $values['description']);
        }
        if (is_int($values['expected_arrival_date'] ?? null)) { // The start of a day.
            $values['expected_arrival_date'] = 'a day';
        }
        if (is_string($values['flow_type'] ?? null) && is_string($values['description'] ?? null)) { // The end of a card number, and what it is about. The name of an account is its own.
            $values['description'] = preg_replace(['/^(?!Created from)[^|(]+(?= \(\d{4}\) \| Outbound| \| Received credit)/', '/\(\d{4}\)/', '/_(?=\w*\d)[a-zA-Z0-9]{14,}/'], ['a name', '(last4)', '_id'], $values['description']);
        }
        foreach (['active_features', 'pending_features', 'restricted_features'] as $features) { // Stripe has them in no order.
            if (is_array($values[$features] ?? null)) {
                sort($values[$features]);
            }
        }
        if (($values['object'] ?? null) === 'issuing.token') { // Stripe draws it, sometimes with letters.
            unset($values['last4']);
        }
        if (! $this->hasTimes) {
            unset($values['arrival_date'], $values['created']);
            if (is_array($values['trace_id'] ?? null)) {
                $values['trace_id']['value'] = isset($values['trace_id']['value']) ? 'string' : null;
            }
        }
        if (in_array($values['object'] ?? null, ['account', 'person', 'capability'], true)) {
            $values = self::withoutChance($values);
        }
        if (($values['object'] ?? null) === 'climate.product') { // Stripe changes them, and shows the price in the currency of the account only.
            unset($values['created'], $values['current_prices_per_metric_ton'], $values['metric_tons_available']);
        }
        foreach ($values as $name => $value) {
            if (in_array($name, self::LEFT_OUT, true) || ($name === 'payment_method' && is_array($value))) {
                continue;
            }
            if (in_array($name, self::OWN_WORDS, true) || (in_array($name, self::SHOWN, true) && is_string($value)) || ($name === 'code' && ($values['object'] ?? null) === 'promotion_code')) {
                $seen[$name] = get_debug_type($value);

                continue;
            }
            $seen[$name] = match (true) {
                is_array($value) => $this->comparable($value),
                is_string($value) && str_starts_with($value, 'https://pm-redirects.stripe.com/return/') => 'https://example.com', // Stripe goes there first, and then on to the return_url.
                $name === 'expires_at' && is_int($value) && $value % 86400 === 3 * 3600 => 'midnight in Brazil',
                is_int($value) && $value > 1_000_000_000 => 'hour '.(int) round(($value - $this->start) / 3600),
                $name === 'payment_reference' && is_string($value), $name === 'failure_message' && is_string($value) && isset($values['failure_balance_transaction']) => 'string',
                $name === 'failure_message' && is_string($value) && (RedirectMethods::isKnown($values['payment_method_details']['type'] ?? '') || str_starts_with($values['outcome']['network_status'] ?? '', 'not_sent')) => 'string',
                $name === 'failure_message' && is_string($value) && is_string($values['type'] ?? null) && isset($values[$values['type']]) => 'string', // Of a reader.
                $name === 'description' && is_string($value) && preg_match('/^(Chargeback |Credit for failed refund )/', $value) === 1 => substr($value, 0, 21),
                is_string($value) && preg_match('/^(FinanceReportRun )?frr_\w+\.?/', $value) === 1 => preg_replace('/frr_\w+/', '<frr>', $value),
                $name === 'description' && is_string($value) && str_contains($value, 'arbon removal order by ') => strstr($value, ' climorder_', true),
                $name === 'description' && is_string($value) && preg_match('/^(\d+ × |Trial |Free trial |Unused time|Remaining time|Time on |.* \(tier \d)/iu', $value) === 1 => 'made by Stripe',
                is_string($value) && str_starts_with($value, 'ics_standard_') => '<ics>',
                is_string($value) && preg_match('/^([a-z]+(?:_[a-z]+)*)_(?=[A-Za-z0-9]*[A-Z0-9])[A-Za-z0-9]{8,}$/', $value, $match) === 1 => "<{$match[1]}>",
                is_string($value) && ($this->met[$value] ?? null) === 'coupon' => '<coupon>',
                default => $value,
            };
        }

        return $seen;
    }

    /**
     * Which fields of an account Stripe leaves out when they are null follows from its country, and what it looks at right now is chance.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function withoutChance(array $values): array
    {
        $seen = [];
        foreach ($values as $name => $value) {
            if ($name === 'pending_verification' || $name === 'details' || $name === 'bacs_debit_payments' || ($value === false && in_array($name, ['id_number_provided', 'ssn_last_4_provided', 'vat_id_provided'], true)) || $value === null || $value === '') {
                continue;
            }
            $isList = is_array($value) && array_is_list($value) && $value !== [] && is_string($value[0]);
            if ($isList) { // Which name the ID of a person, and are in the order of these.
                $value = preg_replace('/^person_\w+/', 'person', $value);
                sort($value);
            }
            $value = is_array($value) && ! $isList ? self::withoutChance($value) : $value;
            if ($value !== [] || $name === 'metadata' || str_ends_with((string) $name, '_due')) {
                $seen[$name] = $value;
            }
        }

        return $seen;
    }

    /** @param  Closure(int): int  $time  Given the time now. */
    private function goTo(Closure $time, Closure $inTheFake): void
    {
        if ($this->fake !== null) {
            $inTheFake($this->fake);

            return;
        }
        $this->advance($time($this->now()));
    }

    private function advance(int $time): void
    {
        $clocks = $this->stripe->testHelpers->testClocks;
        $clocks->advance((string) $this->clock, ['frozen_time' => $time]);
        for ($try = 0; $try < 600; $try++) {
            $this->fake ?? sleep(1);
            if ($clocks->retrieve((string) $this->clock)->status === 'ready') {
                return;
            }
        }

        throw new RuntimeException('The test clock took too long.');
    }

    /** @return list<array{string, string|null, list<int|string>}> */
    private function events(): array
    {
        if ($this->fake !== null) {
            // Stripe lists those of a connected account only there.
            $events = array_filter($this->fake->events(), fn (WebhookEvent $event): bool => $event->account === $this->account);

            return $this->about(array_map(fn (WebhookEvent $event): Event => Event::constructFrom((array) json_decode($event->payload, true)), $events));
        }
        // Events can take a moment, so read them until two readings agree.
        $found = null;
        for ($reading = 0; $reading < 10; $reading++) {
            sleep(2);
            $before = $found;
            $found = $this->about($this->stripe->events->all(['created' => ['gte' => $this->start - 5], 'limit' => 100], $this->account === null ? [] : ['stripe_account' => $this->account])->autoPagingIterator());
            if ($found === $before) {
                break;
            }
        }

        return $found ?? [];
    }

    /**
     * @param  iterable<Event>  $events
     * @return list<array{string, string|null, list<int|string>}>
     */
    private function about(iterable $events): array
    {
        $found = $held = [];
        foreach ($events as $event) {
            $object = $event->data->object;
            // Stripe writes events for its newest API version, in which a refund names its customer.
            $isNamed = $object->object !== 'refund' || ! Version::isBefore('2026-07-29.dahlia');
            $id = (string) ($object->id ?? $object->object); // Settings have no ID.
            $isMet = ($this->customer !== '' && ($object->customer ?? null) === $this->customer && $isNamed) || $id === $this->customer || (isset($this->met[$id]) && $object->object !== 'cash_balance'); // Which belongs to a customer and has no ID.
            $isLeftOut = str_starts_with($event->type, 'charge.') && (! $this->followsCharges || ($event->request?->id === null && ! str_starts_with($event->type, 'charge.dispute.')));
            // The older version of the API has no events about refunds, and the newer one adds the reference later.
            // The first settings of an account, which it only gets once at Stripe.
            // Stripe also sends the events of Treasury under other names, which its documentation does not have.
            $isLeftOut = $isLeftOut || preg_match('/^(financial_account|(received|outbound|inbound)_\w+|(credit|debit)_reversal)\./', $event->type) === 1;
            // It activates features one by one, as they are ready.
            $isLeftOut = $isLeftOut || $event->type === 'treasury.financial_account.features_status_updated';
            $isLeftOut = $isLeftOut || ($event->type === 'tax.settings.updated' && isset($event->data->previous_attributes['status']));
            // A new account numbers the invoices of each customer.
            $isLeftOut = $isLeftOut || ($event->type === 'customer.updated' && isset($event->data->previous_attributes['next_invoice_sequence']));
            $isLeftOut = $isLeftOut || $event->type === 'refund.updated' || (in_array($event->type, ['refund.created', 'refund.failed'], true) && Version::isBefore('2024-10-28.acacia'));
            if ($event->type === 'payment_intent.amount_capturable_updated' && in_array('cashapp', $object->payment_method_types ?? $object->allowed_payment_method_types ?? [], true)) { // Stripe sends it once or twice.
                $isLeftOut = $isLeftOut || isset($held[$id]);
                $held[$id] = true;
            }
            // The number of the next invoice, which the fake leaves out. Stripe sends it up to half a minute later.
            $isLeftOut = $isLeftOut || ($event->type === 'customer.updated' && isset($event->data->previous_attributes) && $event->data->previous_attributes->keys() === ['next_invoice_sequence']);
            $isLeftOut = $isLeftOut || $event->type === 'invoice_payment.paid'; // Stripe sends it up to a minute later.
            // Stripe gives the same file again when the same report was made before, and then sends nothing about it.
            $isLeftOut = $isLeftOut || ($event->type === 'file.created' && $object->purpose === 'finance_report_run');
            if (! $isMet || $isLeftOut || in_array($event->type, self::EARLY, true)) {
                continue;
            }
            $seen = Scenarios::event($event);
            $seen[2] = array_values(array_diff($seen[2], ['amount_paid_off_stripe', 'plan', 'quantity', 'receipt_url', 'rendering', 'starting_balance'], Version::isBefore('2026-12-16.endive') ? self::NAMED_OTHERWISE : []));
            if ($object->object === 'issuing.authorization' && Version::isBefore('2025-03-31.basil') && $seen[1] === 'expired') { // Only the list of events uses the newer name already.
                $seen[1] = 'reversed';
            }
            if ($object->object === 'subscription' && Version::isBefore('2024-04-10')) { // Which these versions don't have yet.
                $seen[2] = array_values(array_diff($seen[2], ['invoice_settings']));
            }
            if ($object->object === 'product' && Version::isBefore('2026-12-16.endive')) { // Another name of the same list.
                $seen[2] = array_values(array_diff($seen[2], ['features', 'marketing_features']));
            }
            // Stripe is sometimes so quick that the invoice is paid already when it says that it is finalised.
            $found[] = in_array($event->type, ['invoice.created', 'invoice.finalized'], true) ? [$event->type, null, $seen[2]] : $seen;
        }
        sort($found);

        return $this->hasRetries ? array_values(array_unique($found, SORT_REGULAR)) : $found;
    }
}
