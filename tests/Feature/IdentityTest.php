<?php

declare(strict_types=1);

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;
use JonoBuilds\StripeFake\StripeFake;
use JonoBuilds\StripeFake\Tests\Version;
use Stripe\Exception\InvalidRequestException;
use Stripe\Exception\PermissionException;
use Stripe\StripeClient;

/*
 * Verification sessions. IdentityStories compares what an application can do with Stripe. What a check finds follows the documentation.
 */

it('verifies a person', function (): void {
    $fake = StripeFake::install();
    $sessions = (new StripeClient('sk_test_123'))->identity->verificationSessions;
    $session = $sessions->create(['type' => 'document'] + (Version::isBefore('2023-10-16') ? [] : ['client_reference_id' => 'user_1']));

    $event = $fake->verification($session->id)->verifies(['first_name' => 'Ada', 'last_name' => 'Lovelace']);

    $verified = $sessions->retrieve($session->id, ['expand' => ['verified_outputs', 'last_verification_report']]);
    expect($event->type)->toBe('identity.verification_session.verified')
        ->and($event->decoded()->data->object)->not->toHaveProperty('verified_outputs')
        ->and(array_map(fn ($sent) => $sent->type, $fake->events()))->toBe(['identity.verification_session.created', 'identity.verification_session.processing', 'file.created', 'file.created', 'identity.verification_session.verified'])
        ->and($verified->status)->toBe('verified')
        ->and($verified->url)->toBeNull()
        ->and($verified->verified_outputs->first_name)->toBe('Ada')
        ->and($verified->verified_outputs->address->city)->toBe('San Francisco')
        ->and($verified->verified_outputs->toArray())->not->toHaveKeys(['dob', 'id_number'])
        ->and($verified->last_verification_report->document->status)->toBe('verified')
        ->and($verified->last_verification_report->document->last_name)->toBe('Lovelace')
        ->and($verified->last_verification_report->document->toArray())->not->toHaveKey('number')
        ->and($verified->last_verification_report->client_reference_id ?? null)->toBe(Version::isBefore('2023-10-16') ? null : 'user_1');
});

it('shows sensitive results to a restricted key only', function (): void {
    $fake = StripeFake::install();
    $session = (new StripeClient('sk_test_123'))->identity->verificationSessions->create(['type' => 'document', 'options' => ['document' => ['require_id_number' => true]]]);
    $fake->verification($session->id)->verifies(['dob' => ['day' => 10, 'month' => 12, 'year' => 1815], 'id_number' => '1234']);
    $expand = ['expand' => ['verified_outputs.dob', 'verified_outputs.id_number', 'last_verification_report.document.number', 'last_verification_report.document.expiration_date', 'last_verification_report.id_number.id_number']];

    $shown = (new StripeClient('rk_test_123'))->identity->verificationSessions->retrieve($session->id, $expand);

    expect($shown->verified_outputs->dob->year)->toBe(1815)
        ->and($shown->verified_outputs->id_number)->toBe('1234')
        ->and($shown->last_verification_report->document->number)->toBe('000000000')
        ->and($shown->last_verification_report->document->expiration_date->day)->toBe(1)
        ->and($shown->last_verification_report->id_number->id_number)->toBe('1234');
    (new StripeClient('sk_test_123'))->identity->verificationSessions->retrieve($session->id, $expand);
})->throws(PermissionException::class);

it('asks again when a check fails', function (): void {
    $fake = StripeFake::install();
    $stripe = new StripeClient('sk_test_123');
    $session = $stripe->identity->verificationSessions->create(['type' => 'document', 'options' => ['document' => ['require_matching_selfie' => true]]]);

    $event = $fake->verification($session->id)->fails('selfie_face_mismatch');

    $failed = $stripe->identity->verificationSessions->retrieve($session->id);
    $reports = $stripe->identity->verificationReports->all(['verification_session' => $session->id]);
    expect($event->type)->toBe('identity.verification_session.requires_input')
        ->and($event->decoded()->data->object->url)->toBeNull()
        ->and($failed->status)->toBe('requires_input')
        ->and($failed->last_error->code)->toBe('selfie_face_mismatch')
        ->and($failed->url)->toBeString()->not->toBe($session->url)
        ->and($reports->data[0]->id)->toBe($failed->last_verification_report)
        ->and($reports->data[0]->selfie->error->code)->toBe('selfie_face_mismatch')
        ->and($reports->data[0]->document->status)->toBe('verified');

    $fake->verification($session->id)->verifies();
    expect($stripe->identity->verificationSessions->retrieve($session->id)->last_error)->toBeNull();
});

