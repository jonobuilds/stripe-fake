<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Service\V2\Core\AccountService;
use Stripe\Stripe;

beforeEach(function () {
    if (! class_exists(AccountService::class)) {
        $this->markTestSkipped('This stripe-php has no accounts below /v2.');
    }
    $this->fake = StripeFake::install();
});

// https://docs.stripe.com/api/v2/core/accounts Every answer was checked in Stripe test mode on 2026-12-29, unless a test says otherwise.
describe('accounts below v2', function () {
    it('makes one for a business', function () {
        $account = accountBelowV2();

        expect($account)->toMatchArray([
            'object' => 'v2.core.account', 'applied_configurations' => ['recipient', 'merchant'], 'closed' => false, 'contact_email' => 'sam@example.com',
            'dashboard' => 'none', 'display_name' => 'Books', 'metadata' => [], 'livemode' => false,
        ])
            ->and($account['id'])->toMatch('/^acct_\w{16}$/')
            ->and($account['configuration']['customer'])->toBeNull()
            ->and($account['configuration']['merchant'])->toMatchArray(['applied' => true, 'mcc' => null, 'card_payments' => ['decline_on' => ['avs_failure' => false, 'cvc_failure' => false]]])
            ->and($account['configuration']['merchant']['capabilities']['card_payments'])->toBe(['status' => 'restricted', 'status_details' => [['code' => 'requirements_past_due', 'resolution' => 'provide_info']]])
            ->and($account['configuration']['merchant']['capabilities']['stripe_balance']['payouts']['status'])->toBe('restricted')
            ->and($account['configuration']['recipient']['capabilities']['stripe_balance']['stripe_transfers']['status'])->toBe('restricted')
            ->and($account['defaults'])->toMatchArray(['currency' => 'gbp', 'locales' => [], 'responsibilities' => [
                ...(Version::isBefore('2026-12-16.endive') ? [] : ['application_controller' => 'self']), 'fees_collector' => 'application', 'losses_collector' => 'stripe', 'requirements_collector' => 'stripe',
            ]])
            ->and($account['identity']['country'])->toBe('GB')
            ->and(neededBelowV2($account))->toBe([
                'configuration.merchant.mcc', 'configuration.merchant.support.phone', 'defaults.profile.business_url', 'defaults.profile.product_description', 'external_account',
                'identity.attestations.terms_of_service.account.date', 'identity.attestations.terms_of_service.account.ip', 'identity.entity_type',
                'representative.address.city', 'representative.address.line1', 'representative.address.postal_code',
                'representative.date_of_birth.day', 'representative.date_of_birth.month', 'representative.date_of_birth.year',
                'representative.email', 'representative.given_name', 'representative.phone', 'representative.surname',
            ]);
    });

    it('shows the rest only when it is asked for', function () {
        $account = accountBelowV2(include: []);
        $some = belowV2('get', "/v2/core/accounts/{$account['id']}?include[0]=identity&include[1]=configuration.recipient");

        expect(array_intersect_key($account, array_flip(['configuration', 'defaults', 'future_requirements', 'identity', 'requirements'])))
            ->toBe(['configuration' => null, 'defaults' => null, 'future_requirements' => null, 'identity' => null, 'requirements' => null])
            ->and($some['identity']['country'])->toBe('GB')
            ->and($some['defaults'])->toBeNull()
            ->and($some['configuration']['merchant'])->toBeNull()
            ->and($some['configuration']['recipient']['applied'])->toBeTrue()
            ->and(errorBelowV2(fn () => belowV2('get', "/v2/core/accounts/{$account['id']}?include[0]=zzz"))[2])->toContain("'include[0]: Unrecognized enum value 'zzz', valid values are: configuration.customer,");
    });

    it('makes one with almost nothing, and one for a customer', function () {
        $empty = belowV2('post', '/v2/core/accounts', []);
        $customer = belowV2('post', '/v2/core/accounts', ['contact_email' => 'sam@example.com', 'configuration' => ['customer' => new stdClass], 'include' => ALL_OF_ACCOUNT]);

        expect($empty['applied_configurations'])->toBe([])
            ->and($customer['applied_configurations'])->toBe(['customer'])
            ->and($customer['configuration']['customer'])->toMatchArray(['applied' => true])
            ->and($customer['configuration']['customer']['automatic_indirect_tax']['exempt'])->toBe('none')
            ->and($customer['configuration']['customer']['billing']['invoice'])->toMatchArray(['custom_fields' => [], 'next_sequence' => 1])
            ->and($customer['configuration']['customer']['billing']['invoice']['prefix'])->toMatch('/^[0-9A-Z]{8}$/')
            ->and($customer['defaults']['responsibilities'])->toMatchArray(['requirements_collector' => 'application'])
            ->and($customer['requirements']['entries'])->toBe([])
            ->and(errorBelowV2(fn () => belowV2('post', '/v2/core/accounts', ['configuration' => ['customer' => []]]))[2])->toContain("'configuration.customer: Expected a JSON object value.'")
            ->and(errorBelowV2(fn () => stripe()->accounts->retrieve($customer['id'])))->toMatchArray([0 => 400, 1 => 'v2_account_missing_configuration']);
    });

    it('refuses what Stripe refuses', function (array $change, int $status, string $code, string $message) {
        $given = array_replace_recursive(businessBelowV2(), $change);
        $given = array_filter($given, fn (mixed $value): bool => $value !== 'gone');
        array_walk($given, function (mixed &$value): void {
            $value = is_array($value) ? array_filter($value, fn (mixed $inner): bool => $inner !== 'gone') : $value;
        });
        [$was, $is, $why] = errorBelowV2(fn () => belowV2('post', '/v2/core/accounts', array_filter($given)));

        expect([$was, $is])->toBe([$status, $code])->and($why)->toContain($message)
            ->and(belowV2('get', '/v2/core/accounts')['data'])->toBe([]);
    })->with([
        'no dashboard' => [['dashboard' => 'gone'], 400, 'invalid_fields', "'dashboard: You must set dashboard when the account is configured as a merchant or a recipient with the stripe_balance.stripe_transfers capability.'"],
        'nobody for the fees and losses' => [['defaults' => 'gone'], 400, 'invalid_fields', "'defaults.responsibilities.losses_collector: You must set defaults.responsibilities.losses_collector when "],
        'no country' => [['identity' => 'gone'], 400, 'identity_country_required', 'The field identity.country is required before setting configuration.merchant.'],
        'only a recipient, with losses for Stripe' => [['configuration' => ['merchant' => 'gone']], 400, 'invalid_fields', 'Losses collector can only be "application" for the set of configurations this account has.'],
        'an email' => [['contact_email' => 'nope'], 400, 'email_invalid', 'Invalid email.'],
        'an address' => [['defaults' => ['profile' => ['business_url' => 'https://example.com']]], 400, 'url_invalid', 'Invalid URL.'],
        'a dashboard' => [['dashboard' => 'big'], 400, 'invalid_fields', "'dashboard: Unrecognized enum value 'big', valid values are: express, full, none.'"],
        'the terms, for the owner' => [['identity' => ['attestations' => ['terms_of_service' => ['account' => ['date' => '2026-12-29T10:00:00Z', 'ip' => '127.0.0.1']]]]], 400, 'tos_acceptance_on_behalf_not_allowed', 'You cannot accept the Terms of Service on behalf of accounts where requirement collection is owned by Stripe.'],
    ]);

    it('changes only what an update names', function () {
        $id = accountBelowV2(['metadata' => ['a' => '1', 'b' => '2'], 'defaults' => ['profile' => ['product_description' => 'Books']]])['id'];
        $account = belowV2('post', "/v2/core/accounts/{$id}", [
            'metadata' => ['a' => null, 'c' => '3'], 'defaults' => ['profile' => ['business_url' => 'https://accessible.stripe.com', 'product_description' => null]],
            'configuration' => ['merchant' => ['mcc' => '5734', 'support' => ['phone' => '+442079460000']]], 'include' => ALL_OF_ACCOUNT,
        ]);

        expect($account['metadata'])->toBe(['b' => '2', 'c' => '3'])
            ->and($account['defaults']['profile'])->toMatchArray(['business_url' => 'https://accessible.stripe.com', 'product_description' => null])
            ->and($account['configuration']['merchant']['mcc'])->toBe('5734')
            ->and($account['configuration']['merchant']['capabilities']['card_payments']['status'])->toBe('restricted')
            ->and($account['identity']['country'])->toBe('GB')
            ->and(array_slice(neededBelowV2($account), 0, 2))->toBe(['external_account', 'identity.attestations.terms_of_service.account.date']);
    })->skip(fn (): bool => version_compare(Stripe::VERSION, '20.0.0', '<'), 'That stripe-php leaves null out.');

    it('asks a company for more', function () {
        $account = accountBelowV2(['identity' => ['entity_type' => 'company', 'business_details' => ['registered_name' => 'Books Ltd', 'id_numbers' => [['type' => 'gb_vat', 'value' => 'GB123456789']]]]]);

        expect(neededBelowV2($account))->toContain('directors.relationship.title', 'owners.surname', 'identity.attestations.persons_provided.owners', 'identity.business_details.address.city', 'identity.business_details.id_numbers.gb_crn')
            ->and($account['identity']['business_details']['registered_name'])->toBe('Books Ltd')
            ->and($account['identity']['business_details']['id_numbers'][0]['type'])->toBe('gb_vat')
            ->and(json_encode($account))->not->toContain('GB123456789');
    });

    it('adds a configuration and takes it away', function () {
        $id = belowV2('post', '/v2/core/accounts', array_diff_key(businessBelowV2(), ['configuration' => 1]) + ['configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]]]])['id'];
        $added = belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]]], 'include' => ['configuration.recipient']]);
        $gone = belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['recipient' => ['applied' => false]], 'include' => ['configuration.recipient']]);

        expect($added['applied_configurations'])->toBe(['recipient', 'merchant'])
            ->and($added['configuration']['recipient']['capabilities']['stripe_balance']['payouts']['status'])->toBe('restricted')
            ->and($gone['applied_configurations'])->toBe(['merchant'])
            ->and($gone['configuration']['recipient'])->toBe(['applied' => false, 'capabilities' => null])
            ->and(stripe()->accounts->retrieve($id)->capabilities->toArray())->toBe(['card_payments' => 'inactive']);
    });

    it('is an account of v1 too', function () {
        $id = accountBelowV2()['id'];
        $account = stripe()->accounts->retrieve($id);

        expect($account->toArray())->toMatchArray(['type' => 'none', 'country' => 'GB', 'default_currency' => 'gbp', 'email' => 'sam@example.com', 'capabilities' => ['card_payments' => 'inactive', 'transfers' => 'inactive']])
            ->and($account->controller->toArray())->toEqualCanonicalizing(['fees' => ['payer' => 'application'], 'is_controller' => true, 'losses' => ['payments' => 'stripe'], 'requirement_collection' => 'stripe', 'stripe_dashboard' => ['type' => 'none'], 'type' => 'application'])
            ->and($account->requirements->currently_due)->toContain('tos_acceptance.date', 'tos_acceptance.ip', 'external_account');

        stripe()->accounts->createExternalAccount($id, ['external_account' => 'btok_gb']);
        expect(neededBelowV2(belowV2('get', "/v2/core/accounts/{$id}?include[0]=requirements")))->not->toContain('external_account');
        StripeFake::finish();
    });

    // What the page of the link does was not compared: it needs a person.
    it('takes payments once its owner has finished', function () {
        $id = accountBelowV2()['id'];
        $this->fake->connectedAccount($id)->finishesOnboarding();
        $account = belowV2('get', "/v2/core/accounts/{$id}?include[0]=requirements&include[1]=configuration.merchant&include[2]=configuration.recipient");
        $status = fn (): string => belowV2('get', "/v2/core/accounts/{$id}?include[0]=configuration.merchant")['configuration']['merchant']['capabilities']['card_payments']['status'];

        expect($account['configuration']['merchant']['capabilities']['card_payments'])->toBe(['status' => 'active', 'status_details' => []])
            ->and($account['configuration']['recipient']['capabilities']['stripe_balance']['stripe_transfers']['status'])->toBe('active')
            ->and($account['requirements'])->toMatchArray(['entries' => [], 'summary' => null])
            ->and(stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com', 'transfer_data' => ['destination' => $id]])->status)->toBe('succeeded');

        $this->fake->connectedAccount($id)->needsInformation('identity.individual.given_name');
        expect($status())->toBe('restricted')
            ->and(neededBelowV2(belowV2('get', "/v2/core/accounts/{$id}?include[0]=requirements")))->toBe(['identity.individual.given_name']);
    });

    it('closes', function () {
        $id = accountBelowV2()['id'];
        [$status, $code] = errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}/close", ['applied_configurations' => ['merchant']]));
        $closed = belowV2('post', "/v2/core/accounts/{$id}/close", ['applied_configurations' => ['merchant', 'recipient']]);

        expect([$status, $code])->toBe([400, 'configs_must_match_to_close'])
            ->and($closed['closed'])->toBeTrue()
            ->and(belowV2('get', "/v2/core/accounts/{$id}")['closed'])->toBeTrue()
            ->and(belowV2('get', '/v2/core/accounts?closed=false')['data'])->toBe([])
            ->and(belowV2('get', '/v2/core/accounts')['data'])->toBe([])
            ->and(belowV2('get', '/v2/core/accounts?closed=true')['data'][0]['id'])->toBe($id)
            ->and(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}", ['display_name' => 'x'])))->toMatchArray([0 => 403, 1 => 'forbidden'])
            ->and(errorBelowV2(fn () => stripe()->balance->retrieve([], ['stripe_account' => $id])))->toMatchArray([0 => 403, 1 => 'account_invalid'])
            ->and(errorBelowV2(fn () => belowV2('get', '/v2/core/accounts/acct_1abcdefghijklmno'))[2])->toStartWith('Permission denied. API Key does not have permission to access account acct_1a**********lmno. To make');
    });

    it('lists', function () {
        $business = accountBelowV2()['id'];
        $customer = belowV2('post', '/v2/core/accounts', ['configuration' => ['customer' => new stdClass]])['id'];
        $ids = fn (string $query): array => array_column(belowV2('get', "/v2/core/accounts{$query}")['data'], 'id');

        expect($ids(''))->toBe([$customer, $business])
            ->and($ids('?applied_configurations[0]=customer'))->toBe([$customer])
            ->and($ids('?limit=1'))->toBe([$customer])
            ->and(stripe()->v2->core->accounts->all()->data[1]->id)->toBe($business);
    });

    it('shows what an idempotency key made, as it is now', function () {
        $make = fn (array $more = []): array => belowV2('post', '/v2/core/accounts', businessBelowV2($more), ['idempotency_key' => 'once']);
        $id = $make()['id'];
        belowV2('post', "/v2/core/accounts/{$id}", ['display_name' => 'New']);

        expect($make())->toMatchArray(['id' => $id, 'display_name' => 'New'])
            ->and(errorBelowV2(fn () => $make(['display_name' => 'Other'])))->toMatchArray([0 => 409, 1 => 'idempotency_error']);
    });

    // https://docs.stripe.com/api/v2/core/accounts/reject Checked in Stripe test mode on 2026-12-30.
    it('is rejected, and taken back', function () {
        $id = accountBelowV2(['dashboard' => 'none', 'defaults' => ['responsibilities' => ['fees_collector' => 'application', 'losses_collector' => 'application']]])['id'];
        $this->fake->connectedAccount($id)->finishesOnboarding();
        $reject = fn (string $reason): array => belowV2('post', "/v2/core/accounts/{$id}/reject", ['reason' => $reason, 'include' => ['configuration.merchant']]);

        expect(errorBelowV2(fn () => $reject('fraud'))[2])->toContain("'reason: Unrecognized enum value 'fraud', valid values are: credit, fraud_no_intent_to_fulfill,")
            ->and(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}/unreject", [])))->toMatchArray([0 => 400, 1 => 'account_not_rejected_by_platform']);

        $rejected = $reject('fraud_other');
        expect($rejected['rejection'])->toBe(['platform_rejection' => ['reason' => 'fraud_other']])
            ->and($rejected['configuration']['merchant']['capabilities']['card_payments'])->toBe(['status' => 'rejected', 'status_details' => [['code' => 'rejected_platform_fraud', 'resolution' => 'no_resolution']]])
            ->and(stripe()->accounts->retrieve($id)->charges_enabled)->toBeFalse();

        expect($reject('credit')['rejection'])->toBe(['platform_rejection' => ['reason' => 'credit']]);
        $back = belowV2('post', "/v2/core/accounts/{$id}/unreject", ['include' => ['configuration.merchant']]);
        expect($back['rejection'])->toBeNull()
            ->and($back['configuration']['merchant']['capabilities']['card_payments']['status'])->toBe('active')
            ->and($reject('terms_of_service')['configuration']['merchant']['capabilities']['card_payments']['status_details'][0]['code'])->toBe('rejected_platform_terms_of_service');

        foreach ([accountBelowV2()['id'], belowV2('post', '/v2/core/accounts', ['contact_email' => 'jenny.rosen@example.com'])['id']] as $other) {
            expect(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$other}/reject", ['reason' => 'other'])))->toMatchArray([0 => 400, 1 => 'account_rejection_not_permitted']);
        }
    })->skip(fn (): bool => Version::isBefore('2026-12-16.endive'), 'Stripe has this from that version on.');

    it('names what it cannot do', function (array $given, string $name) {
        expect(fn () => belowV2('post', '/v2/core/accounts', $given))->toThrow(UnsupportedRequest::class, $name);
        StripeFake::finish();
    })->with([
        'a token of another test' => [['account_token' => 'accttok_test_1'], 'account_token'],
    ]);

    it('sends events', function () {
        $id = accountBelowV2()['id'];
        belowV2('post', "/v2/core/accounts/{$id}", ['metadata' => ['a' => '1'], 'identity' => ['entity_type' => 'individual']]);
        $this->fake->connectedAccount($id)->finishesOnboarding();
        belowV2('post', "/v2/core/accounts/{$id}/close", ['applied_configurations' => ['merchant', 'recipient']]);
        $events = array_values(array_filter(array_reverse(thinEvents('?limit=100')['data']), fn (array $event): bool => str_starts_with($event['type'], 'v2.core.account')));
        $capability = array_values(array_filter($events, fn (array $event): bool => ($event['data']['updated_capability'] ?? null) === 'card_payments'));

        expect(array_unique(array_column($events, 'type')))->toContain(
            'v2.core.account.created', 'v2.core.account[configuration.merchant].updated', 'v2.core.account[configuration.recipient].capability_status_updated',
            'v2.core.account.updated', 'v2.core.account[identity].updated', 'v2.core.account[requirements].updated', 'v2.core.account.closed', 'v2.core.account.disconnected',
        )
            ->and($events[0]['type'])->toBe('v2.core.account.created')
            ->and($events[0]['related_object'])->toBe(['id' => $id, 'type' => 'v2.core.account', 'url' => "/v2/core/accounts/{$id}"])
            ->and($capability)->toHaveCount(2)
            ->and($capability[1]['reason'])->toBeNull()
            ->and($capability[1]['related_object']['url'])->toBe("/v2/core/accounts/{$id}?include=configuration.merchant")
            ->and($this->fake->lastEvent('v2.core.account[configuration.merchant].capability_status_updated')->decoded()->related_object->id)->toBe($id);
        if (! Version::isBefore('2025-12-15.clover')) {
            expect($capability[1]['changes']['after']['configuration']['merchant']['capabilities']['card_payments']['status'])->toBe('active')
                ->and(firstThinEvent(fn (array $event): bool => $event['type'] === 'v2.core.account.updated')['changes'])->toBe(['before' => ['metadata' => []], 'after' => ['metadata' => ['a' => '1']]]);
        }
    });
});

