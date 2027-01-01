<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;

const IMPORTS_BELOW_V2 = '/v2/commerce/product_catalog/imports';
const SANDBOXES_BELOW_V2 = '/v2/core/claimable_sandboxes';

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function importBelowV2(): string
{
    return belowV2('post', IMPORTS_BELOW_V2, ['feed_type' => 'product', 'mode' => 'upsert', 'metadata' => ['run' => '1']])['id'];
}

function sandboxBelowV2(array $more = []): array
{
    return belowV2('post', SANDBOXES_BELOW_V2, $more + [
        'enable_mcp_access' => false, 'onboarding_link_details' => ['refresh_url' => 'https://example.com/refresh', 'return_url' => 'https://example.com/back'],
        'prefill' => ['country' => 'GB', 'email' => 'jenny@example.com', 'name' => 'Books'],
    ]);
}

/** @return list<string> */
function eventsAboutBelowV2(string $id): array
{
    return array_reverse(array_column(array_filter(thinEvents('?limit=100')['data'], fn (array $event): bool => ($event['related_object']['id'] ?? null) === $id), 'type'));
}

// https://docs.stripe.com/api/v2/commerce/product-catalog-imports The errors were checked in Stripe test mode on 2026-12-30. Stripe answers an evaluation there itself, always with a normal risk.
describe('product catalogue imports below v2', function () {
    beforeEach(fn () => onlySince('2026-06-24'));

    it('waits for a file', function () {
        $import = belowV2('get', IMPORTS_BELOW_V2.'/'.importBelowV2());

        expect($import)->toMatchArray(['status' => 'awaiting_upload', 'feed_type' => 'product', 'mode' => 'upsert', 'metadata' => ['run' => '1']])
            ->and($import['id'])->toStartWith('pcimprt_test_')
            ->and($import['status_details']['awaiting_upload']['upload_url'])->toHaveKeys(['url', 'expires_at'])
            ->and(array_slice(errorBelowV2(fn () => belowV2('get', IMPORTS_BELOW_V2.'/pcimprt_test_none')), 0, 2))->toBe([404, 'invalid_object_id']);
    });

    it('ends as a test says', function (Closure $end, string $status, array $details) {
        $id = importBelowV2();
        $this->fake->catalogueImport($id)->starts();
        $end($this->fake->catalogueImport($id));
        $import = belowV2('get', IMPORTS_BELOW_V2."/{$id}");

        expect($import['status'])->toBe($status)
            ->and($import['status_details'][$status])->toMatchArray($details)
            ->and(eventsAboutBelowV2($id))->toBe(['v2.commerce.product_catalog.imports.processing', "v2.commerce.product_catalog.imports.{$status}"])
            ->and(fn () => $this->fake->catalogueImport($id)->succeeds())->toThrow(StripeFakeException::class, "is {$status}");
    })->with([
        'good' => [fn ($import) => $import->succeeds(3), 'succeeded', ['success_count' => '3']],
        'some errors' => [fn ($import) => $import->succeedsWithErrors([['row' => 2, 'id' => 'sku_2', 'field' => 'price', 'message' => 'The price is missing.']], 3), 'succeeded_with_errors', [
            'success_count' => '3', 'error_count' => '1', 'samples' => [['error_message' => 'The price is missing.', 'field' => 'price', 'id' => 'sku_2', 'row' => '2']],
        ]],
        'bad' => [fn ($import) => $import->fails('invalid_file', 'It has no header.'), 'failed', ['code' => 'invalid_file', 'failure_message' => 'It has no header.', 'type' => 'cannot_proceed']],
    ]);

    it('lists by status', function () {
        [$waiting, $done] = [importBelowV2(), importBelowV2()];
        $this->fake->catalogueImport($done)->succeeds();

        expect(array_column(belowV2('get', IMPORTS_BELOW_V2)['data'], 'id'))->toBe([$done, $waiting])
            ->and(array_column(belowV2('get', IMPORTS_BELOW_V2.'?status=awaiting_upload')['data'], 'id'))->toBe([$waiting])
            ->and(belowV2('get', IMPORTS_BELOW_V2.'?created_gt=2100-01-01T00:00:00Z')['data'])->toBe([]);
    });
});

