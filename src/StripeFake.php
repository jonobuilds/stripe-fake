<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use DateTimeInterface;
use JonoBuilds\StripeFake\Exceptions\LiveKeyRefused;
use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Pages\CheckoutElements;
use JonoBuilds\StripeFake\Pages\Pages;
use JonoBuilds\StripeFake\Pages\StripeJs;
use PHPUnit\Framework\Assert;
use ReflectionProperty;
use SensitiveParameter;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\HttpClient\StreamingClientInterface;
use Stripe\Stripe;
use Throwable;

/** Answers every stripe-php call made in this process, without a network. */
final class StripeFake
{
    /** How webhooks can arrive, for a test that runs once for each. See webhooksArrive(). */
    public const WEBHOOK_ARRIVALS = ['in_order', 'repeated', 'repeated_later', 'reversed', 'shuffled', 'interrupted'];

    /** More than this in one delivery means that the application causes its own webhooks again and again. */
    private const MOST_WEBHOOKS = 10_000;

    private static ?self $installed = null;

    /** How many events deliverWebhooks() has gone through. */
    /** @var array{int, int} How many events your own endpoint has had, and one for connected accounts. */
    private array $delivered = [0, 0];

    private bool $isDelivering = false;

    private readonly Arrivals $arrivals;

    /** @var array<string, AccessStory> By subscription. */
    private array $accessStories = [];

    /** @var array<string, self> The other Stripe accounts of your application, by secret key. */
    private array $others = [];

    private function __construct(
        private readonly FakeHttpClient $client,
        private readonly Vault $vault,
        private readonly PaymentIntents $paymentIntents,
        private readonly Refunds $refunds,
        private readonly SetupIntents $setupIntents,
        private readonly Billing $billing,
        private readonly Renewals $renewals,
        private readonly Inside $inside,
        private readonly SubscriptionSchedules $schedules,
        private readonly Checkout $checkout,
        private readonly PaymentLinks $paymentLinks,
        private readonly Accounts $accounts,
        private readonly OAuth $oauth,
        private readonly MeterEvents $meterEvents,
        private readonly Apps $apps,
        private readonly Payouts $payouts,
        private readonly AutomaticPayouts $automaticPayouts,
        private readonly TopUps $topUps,
        private readonly TaxIds $taxIds,
        private readonly Library $library,
        private readonly ThreeDSecureAuthentications $authentications,
        private readonly SharedPaymentTokens $sharedTokens,
        private readonly Disputes $disputes,
        private readonly Tax $tax,
        private readonly Balance $balance,
        private readonly Events $events,
        private readonly ThinEvents $thinEvents,
        private readonly MoneyAccounts $money,
        private readonly OutboundPayments $outboundPayments,
        private readonly ExchangeRates $exchangeRates,
        private readonly Radar $radar,
        private readonly PayoutFees $payoutFees,
        private readonly PayoutIntents $payoutIntents,
        private readonly InboundTransfers $inboundTransfers,
        private readonly CatalogueImports $catalogueImports,
        private readonly CopiedCatalogue $copiedCatalogue,
        private readonly ClaimableSandboxes $claimableSandboxes,
        private readonly Signals $signals,
        private readonly ReaderActions $readerActions,
        private readonly TerminalUpdates $terminalUpdates,
        private readonly Identity $identity,
        private readonly Issuing $issuing,
        private readonly IssuedPurchases $issuedPurchases,
        private readonly Climate $climate,
        private readonly FinancialConnections $connections,
        private readonly Reports $reports,
        private readonly Files $files,
        private readonly PaymentRecords $paymentRecords,
        private readonly Forwarding $forwarding,
        private readonly Outbox $outbox,
        private readonly EventDestinations $eventDestinations,
        private readonly Pages $pages,
        private readonly StripeJs $stripeJs,
        private readonly Calendar $calendar,
        private readonly AccountSettings $settings,
        private readonly Delays $delays,
        private readonly SearchIndex $searchIndex,
        private readonly TimePassing $timePassing,
        private readonly OutcomeQueue $requestFailures,
        private readonly ?ClientInterface $previousClient,
        private readonly ?StreamingClientInterface $previousStreamingClient,
        private readonly ClientSettings $previousSettings,
    ) {
        $client->catchUp = $this->catchUp(...);
        $this->arrivals = new Arrivals($client->interruption);
    }

    public static function install(): self
    {
        if (self::$installed !== null) {
            self::finish();

            throw new StripeFakeException(
                'A Stripe fake is already installed. Call StripeFake::install() once per test. If you did, an earlier test '
                .'did not clean up: add the JonoBuilds\StripeFake\PHPUnit\CleansUpStripeFake trait to its test case.'
            );
        }

        $key = ApiKey::from((string) Stripe::getApiKey());
        if ($key->isLive) {
            throw LiveKeyRefused::key($key->redacted);
        }

        $previous = self::currentClient('httpClient', '_httpClient');
        $previousStreaming = self::currentClient('streamingHttpClient', '_streamingHttpClient');

        $fake = self::make(
            $previous instanceof ClientInterface ? $previous : null,
            $previousStreaming instanceof StreamingClientInterface ? $previousStreaming : null,
        );
        Clock::use($fake->calendar->clock);
        AccountSettings::use($fake->settings);
        ApiRequestor::setHttpClient($fake->client);
        ApiRequestor::setStreamingHttpClient($fake->client);

        return self::$installed = $fake;
    }

    /**
     * A fake that stripe-php knows nothing about, for the server that answers other languages. There can be any number of them.
     *
     * @internal
     *
     * @param  string|null  $server  The address at which pages(), such as that of Checkout, open.
     */
    public static function separate(?string $server = null): self
    {
        $fake = self::make(null, null, new PageAddresses($server));
        $fake->events->endpointVersions = $fake->outbox->versions(...);
        $fake->events->endpointOlderVersions = $fake->outbox->olderVersions(...);

        return $fake;
    }

