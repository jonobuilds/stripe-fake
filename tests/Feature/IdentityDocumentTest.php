<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;

// https://docs.stripe.com/connect/handling-api-verification What Stripe refuses was checked in Stripe test mode on 2026-12-30.

beforeEach(function () {
    $this->fake = StripeFake::install();
});

function identityFile(string $purpose = 'identity_document', array $options = []): string
{
    return stripe()->files->create(['purpose' => $purpose, 'file' => fopen(__FILE__, 'r')], $options)->id;
}

function custom(array $more = []): mixed
{
    return stripe()->accounts->create($more + ['type' => 'custom', 'country' => 'US', 'business_type' => 'individual', 'capabilities' => ['transfers' => ['requested' => true]]]);
}

it('takes the identity document of the owner', function () {
    [$front, $back] = [identityFile(), identityFile()];

    $account = custom(['individual' => ['first_name' => 'Jenny', 'verification' => ['document' => ['front' => $front, 'back' => $back]]]]);

    expect($account->individual->verification->document->toArray())->toMatchArray(['back' => $back, 'details' => null, 'details_code' => null, 'front' => $front])
        ->and($account->individual->verification->status)->toBe('pending');

    $this->fake->connectedAccount($account->id)->finishesOnboarding();

    expect(stripe()->accounts->retrieve($account->id)->individual->verification->status)->toBe('verified')
        ->and($this->fake->lastEvent('person.updated')->decoded()->data->previous_attributes->verification->status)->toBe('pending');
});

it('makes a file of a test token', function () {
    $account = custom(['individual' => ['verification' => ['document' => ['front' => 'file_identity_document_success']]]]);
    $front = $account->individual->verification->document->front;

    expect($front)->toStartWith('file_')->not->toBe('file_identity_document_success')
        ->and(stripe()->files->retrieve($front)->purpose)->toBe('identity_document');
});

it('asks for another document', function () {
    $id = custom(['individual' => ['verification' => ['document' => ['front' => identityFile()]]]])->id;
    $this->fake->connectedAccount($id)->finishesOnboarding();

    $this->fake->connectedAccount($id)->refusesDocument('verification_document_expired');

    $account = stripe()->accounts->retrieve($id);
    expect($account->payouts_enabled)->toBeFalse()
        ->and($account->requirements->currently_due)->toBe(['individual.verification.document'])
        ->and($account->requirements->errors[0]->toArray())->toMatchArray(['code' => 'verification_document_expired', 'requirement' => 'individual.verification.document'])
        ->and($account->individual->verification->status)->toBe('unverified')
        ->and($account->individual->verification->document->details_code)->toBe('document_expired');

    $account = stripe()->accounts->update($id, ['individual' => ['verification' => ['document' => ['front' => identityFile()]]]]);
    expect($account->requirements->currently_due)->toBe([])
        ->and($account->requirements->errors)->toBe([])
        ->and($account->requirements->pending_verification)->toBe(['individual.verification.document'])
        ->and($account->requirements->disabled_reason)->toBe('requirements.pending_verification')
        ->and($account->individual->verification->document->details_code)->toBeNull();

    $this->fake->connectedAccount($id)->finishesOnboarding();
    expect(stripe()->accounts->retrieve($id)->payouts_enabled)->toBeTrue();
});

it('asks for another document of a company or of one of its people', function () {
    $id = custom(['business_type' => 'company', 'company' => ['verification' => ['document' => ['front' => identityFile('additional_verification')]]]])->id;
    $person = stripe()->accounts->createPerson($id, ['relationship' => ['owner' => true], 'verification' => ['document' => ['front' => identityFile()]]])->id;

    $this->fake->connectedAccount($id)->refusesDocument(person: 'company');
    expect(stripe()->accounts->retrieve($id)->company->verification->document->details_code)->toBe('document_not_readable')
        ->and(stripe()->accounts->retrieve($id)->requirements->currently_due)->toBe(['company.verification.document']);

    $this->fake->connectedAccount($id)->refusesDocument('verification_document_name_mismatch', $person);
    expect(stripe()->accounts->retrieve($id)->requirements->currently_due)->toBe(["{$person}.verification.document"]);
    stripe()->accounts->updatePerson($id, $person, ['verification' => ['document' => ['front' => identityFile()]]]);
    expect(stripe()->accounts->retrieve($id)->requirements->pending_verification)->toBe(["{$person}.verification.document"]);
});