it('has no report when the person declines', function (): void {
    $fake = StripeFake::install();
    $sessions = (new StripeClient('sk_test_123'))->identity->verificationSessions;
    $session = $sessions->create(['type' => 'document']);

    $fake->verification($session->id)->fails('consent_declined');

    expect($sessions->retrieve($session->id))->last_verification_report->toBeNull()->last_error->code->toBe('consent_declined');
});

it('cannot cancel or redact while Stripe is checking', function (string $action): void {
    $fake = StripeFake::install();
    $sessions = (new StripeClient('sk_test_123'))->identity->verificationSessions;
    $session = $sessions->create(['type' => 'document']);
    $fake->verification($session->id)->submits();

    $sessions->{$action}($session->id);
})->with(['cancel', 'redact'])->throws(InvalidRequestException::class, 'processing');

it('forgets a person', function (): void {
    $fake = StripeFake::install();
    $sessions = (new StripeClient('rk_test_123'))->identity->verificationSessions;
    $session = $sessions->create(['type' => 'document']);
    $fake->verification($session->id)->verifies();

    $sessions->redact($session->id);

    $redacted = $sessions->retrieve($session->id, ['expand' => ['verified_outputs.dob', 'last_verification_report.document.number']]);
    expect($redacted->status)->toBe('verified')
        ->and($redacted->redaction->status)->toBe('processing')
        ->and($redacted->verified_outputs->first_name)->toBe('[redacted]')
        ->and($redacted->verified_outputs->address->country)->toBe('US')
        ->and($redacted->verified_outputs->dob->year)->toBe(1)
        ->and($redacted->last_verification_report->document->number)->toBe('[redacted]')
        ->and($redacted->last_verification_report->document->first_name)->toBe('[redacted]');
});

it('refuses what cannot happen', function (Closure $happens, string $message): void {
    $fake = StripeFake::install();
    $session = (new StripeClient('sk_test_123'))->identity->verificationSessions->create(['type' => 'id_number']);

    expect(fn () => $happens($fake, $session->id))->toThrow(StripeFakeException::class, $message);
})->with([
    'a check it does not do' => [fn (StripeFake $fake, string $id) => $fake->verification($id)->fails('document_expired'), 'does not check this'],
    'an unknown code' => [fn (StripeFake $fake, string $id) => $fake->verification($id)->fails('nope'), 'not one of the error codes'],
    'an unknown output' => [fn (StripeFake $fake, string $id) => $fake->verification($id)->verifies(['shoe_size' => 42]), 'does not find shoe_size'],
    'an unknown session' => [fn (StripeFake $fake) => $fake->verification('vs_nope'), 'no verification session vs_nope'],
    'twice' => [function (StripeFake $fake, string $id): void {
        $fake->verification($id)->verifies();
        $fake->verification($id)->verifies();
    }, 'has the status verified'],
]);

it('checks what a flow of the dashboard says', function (): void {
    $fake = StripeFake::install();
    $stripe = new StripeClient('sk_test_123');
    $flow = $fake->verificationFlow(['document' => ['require_matching_selfie' => true], 'email' => ['require_verification' => true], 'phone' => []]);
    $session = $stripe->identity->verificationSessions->create(['verification_flow' => $flow, 'provided_details' => ['email' => 'ada@example.com']]);
    expect($session->type)->toBe('verification_flow')->and($session->verification_flow)->toBe($flow);

    $fake->verification($session->id)->fails('phone_verification_declined');
    $fake->verification($session->id)->verifies(['phone' => '+15555550199']);

    $verified = $stripe->identity->verificationSessions->retrieve($session->id, ['expand' => ['verified_outputs', 'last_verification_report']]);
    expect($verified->verified_outputs->email)->toBe('ada@example.com')
        ->and($verified->verified_outputs->phone)->toBe('+15555550199')
        ->and($verified->last_verification_report->email->status)->toBe('verified')
        ->and($verified->last_verification_report->phone->phone)->toBe('+15555550199')
        ->and($verified->last_verification_report->selfie->status)->toBe('verified')
        ->and($verified->last_verification_report->verification_flow)->toBe($flow)
        ->and(isset($verified->last_verification_report->id_number))->toBeFalse()
        ->and(fn () => $stripe->identity->verificationSessions->create(['verification_flow' => 'vf_nope']))->toThrow(InvalidRequestException::class, 'vf_nope')
        ->and(fn () => $fake->verificationFlow(['shoes' => []]))->toThrow(StripeFakeException::class, 'cannot check shoes')
        ->and(fn () => $fake->verificationFlow(['phone' => ['loud' => true]]))->toThrow(StripeFakeException::class, 'no option loud');
})->skip(Version::isBefore('2024-06-20'), 'This API version has no verification flows with these checks.');