// https://docs.stripe.com/api/v2/core/persons
describe('persons below v2', function () {
    it('makes, changes, lists and deletes them', function () {
        $id = accountBelowV2()['id'];
        $path = "/v2/core/accounts/{$id}/persons";
        $director = belowV2('post', $path, ['given_name' => 'Dee', 'surname' => 'Rector', 'relationship' => ['director' => true], 'id_numbers' => [['type' => 'gb_nino', 'value' => 'QQ123456C']]]);
        $changed = belowV2('post', "{$path}/{$director['id']}", ['surname' => 'Chair', 'relationship' => ['title' => 'Boss']]);

        expect($director)->toMatchArray(['object' => 'v2.core.account_person', 'account' => $id, 'given_name' => 'Dee', 'legal_gender' => null, 'additional_addresses' => [], 'nationalities' => [], 'metadata' => []])
            ->and(json_encode($director))->not->toContain('QQ123456C')
            ->and($changed['given_name'])->toBe('Dee')
            ->and($changed['surname'])->toBe('Chair')
            ->and($changed['relationship'])->toMatchArray(['director' => true, 'title' => 'Boss', 'representative' => null])
            ->and(array_column(belowV2('get', $path)['data'], 'id'))->toBe([$director['id']])
            ->and(belowV2('delete', "{$path}/{$director['id']}"))->toBe(['id' => $director['id'], 'object' => 'v2.core.account_person', 'deleted' => true])
            ->and(errorBelowV2(fn () => belowV2('get', "{$path}/{$director['id']}")))->toMatchArray([0 => 404, 1 => 'invalid_object_id']);
    });

    it('has the individual among them', function () {
        $account = accountBelowV2(['identity' => ['entity_type' => 'individual', 'individual' => ['given_name' => 'Sam', 'email' => 'sam@example.com']]]);
        $path = "/v2/core/accounts/{$account['id']}/persons";
        [$person] = belowV2('get', $path)['data'];

        expect($account['identity']['individual'])->toMatchArray(['id' => $person['id'], 'given_name' => 'Sam'])
            ->and($person['relationship']['representative'])->toBeTrue()
            ->and(neededBelowV2($account))->toContain('identity.individual.surname')->not->toContain('identity.individual.given_name')
            ->and(errorBelowV2(fn () => belowV2('delete', "{$path}/{$person['id']}")))->toBe([400, null, 'Error: Cannot delete the unverified individual.']);
    });

    it('refuses what Stripe refuses for them', function (array $given, string $message) {
        $id = accountBelowV2()['id'];
        expect(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}/persons", $given))[2])->toContain($message);
    })->with([
        'an email' => [['email' => 'nope'], 'Invalid email.'],
        'half a date' => [['date_of_birth' => ['day' => 1]], "'date_of_birth.month: Required request field missing'; 'date_of_birth.year: Required request field missing'"],
        'a word for a boolean' => [['relationship' => ['owner' => 'yes']], "'relationship.owner: Expected a boolean value.'"],
        'a number for a decimal' => [['relationship' => ['percent_ownership' => 5]], "'relationship.percent_ownership: Decimal fields must be passed as string-encoded numbers: pass \"5\" instead of 5.'"],
    ]);
});

