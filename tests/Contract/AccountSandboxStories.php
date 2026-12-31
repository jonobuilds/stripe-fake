<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Account;
use Stripe\Capability;
use Stripe\Collection;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/** Stories about what a connected account needs before it can take money, and how it gets ready. */
final class AccountSandboxStories
{
    private const BOTH = ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]];

    private const TRANSFERS = ['transfers' => ['requested' => true]];

    private const BIRTHDAY = ['day' => 1, 'month' => 1, 'year' => 1901];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $stories = [];
        foreach (['US' => ['individual', 'company', 'non_profit', 'government_entity'], 'GB' => ['individual', 'company', 'non_profit'], 'DE' => ['individual', 'company'], 'JP' => ['individual', 'company'], 'CA' => ['individual', 'company'], 'SG' => ['individual', 'company']] as $country => $types) {
            $stories["account: what one in {$country} needs"] = function (Story $story) use ($country, $types): void {
                self::make($story, 'unknown', ['type' => 'custom', 'country' => $country, 'capabilities' => self::BOTH]);
                foreach ($types as $type) {
                    self::make($story, $type, ['type' => 'custom', 'country' => $country, 'capabilities' => self::BOTH, 'business_type' => $type]);
                }
            };
        }

        return $stories + [
            'account: what one of each type needs' => function (Story $story): void {
                foreach (['express', 'standard'] as $type) {
                    self::make($story, $type, ['type' => $type, 'country' => 'US']);
                    self::make($story, "{$type}, with capabilities", ['type' => $type, 'country' => 'US', 'capabilities' => self::BOTH]);
                    self::make($story, "{$type}, individual", ['type' => $type, 'country' => 'US', 'capabilities' => self::BOTH, 'business_type' => 'individual']);
                }
                self::make($story, 'nothing at all', []);
            },
            'account: what one for transfers needs' => function (Story $story): void {
                self::make($story, 'unknown', ['type' => 'custom', 'country' => 'US', 'capabilities' => self::TRANSFERS]);
                foreach (['individual', 'company', 'non_profit', 'government_entity'] as $type) {
                    self::make($story, $type, ['type' => 'custom', 'country' => 'US', 'capabilities' => self::TRANSFERS, 'business_type' => $type]);
                }
            },
            'account: what nobody can make' => function (Story $story): void {
                $wrong = [
                    'without capabilities' => ['type' => 'custom', 'country' => 'US'],
                    'card payments only' => ['type' => 'custom', 'country' => 'US', 'capabilities' => ['card_payments' => ['requested' => true]]],
                    'transfers in Great Britain' => ['type' => 'custom', 'country' => 'GB', 'capabilities' => self::TRANSFERS],
                    'transfers of a standard account' => ['type' => 'standard', 'country' => 'US', 'capabilities' => self::TRANSFERS],
                    'a business type that is not there' => ['type' => 'custom', 'country' => 'AE', 'capabilities' => self::BOTH, 'business_type' => 'individual'],
                    ...(Version::isBefore('2023-10-16') ? [] : ['a type and a controller' => ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH, 'controller' => ['fees' => ['payer' => 'application']]]]),
                    'an unknown country' => ['type' => 'express', 'country' => 'XX'],
                    'an unknown capability' => ['type' => 'express', 'country' => 'US', 'capabilities' => ['flying' => ['requested' => true]]],
                    'an individual with a company' => ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH, 'business_type' => 'individual', 'company' => ['name' => 'Tea Shop']],
                    'a company with an individual' => ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH, 'business_type' => 'company', 'individual' => ['first_name' => 'Jenny']],
                    'an unknown token' => ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH, 'external_account' => 'btok_nope'],
                ];
                foreach ($wrong as $name => $params) {
                    self::make($story, $name, $params);
                }
            },
            'account: a person in the US gives everything' => function (Story $story): void {
                $id = self::make($story, 'made', ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH])->id;
                self::steps($story, $id, [
                    'a product' => ['business_profile' => ['product_description' => 'We sell tea and mugs to people']],
                    'a code' => ['business_profile' => ['mcc' => '5734']],
                    'an address on the web' => ['business_profile' => ['url' => 'https://accessible.stripe.com']],
                    'a name of the shop' => ['business_profile' => ['name' => 'Jenny Tea']],
                    'an individual' => ['business_type' => 'individual'],
                    'a name' => ['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen']],
                    'a birthday' => ['individual' => ['dob' => self::BIRTHDAY]],
                    'how to reach them' => ['individual' => ['email' => 'jenny@example.com', 'phone' => '0000000000']],
                    'an address' => ['individual' => ['address' => ['line1' => 'address_full_match', 'city' => 'Oakland', 'state' => 'CA', 'postal_code' => '94612']]],
                    'a number' => ['individual' => ['ssn_last_4' => '0000']],
                    'the terms' => ['tos_acceptance' => ['date' => $story->start, 'ip' => '8.8.8.8']],
                    'a bank account' => ['external_account' => 'btok_us_verified'],
                ]);
                self::ready($story, $id);
            },
            'account: a person who first gets transfers and then takes cards' => function (Story $story): void {
                $id = self::make($story, 'made', [
                    'type' => 'custom', 'country' => 'US', 'capabilities' => self::TRANSFERS, 'business_type' => 'individual', 'business_profile' => ['url' => 'https://accessible.stripe.com'],
                    'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen'], 'tos_acceptance' => ['date' => $story->start, 'ip' => '8.8.8.8'], 'external_account' => 'btok_us_verified',
                ])->id;
                $story->tell('its capabilities', fn () => self::requested($story->stripe, $id));
                self::steps($story, $id, ['cards' => ['capabilities' => ['card_payments' => ['requested' => true]]]]);
                $story->tell('its capabilities then', fn () => self::requested($story->stripe, $id));
            },
            'account: a person in Great Britain gives everything' => function (Story $story): void {
                $id = self::make($story, 'made', ['type' => 'custom', 'country' => 'GB', 'capabilities' => self::BOTH, 'business_type' => 'individual'])->id;
                self::steps($story, $id, [
                    'half of it' => ['business_profile' => ['mcc' => '5734', 'url' => 'https://accessible.stripe.com'], 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'email' => 'jenny@example.com', 'phone' => '0000000000']],
                    'the rest' => ['individual' => ['dob' => self::BIRTHDAY, 'address' => ['line1' => 'address_full_match', 'city' => 'London', 'postal_code' => 'WC32 4AP']], 'tos_acceptance' => ['date' => $story->start, 'ip' => '8.8.8.8'], 'external_account' => 'btok_gb'],
                ]);
                self::ready($story, $id);
            },
            'account: a company in the US gives everything' => function (Story $story): void {
                $stripe = $story->stripe;
                $id = self::make($story, 'made', ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH, 'business_type' => 'company'])->id;
                $address = ['line1' => 'address_full_match', 'city' => 'Oakland', 'state' => 'CA', 'postal_code' => '94612'];
                self::steps($story, $id, [
                    'the company' => ['company' => ['name' => 'Jenny Tea Shop', 'phone' => '0000000000', 'address' => $address]],
                    'its number' => ['company' => ['tax_id' => '000000000']],
                    'the rest of it' => ['business_profile' => ['mcc' => '5734', 'url' => 'https://accessible.stripe.com'], 'tos_acceptance' => ['date' => $story->start, 'ip' => '8.8.8.8'], 'external_account' => 'btok_us_verified'],
                ]);
                $person = $story->tell('a person', fn () => $stripe->accounts->createPerson($id, ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'relationship' => ['representative' => true]]));
                $story->tell('after a person', fn () => $stripe->accounts->retrieve($id));
                $story->tell('more of them', fn () => $stripe->accounts->updatePerson($id, $person->id, ['email' => 'jenny@example.com', 'phone' => '0000000000', 'dob' => self::BIRTHDAY, 'address' => $address, 'ssn_last_4' => '0000', 'relationship' => ['title' => 'CEO']]));
                $story->tell('after more of them', fn () => $stripe->accounts->retrieve($id));
                $owner = $story->tell('an owner', fn () => $stripe->accounts->createPerson($id, ['first_name' => 'Kathleen', 'last_name' => 'Banks', 'relationship' => ['owner' => true, 'percent_ownership' => 80]]));
                $story->tell('after an owner', fn () => $stripe->accounts->retrieve($id));
                $story->tell('the owner is reached', fn () => $stripe->accounts->updatePerson($id, $owner->id, ['email' => 'kathleen@example.com']));
                $story->tell('after that', fn () => $stripe->accounts->retrieve($id));
                self::steps($story, $id, ['no other owners' => ['company' => ['owners_provided' => true]]]);
                self::ready($story, $id);
            },
            'account: change its capabilities' => function (Story $story): void {
                $stripe = $story->stripe;
                $id = self::make($story, 'made', ['type' => 'express', 'country' => 'US'])->id;
                $story->tell('none', fn () => self::requested($stripe, $id));
                $story->tell('transfers', fn () => $stripe->accounts->updateCapability($id, 'transfers', ['requested' => true]));
                $story->tell('after that', fn () => $stripe->accounts->retrieve($id));
                $story->tell('cards', fn () => $stripe->accounts->update($id, ['capabilities' => ['card_payments' => ['requested' => true]]]));
                $story->tell('one', fn () => $stripe->accounts->retrieveCapability($id, 'card_payments'));
                $story->tell('all', fn () => self::requested($stripe, $id));
                $story->tell('no cards', fn () => $stripe->accounts->updateCapability($id, 'card_payments', ['requested' => false]));
                $story->tell('after no cards', fn () => $stripe->accounts->retrieve($id));
                $story->tell('unknown', fn () => $stripe->accounts->retrieveCapability($id, 'flying'));
                $story->tell('one that is not requested', fn () => $stripe->accounts->retrieveCapability($id, 'klarna_payments'));
            },
            'account: links, sign-in, rejection and deletion' => function (Story $story): void {
                $stripe = $story->stripe;
                $urls = ['refresh_url' => 'https://example.com/again', 'return_url' => 'https://example.com/done'];
                $express = self::make($story, 'express', ['type' => 'express', 'country' => 'US'])->id;
                $custom = self::make($story, 'custom', ['type' => 'custom', 'country' => 'US', 'capabilities' => self::BOTH])->id;
                $standard = self::make($story, 'standard', ['type' => 'standard', 'country' => 'US'])->id;
                foreach (['express' => $express, 'custom' => $custom, 'standard' => $standard] as $name => $id) {
                    $story->tell("{$name}: onboarding", fn () => $stripe->accountLinks->create(['account' => $id, 'type' => 'account_onboarding'] + $urls));
                    $story->tell("{$name}: change", fn () => $stripe->accountLinks->create(['account' => $id, 'type' => 'account_update'] + $urls));
                    $story->tell("{$name}: sign in", fn () => $stripe->accounts->createLoginLink($id));
                }
                $story->tell('without addresses', fn () => $stripe->accountLinks->create(['account' => $express, 'type' => 'account_onboarding']));
                $story->tell('unknown account', fn () => $stripe->accountLinks->create(['account' => 'acct_doesNotExist1', 'type' => 'account_onboarding'] + $urls));
                $story->tell('rejected', fn () => $stripe->accounts->reject($custom, ['reason' => Version::isBefore('2026-09-30.endive') ? 'fraud' : 'fraud_other']));
                $story->tell('after that', fn () => $stripe->accounts->retrieve($custom));
                $story->tell('rejected again', fn () => $stripe->accounts->reject($custom, ['reason' => 'other']));
                $story->tell('for no known reason', fn () => $stripe->accounts->reject($express, ['reason' => 'boredom']));
                $story->tell('deleted', fn () => $stripe->accounts->delete($express));
                $story->tell('gone', fn () => $stripe->accounts->retrieve($express));
                $story->tell('deleted again', fn () => $stripe->accounts->delete($express));
            },
        ];
    }

    /**
     * Stripe also lists those that nobody asked for, and more of them with time.
     *
     * @return Collection<Capability>
     */
    private static function requested(StripeClient $stripe, string $id): Collection
    {
        $all = $stripe->accounts->allCapabilities($id);
        $all->data = array_values(array_filter($all->data, fn (Capability $one): bool => $one->requested));

        return $all;
    }

    /**
     * Stripe makes only a few in a second.
     *
     * @param  array<string, mixed>  $params
     */
    public static function create(StripeClient $stripe, array $params): Account
    {
        for ($tries = 1; ; $tries++) {
            try {
                return $stripe->accounts->create($params);
            } catch (InvalidRequestException $e) {
                if ($tries === 30 || ! str_contains($e->getMessage(), 'too quickly')) {
                    throw $e;
                }
                sleep(random_int(1, 4));
            }
        }
    }

    /** @param  array<string, mixed>  $params */
    private static function make(Story $story, string $step, array $params): ?Account
    {
        $story->leavesOutEvents();
        $account = $story->tell($step, fn () => self::create($story->stripe, $params));
        if ($account !== null) {
            $story->remove(fn () => $story->stripe->accounts->delete($account->id));
        }

        return $account;
    }

    /** @param  array<string, array<string, mixed>>  $steps */
    private static function steps(Story $story, string $id, array $steps): void
    {
        foreach ($steps as $name => $params) {
            $story->tell($name, fn () => $story->stripe->accounts->update($id, $params));
        }
    }

    /** Stripe takes a minute to look at what it got. */
    private static function ready(Story $story, string $id): void
    {
        $story->inTheFake(fn ($fake) => $fake->timePasses('2 minutes'));
        $ready = $story->soon(fn () => $story->stripe->accounts->retrieve($id), fn (Account $account): bool => $account->charges_enabled && $account->payouts_enabled && $account->requirements->pending_verification === [], 100);
        $story->tell('ready', fn () => $ready);
        $story->tell('its capabilities', fn () => self::requested($story->stripe, $id));
    }
}