it('has pictures of the document and the face', function (): void {
    $fake = StripeFake::install();
    $stripe = new StripeClient('rk_test_123');
    $session = $stripe->identity->verificationSessions->create(['type' => 'document', 'options' => ['document' => ['require_matching_selfie' => true]]]);
    $fake->verification($session->id)->verifies();

    $report = $stripe->identity->verificationSessions->retrieve($session->id, ['expand' => ['last_verification_report']])->last_verification_report;
    [$front, $back] = $report->document->files;
    expect($stripe->files->retrieve($front)->purpose)->toBe('identity_document')
        ->and($back)->not->toBe($front)
        ->and($report->selfie->document)->toBe($front)
        ->and($stripe->files->retrieve($report->selfie->selfie)->purpose)->toBe('selfie')
        ->and($stripe->fileLinks->create(['file' => $front, 'expires_at' => time() + 20])->file)->toBe($front)
        ->and(fn () => $stripe->fileLinks->create(['file' => $front]))->toThrow(InvalidRequestException::class, '30 seconds');

    $stripe->identity->verificationSessions->redact($session->id);
    expect($stripe->files->retrieve($front)->url)->toBeNull();
    $fake->verification($session->id)->isRedacted();
    expect($stripe->identity->verificationSessions->retrieve($session->id)->redaction->status)->toBe('redacted')
        ->and(fn () => $fake->verification($session->id)->isRedacted())->toThrow(StripeFakeException::class, 'is done');
});

it('knows who a session is about', function (): void {
    $fake = StripeFake::install();
    $stripe = new StripeClient('sk_test_123');
    $account = $stripe->accounts->create(['type' => 'custom', 'country' => 'US', 'business_type' => 'company', 'capabilities' => ['transfers' => ['requested' => true]]])->id;
    $person = $stripe->accounts->createPerson($account, ['first_name' => 'Ada'])->id;
    $sessions = $stripe->identity->verificationSessions;

    expect($sessions->create(['type' => 'document', 'related_person' => ['account' => $account, 'person' => $person]])->related_person->person)->toBe($person)
        ->and(fn () => $sessions->create(['type' => 'document', 'related_person' => ['account' => 'acct_nope', 'person' => $person]]))->toThrow(InvalidRequestException::class, 'acct_nope')
        ->and(fn () => $sessions->create(['type' => 'document', 'related_person' => ['account' => $account, 'person' => 'person_nope']]))->toThrow(InvalidRequestException::class, 'person_nope');
})->skip(Version::isBefore('2025-07-30'), 'This API version has no related_person.');

it('waits for a person who left', function (): void {
    $fake = StripeFake::install();
    $sessions = (new StripeClient('sk_test_123'))->identity->verificationSessions;
    $session = $sessions->create(['type' => 'document']);

    expect($fake->verification($session->id)->isAbandoned()->type)->toBe('identity.verification_session.requires_input')
        ->and($sessions->retrieve($session->id)->last_error->code)->toBe('abandoned');
});

it('refuses an address that nobody can return to', function (string $url): void {
    StripeFake::install();

    (new StripeClient('sk_test_123'))->identity->verificationSessions->create(['type' => 'document', 'return_url' => $url]);
})->with(['foo', 'https://', 'ftp://x.y', 'https://example.com/a b'])->throws(InvalidRequestException::class, 'return_url');