// https://docs.stripe.com/api/v2/core/account-tokens That the account takes what the token holds follows the documentation.
describe('account tokens and links below v2', function () {
    it('takes a token once', function () {
        $token = belowV2('post', '/v2/core/account_tokens', ['identity' => ['entity_type' => 'individual', 'attestations' => ['terms_of_service' => ['account' => ['shown_and_accepted' => true]]]]]);
        $account = accountBelowV2(['account_token' => $token['id']]);

        expect($token)->toMatchArray(['object' => 'v2.core.account_token', 'used' => false, 'livemode' => false])
            ->and($token['id'])->toStartWith('accttok_test_')
            ->and(strtotime($token['expires_at']) - strtotime($token['created']))->toBe(3600)
            ->and($account['identity']['entity_type'])->toBe('individual')
            ->and($account['identity']['attestations']['terms_of_service']['account']['date'])->not->toBeNull()
            ->and(neededBelowV2($account))->not->toContain('identity.attestations.terms_of_service.account.date')
            ->and(belowV2('get', "/v2/core/account_tokens/{$token['id']}")['used'])->toBeTrue()
            ->and(fn () => accountBelowV2(['account_token' => $token['id']]))->toThrow(UnsupportedRequest::class, 'account_token')
            ->and(errorBelowV2(fn () => belowV2('get', '/v2/core/account_tokens/accttok_none')))->toMatchArray([0 => 404, 1 => 'invalid_object_id']);
        StripeFake::finish();
    });

    it('takes a token for a person', function () {
        $id = accountBelowV2()['id'];
        $token = belowV2('post', "/v2/core/accounts/{$id}/person_tokens", ['given_name' => 'Sam', 'surname' => 'Token']);

        expect($token)->toMatchArray(['object' => 'v2.core.account_person_token', 'used' => false])
            ->and(belowV2('post', "/v2/core/accounts/{$id}/persons", ['person_token' => $token['id'], 'surname' => 'Given']))->toMatchArray(['given_name' => 'Sam', 'surname' => 'Given']);
    });

    it('links to the page of Stripe', function () {
        $id = accountBelowV2()['id'];
        $urls = ['refresh_url' => 'https://example.com/again', 'return_url' => 'https://example.com/done'];
        $make = fn (string $type, ?array $use): array => belowV2('post', '/v2/core/account_links', ['account' => $id, 'use_case' => ['type' => $type, ...($use === null ? [] : [$type => $use])]]);
        $link = $make('account_onboarding', $urls + (Version::isBefore('2026-09-30.endive') ? ['configurations' => ['merchant']] : []));

        expect($link)->toMatchArray(['object' => 'v2.core.account_link', 'account' => $id])
            ->and($link['url'])->toStartWith('https://connect.stripe.com/setup/')
            ->and(strtotime($link['expires_at']) - strtotime($link['created']))->toBe(300)
            ->and($link['use_case']['type'])->toBe('account_onboarding')
            ->and($link['use_case']['account_onboarding'])->toMatchArray(['collection_options' => ['fields' => 'currently_due', 'future_requirements' => 'omit'], ...$urls])
            ->and(errorBelowV2(fn () => $make('account_onboarding', null))[2])->toContain("'use_case.account_onboarding: You must populate information for the link type you are creating: account_onboarding.'")
            ->and(errorBelowV2(fn () => $make('account_update', ['refresh_url' => 'https://example.com'] + (Version::isBefore('2026-09-30.endive') ? ['configurations' => ['merchant']] : [])))[2])->toContain('You must pass in both return_url and refresh_url');
        if (! Version::isBefore('2026-12-16.endive')) {
            expect(errorBelowV2(fn () => $make('account_dashboard', ['refresh_url' => 'https://example.com'])))->toMatchArray([0 => 400, 1 => 'account_dashboard_not_supported']);
        }
    });
});

