<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\StripeFake;
use Stripe\Service\V2\Core\AccountService;

beforeEach(function () {
    if (! class_exists(AccountService::class)) {
        $this->markTestSkipped('This stripe-php has no accounts below /v2.');
    }
    $this->fake = StripeFake::install();
});

function uploaded(string $purpose = 'identity_document'): string
{
    return stripe()->files->create(['purpose' => $purpose, 'file' => fopen(__FILE__, 'r')])->id;
}

// Every answer was checked in Stripe test mode on 2026-12-30.
describe('documents below v2', function () {
    it('prove who a business and a person are', function () {
        onlySince('2026-03-25');
        $id = accountBelowV2()['id'];
        [$front, $licence] = [uploaded(), uploaded('account_requirement')];
        $shown = ['front_back' => ['back' => null, 'front' => $front], 'type' => 'front_back'];
        $given = ['front_back' => ['front' => $front], 'type' => 'front_back'];

        $documents = belowV2('post', "/v2/core/accounts/{$id}", ['identity' => ['business_details' => ['documents' => ['primary_verification' => $given, 'company_license' => ['files' => [$licence], 'type' => 'files']]]], 'include' => ['identity']])['identity']['business_details']['documents'];
        expect($documents)->toMatchArray(['company_license' => ['files' => [$licence], 'type' => 'files'], 'primary_verification' => $shown, 'proof_of_address' => null]);

        $person = belowV2('post', "/v2/core/accounts/{$id}/persons", ['given_name' => 'Bo', 'documents' => ['primary_verification' => $given]]);
        expect($person['documents'])->toMatchArray(['passport' => null, 'primary_verification' => $shown])
            ->and(belowV2('post', "/v2/core/accounts/{$id}", ['identity' => ['business_details' => ['documents' => ['proof_of_registration' => ['files' => [], 'type' => 'files', 'signer' => ['person' => $person['id']]]]]]])['id'])->toBe($id);
    });

    it('are refused', function (Closure $documents, array $error) {
        $id = accountBelowV2()['id'];
        $front = fn (string $front, ?string $back = null): array => ['primary_verification' => ['type' => 'front_back', 'front_back' => array_filter(['front' => $front, 'back' => $back])]];

        expect(errorBelowV2(fn () => belowV2('post', "/v2/core/accounts/{$id}/persons", ['documents' => $documents($front)])))->toBe($error);
    })->with([
        'an unknown side' => [fn (Closure $front) => $front('file_nope'), [400, 'document_invalid', 'The provided file tokens are either invalid, not found, deleted, or belong to another account. Please try uploading a new file.']],
        'the wrong purpose' => [fn (Closure $front) => $front(uploaded('account_requirement')), [400, 'document_purpose_invalid', 'The file was not uploaded with the correct purpose parameter. Try uploading a new file with a valid purpose identity_document.']],
        'one file for both sides' => [function (Closure $front) {
            $file = uploaded();

            return $front($file, $file);
        }, [400, null, 'Error: Duplicate document detected. Please submit unique documents.']],
        'an unknown file' => [fn () => ['passport' => ['type' => 'files', 'files' => ['file_nope']]], [400, null, "Error: No such file upload: 'file_nope'"]],
    ]);

    it('are only for accounts that get money', function () {
        $documents = ['passport' => ['type' => 'files', 'files' => [uploaded()]]];

        expect(errorBelowV2(fn () => belowV2('post', '/v2/core/accounts', ['identity' => ['individual' => ['documents' => $documents]]]))[2])
            ->toContain("'identity.individual.documents: This field can only be set if the Account is configured as a Merchant or Recipient'");
    });
});

describe('payments in Japan below v2', function () {
    beforeEach(function () {
        onlySince('2026-11-18');
        $id = accountBelowV2()['id'];
        $this->update = fn (array $merchant): array => belowV2('post', "/v2/core/accounts/{$id}", ['configuration' => ['merchant' => $merchant], 'include' => ['configuration.merchant']])['configuration']['merchant'];
    });

    it('have settings', function () {
        $konbini = ['email' => 'sam@example.com', 'hours' => ['end_time' => '17:00', 'start_time' => '09:00'], 'phone' => '0312345678'];
        $link = stripe()->fileLinks->create(['file' => uploaded()])->url;

        expect(($this->update)(['konbini_payments' => ['support' => $konbini]])['konbini_payments'])->toBe(['additional_material' => null, 'support' => $konbini])
            ->and(($this->update)(['paypay_payments' => ['additional_files' => [$link], 'goods_type' => 'other', 'site' => ['type' => 'in_development', 'in_development' => ['username' => 'u', 'password' => 'p']]]])['paypay_payments'])->toBe([
                'additional_files' => [$link], 'goods_type' => 'other',
                'site' => ['accessible' => null, 'in_development' => ['password_provided' => true, 'username' => 'u'], 'restricted' => null, 'type' => 'in_development'], 'specified_commercial_transactions_act_url' => null,
            ])
            ->and(($this->update)(['paypay_payments' => ['additional_files' => [], 'site' => ['type' => 'accessible']]])['paypay_payments']['site'])->toMatchArray(['accessible' => [], 'in_development' => null]);
    });

    it('refuse other values', function (array $merchant, string $code) {
        expect(errorBelowV2(fn () => ($this->update)($merchant))[1])->toBe($code);
    })->with([
        'a mobile phone' => [['konbini_payments' => ['support' => ['phone' => '09012345678']]], 'invalid_konbini_payments_support_phone_number'],
        'no time' => [['konbini_payments' => ['support' => ['hours' => ['start_time' => '8:00']]]], 'invalid_konbini_payments_support_hours'],
        'another address' => [['paypay_payments' => ['additional_files' => ['https://example.com/a']]], 'url_invalid'],
        'no password' => [['paypay_payments' => ['additional_files' => [], 'site' => ['type' => 'in_development']]], 'invalid_fields'],
    ]);
});
