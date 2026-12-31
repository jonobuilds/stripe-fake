<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\OAuth\OAuthErrorException;

/**
 * Stories of connected accounts that a platform makes with /v1/accounts. They are told in the sandbox of SandboxStories.
 *
 * @link https://docs.stripe.com/connect/custom-accounts
 */
final class SellerStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'card shared with a connected account' => function (Story $story): void {
                $seller = ['stripe_account' => self::seller($story)];
                $of = $story->stripe->paymentMethods;
                $customer = $story->customer();
                $card = $of->all(['customer' => $customer, 'type' => 'card'])->data[0]->id;
                $shared = $story->tell('shared', fn () => $of->create(['customer' => $customer, 'payment_method' => $card], $seller));
                $theirs = $story->stripe->customers->create(['description' => 'stripe-fake contract test'], $seller)->id;
                $story->tell('attached', fn () => $of->attach($shared->id, ['customer' => $theirs], $seller)->customer !== null);
                $story->tell('without the customer', fn () => $of->create(['payment_method' => $card], $seller));
                $story->tell('on the platform', fn () => $of->create(['customer' => $customer, 'payment_method' => $card]));
                $story->tell('unknown customer', fn () => $of->create(['customer' => 'cus_doesNotExist', 'payment_method' => $card], $seller));
                $story->tell('unknown card', fn () => $of->create(['customer' => $customer, 'payment_method' => 'pm_doesNotExist'], $seller));
                $story->tell('with a type', fn () => $of->create(['customer' => $customer, 'payment_method' => $card, 'type' => 'card'], $seller));
                $story->tell('only a customer', fn () => $of->create(['customer' => $customer], $seller));
            },
            'debit card for payouts' => function (Story $story): void {
                $of = $story->stripe->accounts;
                $seller = self::seller($story);
                $bank = $story->tell('bank account', fn () => $of->createExternalAccount($seller, ['external_account' => 'btok_us_verified']));
                $card = $story->tell('card', fn () => $of->createExternalAccount($seller, ['external_account' => 'tok_visa_debit', 'metadata' => ['a' => 'b']]));
                $story->tell('found', fn () => $of->retrieveExternalAccount($seller, $card->id));
                $story->tell('cards', fn () => $of->allExternalAccounts($seller, ['object' => 'card']));
                $story->tell('changed', fn () => $of->updateExternalAccount($seller, $card->id, ['exp_year' => 2035, 'metadata' => ['a' => '']]));
                $story->tell('default', fn () => $of->updateExternalAccount($seller, $card->id, ['default_for_currency' => true]));
                $story->tell('bank account now', fn () => $of->retrieveExternalAccount($seller, $bank->id)->default_for_currency);
                $story->tell('credit card', fn () => $of->createExternalAccount($seller, ['external_account' => 'tok_visa']));
                $story->tell('prepaid card', fn () => $of->createExternalAccount($seller, ['external_account' => 'tok_mastercard_prepaid']));
                $story->tell('unknown', fn () => $of->createExternalAccount($seller, ['external_account' => 'tok_doesNotExist']));
                $story->tell('deleted', fn () => $of->deleteExternalAccount($seller, $bank->id));
                $story->tell('the default deleted', fn () => $of->deleteExternalAccount($seller, $card->id));
            },
            'identity document that is refused' => function (Story $story): void {
                $of = $story->stripe->accounts;
                $seller = self::seller($story);
                $front = fn (string $file): array => ['verification' => ['document' => ['front' => $file]]];
                $story->tell('unknown file', fn () => $of->createPerson($seller, $front('file_doesNotExist')));
                $story->tell('unknown file of the account', fn () => $of->update($seller, ['individual' => $front('file_doesNotExist')]));
                $story->tell('unknown file of the business', fn () => $of->update($seller, ['documents' => ['company_license' => ['files' => ['file_doesNotExist']]]]));
            },
            'wrong requests to connect an account' => function (Story $story): void {
                $of = $story->stripe->oauth;
                $told = function (Closure $ask): array {
                    try {
                        $ask();
                    } catch (OAuthErrorException $e) {
                        return [$e::class, $e->getHttpStatus(), $e->getError()?->error, $e->getError()?->error_description];
                    }

                    return [];
                };
                $story->tell('no grant type', fn () => $told(fn () => $of->token(['code' => 'ac_nope'])));
                $story->tell('another grant type', fn () => $told(fn () => $of->token(['grant_type' => 'nonsense'])));
                $story->tell('no code', fn () => $told(fn () => $of->token(['grant_type' => 'authorization_code'])));
                $story->tell('unknown code', fn () => $told(fn () => $of->token(['grant_type' => 'authorization_code', 'code' => 'ac_nope'])));
                $story->tell('no refresh token', fn () => $told(fn () => $of->token(['grant_type' => 'refresh_token'])));
                $story->tell('unknown refresh token', fn () => $told(fn () => $of->token(['grant_type' => 'refresh_token', 'refresh_token' => 'rt_nope'])));
                $story->tell('disconnecting nobody', fn () => $told(fn () => $of->deauthorize(['client_id' => 'ca_nope', 'stripe_user_id' => ''])));
                $story->tell('disconnecting without a real client', fn () => $told(fn () => $of->deauthorize(['client_id' => 'nonsense', 'stripe_user_id' => 'acct_nope'])));
            },
            'refund of money left over that is refused' => function (Story $story): void {
                $of = $story->stripe->refunds;
                $customer = $story->stripe->customers->create(['description' => 'stripe-fake contract test'])->id;
                $story->follow($customer);
                $params = ['amount' => 100, 'currency' => 'usd', 'customer' => $customer, 'origin' => 'customer_balance'];
                foreach (['amount', 'currency', 'customer', 'origin'] as $name) {
                    $story->tell("no {$name}", fn () => $of->create(array_diff_key($params, [$name => 1])));
                }
                $story->tell('no email', fn () => $of->create($params));
                $story->tell('nothing', fn () => $of->create(['amount' => 0] + $params));
                $story->tell('unknown customer', fn () => $of->create(['customer' => 'cus_doesNotExist'] + $params));
                $story->tell('reason', fn () => $of->create($params + ['reason' => 'duplicate']));
            },
        ] + (Version::isBefore('2026-09-30.endive') ? [] : ['unknown app' => function (Story $story): void {
            $of = $story->stripe->apps->installs;
            $story->tell('installed', fn () => $of->create(['app' => 'app_doesNotExist', 'channel' => 'private_test']));
            $story->tell('no app', fn () => $of->create([]));
            $story->tell('found', fn () => $of->retrieve('appinst_doesNotExist'));
            $story->tell('changed', fn () => $of->update('appinst_doesNotExist'));
            $story->tell('uninstalled', fn () => $of->uninstall('appinst_doesNotExist'));
            $story->tell('listed', fn () => $of->all(['app' => 'app_doesNotExist']));
            $story->tell('listed for another account', fn () => $of->all(['account' => 'acct_doesNotExist']));
            $story->tell('all', fn () => $of->all());
        }]);
    }

    /** A custom account in the United States that has given Stripe nothing yet. */
    private static function seller(Story $story): string
    {
        $id = $story->stripe->accounts->create(['type' => 'custom', 'country' => 'US', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]], 'metadata' => ['for' => 'stripe-fake contract test']])->id;
        $story->remove(fn () => $story->stripe->accounts->delete($id));

        return $id;
    }
}