// https://docs.stripe.com/connect/account-capabilities Checked in Stripe test mode on 2026-12-29.
describe('an account that Stripe still needs information about', function () {
    it('takes no payments', function (Closure $options, Closure $extra) {
        $id = accountBelowV2()['id'];
        $given = ['amount' => 1000, 'currency' => 'gbp', ...$extra($id)];
        $error = thrownBy(fn () => stripe()->paymentIntents->create([...$given, 'confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com'], $options($id)));
        $body = $error->getJsonBody()['error'];

        expect($error->getHttpStatus())->toBe(400)
            ->and($body)->not->toHaveKey('code')
            ->and($body['message'])->toBe('Your account cannot currently make charges. To find out why charge creation is currently disabled, look for requirements which restrict the card_payments feature.')
            ->and($body['payment_intent']['status'])->toBe('requires_payment_method')
            ->and($body['payment_intent']['last_payment_error']['type'])->toBe('invalid_request_error')
            ->and($body['payment_intent']['latest_charge'] ?? null)->toBeNull()
            ->and(stripe()->paymentIntents->create($given, $options($id))->status)->toBe('requires_payment_method');
    })->with([
        'its own' => [fn (string $id): array => ['stripe_account' => $id], fn (): array => []],
        'on its behalf' => [fn (): array => [], fn (string $id): array => ['on_behalf_of' => $id]],
    ]);

    it('sets up no cards', function () {
        $id = accountBelowV2()['id'];
        $error = thrownBy(fn () => stripe()->setupIntents->create(['confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com'], ['stripe_account' => $id]));

        expect($error->getJsonBody()['error']['message'])->toStartWith('Your account cannot currently make charges.')
            ->and($error->getJsonBody()['error']['setup_intent']['status'])->toBe('requires_payment_method')
            ->and($error->getJsonBody()['error']['setup_intent']['latest_attempt'])->toStartWith('setatt_');
    });

    it('gets no transfers', function (Closure $send) {
        $id = accountBelowV2()['id'];

        expect(errorBelowV2(fn () => $send($id)))->toMatchArray([0 => 400, 1 => 'insufficient_capabilities_for_transfer']);
    })->with([
        'a transfer' => [fn (string $id) => stripe()->transfers->create(['amount' => 100, 'currency' => 'gbp', 'destination' => $id])],
        'a payment that is not confirmed' => [fn (string $id) => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'transfer_data' => ['destination' => $id]])],
    ]);

    it('can still have customers, unless it is closed', function () {
        $id = accountBelowV2()['id'];
        expect(stripe()->customers->create([], ['stripe_account' => $id])->id)->toStartWith('cus_');

        belowV2('post', "/v2/core/accounts/{$id}/close", ['applied_configurations' => ['merchant', 'recipient']]);
        expect(errorBelowV2(fn () => stripe()->customers->create([], ['stripe_account' => $id])))->toMatchArray([0 => 403, 1 => 'account_invalid']);
    });
});