it('keeps the side that an update does not name', function () {
    $id = custom()->id;
    [$front, $back, $new] = [identityFile(), identityFile(), identityFile()];
    $person = stripe()->accounts->createPerson($id, ['verification' => ['document' => ['front' => $front, 'back' => $back], 'additional_document' => ['front' => identityFile()]]])->id;

    $document = stripe()->accounts->updatePerson($id, $person, ['verification' => ['document' => ['front' => $new]]])->verification->document;
    expect([$document->front, $document->back])->toBe([$new, $back])
        ->and((array) $this->fake->lastEvent('person.updated')->decoded()->data->previous_attributes->verification->document)->toBe(['front' => $front]);

    $verification = stripe()->accounts->updatePerson($id, $person, ['verification' => ['document' => ['back' => '']]])->verification;
    expect([$verification->document->front, $verification->document->back])->toBe([$new, null])
        ->and($verification->additional_document->front)->not->toBeNull();
});

it('takes documents about the business, which Stripe never shows', function () {
    onlySince('2025-12-15.clover');
    $id = custom(['documents' => ['bank_account_ownership_verification' => ['files' => [identityFile('account_requirement')]]]])->id;
    $person = stripe()->accounts->createPerson($id, ['documents' => ['passport' => ['files' => [identityFile('account_requirement'), 'file_relationship_document_success']]]]);
    $account = stripe()->accounts->update($id, ['documents' => ['proof_of_registration' => ['files' => [], 'signer' => ['person' => $person->id]]]]);

    expect($person->toArray())->not->toHaveKey('documents')
        ->and($account->toArray())->not->toHaveKey('documents');
});

it('takes a file that the account uploaded itself', function () {
    $id = custom()->id;
    $file = identityFile(options: ['stripe_account' => $id]);

    expect(stripe()->accounts->createPerson($id, ['verification' => ['document' => ['front' => $file]]])->verification->document->front)->toBe($file);
});

it('refuses what Stripe refuses', function (Closure $given, ?string $code, ?string $param, string $since = '') {
    onlySince($since);
    $before = count(stripe()->accounts->all()->data);

    $error = thrownBy(fn () => custom($given()));

    expect([$error->getHttpStatus(), $error->getStripeCode(), $error->getError()?->param])->toBe([400, $code, $param])
        ->and(stripe()->accounts->all()->data)->toHaveCount($before);
})->with([
    'an unknown file' => [fn (): array => ['individual' => ['verification' => ['document' => ['front' => 'file_nope']]]], 'resource_missing', 'document[front]'],
    'a file for something else' => [fn (): array => ['individual' => ['verification' => ['document' => ['front' => identityFile('dispute_evidence')]]]], null, 'individual[verification][document[front]]'],
    'a document for something else' => [fn (): array => ['documents' => ['bank_account_ownership_verification' => ['files' => [identityFile()]]]], null, 'documents[bank_account_ownership_verification][0]'],
    'an unknown document' => [fn (): array => ['documents' => ['proof_of_address' => ['files' => ['file_nope']]]], 'resource_missing', 'document', '2025-06-30.basil'],
    'an unknown signer' => [fn (): array => ['documents' => ['proof_of_registration' => ['signer' => ['person' => 'person_nope']]]], 'resource_missing', 'documents[proof_of_registration][signer][person]', '2026-12-16.endive'],
]);

it('refuses a file twice', function () {
    $file = identityFile();

    expect(fn () => custom(['individual' => ['verification' => ['document' => ['front' => $file, 'back' => $file]]]]))->toThrow('two files');

    custom(['individual' => ['verification' => ['document' => ['front' => $file]]]]);
    expect(thrownBy(fn () => custom(['individual' => ['verification' => ['document' => ['front' => $file]]]]))->getError()->param)->toBe('[verification][document[front]]');
});

it('says when there is no document to refuse, or no such reason', function () {
    $account = $this->fake->connectAccount();

    expect(fn () => $account->refusesDocument())->toThrow(StripeFakeException::class, 'has sent no document')
        ->and(fn () => $account->refusesDocument('expired'))->toThrow(StripeFakeException::class, 'verification_document_expired');
});