// https://docs.stripe.com/sandboxes/claimable-sandboxes Not checked in Stripe test mode, which needs a platform with an app for it.
describe('claimable sandboxes below v2', function () {
    beforeEach(fn () => onlySince('2026-11-18'));

    it('gives its keys once', function () {
        $sandbox = sandboxBelowV2();
        $keys = $sandbox['sandbox_details']['api_keys'];

        expect($sandbox)->toMatchArray(['status' => 'unclaimed', 'channel' => 'public', 'claimed_at' => null, 'owner_details' => null, 'prefill' => ['country' => 'GB', 'email' => 'jenny@example.com', 'name' => 'Books']])
            ->and($keys['secret']['secret_key']['token'])->toStartWith('sk_test_')
            ->and($keys['publishable']['publishable_key']['token'])->toStartWith('pk_test_')
            ->and($keys['mcp'])->toBeNull()
            ->and(sandboxBelowV2(['enable_mcp_access' => true])['sandbox_details']['api_keys']['mcp']['secret_key']['token'])->toStartWith('rk_test_')
            ->and(belowV2('get', SANDBOXES_BELOW_V2."/{$sandbox['id']}")['sandbox_details'])->toBe(['account' => $sandbox['sandbox_details']['account'], 'api_keys' => null]);

        $later = belowV2('get', SANDBOXES_BELOW_V2."/{$sandbox['id']}?include[0]=sandbox_details.api_keys")['sandbox_details']['api_keys'];
        expect($later['secret']['id'])->toBe($keys['secret']['id'])->and($later['secret']['secret_key'])->toBeNull();
    });

    it('becomes live step by step', function () {
        $id = sandboxBelowV2()['id'];
        $user = $this->fake->claimableSandbox($id);
        $steps = [];
        foreach (['isClaimed', 'finishesOnboarding', 'installsApp'] as $step) {
            $user->{$step}();
            $sandbox = belowV2('get', SANDBOXES_BELOW_V2."/{$id}");
            $steps[] = [$sandbox['status'], $sandbox['owner_details']['app_install_status'], $sandbox['owner_details']['account'] !== null, $sandbox['onboarding_link_details'] !== null];
        }

        expect($steps)->toBe([['claimed', 'pending_onboarding', false, true], ['claimed', 'pending_install', false, true], ['live', 'installed', true, false]])
            ->and(eventsAboutBelowV2($id))->toBe(['v2.core.claimable_sandbox.created', 'v2.core.claimable_sandbox.claimed', 'v2.core.claimable_sandbox.updated', 'v2.core.claimable_sandbox.updated'])
            ->and(array_slice(errorBelowV2(fn () => belowV2('post', SANDBOXES_BELOW_V2."/{$id}/renew_onboarding_link")), 0, 2))->toBe([400, 'claimable_sandbox_cannot_renew_link']);
    });

    it('expires when nobody claims it', function () {
        $id = sandboxBelowV2()['id'];
        $this->fake->timePasses('53 days');
        $warned = eventsAboutBelowV2($id);
        $this->fake->timePasses('7 days');

        expect($warned)->toBe(['v2.core.claimable_sandbox.created', 'v2.core.claimable_sandbox.expiring'])
            ->and(eventsAboutBelowV2($id))->toBe([...$warned, 'v2.core.claimable_sandbox.expired'])
            ->and(belowV2('get', SANDBOXES_BELOW_V2."/{$id}")['status'])->toBe('expired');
    });

    it('is live at once where the app is already', function () {
        $id = sandboxBelowV2()['id'];
        $this->fake->claimableSandbox($id)->isClaimedIntoExistingAccount(hasApp: true);

        expect(belowV2('get', SANDBOXES_BELOW_V2."/{$id}")['status'])->toBe('live');
    });

    it('gets another link', function () {
        $sandbox = sandboxBelowV2();
        $link = belowV2('post', SANDBOXES_BELOW_V2."/{$sandbox['id']}/renew_onboarding_link", ['onboarding_link_details' => ['return_url' => null]])['onboarding_link_details'];

        expect($link['url'])->not->toBe($sandbox['onboarding_link_details']['url'])->and($link)->toMatchArray(['refresh_url' => 'https://example.com/refresh', 'return_url' => null]);
    });

    it('expires', function () {
        $id = sandboxBelowV2()['id'];
        $this->fake->claimableSandbox($id)->isAboutToExpire();
        $this->fake->claimableSandbox($id)->expires();

        expect(belowV2('get', SANDBOXES_BELOW_V2."/{$id}"))->toMatchArray(['status' => 'expired', 'onboarding_link_details' => null])
            ->and(eventsAboutBelowV2($id))->toBe(['v2.core.claimable_sandbox.created', 'v2.core.claimable_sandbox.expiring', 'v2.core.claimable_sandbox.expired'])
            ->and(fn () => $this->fake->claimableSandbox($id)->isClaimed())->toThrow(StripeFakeException::class, 'expired');
    });
});