    private static function make(?ClientInterface $previous, ?StreamingClientInterface $previousStreaming, PageAddresses $addresses = new PageAddresses, Calendar $calendar = new Calendar(new Clock)): self
    {
        $events = new Events($addresses);
        $thinEvents = new ThinEvents($events);
        $library = new Library;
        $vault = new Vault($events, $library);
        $billing = new Billing($vault, $events);
        $events->olderVersions = new OlderVersions($library);
        $balance = new Balance($library, $events, ($settings = new AccountSettings)->settlement);
        $files = new Files($library, $events);
        $accounts = new Accounts($library, $events, $files);
        $coreAccounts = new CoreAccounts($library, $events, $thinEvents, $accounts);
        $fees = new ApplicationFees($library, $events, $balance);
        $transfers = new Transfers($library, $events, $balance, $accounts, $fees);
        $connect = new Connect($library, $events, $balance, $accounts, $transfers, $fees, $delays = new Delays);
        $treasury = new Treasury($library, $events);
        $flows = new TreasuryFlows($library, $events, $treasury);
        $payouts = new Payouts($library, $events, $balance, $treasury, $flows);
        $automaticPayouts = new AutomaticPayouts($library, $balance, $payouts);
        $authentications = new ThreeDSecureAuthentications($library, $events, $vault);
        $topUps = new TopUps($library, $events, $balance, $treasury, $flows, $vault);
        $issuedMoney = new IssuedMoney($library, $balance, $treasury, $flows);
        $tokens = new ConfirmationTokens($library, $vault);
        $cash = new CashBalances($library, $vault, $events);
        $sharedTokens = new SharedPaymentTokens($vault, $events);
        $radar = new Radar($library, $vault, $rateList = new ExchangeRateList($exchangeRates = new ExchangeRates), $defaultLists = new DefaultLists($library));
        $library->shelve('rule', $radar->named(...)); // As versions before 2026-10-28.endive call it.
        $library->shelve('radar.rule', $radar->named(...));
        $paymentIntents = new PaymentIntents($vault, $events, $billing, $connect, $tokens, $cash, $sharedTokens, $delays, $offers = new MethodConfigurations($library), $library, $radar);
        $setupIntents = new SetupIntents($vault, $events, $billing, $library, $tokens, $accounts, $offers);
        $disputes = new Disputes($library, $events, $balance, $paymentIntents);
        $refunds = new Refunds($paymentIntents, $events, $balance, $connect, $disputes, $library, new CashRefunds($library, $vault, $events, $cash), $defaultLists);
        $credits = new Credits($library, $events, $vault);
        $usage = new Usage($events, $delays);
        $meters = new Meters($library, $events, $billing, $usage, $delays, new UsageAlerts($library, $events));
        $catalogue = new Catalogue($library, $usage);
        $entitlements = new Entitlements($library, $events, $catalogue, $billing);
        $revenue = new RecurringRevenue;
        $events->afterSubscription = function (Subscription $subscription) use ($entitlements, $revenue): void {
            $entitlements->follow($subscription);
            $revenue->follow($subscription);
        };
        $library->shelve('subscription_item_change', $revenue->all(...));
        $library->shelve('billing.meter_hour', $meters->hours(...));
        $products = new Products($catalogue, $events);
        $tax = new Tax($library, $events, $vault, $catalogue);
        $taxIds = new TaxIds($library, $vault, $events);
        $discounts = new Discounts($library, $events);
        $taxRates = new TaxRates($library, $tax, $accounts);
        $planReader = new PlanReader($catalogue, $discounts, $taxRates, $library);
        $periods = new Periods($catalogue);
        $planChanges = new PlanChanges($vault, $catalogue, $periods, $billing, $paymentIntents, $discounts, $events);
        $library->shelve('charge', fn (?string $account): array => $paymentIntents->charges($account) + $transfers->received($account));
        $mandates = new Mandates($vault, $paymentIntents, $setupIntents);
        $events->findMandate = $mandates->onAnyAccount(...);
        $library->shelve('mandate', $mandates->all(...));
        $library->shelve('tax_code', fn (): array => TaxCodes::all());
        $library->shelve('customer', $vault->customers(...));
        $library->shelve('customer_balance_transaction', fn (?string $account): array => array_merge(...array_values(array_map(fn (Customer $customer): array => $customer->balanceTransactions, $vault->customers($account)))));
        $library->shelve('discount', $discounts->all(...));
        $library->shelve('invoice', $billing->invoices(...));
        $library->shelve('invoice_payment', $billing->invoicePayments(...));
        $library->shelve('invoiceitem', $billing->items(...));
        $library->shelve('payment_method', $vault->cards(...));
        $library->shelve('payment_source', $vault->allSources(...));
        $library->shelve('payment_intent', $paymentIntents->all(...));
        $library->shelve('price', $catalogue->prices(...));
        $library->shelve('product', $catalogue->products(...));
        $library->shelve('refund', function (?string $account) use ($refunds, $library): array {
            $all = $refunds->all($account) + $library->records('refund', $account);
            uasort($all, fn (Refund|Record $one, Refund|Record $other): int => $one->madeAt <=> $other->madeAt);

            return $all;
        });
        $library->shelve('setup_intent', $setupIntents->all(...));
        $library->shelve('subscription', $billing->subscriptions(...));
        $requestFailures = new OutcomeQueue;
        $terms = new SubscriptionTerms($planReader, $accounts);
        $pauses = new Pauses($vault, $catalogue, $periods, $billing, $paymentIntents, $setupIntents, $events, $planChanges, $discounts);
        $shippingRates = new ShippingRates($library, $events);
        $details = new InvoiceDetails($library, $accounts, $billing, $shippingRates);
        $billAhead = new BillingSchedules($catalogue, $planReader);
        $subscriptions = new Subscriptions($vault, $catalogue, $billing, $paymentIntents, $setupIntents, $events, $planReader, $planChanges, $periods, $terms, $pauses, $discounts, $taxRates, $details, $library, $billAhead);
        $inside = new Inside;
        $taxAssociations = new TaxAssociations($library, $inside, $tax);
        $events->afterPayment = function (PaymentIntent $payment) use ($disputes, $refunds, $billing, $taxAssociations): void {
            $taxAssociations->follow($payment);
            $disputes->follow($payment, fn () => $refunds->giveAll($payment));
            $billing->attachedPaymentChanged($payment);
        };
        $events->afterRefund = $taxAssociations->followRefund(...);
        $basketReader = new BasketReader($library, $catalogue);
        $checkout = new Checkout($library, $vault, $billing, $paymentIntents, $setupIntents, $subscriptions, $basketReader, $discounts, $shippingRates, $events, $inside, $accounts, new CheckoutDates($terms, $periods, $accounts, $details), $taxRates, $offers);
        $paymentLinks = new PaymentLinks($library, $events, $basketReader, $shippingRates, $checkout, $taxRates, $accounts);
        $renewals = new Renewals($vault, $periods, $billing, $paymentIntents, $setupIntents, $events, $discounts, $catalogue, new EarlyInvoices($vault, $catalogue, $billing, $planChanges, $discounts, $events));
        $schedules = new SubscriptionSchedules($library, $vault, $catalogue, $billing, $subscriptions, $renewals, $taxRates, $events, $pauses, new PhaseShares($accounts));
        $invoiceItems = new InvoiceItems($vault, $catalogue, $billing, $planReader, $events, $discounts, $taxRates);
        $moneyObjects = new MoneyObjects($library, $thinEvents);
        $money = new MoneyAccounts($moneyObjects);
        $payoutMethods = new PayoutMethods($moneyObjects);
        $outboundPayments = new OutboundPayments($moneyObjects, $money, $payoutMethods, new PayoutCapabilities($library), $exchangeRates, $payoutFees = new PayoutFees);
        $payoutIntents = new PayoutIntents($moneyObjects, $money, $outboundPayments);
        $inboundTransfers = new InboundTransfers($moneyObjects, $money, $payoutMethods);
        $catalogueImports = new CatalogueImports($moneyObjects, $thinEvents);
        $eventDestinations = new EventDestinations($library, $thinEvents, $events);
        $claimableSandboxes = new ClaimableSandboxes($moneyObjects);
        $signals = new Signals($library, $thinEvents);
        $identity = new Identity($library, $events, $files);
        $issuing = new Issuing($library, $events, $issuingRules = new IssuingRules);
        $issuedPurchases = new IssuedPurchases($library, $events, $issuedMoney, $issuingRules, $exchangeRates);
        $climate = new Climate($library, $events, $balance);
        $connections = new FinancialConnections($library, $events, $vault);
        $reports = new Reports($library, $events, $files, new ReportContents($library, $taxEntries = new TaxEntries($library, $exchangeRates)), new Sigma($library, $accounts, $taxEntries, $rateList));
        $terminalUpdates = new TerminalUpdates($library, $events);
        $readerActions = new ReaderActions($library, $events, $paymentIntents, $setupIntents, $refunds);
        $timePassing = new TimePassing($library, $vault, $billing, $renewals, $schedules, $events);
        $paymentRecords = new PaymentRecords($library, $paymentIntents, $billing);
        $library->shelve(PaymentRecords::RECORD, $paymentRecords->records(...));
        $library->shelve(PaymentRecords::ATTEMPT, $paymentRecords->allAttempts(...));
        $invoices = new Invoices($vault, $billing, $paymentIntents, $planReader, $events, $discounts, $taxRates, $accounts, $details, $paymentRecords);
        $timePassing->ofInvoices = $invoices->withClock(...);
        $quotes = new Quotes($library, $vault, $billing, $subscriptions, $schedules, $basketReader, $discounts, $events, $accounts, $taxRates);
        $sources = new CustomerSources($vault, $events, $billing);
        $endpoints = [
            $paymentIntents,
            $refunds,
            $customers = new Customers($vault, $events, $billing, $discounts, $library, $taxIds, $cash, $tax, $credits, $details, $sources),
            $sources,
            $taxIds,
            new EventEndpoints($library, $events),
            $thinEvents,
            $eventDestinations,
            $coreAccounts,
            $money,
            $payoutMethods,
            new BankAccountSpecs,
            $outboundPayments,
            $payoutIntents,
            $inboundTransfers,
            $catalogueImports,
            $claimableSandboxes,
            $signals,
            new Terminal($library, $events, $terminalUpdates),
            $terminalUpdates,
            $readerActions,
            $identity,
            $issuing,
            $issuedMoney,
            $issuedPurchases,
            $climate,
            $connections,
            $reports,
            $files,
            $treasury,
            $flows,
            new ValueLists($library, $events, $defaultLists),
            $radar,
            $rateList,
            new Plans($catalogue, $events, $products),
            new UsageRecords($library, $billing, $usage),
            $meters,
            $meterEvents = new MeterEvents($meters, $library),
            new TestClocks($library, $events, $vault, $billing, $timePassing),
            new PaymentMethods($vault, $events, $billing, $connections),
            $setupIntents,
            $products,
            new Prices($catalogue, $events, $products),
            new TrialOffers($library, $catalogue, $events),
            new FeedbackOptions($library, $events),
            $subscriptions,
            new SubscriptionItems($billing, $planReader, $planChanges, $discounts),
            $invoices,
            $invoiceItems,
            new InvoiceLineChanges($billing, $invoiceItems, $library, $events, $products, $catalogue, $taxRates),
            $credits,
            $entitlements,
            $cash,
            new BankTransfers($cash, $paymentIntents, $events),
            $mandates,
            new Microdeposits($paymentIntents, $setupIntents, $vault, $checkout),
            new IncrementalAuthorization($paymentIntents, $events),
            new DirectCharges($library, $vault),
            new BrowserKeys($library, $vault),
            $tokens,
            $sharedTokens,
            $tax,
            $taxAssociations,
            new TaxCodes,
            new CountrySpecs,
            $paymentRecords,
            new Settings($library, $events, $offers),
            new Previews($vault, $catalogue, $billing, $planReader, $planChanges, $periods, $discounts, $taxRates, $terms, $library, $schedules, $subscriptions, $pauses, $delays, $invoiceItems, $details, $accounts, $billAhead, $events),
            new CustomerBalanceTransactions($vault, $events),
            $balance,
            $accounts,
            $oauth = new OAuth($library, $accounts),
            $apps = new Apps($library, $events, $accounts, $oauth),
            $transfers,
            $fees,
            $payouts,
            $topUps,
            $authentications,
            $disputes,
            new Charges($library, $events, $defaultLists, $vault),
            new InvoicePayments($library),
            new Coupons($library, $events),
            $forwarding = new Forwarding($library, $events, $vault),
            $older = new OlderPaths($library, $vault, $billing, $disputes, $refunds),
            new DiscountEndpoints($vault, $billing, $discounts, $events),
            $checkout,
            $paymentLinks,
            $shippingRates,
            new CustomerPortal($library, $events, $vault, $billing),
            $schedules,
            $quotes,
            new CreditNotes($library, $billing, $taxRates, $events, $inside),
            new Lists($library),
            new Search($library, $searchIndex = new SearchIndex($library, $events, $delays, array_keys(Search::FIELDS))),
        ];
        $inside->use($endpoints);
        $calendar->watch([$timePassing, $invoices, $checkout, $paymentIntents, new DebitTimes($paymentIntents, $events, $checkout), new RevokedMandates($vault, $events), new ExpiringSources($vault, $events), $refunds, $sharedTokens, $quotes, $disputes, $balance, $payouts, $automaticPayouts, $topUps, $issuing, $issuedPurchases, $connections, $reports, $flows, $credits, $payoutIntents, $outboundPayments, $inboundTransfers, $claimableSandboxes, $eventDestinations, $accounts, $files], $settings);
        $calendar->beforeEachStep($searchIndex->keep(...));
        $client = new FakeHttpClient(
            $endpoints,
            new Expansion($paymentIntents, $billing, $library),
            $events,
            $requestFailures,
            $accounts,
            $oauth,
            $addresses,
        );
        $client->older = $older;
        $client->losesAgain = function () use ($paymentIntents, $refunds, $setupIntents): bool {
            foreach ([$paymentIntents->confirmations, $paymentIntents->captures, $refunds->outcomes, $setupIntents->outcomes] as $queue) {
                if ($queue->goesOn()) {
                    return $queue->take() !== null;
                }
            }

            return false;
        };
        $client->settings = $settings;
        $client->customers = $coreAccounts->customers = new AccountCustomers($library, $vault, $events, $customers, $tax, $coreAccounts);

        return new self(
            $client,
            $vault,
            $paymentIntents,
            $refunds,
            $setupIntents,
            $billing,
            $renewals,
            $inside,
            $schedules,
            $checkout,
            $paymentLinks,
            $accounts,
            $oauth,
            $meterEvents,
            $apps,
            $payouts,
            $automaticPayouts,
            $topUps,
            $taxIds,
            $library,
            $authentications,
            $sharedTokens,
            $disputes,
            $tax,
            $balance,
            $events,
            $thinEvents,
            $money,
            $outboundPayments,
            $exchangeRates,
            $radar,
            $payoutFees,
            $payoutIntents,
            $inboundTransfers,
            $catalogueImports,
            new CopiedCatalogue($catalogue, $library),
            $claimableSandboxes,
            $signals,
            $readerActions,
            $terminalUpdates,
            $identity,
            $issuing,
            $issuedPurchases,
            $climate,
            $connections,
            $reports,
            $files,
            $paymentRecords,
            $forwarding,
            new Outbox($library, $events, $thinEvents),
            $eventDestinations,
            new Pages($library, $billing, $checkout, $paymentLinks, $paymentIntents, $setupIntents, $events, $inside, new Onboarding($library, $accounts, $coreAccounts, $inside, $events), $accounts, $exchangeRates, $mandates, $authentications),
            new StripeJs($library, $vault, $paymentIntents, $setupIntents, $inside, new CheckoutElements($library, $checkout), $connections, $identity, $events),
            $calendar,
            $settings,
            $delays,
            $searchIndex,
            $timePassing,
            $requestFailures,
            $previous,
            $previousStreaming,
            ClientSettings::current(),
        );
    }

