<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use Stripe\Issuing\Cardholder;

/** Stories about Issuing in the US sandbox. Its account for the money of cards never opened, so there are none about cards. */
final class IssuingSandboxStories
{
    private const HOME = ['address' => ['line1' => '510 Townsend St', 'city' => 'San Francisco', 'state' => 'CA', 'postal_code' => '94103', 'country' => 'US']];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        $jenny = ['name' => 'Jenny Rosen', 'billing' => self::HOME];
        $terms = fn (Story $story): array => ['card_issuing' => ['user_terms_acceptance' => ['date' => $story->start, 'ip' => '8.8.8.8']]];

        $reviewed = function (Story $story, string $holder): Cardholder { // Only some programs need the terms, so a test asks the fake for that.
            $story->inTheFake(fn ($fake) => $fake->timePasses('10 seconds'));

            return $story->soon(fn () => $story->stripe->issuing->cardholders->retrieve($holder), fn (Cardholder $one): bool => $one->requirements->disabled_reason !== 'under_review', 30);
        };
        $complete = fn (Story $story) => $story->inTheFake(fn ($fake) => $fake->checksCardholders());

        return [
            'issuing: a cardholder who gives details one by one' => function (Story $story) use ($jenny, $terms, $complete, $reviewed): void {
                $complete($story);
                $of = $story->stripe->issuing->cardholders;
                $holder = $story->tell('made', fn () => $of->create($jenny + ['type' => 'individual']));
                $story->tell('names', fn () => $of->update($holder->id, ['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen']]));
                $story->tell('birthday', fn () => $of->update($holder->id, ['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 1, 'month' => 11, 'year' => 1981]]]));
                $story->tell('terms', fn () => $of->update($holder->id, ['individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen'] + $terms($story)]));
                $story->tell('inactive', fn () => $of->update($holder->id, ['status' => 'inactive', 'email' => 'jenny@example.com', 'phone_number' => '+14155550123', 'metadata' => ['a' => 'b']]));
                $story->tell('looked up', fn () => $of->retrieve($holder->id));
                $seen = $reviewed($story, $holder->id);
                $story->tell('reviewed', fn () => $seen);
                $story->tell('no metadata', fn () => $of->update($holder->id, ['metadata' => '', 'preferred_locales' => ['en', 'fr']]));
                $story->tell('elsewhere', fn () => $of->update($holder->id, ['billing' => ['address' => ['line2' => 'Floor 2'] + self::HOME['address']]]));
            },
            'issuing: a cardholder with everything at once' => function (Story $story) use ($jenny, $terms, $complete, $reviewed): void {
                $complete($story);
                $of = $story->stripe->issuing->cardholders;
                $holder = $story->tell('made', fn () => $of->create($jenny + [
                    'type' => 'individual', 'status' => 'inactive', 'email' => 'jenny@example.com', 'phone_number' => '+14155550123', 'preferred_locales' => ['de'], 'metadata' => ['a' => 'b'],
                    'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 1, 'month' => 11, 'year' => 1981]] + $terms($story),
                ]));
                $story->tell('active', fn () => $of->update($holder->id, ['status' => 'active']));
                $seen = $reviewed($story, $holder->id);
                $story->tell('reviewed', fn () => $seen);
                $story->tell('listed by email', fn () => count($of->all(['email' => 'nobody@example.com'])->data));
            },
            'issuing: what a cardholder may spend' => function (Story $story) use ($jenny, $complete, $reviewed): void {
                $complete($story);
                $of = $story->stripe->issuing->cardholders;
                $holder = $story->tell('made', fn () => $of->create($jenny + ['type' => 'individual', 'spending_controls' => [
                    'spending_limits' => [['amount' => 5000, 'interval' => 'daily'], ['amount' => 9000, 'interval' => 'monthly', 'categories' => ['bakeries']]], 'allowed_categories' => ['bakeries', 'florists'],
                ]]));
                $seen = $reviewed($story, $holder->id);
                $story->tell('reviewed', fn () => $seen);
                $story->tell('others', fn () => $of->update($holder->id, ['spending_controls' => ['spending_limits' => [['amount' => 100, 'interval' => 'per_authorization']], 'allowed_categories' => '', 'blocked_categories' => ['bakeries']]]));
                $story->tell('both', fn () => $of->update($holder->id, ['spending_controls' => ['allowed_categories' => ['florists'], 'blocked_categories' => ['bakeries']]]));
                $story->tell('no limits', fn () => $of->update($holder->id, ['spending_controls' => ['spending_limits' => '']]));
                $story->tell('an unknown category', fn () => $of->update($holder->id, ['spending_controls' => ['blocked_categories' => ['tea']]]));
                $story->tell('a negative limit', fn () => $of->update($holder->id, ['spending_controls' => ['spending_limits' => [['amount' => -1, 'interval' => 'daily']]]]));
            },
            'issuing: cardholders and cards that Stripe refuses' => function (Story $story) use ($jenny, $complete, $reviewed): void {
                $complete($story);
                $of = $story->stripe->issuing->cardholders;
                $story->tell('no name', fn () => $of->create(['billing' => self::HOME, 'type' => 'individual']));
                $story->tell('no address', fn () => $of->create(['name' => 'Jenny Rosen', 'type' => 'individual']));
                $story->tell('a long name', fn () => $of->create(['name' => 'Jennifer Wilhelmina Rosenbergen'] + $jenny + ['type' => 'individual']));
                $story->tell('a name with digits', fn () => $of->create(['name' => 'Jenny 5'] + $jenny + ['type' => 'individual']));
                $one = $story->tell('one name', fn () => $of->create(['name' => 'Jenny'] + $jenny + ['type' => 'individual']));
                $story->tell('a wrong email', fn () => $of->create($jenny + ['type' => 'individual', 'email' => 'jenny']));
                $story->tell('a wrong phone', fn () => $of->create($jenny + ['type' => 'individual', 'phone_number' => '12']));
                $story->tell('a wrong country', fn () => $of->create(['billing' => ['address' => ['country' => 'XX'] + self::HOME['address']]] + $jenny + ['type' => 'individual']));
                $story->tell('a wrong state', fn () => $of->create(['billing' => ['address' => ['state' => 'Tea'] + self::HOME['address']]] + $jenny + ['type' => 'individual']));
                $two = $story->tell('a wrong postcode', fn () => $of->create(['billing' => ['address' => ['postal_code' => '1'] + self::HOME['address']]] + $jenny + ['type' => 'individual']));
                $three = $story->tell('a country without cards', fn () => $of->create(['billing' => ['address' => ['country' => 'CN'] + self::HOME['address']]] + $jenny + ['type' => 'individual']));
                $story->tell('a child', fn () => $of->create($jenny + ['type' => 'individual', 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 1, 'month' => 1, 'year' => 2020]]]));
                $story->tell('no such day', fn () => $of->create($jenny + ['type' => 'individual', 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 31, 'month' => 2, 'year' => 1981]]]));
                $story->tell('half a birthday', fn () => $of->create($jenny + ['type' => 'individual', 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 31]]]));
                $four = $story->tell('a state in full', fn () => $of->create(['billing' => ['address' => ['state' => 'California'] + self::HOME['address']]] + $jenny + ['type' => 'individual']));
                foreach ([$one, $two, $three, $four] as $holder) {
                    $reviewed($story, $holder->id);
                }
                $story->tell('a company of a person', fn () => $of->create($jenny + ['type' => 'individual', 'company' => ['tax_id' => '000000000']]));
                $story->tell('an unknown file', fn () => $of->create($jenny + ['type' => 'individual', 'individual' => ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'verification' => ['document' => ['front' => 'file_none']]]]));
                $story->tell('unknown', fn () => $of->retrieve('ich_none'));
                $story->tell('unknown to change', fn () => $of->update('ich_none', ['status' => 'active']));
                $story->tell('a card for nobody', fn () => $story->stripe->issuing->cards->create(['cardholder' => 'ich_none', 'currency' => 'usd', 'type' => 'virtual']));
                $story->tell('no such card', fn () => $story->stripe->issuing->cards->retrieve('ic_none'));
                $story->tell('no such purchase', fn () => $story->stripe->issuing->authorizations->retrieve('iauth_none'));
                $story->tell('no such transaction', fn () => $story->stripe->issuing->transactions->retrieve('ipi_none'));
                $story->tell('no such dispute', fn () => $story->stripe->issuing->disputes->retrieve('idp_none'));
                $story->tell('a purchase with no card', fn () => $story->stripe->testHelpers->issuing->authorizations->create(['card' => 'ic_none', 'amount' => 100]));
                $story->tell('a dispute of nothing', fn () => $story->stripe->issuing->disputes->create(['transaction' => 'ipi_none']));
            },
        ];
    }
}