// https://docs.stripe.com/api/v2/signals/account-evaluations The errors were checked in Stripe test mode on 2026-12-30. Stripe answers an evaluation there itself, always with a normal risk.
describe('account signals below v2', function () {
    beforeEach(fn () => onlySince('2026-12-16'));

    it('evaluates a customer', function () {
        $about = ['contact_email' => 'sam@example.com', 'defaults' => ['profile' => ['business_url' => 'https://accessible.stripe.com']]];
        $evaluation = belowV2('post', '/v2/signals/account_evaluations', [
            'account_details' => ['data' => $about], 'requested_signals' => ['user_multi_accounting', 'fraudulent_website'],
            'account_activity_details' => ['data' => ['type' => 'registration_attempt', 'registration_attempt' => ['client_details' => ['radar_session' => 'rse_123']]]],
        ]);
        $id = $evaluation['id'];
        expect($evaluation)->toMatchArray(['pending_signals' => ['user_multi_accounting', 'fraudulent_website'], 'requested_signals' => ['user_multi_accounting', 'fraudulent_website']])
            ->and($id)->toStartWith('acctevl_')
            ->and(belowV2('get', "/v2/signals/account_activities/{$evaluation['account_activity_details']['account_activity']}"))->toMatchArray(['type' => 'registration_attempt', 'account_evaluation' => $id]);

        $this->fake->accountEvaluation($id)->finds('user_multi_accounting', 'highest', 85);
        expect(belowV2('get', "/v2/signals/account_evaluations/{$id}")['pending_signals'])->toBe(['fraudulent_website'])->and(eventsAboutBelowV2($id))->toBe([]);

        $this->fake->accountEvaluation($id)->finds('fraudulent_website', 'low');
        $evaluation = belowV2('get', "/v2/signals/account_evaluations/{$id}");
        $found = $evaluation['evaluated_signals']['user_multi_accounting'];
        expect($evaluation['pending_signals'])->toBe([])
            ->and($found)->toMatchArray(['risk_level' => 'highest', 'score' => '85.00'])
            ->and(belowV2('get', "/v2/signals/account_signals/{$found['signal']}"))->toMatchArray(['type' => 'user_multi_accounting', 'account_evaluation' => $id])
            ->and(eventsAboutBelowV2($id))->toBe(['v2.signals.account_evaluation.complete'])
            ->and(fn () => $this->fake->accountEvaluation($id)->finds('fraudulent_website', 'low'))->toThrow(StripeFakeException::class, 'does not wait');
    });

    it('needs the details of the activity that it names', function () {
        $call = fn () => belowV2('post', '/v2/signals/account_evaluations', [
            'account_details' => ['data' => ['contact_email' => 'sam@example.com']], 'requested_signals' => ['user_multi_accounting'], 'account_activity_details' => ['data' => ['type' => 'registration_attempt']],
        ]);

        expect(errorBelowV2($call)[1])->toBe('invalid_fields');
    });

    it('lists the newest signal of each type', function () {
        $account = accountBelowV2()['id'];
        $old = $this->fake->hasAccountSignal($account, 'fraudulent_merchant', 'normal', 12.5);
        $new = $this->fake->hasAccountSignal($account, 'fraudulent_merchant', 'elevated');
        $list = fn (string $more = ''): array => array_column(belowV2('get', "/v2/signals/account_signals?account_details[account]={$account}&type[0]=fraudulent_merchant{$more}")['data'], 'id');

        expect($list())->toBe([$new])->and($list('&latest_per_type=false'))->toBe([$new, $old])
            ->and(belowV2('get', "/v2/signals/account_signals/{$old}")['fraudulent_merchant'])->toMatchArray(['risk_level' => 'normal', 'probability' => '12.50'])
            ->and(eventsAboutBelowV2($new))->toBe(['v2.signals.account_signal.fraudulent_merchant_ready']);
    });

    it('needs one account or customer', function (array $about, int $status, string $code) {
        $call = fn () => belowV2('post', '/v2/signals/account_evaluations', ['account_details' => $about ?: new stdClass, 'requested_signals' => ['user_account_sharing']]);

        expect(array_slice(errorBelowV2($call), 0, 2))->toBe([$status, $code]);
    })->with([
        'both' => [['account' => 'acct_1', 'customer' => 'cus_1'], 400, 'invalid_account_details'],
        'none' => [[], 400, 'invalid_account_details'],
        'an unknown one' => [['account' => 'acct_1'], 403, 'account_inaccessible'],
    ]);

    it('needs an account that exists', function () {
        expect(fn () => $this->fake->hasAccountSignal('acct_nope', 'fraudulent_website', 'low'))->toThrow(StripeFakeException::class, 'acct_nope');
    });

    it('forgets an activity', function () {
        $id = belowV2('post', '/v2/signals/account_activities', ['type' => 'login_decision', 'login_decision' => ['status' => 'blocked'], 'account_details' => ['customer' => customer()]])['id'];

        expect(belowV2('delete', "/v2/signals/account_activities/{$id}"))->toMatchArray(['id' => $id, 'deleted' => true])
            ->and(array_slice(errorBelowV2(fn () => belowV2('get', "/v2/signals/account_activities/{$id}")), 0, 2))->toBe([404, 'invalid_object_id']);
    });

    // Checked in Stripe test mode on 2026-12-30.
    it('refuses an activity as Stripe does', function (array $given, string $code, string $message) {
        expect(errorBelowV2(fn () => belowV2('post', '/v2/signals/account_activities', $given)))->toBe([400, $code, $message]);
    })->with([
        'of another type' => [['type' => 'login_decision', 'registration_decision' => ['status' => 'blocked']], 'invalid_fields', "Some fields in the request were invalid: 'login_decision: login_decision must be provided when type is login_decision.'"],
        'about nobody' => [['type' => 'login_decision', 'login_decision' => ['status' => 'blocked'], 'account_details' => new stdClass], 'invalid_account_details', 'Exactly one of account, customer or data must be provided within account_details.'],
        'without account_details' => [['type' => 'login_decision', 'login_decision' => ['status' => 'blocked']], 'invalid_account_details', 'Exactly one of account, customer or data must be provided within account_details.'],
    ]);

    it('refuses an evaluation that knows too little', function (array $about, array $signals, string $code, string $message) {
        $about = array_map(fn (mixed $value): mixed => match ($value) {
            'an account' => belowV2('post', '/v2/core/accounts', ['contact_email' => 'x@example.com'])['id'],
            'a customer' => customer(),
            default => $value,
        }, $about);
        $error = errorBelowV2(fn () => belowV2('post', '/v2/signals/account_evaluations', ['account_details' => $about, 'requested_signals' => $signals]));

        expect($error[1])->toBe($code)->and($error[2])->toContain($message);
    })->with([
        'no signals' => [['customer' => 'a customer'], [], 'invalid_fields', 'requested_signals: Field must not be empty'],
        'an unknown account' => [['account' => 'acct_nope'], ['fraudulent_website'], 'account_inaccessible', 'API Key does not have permission'],
        'an account without a website' => [['account' => 'an account'], ['fraudulent_website'], 'invalid_fields', 'has no business URL. Set business_profile.url (v1) or defaults.profile.business_url (v2) on the account.'],
        'a customer without a website' => [['customer' => 'a customer'], ['fraudulent_website'], 'missing_data_for_evaluation', 'does not have the required fields'],
        'an account as a user' => [['account' => 'an account'], ['user_account_sharing'], 'missing_data_for_evaluation', 'does not have the required fields'],
        'no activity' => [['customer' => 'a customer'], ['user_multi_accounting'], 'invalid_fields', 'account_activity_details.data.registration_attempt.client_details is required.'],
    ]);
});