    /**
     * Puts the previous client and the settings of stripe-php back, clears all state and returns the problems the test should fail on.
     * The Pest plugin and the PHPUnit trait call this after every test.
     *
     * @return list<string>
     */
    public static function finish(): array
    {
        $fake = self::$installed;
        if ($fake === null) {
            return [];
        }

        self::$installed = null;
        Clock::use(null);
        AccountSettings::use(null);
        // @phpstan-ignore argument.type (null makes stripe-php create its normal curl client on the next request)
        ApiRequestor::setHttpClient($fake->previousClient);
        // @phpstan-ignore argument.type
        ApiRequestor::setStreamingHttpClient($fake->previousStreamingClient);
        // Otherwise the next real request would report one of the fake's request IDs to Stripe.
        ApiRequestor::resetTelemetry();
        $fake->previousSettings->restore();

        return $fake->problems();
    }

    /**
     * What a test should fail on.
     *
     * @internal
     *
     * @return list<string>
     */
    public function problems(): array
    {
        return [
            ...$this->client->problems,
            ...$this->client->mistypedResponses(),
            ...$this->requestFailures->unused(),
            ...$this->paymentIntents->confirmations->unused(),
            ...$this->paymentIntents->captures->unused(),
            ...$this->refunds->outcomes->unused(),
            ...$this->setupIntents->outcomes->unused(),
            ...array_merge(...array_map(fn (self $other): array => $other->problems(), array_values($this->others))),
        ];
    }

    /**
     * Whether the test wants the next attempt to fail as the last one did.
     *
     * @internal
     */
    public function losesMore(): bool
    {
        return $this->requestFailures->goesOn() || $this->paymentIntents->confirmations->goesOn() || $this->paymentIntents->captures->goesOn()
            || $this->refunds->outcomes->goesOn() || $this->setupIntents->outcomes->goesOn();
    }

