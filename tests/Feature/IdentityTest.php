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
        ->and(array_map(fn ($sent) => $sent->type, $fake->events()))->toBe(['identity.verification_session.created', 'identity.verification_session.processing', 'identity.verification_session.verified'])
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
