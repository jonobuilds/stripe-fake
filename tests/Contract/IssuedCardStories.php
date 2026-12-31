<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Issuing\Authorization;
use Stripe\Issuing\Dispute;

/** Stories about the cards that a connected account issues, in the US sandbox. */
final class IssuedCardStories
{
    private const SHOP = ['category' => 'bakeries', 'city' => 'Oakland', 'country' => 'US', 'name' => 'Rolls', 'network_id' => '1234567890', 'postal_code' => '94612', 'state' => 'CA'];

    private const TO = ['name' => 'Jenny Rosen', 'address' => IssuingSeller::HOME];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return array_diff_key([...self::cards(), ...self::purchases(), ...self::disputes()], self::isFirst() ? ['issued: designs' => 1] : []);
    }

    /** Whether this is the version without designs, a second line and blocked countries. */
    private static function isFirst(): bool
    {
        return Version::isBefore('2023-10-16');
    }

    /** @return array<string, Closure(Story): void> */
    private static function cards(): array
    {
        return [
            'issued: a virtual card' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $cards = $seller->stripe->issuing->cards;
                $holder = $seller->cardholder();
                $card = $story->tell('made', fn () => $cards->create(['cardholder' => $holder, 'currency' => 'usd', 'type' => 'virtual', 'financial_account' => $seller->money]));
                $story->tell('looked up', fn () => $cards->retrieve($card->id));
                $story->tell('with its number', fn () => $cards->retrieve($card->id, ['expand' => ['number', 'cvc']]));
                $story->tell('a purchase before it is active', fn () => self::buy($seller, $card->id, 1000));
                $story->tell('active', fn () => $cards->update($card->id, ['status' => 'active', 'metadata' => ['a' => 'b']]));
                $story->tell('limits', fn () => $cards->update($card->id, ['spending_controls' => ['spending_limits' => [['amount' => 5000, 'interval' => 'daily']], 'allowed_categories' => ['bakeries']] + (self::isFirst() ? [] : ['blocked_merchant_countries' => ['FR']])]));
                $story->tell('inactive', fn () => $cards->update($card->id, ['status' => 'inactive']));
                $story->tell('canceled as lost', fn () => $cards->update($card->id, ['status' => 'canceled', 'cancellation_reason' => 'lost']));
                $story->tell('active again', fn () => $cards->update($card->id, ['status' => 'active']));
                $story->tell('changed after that', fn () => $cards->update($card->id, ['metadata' => ['a' => '']]));
                $story->tell('listed', fn () => $cards->all(['cardholder' => $holder]));
                $story->tell('listed when active', fn () => count($cards->all(['cardholder' => $holder, 'status' => 'active'])->data));
            },
            'issued: a card in place of another' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $cards = $seller->stripe->issuing->cards;
                $holder = $seller->cardholder();
                $with = ['cardholder' => $holder, 'currency' => 'usd', 'type' => 'virtual', 'financial_account' => $seller->money, 'status' => 'active'];
                $old = $story->tell('made', fn () => $cards->create($with));
                $story->tell('without a reason', fn () => $cards->create($with + ['replacement_for' => $old->id]));
                $story->tell('lost while it is active', fn () => $cards->create($with + ['replacement_for' => $old->id, 'replacement_reason' => 'lost']));
                $story->tell('a reason alone', fn () => $cards->create($with + ['replacement_reason' => 'lost']));
                $story->tell('for somebody else', fn () => $cards->create(['cardholder' => $seller->cardholder(), 'replacement_for' => $old->id, 'replacement_reason' => 'damaged'] + $with));
                $story->tell('damaged', fn () => $cards->create($with + ['replacement_for' => $old->id, 'replacement_reason' => 'damaged']));
                $waiting = $story->tell('expired and not active yet', fn () => $cards->create(['status' => 'inactive', 'replacement_for' => $old->id, 'replacement_reason' => 'expired'] + $with));
                $story->tell('replaced already', fn () => $cards->create($with + ['replacement_for' => $old->id, 'replacement_reason' => 'expired']));
                $story->tell('the old one still', fn () => $cards->retrieve($old->id));
                $story->tell('the new one is active', fn () => $cards->update($waiting->id, ['status' => 'active']));
                $story->tell('the old one', fn () => $cards->retrieve($old->id));
                $story->tell('canceled as stolen', fn () => $cards->update($waiting->id, ['status' => 'canceled', 'cancellation_reason' => 'stolen']));
                $story->tell('canceled again', fn () => $cards->update($waiting->id, ['status' => 'canceled']));
                $story->tell('lost', fn () => $cards->create($with + ['replacement_for' => $waiting->id, 'replacement_reason' => 'lost']));
                $story->tell('stolen', fn () => $cards->create($with + ['replacement_for' => $waiting->id, 'replacement_reason' => 'stolen']));
                $story->tell('stolen a second time', fn () => $cards->create($with + ['replacement_for' => $waiting->id, 'replacement_reason' => 'stolen']));
                $expired = $cards->create($with);
                $story->tell('expired', fn () => $cards->create($with + ['replacement_for' => $expired->id, 'replacement_reason' => 'expired']));
            },
            'issued: a card in the post' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $cards = $seller->stripe->issuing->cards;
                $holder = $seller->cardholder();
                $with = ['cardholder' => $holder, 'currency' => 'usd', 'type' => 'physical', 'financial_account' => $seller->money];
                $post = $seller->stripe->testHelpers->issuing->cards;
                $story->tell('without an address', fn () => $cards->create($with));
                $story->tell('active at once', fn () => $cards->create($with + ['shipping' => self::TO, 'status' => 'active']));
                $card = $story->tell('made', fn () => $cards->create($with + ['shipping' => self::TO + ['service' => 'express', 'type' => 'individual']]));
                $story->tell('delivered too early', fn () => $post->deliverCard($card->id));
                $story->tell('returned too early', fn () => $post->returnCard($card->id));
                $story->tell('shipped', fn () => $post->shipCard($card->id));
                $story->tell('shipped again', fn () => $post->shipCard($card->id));
                $isMoved = ! Version::isBefore('2024-06-20'); // Whether a request can change where a card goes.
                $isMoved && $story->tell('to somewhere else', fn () => $cards->update($card->id, ['shipping' => ['name' => 'Ada'] + self::TO]));
                $story->tell('delivered', fn () => $post->deliverCard($card->id));
                $story->tell('delivered again', fn () => $post->deliverCard($card->id));
                $story->tell('failed after that', fn () => $post->failCard($card->id));
                $story->tell('active', fn () => $cards->update($card->id, ['status' => 'active']));
                $lost = $cards->create($with + ['shipping' => self::TO]);
                $story->tell('failed', fn () => $post->failCard($lost->id));
                $story->tell('shipped after that', fn () => $post->shipCard($lost->id));
                $back = $cards->create($with + ['shipping' => ['service' => 'priority'] + self::TO]);
                $isMoved && $story->tell('elsewhere', fn () => $cards->update($back->id, ['shipping' => ['name' => 'Ada'] + self::TO]));
                $post->shipCard($back->id);
                $story->tell('returned', fn () => $post->returnCard($back->id));
                $away = $cards->create($with + ['shipping' => self::TO]);
                $story->tell('canceled before it is sent', fn () => $cards->update($away->id, ['status' => 'canceled']));
                $story->tell('shipped when it is canceled', fn () => $post->shipCard($away->id));
            },
            'issued: cards that Stripe refuses' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $cards = $seller->stripe->issuing->cards;
                $with = ['cardholder' => $seller->cardholder(), 'currency' => 'usd', 'type' => 'virtual', 'financial_account' => $seller->money];
                foreach ([
                    'another currency' => ['currency' => 'eur'], 'no financial account' => ['financial_account' => null], 'an unknown financial account' => ['financial_account' => 'fa_none'], 'nobody' => ['cardholder' => null],
                    'an unknown cardholder' => ['cardholder' => 'ich_none'], 'canceled' => ['status' => 'canceled'], 'an unknown type' => ['type' => 'paper'], 'shipping' => ['shipping' => self::TO],
                    'an unknown category' => ['spending_controls' => ['allowed_categories' => ['tea']]], 'both kinds of categories' => ['spending_controls' => ['allowed_categories' => ['florists'], 'blocked_categories' => ['bakeries']]],
                    ...(self::isFirst() ? [] : [
                        'another line' => ['second_line' => 'Pots'], 'a design' => ['personalization_design' => 'issfo_none'], 'no such country' => ['spending_controls' => ['allowed_merchant_countries' => ['XX']]],
                        'both kinds of countries' => ['spending_controls' => ['allowed_merchant_countries' => ['US'], 'blocked_merchant_countries' => ['FR']]],
                    ]),
                    'a limit of nothing' => ['spending_controls' => ['spending_limits' => [['amount' => 0, 'interval' => 'daily']]]], 'a limit without an interval' => ['spending_controls' => ['spending_limits' => [['amount' => 100]]]],
                ] as $name => $wrong) {
                    $story->tell($name, fn () => $cards->create(array_filter($wrong + $with, fn (mixed $value): bool => $value !== null)));
                }
                $card = $seller->card();
                $story->tell('a reason without the end', fn () => $cards->update($card->id, ['cancellation_reason' => 'lost']));
                $story->tell('a reason of Stripe', fn () => $cards->update($card->id, ['status' => 'canceled', 'cancellation_reason' => 'design_rejected']));
                self::isFirst() || $story->tell('a design of a virtual card', fn () => $cards->update($card->id, ['personalization_design' => 'issfo_none']));
            },
            'issued: designs' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $designs = $seller->stripe->issuing->personalizationDesigns;
                $bundle = $seller->stripe->issuing->physicalBundles->all(['limit' => 1])->data[0]->id;
                $story->tell('bundles', fn () => $seller->stripe->issuing->physicalBundles->all(['type' => 'standard', 'status' => 'active']));
                $picture = fopen(__DIR__.'/../Fixtures/card-logo.png', 'r');
                $logo = $seller->stripe->files->create(['purpose' => 'issuing_logo', 'file' => $picture])->id;
                $text = ['carrier_text' => ['header_title' => 'Hello', 'header_body' => 'Your card']];
                $story->tell('no bundle', fn () => $designs->create(['name' => 'Pots']));
                $story->tell('an unknown bundle', fn () => $designs->create(['physical_bundle' => 'ics_none']));
                $story->tell('no logo', fn () => $designs->create(['physical_bundle' => $bundle] + $text));
                $story->tell('no text', fn () => $designs->create(['physical_bundle' => $bundle, 'card_logo' => $logo]));
                $story->tell('an unknown logo', fn () => $designs->create(['physical_bundle' => $bundle, 'card_logo' => 'file_none'] + $text));
                $key = 'pots_'.uniqid();
                $design = $story->tell('made', fn () => $designs->create(['physical_bundle' => $bundle, 'card_logo' => $logo, 'name' => 'Pots', 'lookup_key' => $key, 'metadata' => ['a' => 'b']] + $text));
                $story->tell('the same key', fn () => $designs->create(['physical_bundle' => $bundle, 'card_logo' => $logo, 'lookup_key' => $key] + $text));
                $tests = $seller->stripe->testHelpers->issuing->personalizationDesigns;
                $order = fn (string $of) => $seller->stripe->issuing->cards->create(['cardholder' => $seller->cardholder(), 'currency' => 'usd', 'type' => 'physical', 'financial_account' => $seller->money, 'personalization_design' => $of, 'shipping' => self::TO]);
                $story->tell('a card too early', fn () => $order($design->id));
                $story->tell('inactive too early', fn () => $tests->deactivate($design->id));
                $story->tell('another text', fn () => $designs->update($design->id, ['carrier_text' => ['header_title' => 'Ho']]));
                $story->tell('active', fn () => $tests->activate($design->id));
                $story->tell('active again', fn () => $tests->activate($design->id));
                $story->tell('renamed', fn () => $designs->update($design->id, ['name' => 'Pans']));
                $story->tell('a card', fn () => $order($design->id));
                $story->tell('inactive', fn () => $tests->deactivate($design->id));
                $story->tell('the default', fn () => $designs->update($design->id, ['preferences' => ['is_default' => true]]));
                $story->tell('a card without it', fn () => $order($design->id));
                $second = $designs->create(['physical_bundle' => $bundle, 'card_logo' => $logo] + $text);
                $story->tell('rejected', fn () => $tests->reject($second->id, ['rejection_reasons' => ['card_logo' => ['geographic_location'], 'carrier_text' => ['promotional_material']]]));
                $story->tell('a better text', fn () => $designs->update($second->id, ['carrier_text' => ['header_title' => 'Ho', 'header_body' => 'Yours']]));
                $story->tell('without a text', fn () => $designs->update($second->id, ['carrier_text' => '']));
                $story->tell('listed', fn () => $designs->all(['lookup_keys' => [$key]]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function purchases(): array
    {
        $end = function (Story $story, IssuingSeller $seller, string $step, string $authorization): void {
            $story->tell("{$step}: authorization", fn () => $seller->stripe->issuing->authorizations->retrieve($authorization));
            $story->tell("{$step}: transactions", fn () => $seller->stripe->issuing->transactions->all(['card' => $seller->stripe->issuing->authorizations->retrieve($authorization)->card->id]));
        };

        return [
            'issued: a purchase' => function (Story $story) use ($end): void {
                $seller = IssuingSeller::of($story);
                $tests = $seller->stripe->testHelpers->issuing;
                $card = $seller->card();
                $made = $story->tell('made', fn () => self::buy($seller, $card->id, 1000, ['merchant_data' => self::SHOP]));
                $story->tell('noted', fn () => $seller->stripe->issuing->authorizations->update($made->id, ['metadata' => ['a' => 'b']]));
                $story->tell('captured', fn () => $tests->authorizations->capture($made->id));
                $end($story, $seller, 'after that', $made->id);
                $story->tell('captured again', fn () => $tests->authorizations->capture($made->id));
                $transaction = $seller->stripe->issuing->transactions->all(['card' => $card->id])->data[0]->id;
                $story->tell('refunded in part', fn () => $tests->transactions->refund($transaction, ['refund_amount' => 400]));
                $story->tell('refunded more than is left', fn () => $tests->transactions->refund($transaction, ['refund_amount' => 700]));
                $story->tell('refunded more than it was', fn () => $tests->transactions->refund($transaction, ['refund_amount' => 1100]));
                $story->tell('the rest', fn () => $tests->transactions->refund($transaction));
                $end($story, $seller, 'refunded', $made->id);
            },
            'issued: a purchase in parts' => function (Story $story) use ($end): void {
                $seller = IssuingSeller::of($story);
                $tests = $seller->stripe->testHelpers->issuing;
                $made = $story->tell('made', fn () => self::buy($seller, $seller->card()->id, 1000));
                $story->waits(2);
                $story->tell('more', fn () => $tests->authorizations->increment($made->id, ['increment_amount' => 500]));
                $story->tell('too much less', fn () => $tests->authorizations->reverse($made->id, ['reverse_amount' => 3000]));
                $story->tell('less', fn () => $tests->authorizations->reverse($made->id, ['reverse_amount' => 300]));
                $story->tell('less again', fn () => $tests->authorizations->reverse($made->id, ['reverse_amount' => 100]));
                $story->tell('a part', fn () => $tests->authorizations->capture($made->id, ['capture_amount' => 400, 'close_authorization' => 'false']));
                $story->tell('more than it', fn () => $tests->authorizations->capture($made->id, ['capture_amount' => 900]));
                $end($story, $seller, 'after that', $made->id);
            },
            'issued: purchases that end without money' => function (Story $story) use ($end): void {
                $seller = IssuingSeller::of($story);
                $tests = $seller->stripe->testHelpers->issuing->authorizations;
                $card = $seller->card()->id;
                $one = self::buy($seller, $card, 1000);
                $story->tell('reversed', fn () => $tests->reverse($one->id));
                $story->tell('reversed again', fn () => $tests->reverse($one->id));
                $story->tell('captured after that', fn () => $tests->capture($one->id));
                $two = self::buy($seller, $card, 2000);
                $story->tell('expired', fn () => $tests->expire($two->id));
                $story->tell('expired again', fn () => $tests->expire($two->id));
                $story->tell('more after that', fn () => $tests->increment($two->id, ['increment_amount' => 100]));
                $end($story, $seller, 'after that', $two->id);
            },
            'issued: purchases without asking' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $tests = $seller->stripe->testHelpers->issuing->transactions;
                $card = $seller->card()->id;
                $forced = $story->tell('taken', fn () => $tests->createForceCapture(['card' => $card, 'amount' => 1500, 'currency' => 'usd', 'merchant_data' => self::SHOP]));
                $story->tell('refunded', fn () => $tests->refund($forced->id));
                $story->tell('a refund of nothing', fn () => $tests->createUnlinkedRefund(['card' => $card, 'amount' => 700, 'currency' => 'usd']));
                $story->tell('noted', fn () => $seller->stripe->issuing->transactions->update($forced->id, ['metadata' => ['a' => 'b']]));
                $story->tell('all', fn () => $seller->stripe->issuing->transactions->all(['card' => $card]));
                $story->tell('refunds alone', fn () => count($seller->stripe->issuing->transactions->all(['card' => $card, 'type' => 'refund'])->data));
                $story->tell('taken from a card that ended', function () use ($seller, $tests, $card) {
                    $seller->stripe->issuing->cards->update($card, ['status' => 'canceled']);

                    return $tests->createForceCapture(['card' => $card, 'amount' => 500, 'currency' => 'usd']);
                });
            },
            'issued: purchases that are declined' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $cards = $seller->stripe->issuing->cards;
                $limited = fn (array $controls): string => $seller->card(['spending_controls' => $controls])->id;
                $daily = $limited(['spending_limits' => [['amount' => 5000, 'interval' => 'daily']]]);
                $story->tell('within the limit', fn () => self::buy($seller, $daily, 3000));
                $story->tell('beyond the limit', fn () => self::buy($seller, $daily, 3000));
                $story->tell('one that is too much', fn () => self::buy($seller, $limited(['spending_limits' => [['amount' => 500, 'interval' => 'per_authorization']]]), 600));
                $story->tell('a blocked category', fn () => self::buy($seller, $limited(['blocked_categories' => ['bakeries']]), 600, ['merchant_data' => self::SHOP]));
                $story->tell('another category', fn () => self::buy($seller, $limited(['allowed_categories' => ['florists']]), 600, ['merchant_data' => self::SHOP]));
                self::isFirst() || $story->tell('a blocked country', fn () => self::buy($seller, $limited(['blocked_merchant_countries' => ['US']]), 600, ['merchant_data' => self::SHOP]));
                $story->tell('more than there is', fn () => self::buy($seller, $seller->card()->id, 90000000));
                $inactive = $seller->card(['status' => 'inactive'])->id;
                $story->tell('an inactive card', fn () => self::buy($seller, $inactive, 600));
                $cards->update($inactive, ['status' => 'canceled']);
                $story->tell('a canceled card', fn () => self::buy($seller, $inactive, 600));
                $holder = $seller->cardholder();
                $card = $seller->card(['cardholder' => $holder])->id;
                $seller->stripe->issuing->cardholders->update($holder, ['status' => 'inactive']);
                $story->tell('an inactive cardholder', fn () => self::buy($seller, $card, 600));
                $declined = self::buy($seller, $daily, 9000);
                $story->tell('captured', fn () => $seller->stripe->testHelpers->issuing->authorizations->capture($declined->id));
            },
            'issued: other kinds of purchases' => function (Story $story): void {
                $seller = IssuingSeller::of($story);
                $tests = $seller->stripe->testHelpers->issuing->authorizations;
                $card = $seller->card()->id;
                foreach ([
                    'cash' => ['amount' => 2000, 'amount_details' => ['atm_fee' => 200]], 'cash back' => ['amount' => 3000, 'amount_details' => ['cashback_amount' => 1000]], 'in a shop' => ['amount' => 500, 'authorization_method' => 'contactless'],
                    'with a chip' => ['amount' => 500, 'authorization_method' => 'chip', 'verification_data' => ['cvc_check' => 'match', 'expiry_check' => 'match', 'address_line1_check' => 'mismatch', 'address_postal_code_check' => 'not_provided']],
                    'in a wallet' => ['amount' => 500, 'wallet' => 'apple_pay'], 'of nothing' => ['amount' => 0], 'below nothing' => ['amount' => -5], 'which can be less' => ['amount' => 90000000, 'is_amount_controllable' => 'true'],
                    'in another currency' => ['amount' => 500, 'currency' => 'eur'],
                    ...(Version::isBefore('2024-11-20') ? [] : ['with two amounts' => ['amount' => 500, 'merchant_amount' => 400, 'merchant_currency' => 'eur'], 'without an amount' => []]),
                    'typed in' => ['amount' => 500, 'authorization_method' => 'keyed_in'], 'in a shop with a wallet' => ['amount' => 500, 'authorization_method' => 'contactless', 'wallet' => 'google_pay'], 'with a wrong CVC' => ['amount' => 500, 'verification_data' => ['cvc_check' => 'mismatch']], 'with a wrong date' => ['amount' => 500, 'verification_data' => ['expiry_check' => 'mismatch']], 'in a wrong wallet' => ['amount' => 500, 'wallet' => 'purse'],
                ] as $name => $with) {
                    $story->tell($name, fn () => $tests->create(['card' => $card] + $with));
                }
                $printed = $seller->card(['type' => 'physical', 'shipping' => self::TO])->id;
                foreach (['chip', 'contactless', 'swipe', 'keyed_in'] as $method) {
                    $story->tell("a printed card: {$method}", fn () => $tests->create(['card' => $printed, 'amount' => 500, 'authorization_method' => $method]));
                }
                $story->tell('tokens', fn () => $seller->stripe->issuing->tokens->all(['card' => $card]));
            },
        ];
    }

    /** @return array<string, Closure(Story): void> */
    private static function disputes(): array
    {
        $buys = function (IssuingSeller $seller): string {
            return $seller->stripe->testHelpers->issuing->transactions->createForceCapture(['card' => $seller->card()->id, 'amount' => 2500, 'currency' => 'usd'])->id;
        };

        return [
            'issued: a dispute' => function (Story $story) use ($buys): void {
                $seller = IssuingSeller::of($story);
                $disputes = $seller->stripe->issuing->disputes;
                $transaction = $buys($seller);
                $story->tell('without evidence', fn () => $disputes->create(['transaction' => $transaction]));
                $dispute = $story->tell('made', fn () => $disputes->create(['transaction' => $transaction, 'evidence' => ['reason' => 'fraudulent']]));
                $story->tell('explained', fn () => $disputes->update($dispute->id, ['evidence' => ['reason' => 'fraudulent', 'fraudulent' => ['explanation' => 'Not mine']], 'metadata' => ['a' => 'b']]));
                $story->tell('for another reason', fn () => $disputes->update($dispute->id, ['evidence' => ['reason' => 'not_received', 'not_received' => ['expected_at' => $story->start - 86400, 'explanation' => 'Nothing came', 'product_description' => 'Pots', 'product_type' => 'merchandise']]]));
                $story->tell('sent', fn () => $disputes->submit($dispute->id));
                $story->tell('noted', fn () => $disputes->update($dispute->id, ['metadata' => ['a' => 'c']]));
                $story->tell('sent again', fn () => $disputes->submit($dispute->id));
                $story->tell('changed after that', fn () => $disputes->update($dispute->id, ['evidence' => ['reason' => 'other', 'other' => ['explanation' => 'Tea']]]));
                $story->tell('a second one', fn () => $disputes->create(['transaction' => $transaction, 'evidence' => ['reason' => 'fraudulent']]));
                $bare = $disputes->create(['transaction' => $buys($seller), 'evidence' => ['reason' => 'duplicate']]);
                $story->tell('sent without an explanation', fn () => $disputes->submit($bare->id));
                $story->tell('listed', fn () => $disputes->all(['transaction' => $transaction]));
                $story->tell('the purchase', fn () => $seller->stripe->issuing->transactions->retrieve($transaction));
            },
            'issued: disputes that end' => function (Story $story) use ($buys): void {
                $seller = IssuingSeller::of($story);
                $disputes = $seller->stripe->issuing->disputes;
                foreach (['won' => 'winning_evidence', 'lost' => 'losing_evidence'] as $name => $words) {
                    $dispute = $disputes->create(['transaction' => $buys($seller), 'evidence' => ['reason' => 'fraudulent', 'fraudulent' => ['explanation' => $words]]]);
                    $story->tell("{$name}: sent", fn () => $disputes->submit($dispute->id));
                    $seen = $story->soon(fn () => $disputes->retrieve($dispute->id), fn (Dispute $one): bool => $one->status === $name, 8);
                    $story->tell($name, fn () => $seen);
                }
            },
            'issued: disputes that Stripe refuses' => function (Story $story) use ($buys): void {
                $seller = IssuingSeller::of($story);
                $disputes = $seller->stripe->issuing->disputes;
                $transaction = $buys($seller);
                foreach ([
                    'too much' => ['amount' => 9000], 'nothing' => ['amount' => 0], 'an unknown reason' => ['evidence' => ['reason' => 'tea']], 'a reason with other details' => ['evidence' => ['reason' => 'fraudulent', 'other' => ['explanation' => 'Tea']]],
                    'no evidence' => ['evidence' => []], 'details without a reason' => ['evidence' => ['fraudulent' => ['explanation' => 'Tea']]], 'an unknown file' => ['evidence' => ['reason' => 'other', 'other' => ['additional_documentation' => 'file_none']]],
                ] as $name => $wrong) {
                    $story->tell($name, fn () => $disputes->create($wrong + ['transaction' => $transaction, 'evidence' => ['reason' => 'fraudulent', 'fraudulent' => ['explanation' => 'Tea']]]));
                }
                $refund = $seller->stripe->testHelpers->issuing->transactions->createUnlinkedRefund(['card' => $seller->card()->id, 'amount' => 700, 'currency' => 'usd'])->id;
                $story->tell('of a refund', fn () => $disputes->create(['transaction' => $refund, 'evidence' => ['reason' => 'fraudulent']]));
                $story->tell('nothing at all', fn () => $disputes->create([]));
            },
        ];
    }

    /** @param  array<string, mixed>  $with */
    private static function buy(IssuingSeller $seller, string $card, int $amount, array $with = []): Authorization
    {
        return $seller->stripe->testHelpers->issuing->authorizations->create($with + ['card' => $card, 'amount' => $amount, 'currency' => 'usd']);
    }
}