    /**
     * Answers a request that did not come from stripe-php.
     *
     * @internal
     *
     * @param  list<string>  $headers  Such as 'Stripe-Version: 2026-12-16.endive'.
     * @param  array<array-key, mixed>  $params
     * @return array{string, int, array<string, string>}
     */
    public function answer(string $method, string $url, #[SensitiveParameter] array $headers, array $params): array
    {
        [$body, $status, $answered] = $this->client->request($method, $url, $headers, $params, false);
        $named = [];
        foreach ($answered as $name => $value) {
            $named[(string) $name] = is_scalar($value) ? (string) $value : '';
        }

        return [$body, $status, $named];
    }

    /**
     * What the server has to deliver.
     *
     * @internal
     */
    public function outbox(): Outbox
    {
        return $this->outbox;
    }

    /**
     * Something else that happens while time passes, such as another try of a webhook.
     *
     * @internal
     */
    public function expect(Deadlines $more): void
    {
        $this->calendar->watch([$more], $this->settings);
    }

    /**
     * The purchases with issued cards that wait for what the application answers to a webhook.
     *
     * @internal
     *
     * @return list<string>
     */
    public function purchasesThatWait(): array
    {
        return $this->issuedPurchases->unanswered();
    }

    /**
     * What it answered.
     *
     * @internal
     */
    public function decidePurchase(string $id, mixed $said, string $problem): void
    {
        $this->issuedPurchases->decidedByWebhook($id, $said, $problem);
    }

    /**
     * The pages that the server shows.
     *
     * @internal
     */
    public function pages(): Pages
    {
        return $this->pages;
    }

    /**
     * What the stand-in for Stripe's JavaScript asks for.
     *
     * @internal
     *
     * @param  array<string, mixed>  $asked
     * @return string The answer as JSON.
     */
    public function answerBrowser(#[SensitiveParameter] array $asked): string
    {
        $this->catchUp();

        return $this->client->fromBrowser(fn (ApiVersion $version): array => $this->stripeJs->answer($asked, $version));
    }

    /**
     * Whether a client secret on a page belongs to this fake.
     *
     * @internal
     */
    public function knowsSecret(#[SensitiveParameter] string $secret): bool
    {
        return $this->stripeJs->knows($secret);
    }

    /**
     * The time of this fake, which the server uses while it works for one key.
     *
     * @internal
     */
    public function clock(): Clock
    {
        return $this->calendar->clock;
    }

    /**
     * How the account of this fake is set up, which the server uses while it works for one key.
     *
     * @internal
     */
    public function settings(): AccountSettings
    {
        return $this->settings;
    }

    /**
     * Does what Stripe did by itself since the last time, when time runs. A problem ends that, because it would come back each time.
     *
     * @internal
     */
    public function catchUp(): void
    {
        try {
            $this->calendar->catchUp();
        } catch (Throwable $problem) {
            $this->timeStops();
            $this->client->problems[] = $problem->getMessage();

            throw $problem;
        }
    }

    /**
     * How many seconds until something happens by itself, when time runs.
     *
     * @internal
     */
    public function secondsUntilNext(): ?float
    {
        return $this->calendar->secondsUntilNext();
    }

    /**
     * Another Stripe account of your application, with everything that belongs to it. Requests with its secret key go there, and those
     * with any other key to the first account. The accounts share the time.
     *
     * @link https://docs.stripe.com/get-started/account/multiple-accounts
     *
     * @param  string  $secretKey  Such as 'sk_test_second'.
     */
    public function accountWithKey(#[SensitiveParameter] string $secretKey): self
    {
        $first = self::$installed ?? $this;
        $key = ApiKey::from($secretKey);
        if ($key->isLive) {
            throw LiveKeyRefused::key($key->redacted);
        }
        if (preg_match('/^(sk|rk)_test_\S/', $secretKey) !== 1) {
            throw new StripeFakeException('accountWithKey() takes the secret key of the other account, such as sk_test_second.');
        }
        $other = $first->others[$secretKey] ?? null;
        if ($other === null) {
            $other = self::make(null, null, calendar: $first->calendar);
            $other->arrivals->follow($first->arrivals);
        }
        $first->others[$secretKey] = $other;
        $first->client->others[$secretKey] = $other->client;

        return $other;
    }

    /**
     * The day on which your test takes place. Call it before anything else happens in the fake. From there the time goes on as usual.
     *
     * @param  DateTimeInterface|string  $time  Such as '2027-01-31 09:00'.
     */
    public function timeStartsAt(DateTimeInterface|string $time): void
    {
        if (! $this->isUntouched()) {
            throw new StripeFakeException('Call timeStartsAt() before your application asks anything of Stripe. After that, use timePasses().');
        }
        $start = is_string($time) ? strtotime($time) : $time->getTimestamp();
        if ($start === false) {
            throw new StripeFakeException('PHP does not understand this time. Write it such as 2027-01-31 09:00.');
        }
        $this->calendar->clock->startAt($start);
    }

    /**
     * From now on the time is that of your application's own clock. When a test moves that one, Stripe does everything that was due by then,
     * at the next request or when the test asks for events or money. It never goes back, except before anything has happened.
     *
     * @param  callable(): DateTimeInterface  $now  Such as now(...) in Laravel.
     */
    public function timeFollows(callable $now): void
    {
        $this->catchUp();
        if ($this->isUntouched()) {
            $this->calendar->clock->startAt($now()->getTimestamp());
        }
        $this->calendar->clock->follow(fn (): int => $now()->getTimestamp());
        $this->catchUp();
    }

    private function isUntouched(): bool
    {
        return $this->client->requests === [] && $this->events->sent === [] && array_filter($this->others, fn (self $other): bool => ! $other->isUntouched()) === [];
    }

    /**
     * Time goes by, and Stripe does everything that it does by itself: it renews subscriptions, tries failed payments again, ends trials, and
     * lets Checkout Sessions and holds expire. The clock of your test does not move.
     *
     * @param  string  $time  A number and a unit, such as '31 days', '2 hours' or '1 month'.
     */
    public function timePasses(string $time): void
    {
        $this->calendar->pass($time);
    }

    /**
     * Stripe finishes some things in the background, and from now on so does the fake: a search, a summary of a meter and an invoice preview do not
     * know what is new, and a payment with automatic_async has no transfer or application fee yet. Let the time pass to see them.
     *
     * @link https://docs.stripe.com/search#data-freshness
     * @link https://docs.stripe.com/payments/payment-intents/asynchronous-capture
     *
     * @param  string  $time  How long that takes, such as '1 minute'.
     */
    public function hasDelays(string $time = '1 minute'): void
    {
        $this->delays->set($time);
        $this->searchIndex->begin();
    }

    /**
     * From now on time passes by itself, as at Stripe or faster. What has happened shows at the next request, or when a test asks for events or money.
     *
     * @param  float  $speed  How many seconds pass in one, such as 86400 for a day every second.
     */
    public function timeRuns(float $speed = 1): void
    {
        if (! is_finite($speed) || $speed <= 0) {
            throw new StripeFakeException('The speed is the number of seconds that pass in one, and has to be more than 0. Use timeStops() to stop.');
        }
        $this->catchUp();
        $this->calendar->clock->run($speed);
    }

    /** Nothing happens by itself any more, after timeRuns() or timeFollows(). Stripe stays at the time that it has got to. */
    public function timeStops(): void
    {
        $this->calendar->clock->stop();
    }

    /**
     * What the settings of your Stripe account do with a subscription when the last retry fails too, while time passes. Without this it is canceled.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
     *
     * @param  string  $status  'canceled', 'unpaid' or 'past_due'.
     */
    public function afterLastRetry(string $status): void
    {
        $this->billing->retries->afterLast = in_array($status, SubscriptionTimes::AFTER_RETRIES, true)
            ? $status
            : throw new StripeFakeException("When Stripe stops trying, a subscription becomes 'canceled', 'unpaid' or 'past_due', not '{$status}'.");
    }

    /**
     * How often Stripe tries a failed payment of a subscription again, and within how many days. Without this it is eight times in two weeks.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
     */
    public function retriesPayments(int $times, int $withinDays): void
    {
        $this->billing->retries->spread($times, $withinDays);
    }

    /**
     * For an account with a retry schedule of its own: how many days after the attempt before it each retry comes.
     *
     * @link https://docs.stripe.com/billing/revenue-recovery/smart-retries
     */
    public function retriesPaymentsAfter(int ...$days): void
    {
        $this->billing->retries->follow($days);
    }

    /**
     * For an account with another setting for "Upcoming renewal events": how many days before a renewal invoice.upcoming comes while time
     * passes. Without this it is seven. Say it before the test creates a subscription.
     *
     * @link https://docs.stripe.com/billing/subscriptions/webhooks
     */
    public function announcesRenewals(int $daysBefore): void
    {
        $this->timePassing->announceRenewals($daysBefore);
    }

    /** The next request of any kind, when it should fail before Stripe does anything. */
    public function nextRequest(): NextRequest
    {
        return new NextRequest($this->requestFailures);
    }

    public function nextConfirmation(): NextConfirmation
    {
        return new NextConfirmation($this->paymentIntents->confirmations);
    }

    /** What the customer does with a payment in the browser, where your application makes no request. */
    public function browser(string $paymentIntent): Browser
    {
        AccountSettings::use($this->settings);

        return new Browser($this->paymentIntents, $paymentIntent);
    }

    public function nextSetup(): NextSetup
    {
        return new NextSetup($this->setupIntents->outcomes);
    }

    /** What the customer does in the browser to save a card, where your application makes no request. */
    public function browserSetup(string $setupIntent): BrowserSetup
    {
        return new BrowserSetup($this->setupIntents, $setupIntent);
    }

    /** What the customer does on the page of their bank, for 3D Secure without a payment. */
    public function browserAuthentication(string $authentication): BrowserAuthentication
    {
        return new BrowserAuthentication($this->authentications, $authentication);
    }

    /**
     * The payment that was attempted last, by your application, in the browser or by Stripe itself.
     *
     * @param  string|null  $paymentIntent  The ID of another one, for a test with several payments that are processing.
     */
    public function lastPayment(?string $paymentIntent = null): LastPayment
    {
        AccountSettings::use($this->settings);

        return new LastPayment($this->paymentIntents, $this->events, $this->checkout, $paymentIntent);
    }

    public function nextCapture(): NextCapture
    {
        return new NextCapture($this->paymentIntents->captures);
    }

    public function nextRefund(): NextRefund
    {
        return new NextRefund($this->refunds->outcomes);
    }

    /** What happens later to the refund that your application made last. */
    public function lastRefund(): LastRefund
    {
        return new LastRefund($this->refunds);
    }

    /** What happens to a subscription as time passes: renewals, retries, and the end of a period or trial. */
    public function subscription(string $id): SubscriptionTimes
    {
        AccountSettings::use($this->settings);

        return new SubscriptionTimes($this->billing, $this->renewals, $this->events, $this->schedules, $id);
    }

    /**
     * Takes customers through trials, failed renewals, cancellations, refunds and disputes, and fails the test when your application gives access
     * to somebody who should have none, or the other way round. Each story has a customer of its own.
     *
     * Stripe says who has access while a subscription is trialing, active, unpaid or canceled. The rest is up to you, and is not checked until you
     * say what your application should do.
     *
     * @link https://docs.stripe.com/billing/subscriptions/overview#subscription-statuses
     *
     * @param  Closure  $subscribe  Has a new customer subscribe in your application, and returns the ID of the subscription.
     * @param  Closure  $hasAccess  Whether your application lets a customer in. It gets the IDs of the customer and the subscription.
     * @param  Closure|null  $deliver  Sends your application its webhooks, after each step.
     * @param  Closure|null  $travel  Moves the clock of your application to a DateTimeInterface, if it compares dates.
     * @param  bool|null  $pastDue  Whether a customer keeps access while Stripe retries a failed payment.
     * @param  bool|null  $refunded  Whether they keep it after a full refund, until the next renewal.
     * @param  bool|null  $disputed  Whether they keep it during a dispute, and after one that you lost, until the next renewal.
     * @param  list<string>|null  $stories  Only these, such as ['failed_renewal'].
     * @return list<AccessStep> Every step, with what your application said.
     */
    public function checkAccess(Closure $subscribe, Closure $hasAccess, ?Closure $deliver = null, ?Closure $travel = null, ?bool $pastDue = null, ?bool $refunded = null, ?bool $disputed = null, ?array $stories = null): array
    {
        $check = new AccessCheck(
            fn (string $id, string $name): AccessStory => $this->tellAccessStory($id, $name, $travel),
            $this->billing->onAnyAccount(...),
            $subscribe,
            $hasAccess,
            $deliver,
            ['pastDue' => $pastDue, 'refunded' => $refunded, 'disputed' => $disputed],
            $travel !== null,
        );
        $steps = $check->run($stories);
        $isRight = array_filter($steps, fn (AccessStep $step): bool => $step->isWrong()) === [];
        if (class_exists(Assert::class)) {
            Assert::assertTrue($isRight, $isRight ? '' : $check->describe($steps));
        } elseif (! $isRight) {
            throw new StripeFakeException($check->describe($steps));
        }

        return $steps;
    }

    /**
     * One of the stories of checkAccess(), a step at a time, for a test that asks the application itself. That is how other languages use it.
     *
     * @param  string  $subscription  The ID of a new subscription.
     * @param  string  $story  'trial', 'cancelled_trial', 'unpaid_trial', 'renewal', 'failed_renewal', 'cancellation', 'refund' or 'dispute'.
     */
    public function accessStory(string $subscription, string $story): AccessStory
    {
        $begun = $this->accessStories[$subscription] ?? null;
        if ($begun !== null && $begun->name !== $story) {
            throw new StripeFakeException("The subscription {$subscription} is in the story '{$begun->name}' already. Begin another one with a new customer.");
        }

        return $this->accessStories[$subscription] = $begun ?? $this->tellAccessStory($subscription, $story);
    }

    private function tellAccessStory(string $subscription, string $story, ?Closure $travel = null): AccessStory
    {
        return new AccessStory($this->billing, $this->renewals, $this->disputes, $this->inside, $this->events, $this->calendar, $subscription, $story, $travel);
    }

    /** What happens to a subscription schedule as time passes: it starts, and its phases end. */
    public function subscriptionSchedule(string $id): ScheduleTimes
    {
        return new ScheduleTimes($this->schedules, $id);
    }

    /**
     * A connected account that your platform made before the test. It has given Stripe everything, and can take payments.
     *
     * @link https://docs.stripe.com/connect/accounts
     *
     * @param  string|null  $id  Such as the one in your database. A new one when null.
     * @param  string  $country  The two-letter code, which also decides the currency that the account is paid out in.
     */
    public function connectAccount(?string $id = null, string $country = 'US'): ConnectedAccount
    {
        return new ConnectedAccount($this->accounts, $this->accounts->connect($id, $country)->id);
    }

    /** What happens to a connected account where your application makes no request, such as its owner finishing onboarding. */
    public function connectedAccount(string $id): ConnectedAccount
    {
        return new ConnectedAccount($this->accounts, $id);
    }

    /**
     * The owner of an account that exists already opens your link and lets your platform use it. Open the address that this returns in your
     * application, which then asks for the access token. The account becomes connected, and can take payments, when it does.
     *
     * @link https://docs.stripe.com/connect/oauth-reference#get-authorize
     *
     * @param  string  $url  From oauth->authorizeUrl().
     * @param  string|null  $account  The ID that their account has, or null for a random one.
     * @param  string|null  $returnUrl  The one in the settings of your platform, for a link without redirect_uri.
     * @return string Where Stripe sends the browser, with the code.
     */
    public function agreeToConnect(string $url, ?string $account = null, string $country = 'US', ?string $returnUrl = null): string
    {
        return $this->apps->answer($url, true, $account, $country, $returnUrl) ?? $this->oauth->answer($url, true, $account, $country, $returnUrl);
    }

    /**
     * The owner of an account opens your link and says no.
     *
     * @return string Where Stripe sends the browser, with the error access_denied.
     */
    public function refuseToConnect(string $url, ?string $returnUrl = null): string
    {
        return $this->apps->answer($url, false, null, 'US', $returnUrl) ?? $this->oauth->answer($url, false, returnUrl: $returnUrl);
    }

    /**
     * A Stripe App that has been uploaded, with what it asks for in its manifest.
     *
     * @link https://docs.stripe.com/stripe-apps/reference/app-manifest
     *
     * @param  string|null  $id  Such as the one in your settings. A new one when null.
     * @param  list<string>  $permissions  Such as ['customer_read'].
     * @param  array<string, list<string>>  $contentSecurityPolicy  With connect_src and image_src.
     * @param  list<string>  $endpoints  URLs.
     * @param  bool  $isPrivate  Whether only your own account can install it.
     * @param  bool  $usesOAuth  Whether it gets an access token for each account that installs it.
     * @param  bool  $isYours  False for the app of another developer, who lets your platform install it on connected accounts.
     */
    public function hasApp(?string $id = null, array $permissions = [], array $contentSecurityPolicy = [], array $endpoints = [], bool $isPrivate = false, bool $usesOAuth = false, bool $isYours = true): App
    {
        return new App($this->apps, $this->apps->add($id, ['permissions' => $permissions, 'content_security_policy' => $contentSecurityPolicy, 'endpoints' => $endpoints], $isPrivate, $usesOAuth, $isYours));
    }

    /** An app from hasApp(), and what the people who install it do. */
    public function app(string $id): App
    {
        return new App($this->apps, $this->apps->named($id));
    }

    /**
     * For the page of the local server that connects an account.
     *
     * @internal
     */
    public function oauth(): OAuth
    {
        return $this->oauth;
    }

    /**
     * Whether the key is an access token of a connected account.
     *
     * @internal
     */
    public function gave(#[SensitiveParameter] string $key): bool
    {
        return $this->oauth->isToken($key) || $this->meterEvents->isToken($key);
    }

    /**
     * A financial account that you opened in the Stripe Dashboard, where payouts to other people come from.
     *
     * @link https://docs.stripe.com/global-payouts/send-money
     *
     * @param  array<string, int>  $balance  What it holds in minor units by currency, such as ['usd' => 10000].
     * @param  string  $country  The two-letter code of the country that it is in.
     */
    public function hasFinancialAccount(array $balance = ['usd' => 0], string $country = 'US'): string
    {
        return $this->money->open($balance, $country, null)->id;
    }

    /**
     * The exchange rate for payouts from a financial account that change the currency, for purchases with issued cards in another one, for Radar
     * rules about an amount, and for the list of exchange rates. Without one, those fail the test.
     *
     * @link https://docs.stripe.com/global-payouts/send-money
     *
     * @param  string  $rate  How much of the second currency one of the first makes, such as '0.9200'.
     */
    public function hasExchangeRate(string $from, string $to, string $rate): void
    {
        $this->exchangeRates->set($from, $to, $rate);
    }

    /**
     * A custom payment method that you made in the Dashboard, such as cheques, so that payment records can name it.
     *
     * @link https://docs.stripe.com/payments/payment-methods/custom-payment-methods
     *
     * @param  string  $id  Such as 'cpmt_123'.
     * @param  string  $name  What customers see, such as 'Cheque'.
     */
    public function hasCustomPaymentMethod(string $id, string $name): void
    {
        $this->paymentRecords->name($id, $name);
    }

    /**
     * What Stripe charges for a payout from a financial account. A payout intent shows it in estimated_fees when it fits, such as a fee for a
     * wire. Your balance does not change.
     *
     * @link https://docs.stripe.com/api/v2/money-management/payout-intents/object
     *
     * @param  int  $amount  In minor units.
     * @param  string  $type  One of Stripe's types, such as 'real_time_payout_fee'.
     */
    public function hasPayoutFee(int $amount, string $currency = 'usd', string $type = 'standard_payout_fee'): void
    {
        $this->payoutFees->set($amount, $currency, $type);
    }

    /** What the bank does with a payout from a financial account. */
    public function outboundPayment(string $id): OutboundPaymentTimes
    {
        return new OutboundPaymentTimes($this->outboundPayments, $this->outboundPayments->named($id)->id);
    }

    /** What Stripe and the bank do with a payout intent. */
    public function payoutIntent(string $id): PayoutIntentTimes
    {
        return new PayoutIntentTimes($this->payoutIntents, $this->outboundPayments, $this->payoutIntents->named($id)->id);
    }

    /** What the bank does with a transfer into a financial account. */
    public function inboundTransfer(string $id): InboundTransferTimes
    {
        return new InboundTransferTimes($this->inboundTransfers, $this->inboundTransfers->named($id)->id);
    }

    /**
     * The products that files of product catalogue imports have given the account, by their ID in the file. Each has the columns that had a value or not.
     *
     * @return array<string, array<string, string>>
     */
    public function catalogueProducts(?string $account = null): array
    {
        return $this->catalogueImports->products($account);
    }

    /**
     * What the local server does at the address of a file for a product catalogue import.
     *
     * @internal
     *
     * @return array{int, string}|null
     */
    public function catalogueFileAt(string $path, string $method, string $body): ?array
    {
        return $this->catalogueImports->at($path, $method, $body);
    }

    /** What Stripe finds in the file of a product catalogue import. */
    public function catalogueImport(string $id): CatalogueImportTimes
    {
        return new CatalogueImportTimes($this->catalogueImports, $this->catalogueImports->named($id)->id);
    }

    /** What happens at Amazon EventBridge or Azure Event Grid to an event destination, and what it gets there. */
    public function eventDestination(string $id): EventDestinationTimes
    {
        return new EventDestinationTimes($this->eventDestinations, $this->outbox, $this->eventDestinations->named($id)->id);
    }

    /** What a user does with a claimable sandbox. */
    public function claimableSandbox(string $id): ClaimableSandboxTimes
    {
        return new ClaimableSandboxTimes($this->claimableSandboxes, $this->claimableSandboxes->named($id)->id);
    }

    /** What Stripe finds out for an account evaluation. */
    public function accountEvaluation(string $id): AccountEvaluationTimes
    {
        return new AccountEvaluationTimes($this->signals, $this->signals->named($id)->id);
    }

    /**
     * Stripe finds something out about an account below /v2 without being asked.
     *
     * @link https://docs.stripe.com/api/v2/signals/account-signals
     *
     * @param  string  $signal  Such as fraudulent_merchant.
     * @param  string  $risk  low, normal, elevated, highest or unknown.
     * @param  float|null  $likelihood  Between 0 and 100. Stripe leaves it out for some accounts.
     * @return string The ID of the signal.
     */
    public function hasAccountSignal(string $account, string $signal, string $risk, ?float $likelihood = null): string
    {
        return $this->signals->signal(['account' => $account], null, $signal, $risk, $likelihood)->id;
    }

    /**
     * A customer disputes a payment by card or by direct debit. Stripe takes the money back at once, and sends charge.dispute.created. One about a
     * direct debit is lost at once.
     *
     * @link https://docs.stripe.com/disputes/how-disputes-work
     *
     * @param  string  $payment  The ID of the payment or of its charge.
     * @param  string|null  $reason  When null, fraudulent for a card, and what the bank says for a direct debit.
     * @param  bool  $isInquiry  The bank only asks a question first, and takes no money.
     */
    public function disputePayment(string $payment, ?string $reason = null, bool $isInquiry = false): DisputeTimes
    {
        $charge = $this->disputes->chargeOf($payment, canBeDebit: true);
        $reason ??= PaymentTypes::isDebit($charge->type()) ? TestBankAccounts::disputedFor($charge->type()) : 'fraudulent';

        return new DisputeTimes($this->disputes, $this->disputes->open($charge, $reason, $isInquiry)->id);
    }

    /**
     * When Stripe tells you about an invoice, such as that it is overdue. The settings of your account choose that time, so your test does.
     *
     * @link https://docs.stripe.com/invoicing/automations
     */
    public function invoice(string $id): InvoiceTimes
    {
        AccountSettings::use($this->settings);
        $this->catchUp();

        return new InvoiceTimes($this->billing, $this->events, $this->billing->allInvoices()[$id] ?? throw new StripeFakeException("There is no invoice '{$id}' in this test. Create it through stripe-php first."));
    }

    /** What the bank decides about a dispute. */
    public function dispute(string $id): DisputeTimes
    {
        return new DisputeTimes($this->disputes, $this->disputes->named($id)->id);
    }

    /**
     * The bank warns that a payment is probably fraud, which often comes before a dispute.
     *
     * @link https://docs.stripe.com/disputes/prevention/fraud-indicators#early-fraud-warnings
     */
    public function warnOfFraud(string $payment): WebhookEvent
    {
        $this->disputes->warn($this->disputes->chargeOf($payment));

        return $this->lastEvent('radar.early_fraud_warning.created');
    }

    /**
     * A payment waits for somebody to look at it. Approve it through stripe-php, or refund it.
     *
     * @link https://docs.stripe.com/radar/reviews
     */
    public function openReview(string $payment): WebhookEvent
    {
        $this->disputes->review($this->disputes->chargeOf($payment));

        return $this->lastEvent('review.opened');
    }

    /**
     * The products and prices of your own Stripe account, with their real IDs, which are there from now on without any events. The command
     * `vendor/bin/stripe-fake copy-catalogue` writes the file from a sandbox.
     *
     * @param  string|array<array-key, mixed>  $catalogue  The path of the file, or what is in it.
     */
    public function hasCatalogue(string|array $catalogue): void
    {
        $this->copiedCatalogue->add(is_string($catalogue) ? CopiedCatalogue::read($catalogue) : $catalogue);
    }

    /**
     * A rule of Radar, in the language of the Dashboard, such as "Block if :card_country: = 'FR'". It decides about every payment by card from
     * now on.
     *
     * @link https://docs.stripe.com/radar/rules/reference
     *
     * @return string Its ID, which the charge names as outcome.rule.
     */
    public function hasRadarRule(string $rule): string
    {
        return $this->radar->add($rule)->id;
    }

    /**
     * The ID that stripe.createRadarSession() gives an application in the browser, for radar_options[session]. Stripe refuses any other.
     *
     * @link https://docs.stripe.com/radar/radar-session
     */
    public function radarSession(?string $account = null): string
    {
        return $this->radar->startSession($account);
    }

    /**
     * What Radar knows about the payments from now on, and the fake cannot, such as the risk score or the country of the IP address. The next
     * call replaces it, and an empty one takes it back.
     *
     * @link https://docs.stripe.com/radar/rules/supported-attributes
     *
     * @param  array<string, string|int|float|bool|null>  $attributes  By name, such as ['risk_score' => 80]. Null is for what Radar does not know either.
     */
    public function radarSees(array $attributes): void
    {
        $this->radar->see($attributes);
    }

    /** What the bank does with a payout: it arrives, or fails. */
    public function payout(string $id): PayoutTimes
    {
        return new PayoutTimes($this->payouts, $id);
    }

    /**
     * While time passes, Stripe pays out what is available on the days of the payout schedule, which is every weekday unless your application
     * changes it. Without this, the money stays until your application makes a payout.
     *
     * @link https://docs.stripe.com/payouts#payout-schedule
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function paysOutAutomatically(?string $account = null): void
    {
        $this->automaticPayouts->begin($account);
    }

    /** What the bank does with a top-up: it succeeds, or fails. */
    public function topUp(string $id): TopUpTimes
    {
        return new TopUpTimes($this->topUps, $id);
    }

    /**
     * What a customer does at a reader for payments in person, after your application gave it something to do.
     *
     * @link https://docs.stripe.com/terminal
     */
    public function reader(string $id): ReaderTimes
    {
        AccountSettings::use($this->settings);

        return new ReaderTimes($this->readerActions, $this->events, $this->readerActions->named($id));
    }

    /**
     * What Stripe decides about a version of an app for your readers, which is a device asset version.
     *
     * @link https://docs.stripe.com/terminal/features/apps-on-devices/app-review
     */
    public function appReview(string $id): AppReview
    {
        return new AppReview($this->terminalUpdates->named($id) ?? throw new StripeFakeException("There is no device asset version {$id} in this test."));
    }

    /**
     * Makes a verification flow, as people do in the dashboard, and returns its ID for the verification_flow parameter of a session.
     *
     * @link https://docs.stripe.com/identity/verification-flows
     *
     * @param  array{document?: array<string, mixed>, email?: array<string, mixed>, id_number?: array<string, mixed>, phone?: array<string, mixed>}  $checks  What it checks, with the options of each, such as ['document' => ['require_matching_selfie' => true], 'email' => ['require_verification' => true]].
     */
    public function verificationFlow(array $checks): string
    {
        return $this->identity->addFlow(VerificationFlow::make($checks));
    }

    /**
     * What a person does on Stripe's page for a verification session, and what Stripe finds.
     *
     * @link https://docs.stripe.com/identity
     */
    public function verification(string $id): VerificationTimes
    {
        return new VerificationTimes($this->identity, $this->events, $this->identity->named($id) ?? throw new StripeFakeException("There is no verification session {$id} in this test."));
    }

    /**
     * What a person does with a card that your application issued.
     *
     * @link https://docs.stripe.com/issuing
     */
    public function issuedCard(string $id): IssuedCardTimes
    {
        return new IssuedCardTimes($this->issuing, $this->issuedPurchases, $this->events, $this->issuing->named($id) ?? throw new StripeFakeException("There is no issued card {$id} in this test."));
    }

    /**
     * What happens to an order of carbon removal after your application placed it.
     *
     * @link https://docs.stripe.com/climate/orders
     */
    public function climateOrder(string $id): ClimateOrderTimes
    {
        return new ClimateOrderTimes($this->climate, $this->events, $this->climate->named($id) ?? throw new StripeFakeException("There is no Climate order {$id} in this test."));
    }

    /**
     * What Stripe does with a product of Climate, such as climsku_vaulted_2026.
     *
     * @link https://docs.stripe.com/climate/orders
     */
    public function climateProduct(string $id): ClimateProductTimes
    {
        return new ClimateProductTimes($this->climate, $this->events, $this->climate->productNamed($id));
    }

    /**
     * Stripe sells a new product of Climate, and tells about it with a climate.product.created event.
     *
     * @link https://docs.stripe.com/climate/orders
     *
     * @param  int  $year  When the carbon is removed.
     * @param  array<string, int>  $pricePerTon  In the smallest unit of each currency, such as ['usd' => 60000]. The fee of 3% is added to it.
     */
    public function addClimateProduct(string $name, int $year, array $pricePerTon, string $metricTons = '1000'): ClimateProductTimes
    {
        return new ClimateProductTimes($this->climate, $this->events, $this->climate->addProduct($name, $year, $pricePerTon, $metricTons));
    }

    /**
     * A customer connects a bank account on Stripe's page, for a Financial Connections session of your application.
     *
     * @link https://docs.stripe.com/financial-connections
     *
     * @param  array{category?: string, display_name?: string|null, institution_name?: string, last4?: string|null, subcategory?: string, supported_payment_method_types?: list<string>}  $details  Of the account. The rest is the test bank of Stripe.
     */
    public function connectBank(string $session, array $details = []): ConnectedBankTimes
    {
        $record = $this->connections->sessionNamed($session) ?? throw new StripeFakeException("There is no Financial Connections session {$session} in this test.");

        return new ConnectedBankTimes($this->connections, $this->events, $this->connections->connect($record, $details));
    }

    /** What happens to a bank account that a customer connected. */
    public function connectedBank(string $id): ConnectedBankTimes
    {
        return new ConnectedBankTimes($this->connections, $this->events, $this->connections->named($id) ?? throw new StripeFakeException("There is no connected bank account {$id} in this test."));
    }

    /**
     * What becomes of a financial report that your application asked for.
     *
     * @link https://docs.stripe.com/reports/api
     */
    public function reportRun(string $id): ReportRunTimes
    {
        return new ReportRunTimes($this->reports, $this->events, $this->reports->named($id) ?? throw new StripeFakeException("There is no report run {$id} in this test."));
    }

    /**
     * What is in a file, such as the CSV of a report or an upload of your application, for a test that looks at it. Your application downloads it
     * from the url of the file.
     *
     * @link https://docs.stripe.com/file-upload#download-file-contents
     */
    public function fileContent(string $id): string
    {
        return $this->files->content($id);
    }

    /**
     * What Stripe has for one type of financial report, such as balance.summary.1.
     *
     * @link https://docs.stripe.com/api/reporting/report_type/object
     */
    public function reportType(string $type): ReportTypeTimes
    {
        return new ReportTypeTimes($this->reports, $this->events, isset(ReportTypes::ALL[$type]) ? $type : throw new StripeFakeException("Stripe has no report type {$type}."));
    }

    /**
     * Sigma runs a query that you scheduled in the dashboard.
     *
     * @link https://docs.stripe.com/sigma/scheduled-queries
     *
     * @param  string|null  $csv  What it found. Without it, the fake runs the query on what happened in the test, which needs the PHP extension sqlite3.
     * @param  string|null  $error  Why it failed.
     */
    public function runScheduledQuery(string $title, string $sql, ?string $csv = null, ?string $error = null): WebhookEvent
    {
        $this->reports->runQuery($title, $sql, $csv, $error);

        return $this->events->last('sigma.scheduled_query_run.created');
    }

    /**
     * Someone saved a query of Sigma in the dashboard, so that your application can change it.
     *
     * @link https://docs.stripe.com/api/sigma/saved_query/update
     *
     * @return string The ID of the query.
     */
    public function hasSavedQuery(string $name, string $sql): string
    {
        return $this->reports->saveQuery($name, $sql);
    }

    /** What Stripe finds out about someone who has a card that your application issued. */
    public function issuedCardholder(string $id): IssuedCardholderTimes
    {
        return new IssuedCardholderTimes($this->issuing, $this->issuing->holderNamed($id) ?? throw new StripeFakeException("There is no cardholder {$id} in this test."));
    }

    /**
     * Your account has real-time authorizations: every purchase with an issued card asks your application first, also one of Stripe's test helpers.
     *
     * Give the event to your webhook route in the function, and return what it answers, such as ['approved' => true]. Null means that there was
     * no answer within 2 seconds. Stripe then declines, and also when it cannot read the answer.
     *
     * With true instead of a function, the local server sends the event to your webhook endpoint and reads its response. In a test without the
     * server, a purchase then waits for issuedCard()->answers().
     *
     * @link https://docs.stripe.com/issuing/controls/real-time-authorizations
     *
     * @param  (Closure(WebhookEvent): (array<string, mixed>|bool|null))|bool|null  $answer  False or null to switch it off again.
     */
    public function asksAboutPurchases(Closure|bool|null $answer): void
    {
        $this->issuedPurchases->rules->answer = $answer instanceof Closure ? $answer : null;
        $this->issuedPurchases->rules->asksByWebhook = $answer === true;
    }

    /**
     * Stripe checks from now on whether a person is complete before it activates their cards, as it does for cards of Celtic Bank. It needs the first
     * and the last name, and when and where the person accepted the terms for authorized users.
     *
     * @link https://docs.stripe.com/issuing/cards/virtual/issue-cards#accept-authorized-user-terms
     */
    public function checksCardholders(): void
    {
        $this->issuedPurchases->rules->checksCardholders = true;
    }

    /**
     * Your account has fraud challenges switched on: Stripe asks a cardholder in a text message about each purchase that it declined for fraud.
     *
     * @link https://docs.stripe.com/issuing/controls/fraud-challenges
     */
    public function challengesFraud(): void
    {
        $this->issuedPurchases->rules->challengesFraud = true;
    }

    /**
     * The payouts of your own account go to a financial account of Treasury, and its top-ups come from there. Stripe only has that in the Dashboard.
     *
     * For a connected account, create an external account with the account number of its financial account.
     *
     * @link https://docs.stripe.com/treasury/connect/legacy/v1/moving-money/payouts
     *
     * @return string The ID of the bank account.
     */
    public function banksWith(string $financialAccount): string
    {
        return $this->payouts->bankWith($financialAccount);
    }

    /** What the card network decides about a purchase with an issued card that your application disputed. */
    public function issuedDispute(string $id): IssuedDisputeTimes
    {
        return new IssuedDisputeTimes($this->issuedPurchases, $this->issuedPurchases->disputeNamed($id) ?? throw new StripeFakeException("There is no dispute {$id} of an issued card in this test."));
    }

    /**
     * What happens to the shared payment token of an AI agent that nobody uses in time. This is a preview of Stripe, which can still change.
     *
     * @link https://docs.stripe.com/agentic-commerce/concepts/shared-payment-tokens
     */
    public function sharedPaymentToken(string $id): SharedPaymentTokenTimes
    {
        return new SharedPaymentTokenTimes($this->sharedTokens, $this->events, $id);
    }

    /**
     * The days pass after which Stripe lets an account use the money of its payments. Until then a transfer or payout
     * fails with balance_insufficient. Stripe sends balance.available.
     *
     * @link https://docs.stripe.com/payouts#standard-payout-timing
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function fundsBecomeAvailable(?string $account = null): void
    {
        $this->balance->settle($account);
    }

    /**
     * What Stripe Tax charges from now on, also with automatic_tax. The fake knows no tax rates.
     *
     * Without a country it is the tax everywhere. When you only name countries or states, Stripe Tax collects nothing in any other one.
     * Call it again for another place or tax code. The one that names the tax code counts first, and then the one with the closest place.
     *
     * @link https://docs.stripe.com/tax/set-up
     * @link https://docs.stripe.com/tax/tax-codes
     *
     * @param  float  $percentage  Such as 20.
     * @param  string  $type  What Stripe calls the tax, such as vat, gst or sales_tax.
     * @param  string|null  $country  Where the customer is, such as GB.
     * @param  string|null  $state  The code of a state or province, such as WA.
     * @param  string|null  $city  Such as Seattle. The percentage is the whole one there, with that of the state.
     * @param  string|null  $taxCode  For products with this tax code only, such as txcd_35010000 for books.
     */
    public function chargesTax(float $percentage, string $type = 'vat', ?string $country = null, ?string $state = null, ?string $city = null, ?string $taxCode = null): void
    {
        $this->tax->charge($percentage, $type, $country, $state, $city, $taxCode);
    }

    /**
     * What Stripe Tax charges for a state of the United States, its county, its city and its districts, one by one.
     *
     * An invoice shows them as one tax, like with Stripe. A calculation of the Stripe Tax API and the reports about tax show each of them.
     *
     * @link https://docs.stripe.com/tax/calculating#tax-breakdowns
     *
     * @param  string  $state  Its code, such as NY.
     * @param  float  $percentage  Of the state alone, such as 4.
     * @param  array<string, float|int>  $county  Such as ['Nassau' => 4.25]. A percentage of 0 is a county without a tax of its own.
     * @param  array<string, float|int>  $city  Such as ['New York (New York)' => 4.5].
     * @param  array<string, float|int>  $districts  Such as ['Metropolitan Commuter Transportation District' => 0.375].
     * @param  string|null  $in  The city in the address of the customer, such as Garden City. The whole state when null.
     * @param  string|null  $taxCode  For products with this tax code only. A place that you leave out charges what it charges for others.
     */
    public function chargesSalesTax(string $state, float $percentage, array $county = [], array $city = [], array $districts = [], ?string $in = null, ?string $taxCode = null): void
    {
        $this->tax->chargeSales($state, $percentage, $county, $city, $districts, $in, $taxCode);
    }

    /**
     * Where Stripe Tax finds an IP address, for a customer with tax[ip_address] and no address. The fake cannot look it up.
     *
     * @link https://docs.stripe.com/tax/customer-locations#ip-address-accuracy
     *
     * @param  string|null  $country  Such as GB. Null when Stripe cannot tell.
     * @param  string|null  $state  Such as WA.
     */
    public function locatesIpAddress(string $address, ?string $country, ?string $state = null): void
    {
        $this->tax->findIpAddress($address, $country, $state);
    }

    /**
     * Your account may capture more than a card holds, which it asks for with request_overcapture. How much more depends on the brand of the
     * card, your country and what your business sells, so the test names it.
     *
     * @link https://docs.stripe.com/payments/overcapture#availability
     *
     * @param  float  $percentage  How much more, such as 15 for most businesses with Visa.
     */
    public function allowsOvercapture(float $percentage): void
    {
        if ($percentage <= 0 || $percentage > 100) {
            throw new StripeFakeException("{$percentage} is not a limit of overcapture. Use the percentage for your kind of business, such as 15.");
        }
        $this->settings->overcapture = $percentage;
    }

    /**
     * Your account still saves cards for customers from tokens such as tok_visa. Stripe refused that in every account in which we tried it, so the
     * fake refuses it too. From now on createSource() and the source of a customer take Stripe's test tokens for cards.
     *
     * @link https://docs.stripe.com/payments/payment-methods/transitioning
     */
    public function acceptsCardTokens(): void
    {
        $this->settings->takesCardTokens = true;
    }

    /**
     * Your account may send the numbers of cards to Stripe, which most may not. From now on the fake takes those of Stripe's common test cards.
     *
     * @link https://support.stripe.com/questions/enabling-access-to-raw-card-data-apis
     */
    public function acceptsCardNumbers(): void
    {
        $this->settings->takesCardNumbers = true;
    }

    /**
     * Your account may forward requests with a card in them to another payment processor, and this is what that one answers. No request leaves
     * the test. Without this the fake refuses to forward, as Stripe does until you ask for access.
     *
     * @param  string  $url  Where the request goes.
     * @param  array<string, string>  $headers  Of the answer, by name.
     *
     * @link https://docs.stripe.com/payments/forwarding
     */
    public function forwardsRequests(string $url, string $body = '{}', int $status = 200, array $headers = []): void
    {
        $this->forwarding->answer($url, $body, $status, $headers);
    }

    /**
     * These payment methods are not switched on in your account. From now on payments, setups, subscriptions and Checkout refuse them. The fake
     * takes every other one that it knows.
     *
     * @link https://dashboard.stripe.com/settings/payment_methods
     *
     * @param  string  ...$types  Such as klarna and sepa_debit. A second call replaces those of the first one.
     */
    public function switchesOff(string ...$types): void
    {
        foreach ($types as $type) {
            if ($type === PaymentTypes::CARD || ! in_array($type, PaymentTypes::known(), true)) {
                throw new StripeFakeException("switchesOff() takes types of payment methods, such as klarna and sepa_debit, and not '{$type}'.");
            }
        }
        $this->settings->switchedOff = array_values($types);
    }

    /**
     * What Stripe keeps of each payment from now on. Your prices are in your contract with Stripe, so the fake takes nothing by itself.
     *
     * The amounts are in the smallest unit of the currency of your account. A refund gives no fee back.
     *
     * @link https://stripe.com/pricing
     *
     * @param  float  $percentage  Of each payment, such as 1.5.
     * @param  int  $fixed  For each payment, such as 20.
     * @param  int  $dispute  For each dispute.
     * @param  int  $failedDebit  For each direct debit that fails days later.
     */
    public function chargesFees(float $percentage, int $fixed = 0, int $dispute = 0, int $failedDebit = 0): void
    {
        $this->settings->settlement->charge($percentage, $fixed, $dispute, $failedDebit);
    }

    /**
     * The currency in which your account is paid out. Payments in another one are converted from now on.
     *
     * @link https://docs.stripe.com/currencies/conversions
     *
     * @param  string  $currency  Such as gbp.
     * @param  array<string, float|int|null>  $rates  The exchange_rate of every other currency, such as ['usd' => 0.79, 'jpy' => 0.48], for amounts in
     *                                                the smallest unit of both. Null for a currency that your account keeps.
     * @param  float  $conversionFee  The percentage that Stripe keeps for a conversion, such as 2.
     */
    public function settlesIn(string $currency, array $rates = [], float $conversionFee = 0): void
    {
        $this->settings->settlement->settle($currency, $rates, $conversionFee);
    }

    /**
     * Amounts below Stripe's minimum are charged from now on, for tests in which the amount does not matter. Stripe refuses them.
     *
     * @link https://docs.stripe.com/currencies#minimum-and-maximum-charge-amounts
     */
    public function acceptsSmallAmounts(): void
    {
        $this->settings->takesSmallAmounts = true;
    }

    /**
     * From now on completes() fails the test when the page asks for a shipping address and the test gives none.
     *
     * @link https://docs.stripe.com/payments/collect-addresses
     */
    public function requiresShippingAddress(): void
    {
        $this->checkout->requiresAddress = true;
    }

    /**
     * What a customer does on the page of a Checkout Session, such as paying.
     *
     * @param  string  $session  Its ID, or the address that your application sends the customer to.
     */
    public function checkout(string $session): CheckoutPage
    {
        AccountSettings::use($this->settings);

        return new CheckoutPage($this->checkout, Checkout::idIn($session));
    }

    /**
     * A customer opens a payment link, which gives them a Checkout Session of their own. Its ID is in the "id" of the page.
     *
     * @link https://docs.stripe.com/payment-links
     *
     * @param  string  $link  Its ID, or its address.
     */
    public function openPaymentLink(string $link): CheckoutPage
    {
        AccountSettings::use($this->settings);

        return $this->checkout($this->paymentLinks->open($link, $this->events->version()));
    }

    /**
     * The last event of one type that Stripe would have sent to your webhook endpoint. Nothing is delivered: sign
     * the event and send it to your application yourself.
     *
     * @link https://docs.stripe.com/api/events/types
     *
     * @param  string  $type  Such as 'payment_intent.succeeded', or 'v1.payment_intent.succeeded' for the thin event about it.
     */
    public function lastEvent(string $type): WebhookEvent
    {
        $this->catchUp();

        return preg_match('/^v[12]\./', $type) === 1 ? $this->thinEvents->last($type) : $this->events->last($type);
    }

    /**
     * Hands every event since the last call to your webhook route, in order, also those that your application causes meanwhile.
     *
     * When your route or an assertion throws, the next call begins with the same event again, as Stripe does with a failed webhook.
     * webhooksArrive() changes the order, and how often each comes.
     *
     * @link https://docs.stripe.com/webhooks
     *
     * @param  callable(SignedWebhook, WebhookEvent): mixed  $deliver  Sends one to your application.
     * @param  string  $secret  The signing secret that your application checks with.
     * @param  list<string>  $types  Those that your endpoint listens to, such as 'invoice.paid'. All of them when it is ['*'].
     * @param  bool|null  $connect  Stripe sends the events of connected accounts only to an endpoint made for them, and no others to that one. True
     *                              when yours is such an endpoint, and null when you have one of each at the same address.
     * @return list<WebhookEvent> The delivered ones.
     */
    public function deliverWebhooks(callable $deliver, #[SensitiveParameter] string $secret = 'whsec_test', array $types = ['*'], ?bool $connect = false): array
    {
        $this->events->ensureAreTypes($types);
        $this->catchUp();
        if ($this->isDelivering) {
            return []; // The call that is going on does it.
        }
        if ($this->arrivals->are(Arrivals::AT_ONCE)) {
            throw new StripeFakeException("Webhooks that arrive 'at_once' need an application that runs on its own. Use the local server for that: https://jonobuilds.github.io/stripe-fake/guide/webhooks#two-at-once");
        }
        $this->isDelivering = true;
        $start = $this->delivered;
        $done = $failed = [];
        try {
            while (true) {
                $new = $this->nextWebhooks($types, $connect);
                if ($new === [] && $failed === []) {
                    return $done;
                }
                $waiting = count($failed);
                $hasNew = $new !== [];
                $round = $hasNew ? $this->arrivals->arrange($new) : $failed;
                $failed = $hasNew ? $failed : [];
                foreach ($round as $event) {
                    if (count($done) === self::MOST_WEBHOOKS) {
                        throw new StripeFakeException('Your application causes a new webhook with every one that it gets, such as an update of the object that the webhook is about.');
                    }
                    try {
                        $this->deliver($event, $deliver, $secret);
                        $done[] = $event;
                    } catch (Throwable $refusal) {
                        // Stripe sends it again after others, which can be what the application waits for.
                        if ($this->arrivals->are('in_order') || $refusal instanceof StripeFakeException) {
                            throw $refusal;
                        }
                        $failed[] = $event;
                    }
                }
                if (! $hasNew && count($failed) === $waiting && isset($refusal)) {
                    throw $refusal;
                }
            }
        } catch (Throwable $refusal) {
            $this->delivered = $this->arrivals->are('in_order') && isset($event) ? $this->before($event) : $start;

            throw $refusal;
        } finally {
            $this->isDelivering = false;
        }
    }

    /**
     * How your webhooks arrive from now on, with deliverWebhooks() and from the local server. Stripe promises neither that they come in order nor
     * that each comes once, so your application has to end up the same with all of these:
     *
     * - in_order: each once, as they happened. This is the default.
     * - repeated: each twice in a row.
     * - repeated_later: all of them, and then all of them again.
     * - reversed: the last one first.
     * - shuffled: in another order, which is the same each time.
     * - interrupted: your application stops in the middle, at each request to Stripe and each call of mayBeInterrupted(), and gets the webhook again.
     * - at_once: each twice at the same moment. Only from the local server.
     *
     * With all but the first, a webhook that your application refuses comes again after the others, as long as that helps.
     *
     * @link https://docs.stripe.com/webhooks#event-ordering
     * @link https://docs.stripe.com/webhooks#handle-duplicate-events
     *
     * @param  int  $seed  Another number gives another order for shuffled.
     */
    public function webhooksArrive(string $how, int $seed = 1): void
    {
        $this->arrivals->change($how, $seed);
        foreach ($this->others as $other) {
            $other->arrivals->follow($this->arrivals);
        }
    }

    /**
     * A point where your application can stop when webhooks arrive as interrupted. Call it after each write to your database. Otherwise it does nothing.
     */
    public function mayBeInterrupted(): void
    {
        $this->client->interruption->pass();
    }

    /**
     * How the server delivers.
     *
     * @internal
     */
    public function arrivals(): Arrivals
    {
        return $this->arrivals;
    }

    /**
     * Those that happened since the last time. In order there is one at a time, so that a refused one is the first of the next call.
     *
     * @param  list<string>  $types
     * @return list<WebhookEvent>
     */
    private function nextWebhooks(array $types, ?bool $connect): array
    {
        $new = [];
        $from = $connect === null ? min($this->delivered) : $this->delivered[(int) $connect];
        for ($place = $from; $place < count($this->events->sent) && ($new === [] || ! $this->arrivals->are('in_order')); $place++) {
            $event = $this->events->sent[$place];
            $isConnect = (int) ($event->account !== null);
            foreach ($connect === null ? [0, 1] : [(int) $connect] as $endpoint) {
                $isNew = $place >= $this->delivered[$endpoint];
                $this->delivered[$endpoint] = max($this->delivered[$endpoint], $place + 1);
                if ($endpoint === $isConnect && $isNew && (in_array('*', $types, true) || in_array($event->type, $types, true))) {
                    $new[] = $event;
                }
            }
        }

        return $new;
    }

    /** @return array{int, int} So that the next call begins with this event again. */
    private function before(WebhookEvent $event): array
    {
        $place = (int) array_search($event, $this->events->sent, true);

        return [min($this->delivered[0], $place), min($this->delivered[1], $place)];
    }

    /** @param  callable(SignedWebhook, WebhookEvent): mixed  $deliver */
    private function deliver(WebhookEvent $event, callable $deliver, #[SensitiveParameter] string $secret): void
    {
        // Each webhook is a request of its own to the application, so what it sets there ends with it. Cashier turns on automatic retries,
        // which would hide a second charge later in the same test.
        $send = function () use ($event, $deliver, $secret): void {
            $retries = Stripe::getMaxNetworkRetries();
            try {
                $deliver($event->signedWith($secret), $event);
            } finally {
                Stripe::setMaxNetworkRetries($retries);
            }
        };
        $interruption = $this->arrivals->interruption;
        $isInterrupted = $this->arrivals->are(Arrivals::INTERRUPTED);
        for ($point = 1; $isInterrupted; $point++) {
            if ($point > Arrivals::MOST_POINTS) {
                throw new StripeFakeException("Your application did not get to the end of {$event->type}, although it was sent ".Arrivals::MOST_POINTS.' times.');
            }
            $interruption->stopAt($point);
            try {
                $send();
                $isInterrupted = $interruption->end();
            } catch (Throwable $thrown) {
                if (! $interruption->end()) {
                    throw $thrown;
                }
            }
        }

        // After an interruption, once more: the application was done, but Stripe did not hear it.
        $send();
    }

    /**
     * The API version of your webhook endpoint, when it is not the one that your application makes its requests with. Events have it from now on.
     *
     * @link https://docs.stripe.com/webhooks/versioning
     *
     * @param  string  $version  Such as '2025-03-31.basil'. It can be older than those of stripe-php, back to '2017-04-06'.
     */
    public function webhooksHaveVersion(string $version): void
    {
        self::ensureEventsHave($version);
        $this->events->received = ApiVersion::tryFrom($version) ?? ApiVersion::August2023;
        $this->events->receivedOlder = OlderVersions::has($version) ? $version : null;
    }

    /**
     * What your webhooks lose in another API version, such as a newer one. The first call for a version begins to compare, so call it before your
     * application does anything. What your application receives stays the same.
     *
     * @link https://docs.stripe.com/webhooks/versioning
     *
     * @param  string  $version  Such as '2025-03-31.basil'.
     * @param  list<string>  $types  Those that your endpoint listens to, such as 'invoice.paid'. All of them when it is ['*'].
     */
    public function webhookUpgrade(string $version, array $types = ['*']): WebhookUpgrade
    {
        self::ensureEventsHave($version);
        $this->catchUp();
        $this->events->ensureAreTypes($types);
        $isBegun = isset($this->events->compared[$version]);
        $before = $this->events->compared[$version] ??= count($this->events->sent);

        return new WebhookUpgrade($version, $types, $before, $isBegun, function () use ($before): array {
            $this->catchUp();

            return array_slice($this->events->sent, $before);
        });
    }

    private static function ensureEventsHave(string $version): void
    {
        if (ApiVersion::tryFrom($version) === null && ! OlderVersions::has($version)) {
            throw new StripeFakeException(sprintf("stripe-fake can send events in the API versions from %s to %s, and not in '%s'.", OlderVersions::oldest(), ApiVersion::newest()->value, $version));
        }
    }

    /**
     * The bank gave a customer a new card, and the card network told Stripe. Your application made no request.
     *
     * @link https://docs.stripe.com/payments/cards/overview#automatic-card-updates
     *
     * @param  string|null  $last4  The end of the new number. The same number when null.
     * @return WebhookEvent payment_method.automatically_updated.
     */
    public function renewCard(string $paymentMethod, int $expMonth, int $expYear, ?string $last4 = null): WebhookEvent
    {
        $card = $this->vault->card($paymentMethod);
        if ($card === null || $card->type() !== PaymentTypes::CARD || $card->customer === null) {
            throw new StripeFakeException("{$paymentMethod} is not a card that a customer of this test has saved.");
        }
        if ($expMonth < 1 || $expMonth > 12 || $expYear < 2000 || preg_match('/^\d{4}$/', $last4 ?? '0000') !== 1) {
            throw new StripeFakeException('A card has a month from 1 to 12, a year with four digits and, when its number is new, the last four digits of that.');
        }
        $before = clone $card;
        [$card->expiryMonth, $card->expiryYear, $card->renewedAs] = [$expMonth, $expYear, $last4 ?? $card->renewedAs];
        $this->events->changed('payment_method.automatically_updated', $before, $card);

        return $this->lastEvent('payment_method.automatically_updated');
    }

    /**
     * What the government answers when Stripe asks it about a tax ID from Australia, the EU or the United Kingdom. Stripe sends customer.tax_id.updated for that of a customer.
     *
     * @link https://docs.stripe.com/billing/customer/tax-ids#validation
     *
     * @param  string  $status  verified, unverified, unavailable or pending.
     * @param  string|null  $name  The name that the government has for it.
     * @param  string|null  $address  The address that the government has for it.
     */
    public function verifyTaxId(string $id, string $status = 'verified', ?string $name = null, ?string $address = null): void
    {
        $this->catchUp();
        $this->taxIds->verify($id, $status, $name, $address);
    }

    /** @return list<WebhookEvent> Every event so far, in order. Stripe does not promise to deliver them in order. */
    public function events(): array
    {
        $this->catchUp();

        return $this->events->sent;
    }

    /**
     * An event that the fake does not build, with the object that you describe.
     *
     * @param  array<array-key, mixed>|string  $object  Or the ID of one that the fake has, which the event then shows as it is now.
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function customEvent(string $type, array|string $object, ?string $account = null): WebhookEvent
    {
        if (is_string($object)) {
            $object = $this->library->any($object, $account) ?? throw new StripeFakeException("There is no object with the ID {$object} on this account in this test.");
        }

        return $this->events->custom($type, $object, $account);
    }

    /**
     * Answers an endpoint that the fake does not support. It also takes priority over one that it does.
     *
     * @param  array<array-key, mixed>  $body
     */
    public function respondTo(string $method, string $path, array $body, int $status = 200): void
    {
        if (! in_array(strtoupper($method), ['GET', 'POST', 'DELETE'], true)) {
            throw new StripeFakeException("'{$method}' would never match. Stripe has GET, POST and DELETE.");
        }
        if (preg_match('#^/(v\d+|oauth)(/[^/?\s]+)+$#', $path) !== 1) {
            throw new StripeFakeException("'{$path}' would never match. Give the path alone, such as '/v1/coupons', without a host or query string.");
        }

        $this->client->respondTo($method, $path, new Response($status, $body));
    }

    /** @return list<RecordedRequest> */
    public function requests(): array
    {
        return $this->client->requests;
    }

    /**
     * Also those with the keys of accountWithKey().
     *
     * @internal
     *
     * @return list<RecordedRequest>
     */
    public function requestsOfAllAccounts(): array
    {
        return [...$this->requests(), ...array_merge(...array_map(fn (self $other): array => $other->requestsOfAllAccounts(), array_values($this->others)))];
    }

    /** @return list<Capture> Every time money was taken on any account, including automatic captures. */
    public function captures(): array
    {
        $this->catchUp();

        return $this->paymentIntents->captured;
    }

    /** @param  string|null  $account  A connected account. Your own account when null. */
    public function timesCaptured(?string $account = null): int
    {
        return count($this->of($this->captures(), $account));
    }

    /**
     * The total captured in one currency, in its smallest unit.
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function captured(string $currency, ?string $account = null): int
    {
        return $this->total($this->of($this->captures(), $account), $currency);
    }

    /** @return list<RefundRecord> Every refund on any account, including those that are pending or have failed. */
    public function refunds(): array
    {
        $this->catchUp();

        return $this->refunds->records();
    }

    /**
     * How many refunds have succeeded and not failed since.
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function timesRefunded(?string $account = null): int
    {
        return count($this->of($this->succeededRefunds(), $account));
    }

    /**
     * The total refunded in one currency, in its smallest unit. Pending and failed refunds do not count.
     *
     * @param  string|null  $account  A connected account. Your own account when null.
     */
    public function refunded(string $currency, ?string $account = null): int
    {
        return $this->total($this->of($this->succeededRefunds(), $account), $currency);
    }

    /** @return list<RefundRecord> */
    private function succeededRefunds(): array
    {
        return array_values(array_filter($this->refunds(), fn (RefundRecord $refund): bool => $refund->status === 'succeeded'));
    }

    /**
     * @template T of Capture|RefundRecord
     *
     * @param  list<T>  $movements
     * @return list<T>
     */
    private function of(array $movements, ?string $account): array
    {
        if ($account !== null && preg_match('/^acct_\w+$/', $account) !== 1) {
            throw new StripeFakeException("'{$account}' is not the ID of an account. Give one such as acct_123, or null for your own.");
        }

        return array_values(array_filter($movements, fn (Capture|RefundRecord $movement): bool => $movement->account === $account));
    }

    /** @param  list<Capture|RefundRecord>  $movements */
    private function total(array $movements, string $currency): int
    {
        if (preg_match('/^[a-z]{3}$/', $currency) !== 1) {
            throw new StripeFakeException("'{$currency}' is not a currency as Stripe writes it. Use lowercase, such as 'gbp'.");
        }
        if (! ChargeLimits::isCurrency($currency)) {
            throw new StripeFakeException("Stripe has no currency '{$currency}'.");
        }

        return array_sum(array_map(
            fn (Capture|RefundRecord $movement): int => $movement->currency === $currency ? $movement->amount : 0,
            $movements,
        ));
    }

    /**
     * stripe-php has a public getter from version 16. Before that the client is a private property of a
     * release line that no longer changes, so reading it by reflection is safe. It is never written that way.
     */
    private static function currentClient(string $getter, string $property): mixed
    {
        return is_callable([ApiRequestor::class, $getter])
            ? ApiRequestor::{$getter}()
            : (new ReflectionProperty(ApiRequestor::class, $property))->getValue();
    }
}
