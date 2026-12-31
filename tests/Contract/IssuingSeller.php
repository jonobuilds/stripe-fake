<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Issuing\Card;
use Stripe\Issuing\Cardholder;
use Stripe\StripeClient;
use Stripe\Treasury\FinancialAccount;

/** The connected account in the US sandbox that has cards and a financial account. Stripe takes minutes to open one, so the stories share it. */
final readonly class IssuingSeller
{
    public const HOME = ['line1' => '510 Townsend St', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94103', 'country' => 'US'];

    private const NAME = 'stripe-fake issuing seller';

    private const FEATURES = [
        'card_issuing' => ['requested' => true], 'deposit_insurance' => ['requested' => true], 'financial_addresses' => ['aba' => ['requested' => true]], 'inbound_transfers' => ['ach' => ['requested' => true]],
        'intra_stripe_flows' => ['requested' => true], 'outbound_payments' => ['ach' => ['requested' => true], 'us_domestic_wire' => ['requested' => true]], 'outbound_transfers' => ['ach' => ['requested' => true], 'us_domestic_wire' => ['requested' => true]],
    ];

    /** @param  StripeClient  $stripe  Makes its requests for the seller. */
    private function __construct(private Story $story, public string $id, public StripeClient $stripe, public string $money) {}

    /**
     * @param  bool  $isNew  Whether the story needs a financial account of its own. A seller has three at most, so the story has to close it.
     */
    public static function of(Story $story, bool $isNew = false): self
    {
        $id = $story->isReal() ? self::find($story->stripe) : $story->seller();
        $story->follow('', $id);
        $story->inTheFake(fn (StripeFake $fake) => $fake->checksCardholders());
        $stripe = new StripeClient(['api_key' => $story->stripe->getApiKey(), 'stripe_account' => $id, 'stripe_version' => $story->stripe->getStripeVersion()]);

        return new self($story, $id, $stripe, self::money($story, $stripe, $isNew)->id);
    }

    /** The ID of a second financial account, which stays as well. */
    public function otherMoney(): string
    {
        return self::money($this->story, $this->stripe, of: 'stripe-fake other account')->id;
    }

    /** @param  array<string, mixed>  $with */
    public function card(array $with = []): Card
    {
        return $this->stripe->issuing->cards->create($with + ['cardholder' => $this->cardholder(), 'currency' => 'usd', 'type' => 'virtual', 'status' => 'active', 'financial_account' => $this->money]);
    }

    public function cardholder(): string
    {
        $terms = ['card_issuing' => ['user_terms_acceptance' => ['date' => $this->story->start, 'ip' => '8.8.8.8']]];

        $made = $this->stripe->issuing->cardholders->create([
            'name' => 'Jenny Rosen', 'type' => 'individual', 'email' => 'jenny@example.com', 'phone_number' => '+14155550123', 'billing' => ['address' => self::HOME], 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen'] + $terms,
        ])->id;
        $this->story->inTheFake(fn (StripeFake $fake) => $fake->timePasses('10 seconds'));
        $this->story->soon(fn () => $this->stripe->issuing->cardholders->retrieve($made), fn (Cardholder $one): bool => $one->requirements->disabled_reason === null, 30);

        return $made;
    }

    private static function find(StripeClient $stripe): string
    {
        foreach ($stripe->accounts->all(['limit' => 100])->autoPagingIterator() as $account) {
            if (($account->metadata['name'] ?? null) === self::NAME) {
                return $account->id;
            }
        }
        $terms = ['tos_acceptance' => ['date' => time(), 'ip' => '8.8.8.8']];
        $isAsked = ['requested' => true];
        $account = $stripe->accounts->create($terms + [
            'type' => 'custom', 'country' => 'US', 'metadata' => ['name' => self::NAME], 'business_type' => 'individual', 'external_account' => 'btok_us_verified',
            'capabilities' => ['card_issuing' => $isAsked, 'treasury' => $isAsked, 'transfers' => $isAsked, 'card_payments' => $isAsked],
            'business_profile' => ['mcc' => '5734', 'url' => 'https://accessible.stripe.com', 'annual_revenue' => ['amount' => 100000, 'currency' => 'usd', 'fiscal_year_end' => '2025-12-31'], 'estimated_worker_count' => 1],
            'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'email' => 'jenny@example.com', 'phone' => '0000000000', 'id_number' => '000000000', 'dob' => ['day' => 1, 'month' => 1, 'year' => 1901], 'address' => ['line1' => 'address_full_match', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94111']],
            'settings' => ['card_issuing' => $terms, 'treasury' => $terms],
        ]);
        for ($tries = 0; $tries < 60 && ($account->capabilities['treasury'] ?? null) !== 'active'; $tries++) {
            sleep(5);
            $account = $stripe->accounts->retrieve($account->id);
        }

        return $account->id;
    }

    private static function money(Story $story, StripeClient $stripe, bool $isNew = false, string $of = self::NAME): FinancialAccount
    {
        $accounts = $stripe->treasury->financialAccounts;
        foreach ($isNew ? [] : $accounts->all(['limit' => 100])->data as $account) {
            if ($account->status === 'open' && ($account->metadata['name'] ?? null) === $of) {
                return $account;
            }
        }
        $account = $accounts->create(['supported_currencies' => ['usd'], 'features' => self::FEATURES, 'metadata' => $isNew ? [] : ['name' => $of]]);
        $account = $story->soon(fn () => $accounts->retrieve($account->id), fn (FinancialAccount $one): bool => ($one->pending_features ?? []) === [], 120);
        $stripe->testHelpers->treasury->receivedCredits->create(['financial_account' => $account->id, 'network' => 'ach', 'amount' => $isNew ? 100000 : 5000000, 'currency' => 'usd']);

        return $account;
    }
}