describe('a change of an account below v2', function () {
    // Checked in Stripe test mode on 2026-12-29.
    it('is refused for what is set once', function (array $given, string $message) {
        $id = accountBelowV2()['id'];

        expect(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}", $given))[2])->toContain($message);
    })->with([
        'the dashboard' => [['dashboard' => 'full'], "'dashboard: You cannot change dashboard via API once it has been set.'"],
        'who pays the fees' => [['defaults' => ['responsibilities' => ['fees_collector' => 'stripe', 'losses_collector' => 'stripe']]], "'defaults.responsibilities.fees_collector: You cannot change defaults.responsibilities.fees_collector via API once it has been set.'"],
    ]);

    // Checked in Stripe test mode on 2026-12-30.
    it('stays as it is for null instead of a section', function () {
        $made = accountBelowV2();
        $error = errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$made['id']}", ['identity' => ['country' => null]]));

        expect(belowV2('post', "/v2/core/accounts/{$made['id']}", ['configuration' => null, 'dashboard' => null, 'defaults' => null, 'identity' => null, 'include' => ALL_OF_ACCOUNT]))->toEqual($made)
            ->and($error[2])->toContain("'identity.country: Cannot be reset by setting null.'");
    })->skip(fn (): bool => version_compare(Stripe::VERSION, '20.0.0', '<'), 'That stripe-php leaves null out.');

    it('is refused for null instead of a configuration', function () {
        $id = accountBelowV2()['id'];

        expect(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['merchant' => null]]))[2])->toContain("'configuration.merchant: You passed a null for 'configuration.merchant'.");
    })->skip(fn (): bool => version_compare(Stripe::VERSION, '20.0.0', '<'), 'That stripe-php leaves null out.');

    it('changes nothing when it is refused', function () {
        $id = accountBelowV2()['id'];
        $token = belowV2('post', '/v2/core/account_tokens', ['display_name' => 'Token'])['id'];
        [, $code] = errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}", ['account_token' => $token, 'display_name' => 'Changed', 'identity' => ['individual' => ['email' => 'nope']]]));

        expect($code)->toBe('email_invalid')
            ->and(belowV2('get', "/v2/core/accounts/{$id}")['display_name'])->toBe('Books')
            ->and(belowV2('get', "/v2/core/account_tokens/{$token}")['used'])->toBeFalse();
    });

    it('keeps what its owner has given', function () {
        $id = accountBelowV2()['id'];
        $this->fake->connectedAccount($id)->finishesOnboarding();
        $account = belowV2('post', "/v2/core/accounts/{$id}", ['display_name' => 'New', 'include' => ['identity', 'configuration.merchant']]);

        expect($account['identity']['entity_type'])->toBe('individual')
            ->and($account['configuration']['merchant']['capabilities']['card_payments']['status'])->toBe('active')
            ->and(array_column(thinEvents()['data'], 'type')[0])->toBe('v2.core.account.updated')
            ->and(stripe()->accounts->retrieve($id)->business_type)->toBe('individual');
    });

    it('ends its payments with the configuration', function () {
        $id = belowV2('post', '/v2/core/accounts', array_replace(businessBelowV2(), ['configuration' => ['merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]]]]))['id'];
        $this->fake->connectedAccount($id)->finishesOnboarding();
        $pay = fn () => stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com'], ['stripe_account' => $id]);
        expect($pay()->status)->toBe('succeeded');

        belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['merchant' => ['applied' => false]]]);
        expect(errorBelowV2($pay)[1])->toBe('v2_account_missing_configuration');
    });
});

