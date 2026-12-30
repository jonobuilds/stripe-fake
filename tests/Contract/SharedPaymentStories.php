<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\PaymentIntent;
use Stripe\StripeObject;

/** Stories about the shared payment tokens that AI agents give to a shop, which are a preview of Stripe. */
final class SharedPaymentStories
{
    private const GRANTED = '/v1/shared_payment/granted_tokens';

    private const PREVIEW = ['stripe_version' => '2026-09-30.preview'];

    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'charge a shared payment token' => function (Story $story): void {
                $story->followCharges();
                $token = self::token($story, ['shared_metadata' => ['order' => '7']]);
                self::look($story, 'before', $token);
                $payment = self::pay($story, 'paid', $token, ['amount' => 400]);
                $story->tell('names', fn () => self::names($story, $payment->id, $token));
                self::look($story, 'after', $token);
                self::pay($story, 'again', $token);
                $story->tell('refund', fn () => $story->stripe->refunds->create(['payment_intent' => $payment->id])->status);
                self::look($story, 'after the refund', $token);
            },
            'refuse a payment with a shared payment token' => function (Story $story): void {
                $token = self::token($story);
                self::pay($story, 'too much', $token, ['amount' => 1001]);
                self::pay($story, 'too little', $token, ['amount' => 10]);
                self::pay($story, 'other currency', $token, ['currency' => 'eur']);
                self::pay($story, 'return_url', $token, ['return_url' => 'https://example.com']);
                self::pay($story, 'redirects', $token, ['automatic_payment_methods' => ['enabled' => true]]);
                self::pay($story, 'off_session', $token, ['off_session' => true]);
                self::pay($story, 'saved', $token, ['setup_future_usage' => 'off_session']);
                self::pay($story, 'saved by an option', $token, ['payment_method_options' => ['card' => ['setup_future_usage' => 'off_session']]]);
                self::pay($story, 'unconfirmed', $token, ['confirm' => false]);
                self::pay($story, 'with a card', $token, ['payment_method' => 'pm_card_visa']);
                self::pay($story, 'with a type', $token, ['payment_method_data' => ['shared_payment_granted_token' => $token, 'type' => 'card']]);
                self::pay($story, 'unknown', 'spt_nope');
                self::look($story, 'unknown token', 'spt_nope');
                $story->tell('revoke an unknown token', fn () => self::revoke($story, 'spt_nope'));
                self::look($story, 'after all that', $token);
            },
            'refuse to make a shared payment token' => function (Story $story): void {
                $make = fn (string $step, array $params) => $story->tell($step, fn () => self::make($story, $params));
                $limits = ['currency' => 'gbp', 'max_amount' => 1000, 'expires_at' => $story->start + 86400];
                $make('empty', []);
                $make('no limits', ['payment_method' => 'pm_card_visa']);
                foreach (array_keys($limits) as $name) {
                    $make("no {$name}", ['payment_method' => 'pm_card_visa', 'usage_limits' => array_diff_key($limits, [$name => 1])]);
                }
                $make('nothing', ['payment_method' => 'pm_card_visa', 'usage_limits' => ['max_amount' => 0] + $limits]);
                $make('past', ['payment_method' => 'pm_card_visa', 'usage_limits' => ['expires_at' => $story->start - 3600] + $limits]);
                $make('too long', ['payment_method' => 'pm_card_visa', 'usage_limits' => ['expires_at' => $story->start + 91 * 86400] + $limits]);
                $make('recurring without a preview', ['payment_method' => 'pm_card_visa', 'usage_limits' => ['recurring_interval' => 'month'] + $limits]);
                $make('unknown card', ['payment_method' => 'pm_1Nope', 'usage_limits' => $limits]);
                $make('bank account', ['payment_method' => 'pm_usBankAccount_success', 'usage_limits' => $limits]);
            },
            'hold a shared payment token' => function (Story $story): void {
                $token = self::token($story);
                $hold = self::pay($story, 'on hold', $token, ['capture_method' => 'manual']);
                self::look($story, 'while on hold', $token);
                self::pay($story, 'second payment', $token);
                $story->tell('canceled', fn () => $story->stripe->paymentIntents->cancel($hold->id));
                self::look($story, 'after that', $token);
                $hold = self::pay($story, 'on hold again', $token, ['capture_method' => 'manual']);
                $story->tell('captured', fn () => $story->stripe->paymentIntents->capture($hold->id, ['amount_to_capture' => 300]));
                self::look($story, 'at the end', $token);
            },
            'revoke a shared payment token' => function (Story $story): void {
                $token = self::token($story);
                $hold = self::pay($story, 'on hold', $token, ['capture_method' => 'manual']);
                $story->tell('revoked', fn () => self::revoke($story, $token));
                $story->tell('revoked again', fn () => self::revoke($story, $token));
                $story->tell('captured', fn () => $story->stripe->paymentIntents->capture($hold->id));
                self::look($story, 'at the end', $token);
                self::pay($story, 'too late', $token);
            },
            'let a shared payment token expire' => function (Story $story): void {
                $token = self::token($story, ['usage_limits' => ['currency' => 'gbp', 'max_amount' => 1000, 'expires_at' => time() + 10]]);
                $hold = self::pay($story, 'on hold', $token, ['capture_method' => 'manual']); // Without a payment, test mode sends no event.
                if ($story->isReal()) {
                    sleep(14);
                }
                $story->inTheFake(fn (StripeFake $fake) => $fake->sharedPaymentToken($token)->expires());
                self::look($story, 'after that', $token);
                self::pay($story, 'too late', $token);
                $story->tell('captured', fn () => $story->stripe->paymentIntents->capture($hold->id));
                self::look($story, 'at the end', $token);
            },
            'decline a shared payment token' => function (Story $story): void {
                $token = self::token($story, ['payment_method' => 'pm_card_visa_chargeDeclined']);
                self::pay($story, 'declined', $token);
                self::look($story, 'after that', $token);
                $payment = $story->stripe->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
                $confirm = fn (string $step, array $with) => $story->tell($step, fn () => $story->stripe->paymentIntents->confirm($payment, $with));
                $confirm('confirmed', self::with($token));
                $confirm('confirmed again', self::with($token));
                $confirm('confirmed with another token', self::with(self::token($story)));
                $confirm('confirmed with a card', ['payment_method' => 'pm_card_visa']);
                $story->tell('names no token', fn () => $story->stripe->paymentIntents->retrieve($payment)->toArray()['shared_payment_granted_token']);
                $story->remove(fn () => $story->stripe->paymentIntents->cancel($payment));
            },
            'authenticate a shared payment token' => function (Story $story): void {
                $token = self::token($story, ['payment_method' => 'pm_card_threeDSecure2Required']);
                $payment = self::pay($story, 'waits', $token);
                $story->tell('next action', fn () => $story->stripe->paymentIntents->retrieve($payment->id)->next_action?->toArray());
                self::pay($story, 'second payment', $token);
                $story->tell('canceled', fn () => $story->stripe->paymentIntents->cancel($payment->id)->status);
                self::look($story, 'at the end', $token);
            },
            'charge a recurring shared payment token' => function (Story $story): void {
                $limits = ['currency' => 'gbp', 'max_amount' => 1000, 'expires_at' => $story->start + 86400];
                $make = fn (string $step, array $more) => $story->tell($step, fn () => self::make($story, ['payment_method' => 'pm_card_visa', 'usage_limits' => $more + $limits], self::PREVIEW));
                $make('daily', ['recurring' => ['interval' => 'day', 'interval_count' => 2]]);
                $make('both', ['recurring' => ['interval' => 'month'], 'recurring_interval' => 'month']);
                $token = $make('monthly', ['recurring_interval' => 'month'])->id;
                self::pay($story, 'too much', $token, ['amount' => 1001, 'off_session' => true]);
                // The rest of this answer has the shape of the preview's own version, not of the one in use.
                $story->tell('first month', function () use ($story, $token): array {
                    $payment = $story->stripe->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'off_session' => true] + self::with($token), self::PREVIEW);

                    return [$payment->status, $payment->amount_received, $payment->shared_payment_granted_token === $token];
                });
                self::pay($story, 'second month', $token, ['amount' => 600, 'off_session' => true]);
                self::look($story, 'at the end', $token);
                $story->tell('at the end, as a preview', fn () => $story->stripe->request('get', self::GRANTED."/{$token}", [], self::PREVIEW));
                $story->tell('revoked', fn () => self::revoke($story, $token)->deactivated_reason);
            },
        ] + (Version::has('PaymentRecord') ? ['records of a shared payment token' => self::records(...)] : []);
    }

    /** Stripe reports every payment with a token by itself. */
    private static function records(Story $story): void
    {
        $record = function (string $step, string $payment) use ($story): string {
            if ($story->isReal()) {
                sleep(2); // Until it has followed.
            }
            $id = (string) $story->stripe->paymentIntents->retrieve($payment, [], ['stripe_version' => '2026-09-30.endive'])->payment_record;
            $story->tell("{$step}: record", fn () => $story->stripe->paymentRecords->retrieve($id));
            $story->tell("{$step}: attempts", fn () => $story->stripe->paymentAttemptRecords->all(['payment_record' => $id]));

            return $id;
        };
        $customer = $story->stripe->customers->create(['description' => 'stripe-fake contract test', 'name' => 'Sam'])->id;
        $hold = self::pay($story, 'on hold', self::token($story), ['capture_method' => 'manual', 'customer' => $customer, 'description' => 'Mug', 'metadata' => ['a' => 'b'], 'shipping' => ['name' => 'Sam', 'address' => ['line1' => '1 High Street', 'country' => 'GB']]])->id;
        $record('on hold', $hold);
        $story->stripe->paymentIntents->capture($hold, ['amount_to_capture' => 300]);
        $id = $record('captured in part', $hold);
        $story->stripe->refunds->create(['payment_intent' => $hold, 'amount' => 100]);
        $record('refunded in part', $hold);
        $story->tell('reported by somebody else', fn () => $story->stripe->paymentRecords->reportPaymentAttemptFailed($id, ['failed_at' => $story->start]));
        $payment = $story->stripe->paymentIntents->create(['amount' => 500, 'currency' => 'gbp', 'automatic_payment_methods' => ['enabled' => true, 'allow_redirects' => 'never']])->id;
        $token = self::token($story, ['payment_method' => 'pm_card_visa_chargeDeclined']);
        foreach (['declined', 'declined again'] as $step) {
            $story->tell($step, fn () => $story->stripe->paymentIntents->confirm($payment, self::with($token)));
        }
        $record('declined', $payment);
        $waiting = self::pay($story, 'waits', self::token($story, ['payment_method' => 'pm_card_threeDSecure2Required']))->id;
        $record('waits', $waiting);
        $story->stripe->paymentIntents->cancel($waiting);
        $record('canceled', $waiting);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $options
     */
    private static function make(Story $story, array $params, array $options = []): StripeObject
    {
        return $story->stripe->request('post', '/v1/test_helpers/shared_payment/granted_tokens', $params, $options);
    }

    /** @param  array<string, mixed>  $extra */
    private static function token(Story $story, array $extra = []): string
    {
        $limits = ['currency' => 'gbp', 'max_amount' => 1000, 'expires_at' => $story->start + 86400];

        return $story->tell('token', fn () => self::make($story, $extra + ['payment_method' => 'pm_card_visa', 'usage_limits' => $limits]))->id;
    }

    /** @return array<string, mixed> */
    private static function with(string $token): array
    {
        return ['payment_method_data' => ['shared_payment_granted_token' => $token]];
    }

    /** @param  array<string, mixed>  $extra */
    private static function pay(Story $story, string $step, string $token, array $extra = []): ?PaymentIntent
    {
        return $story->tell($step, fn () => $story->stripe->paymentIntents->create($extra + ['amount' => 1000, 'currency' => 'gbp', 'confirm' => true] + self::with($token)));
    }

    private static function look(Story $story, string $step, string $token): void
    {
        $story->tell("{$step}: token", fn () => $story->stripe->request('get', self::GRANTED."/{$token}", [], []));
    }

    private static function revoke(Story $story, string $token): StripeObject
    {
        return $story->stripe->request('post', "/v1/test_helpers/shared_payment/granted_tokens/{$token}/revoke", [], []);
    }

    /** @return array<string, bool> What names the token. None of it is in Stripe's specification. */
    private static function names(Story $story, string $payment, string $token): array
    {
        $found = $story->stripe->paymentIntents->retrieve($payment, ['expand' => ['latest_charge', 'payment_method']])->toArray();

        return [
            'payment' => $found['shared_payment_granted_token'] === $token,
            'charge' => $found['latest_charge']['payment_method_details']['shared_payment_granted_token'] === $token,
            'card' => $found['payment_method']['shared_payment_granted_token'] === $token,
        ];
    }
}