// Checked in Stripe test mode on 2026-12-29.
it('leaves a subscription incomplete on an account that takes no payments', function () {
    $there = ['stripe_account' => accountBelowV2()['id']];
    $customer = stripe()->customers->create(['payment_method' => 'pm_card_visa', 'invoice_settings' => ['default_payment_method' => 'pm_card_visa']], $there)->id;
    $price = stripe()->prices->create(['currency' => 'gbp', 'unit_amount' => 500, 'recurring' => ['interval' => 'month'], 'product_data' => ['name' => 'Plan']], $there)->id;
    $subscription = stripe()->subscriptions->create(['customer' => $customer, 'items' => [['price' => $price]], 'expand' => ['latest_invoice']], $there);

    expect($subscription->status)->toBe('incomplete')->and($subscription->latest_invoice->status)->toBe('open');
});

it('completes no Checkout Session on an account that takes no payments', function () {
    $id = accountBelowV2()['id'];
    $session = stripe()->checkout->sessions->create(['mode' => 'payment', 'success_url' => 'https://example.com', 'line_items' => [['quantity' => 1, 'price_data' => ['currency' => 'gbp', 'unit_amount' => 500, 'product_data' => ['name' => 'x']]]]], ['stripe_account' => $id])->id;

    expect(fn () => $this->fake->checkout($session)->completes())->toThrow(StripeFakeException::class, 'finishesOnboarding()');
    $this->fake->connectedAccount($id)->finishesOnboarding();
    $this->fake->checkout($session)->completes();
});

// Checked in Stripe test mode on 2026-12-29.
it('lets an account that is only a customer make no requests', function () {
    $id = belowV2('post', '/v2/core/accounts', ['configuration' => ['customer' => new stdClass]])['id'];

    expect(errorBelowV2(fn () => stripe()->customers->create([], ['stripe_account' => $id])))->toMatchArray([0 => 400, 1 => 'v2_account_missing_configuration']);
});

it('sends transfers to a standard account that is ready', function () {
    $id = stripe()->accounts->create(['type' => 'standard', 'country' => 'GB'])->id;
    $this->fake->connectedAccount($id)->finishesOnboarding();

    expect(stripe()->paymentIntents->create(['amount' => 1000, 'currency' => 'gbp', 'confirm' => true, 'payment_method' => 'pm_card_visa', 'return_url' => 'https://example.com', 'transfer_data' => ['destination' => $id]])->status)->toBe('succeeded');
});

it('goes on with the next person when one is deleted between two pages', function () {
    $path = '/v2/core/accounts/'.accountBelowV2()['id'].'/persons';
    $ids = array_map(fn (int $number): string => belowV2('post', $path, ['given_name' => "P{$number}"])['id'], range(1, 4));
    $page = belowV2('get', "{$path}?limit=1");
    belowV2('delete', "{$path}/{$ids[2]}");

    expect($page['data'][0]['id'])->toBe($ids[3])
        ->and(belowV2('get', $page['next_page_url'])['data'][0]['id'])->toBe($ids[1]);
});

// https://docs.stripe.com/connect/accounts-v2/migrate-integration Checked in Stripe test mode on 2026-12-30 with an account that was made below /v2.
describe('one account in v1 and v2', function () {
    beforeEach(fn () => onlySince('2025-12-15'));

    it('changes an account made below v2 with v1', function () {
        $id = accountBelowV2(['defaults' => ['responsibilities' => ['losses_collector' => 'application']], 'identity' => ['entity_type' => 'company', 'business_details' => ['registered_name' => 'Rides Ltd', 'id_numbers' => [['type' => 'gb_crn', 'value' => '12345678']]]]])['id'];
        expect(stripe()->accounts->retrieve($id)->company->toArray())->toMatchArray(['name' => 'Rides Ltd', 'tax_id_provided' => true, 'directors_provided' => false]);

        stripe()->accounts->update($id, [
            'email' => 'new@example.com', 'metadata' => ['a' => '1'], 'business_profile' => ['mcc' => '5734', 'name' => 'Rides', 'support_address' => ['line1' => 'Y street']],
            'company' => ['name' => 'Rides Two', 'phone' => '+442071838750', 'directors_provided' => true], 'capabilities' => ['link_payments' => ['requested' => true]],
            'settings' => ['payments' => ['statement_descriptor' => 'TWO TWO'], 'branding' => ['secondary_color' => '#445566'], 'card_payments' => ['statement_descriptor_prefix' => 'TWO', 'decline_on' => ['cvc_failure' => true]]],
            'tos_acceptance' => ['date' => 1798660800, 'ip' => '8.8.8.8'],
        ]);

        $account = belowV2('get', "/v2/core/accounts/{$id}?".http_build_query(['include' => ALL_OF_ACCOUNT]));
        $merchant = $account['configuration']['merchant'];
        expect($account)->toMatchArray(['contact_email' => 'new@example.com', 'metadata' => ['a' => '1']])
            ->and($account['defaults']['profile']['doing_business_as'])->toBe('Rides')
            ->and($account['identity']['business_details'])->toMatchArray(['registered_name' => 'Rides Two', 'phone' => '+442071838750'])
            ->and($account['identity']['attestations']['persons_provided']['directors'])->toBeTrue()
            ->and($account['identity']['attestations']['terms_of_service']['account'])->toMatchArray(['date' => '2026-12-30T20:00:00.000Z', 'ip' => '8.8.8.8'])
            ->and($merchant)->toMatchArray(['mcc' => '5734'])
            ->and($merchant['statement_descriptor'])->toMatchArray(['descriptor' => 'TWO TWO', 'prefix' => 'TWO'])
            ->and($merchant['branding']['secondary_color'])->toBe('#445566')
            ->and($merchant['card_payments']['decline_on'])->toBe(['avs_failure' => false, 'cvc_failure' => true])
            ->and($merchant['support']['address']['line1'])->toBe('Y street')
            ->and($merchant['capabilities']['link_payments']['status'])->toBe('restricted')
            ->and(array_column(belowV2('get', "/v2/core/events?object_id={$id}&limit=50")['data'], 'type'))->toContain('v2.core.account[identity].updated', 'v2.core.account[configuration.merchant].updated', 'v2.core.account[defaults].updated');
    });

    it('sends the events of v1 for a change below v2', function () {
        $id = accountBelowV2()['id'];
        belowV2('post', "/v2/core/accounts/{$id}", ['contact_email' => 'new@example.com']);

        $event = json_decode($this->fake->lastEvent('account.updated')->payload, true);
        expect($event['account'])->toBe($id)->and($event['data']['previous_attributes'])->toBe(['email' => 'sam@example.com']);
    });

    it('lets an account of v1 pay for a subscription', function () {
        $id = stripe()->accounts->create(['type' => 'express', 'country' => 'GB'])->id;
        belowV2('post', "/v2/core/accounts/{$id}", ['contact_email' => 'host@example.com', 'configuration' => ['customer' => new stdClass]]);
        $subscription = stripe()->subscriptions->create(['customer_account' => $id, 'items' => [['price' => monthly()]], 'trial_period_days' => 5]);

        expect(stripe()->accounts->retrieve($id)->email)->toBe('host@example.com')->and($subscription->customer_account)->toBe($id);
    });

    it('shares people, who have an ID of their own in v1', function () {
        $id = accountBelowV2()['id'];
        $below = belowV2('post', "/v2/core/accounts/{$id}/persons", ['given_name' => 'Jenny', 'surname' => 'Rosen', 'date_of_birth' => ['day' => 1, 'month' => 2, 'year' => 1980], 'relationship' => ['owner' => true, 'percent_ownership' => '25.5']]);
        $person = stripe()->accounts->allPersons($id)->data[0];
        expect($person->toArray())->toMatchArray(['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 1, 'month' => 2, 'year' => 1980]])
            ->and($person->relationship->percent_ownership)->toBe(25.5)
            ->and($person->id)->not->toBe($below['id']);

        stripe()->accounts->updatePerson($id, $person->id, ['first_name' => 'Jen']);
        $other = stripe()->accounts->createPerson($id, ['first_name' => 'Bob', 'relationship' => ['director' => true]]);
        $all = belowV2('get', "/v2/core/accounts/{$id}/persons")['data'];
        expect(array_column($all, 'given_name'))->toEqualCanonicalizing(['Bob', 'Jen'])
            ->and(belowV2('get', "/v2/core/accounts/{$id}/persons/{$below['id']}")['given_name'])->toBe('Jen')
            ->and(array_slice(errorBelowV2(fn () => belowV2('get', "/v2/core/accounts/{$id}/persons/{$person->id}")), 0, 2))->toBe([404, 'invalid_object_id']);

        belowV2('delete', "/v2/core/accounts/{$id}/persons/{$below['id']}");
        expect(array_column(stripe()->accounts->allPersons($id)->toArray()['data'], 'id'))->toBe([$other->id]);

        stripe()->accounts->deletePerson($id, $other->id);
        expect(belowV2('get', "/v2/core/accounts/{$id}/persons")['data'])->toBe([]);
    });

    it('rejects and unrejects with v1', function () {
        onlySince('2026-12-16');
        $id = accountBelowV2(['defaults' => ['responsibilities' => ['losses_collector' => 'application']]])['id'];

        stripe()->accounts->reject($id, ['reason' => 'fraud_other']);
        expect(belowV2('get', "/v2/core/accounts/{$id}")['rejection'])->toBe(['platform_rejection' => ['reason' => 'fraud_other']]);

        stripe()->accounts->unreject($id);
        expect(belowV2('get', "/v2/core/accounts/{$id}")['rejection'])->toBeNull();
    });

    it('closes an account that v1 deletes, unless it is a customer', function () {
        $id = accountBelowV2()['id'];
        stripe()->accounts->delete($id);
        $gone = belowV2('get', "/v2/core/accounts/{$id}?include[0]=identity");
        expect($gone)->toMatchArray(['closed' => true, 'applied_configurations' => ['recipient', 'merchant'], 'contact_email' => null, 'dashboard' => null, 'display_name' => null, 'identity' => null, 'metadata' => null]);

        $customer = accountBelowV2(['configuration' => ['customer' => new stdClass]])['id'];
        expect(thrownBy(fn () => stripe()->accounts->delete($customer))->getMessage())->toContain('must be closed by the v2/core/accounts/:id/close endpoint');
    });

    it('uses an account made with v1 below v2', function () {
        $id = stripe()->accounts->create(['type' => 'custom', 'country' => 'GB', 'email' => 'sam@example.com', 'business_type' => 'individual', 'individual' => ['first_name' => 'Sam'], 'capabilities' => ['transfers' => ['requested' => true]], 'tos_acceptance' => ['service_agreement' => 'recipient'], 'metadata' => ['a' => '1']])->id;
        $account = belowV2('get', "/v2/core/accounts/{$id}?".http_build_query(['include' => ALL_OF_ACCOUNT]));

        expect($account)->toMatchArray(['applied_configurations' => ['recipient'], 'contact_email' => 'sam@example.com', 'dashboard' => 'none', 'metadata' => ['a' => '1']])
            ->and($account['defaults']['responsibilities'])->toMatchArray(['fees_collector' => 'application_custom', 'losses_collector' => 'application', 'requirements_collector' => 'application'])
            ->and($account['identity'])->toMatchArray(['country' => 'GB', 'entity_type' => 'individual'])
            ->and($account['identity']['individual']['given_name'])->toBe('Sam')
            ->and($account['configuration']['recipient']['capabilities']['stripe_balance']['stripe_transfers']['status'])->toBe('restricted')
            ->and(array_column(belowV2('get', "/v2/core/events?object_id={$id}&limit=50")['data'], 'type'))->toContain('v2.core.account.created')
            ->and(array_column(belowV2('get', '/v2/core/accounts')['data'], 'id'))->toBe([$id]);

        belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['customer' => new stdClass], 'identity' => ['individual' => ['given_name' => 'Kim']]]);
        expect(stripe()->accounts->retrieve($id)->toArray())->toMatchArray(['type' => 'custom', 'capabilities' => ['transfers' => 'inactive']])
            ->and(stripe()->accounts->retrieve($id)->individual->first_name)->toBe('Kim')
            ->and(stripe()->customers->all()->data[0]->customer_account)->toBe($id);
    });

    it('gives an account made with v1 the configurations that Stripe does', function (array $given, array $configurations, string $dashboard) {
        $id = stripe()->accounts->create($given + ['country' => 'US'])->id;

        expect(belowV2('get', "/v2/core/accounts/{$id}"))->toMatchArray(['applied_configurations' => $configurations, 'dashboard' => $dashboard]);
    })->with([
        'standard' => [['type' => 'standard'], ['merchant'], 'full'],
        'express' => [['type' => 'express', 'capabilities' => ['card_payments' => ['requested' => true], 'transfers' => ['requested' => true]]], ['recipient', 'merchant'], 'express'],
        'custom' => [['type' => 'custom', 'capabilities' => ['transfers' => ['requested' => true]]], ['recipient'], 'none'],
    ]);

    it('uses a connected account that a test has', function () {
        $id = $this->fake->connectAccount()->id;

        expect(belowV2('get', "/v2/core/accounts/{$id}"))->toMatchArray(['applied_configurations' => ['recipient', 'merchant'], 'dashboard' => 'express'])
            ->and(stripe()->accounts->retrieve($id)->charges_enabled)->toBeTrue();
    });

    it('reads and makes accounts for a connected account', function () {
        $id = accountBelowV2()['id'];
        $as = ['stripe_context' => $id];
        $own = belowV2('post', '/v2/core/accounts', ['contact_email' => 'x@example.com'], $as)['id'];

        expect(belowV2('get', "/v2/core/accounts/{$id}", options: $as)['id'])->toBe($id)
            ->and(array_column(belowV2('get', '/v2/core/accounts', options: $as)['data'], 'id'))->toBe([$own])
            ->and(array_column(belowV2('get', '/v2/core/accounts')['data'], 'id'))->toBe([$id]);
    });

    // Checked in Stripe test mode on 2026-12-30.
    it('knows the countries that an account can be in', function () {
        $make = fn (string $country, array $configuration = ['merchant' => ['capabilities' => ['card_payments' => ['requested' => true]]]]): array => belowV2('post', '/v2/core/accounts', ['identity' => ['country' => $country], 'configuration' => $configuration, 'include' => ['defaults']] + businessBelowV2(['defaults' => ['responsibilities' => ['losses_collector' => 'application']]]));

        expect($make('KR')['defaults']['currency'])->toBe('krw')
            ->and($make('KE')['defaults']['currency'])->toBe('usdc')
            ->and(errorBelowV2(fn () => $make('RU')))->toBe([400, null, 'Error: v2 Account creation with configuration.merchant is currently unavailable in RU for your platform.'])
            ->and(errorBelowV2(fn () => $make('RU', ['recipient' => ['capabilities' => ['stripe_balance' => ['stripe_transfers' => ['requested' => true]]]]]))[2])->toContain('stripe_transfers is currently unavailable in RU')
            ->and(errorBelowV2(fn () => $make('MD'))[1])->toBe('cross_border_connected_account_creation_not_allowed')
            ->and(errorBelowV2(fn () => $make('xx'))[2])->toContain('identity.country: Country must be a valid ISO 3166-1 alpha-2 country code.')
            ->and(thrownBy(fn () => stripe()->accounts->create(['type' => 'custom', 'country' => 'RU']))->getStripeCode())->toBe('country_unsupported');
    });
});
