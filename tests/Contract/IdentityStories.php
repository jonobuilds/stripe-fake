<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake\Tests\Contract;

use Closure;
use JonoBuilds\StripeFake\Tests\Version;

/** Verification sessions, as far as an application can take one without a person on Stripe's page. */
final class IdentityStories
{
    /** @return array<string, Closure(Story): void> */
    public static function all(): array
    {
        return [
            'ask for a document' => function (Story $story): void {
                $sessions = $story->stripe->identity->verificationSessions;
                $session = $story->tell('create', fn () => $sessions->create(['type' => 'document', 'metadata' => ['user' => '1'], 'options' => ['document' => ['require_matching_selfie' => true, 'allowed_types' => ['passport']]]]));
                $story->tell('see the outputs', fn () => $sessions->retrieve($session->id, ['expand' => ['verified_outputs', 'last_verification_report']]));
                $story->tell('sensitive', fn () => $sessions->retrieve($session->id, ['expand' => ['verified_outputs.dob']]));
                $story->tell('sensitive number', fn () => $sessions->retrieve($session->id, ['expand' => ['last_verification_report.document.number']]));
                $story->tell('a name', fn () => $sessions->retrieve($session->id, ['expand' => ['verified_outputs.first_name']]));
                $story->tell('no options', fn () => $sessions->update($session->id, ['options' => ['document' => ''], 'metadata' => ['x' => '1']]));
                $story->tell('ask for the number too', fn () => $sessions->update($session->id, ['options' => ['document' => ['require_id_number' => true]]]));
                $story->tell('ask for a number instead', fn () => $sessions->update($session->id, ['type' => 'id_number']));
                $story->tell('cancel', fn () => $sessions->cancel($session->id));
                $story->tell('cancel again', fn () => $sessions->cancel($session->id));
                $story->tell('change it afterwards', fn () => $sessions->update($session->id, ['type' => 'document']));
                $story->tell('metadata afterwards', fn () => $sessions->update($session->id, ['metadata' => ['x' => '2']]));
            },
            'forget a verification' => function (Story $story): void {
                $sessions = $story->stripe->identity->verificationSessions;
                $session = $story->tell('create', fn () => $sessions->create(['type' => 'id_number', 'metadata' => ['user' => '1']]));
                $story->tell('redact', fn () => $sessions->redact($session->id));
                $story->tell('redact again', fn () => $sessions->redact($session->id));
                $story->tell('cancel', fn () => $sessions->cancel($session->id));
                $story->tell('change', fn () => $sessions->update($session->id, ['metadata' => ['x' => '2']]));
                $story->tell('after', fn () => $sessions->retrieve($session->id));
            },
            'ask for a verification of someone unknown' => function (Story $story): void {
                $sessions = $story->stripe->identity->verificationSessions;
                foreach (['nope', 'https://', 'ftp://example.com', 'https://example.com/a b'] as $url) {
                    $story->tell("return to {$url}", fn () => $sessions->create(['type' => 'document', 'return_url' => $url]));
                }
                if (! Version::isBefore('2024-06-20')) {
                    $story->tell('unknown flow', fn () => $sessions->create(['verification_flow' => 'vf_nope']));
                    $story->tell('a flow and a type', fn () => $sessions->create(['verification_flow' => 'vf_nope', 'type' => 'document']));
                    $story->tell('unknown customer', fn () => $sessions->create(['type' => 'document', 'related_customer' => 'cus_nope']));
                }
                if (! Version::isBefore('2025-08-27')) {
                    $story->tell('unknown account', fn () => $sessions->create(['type' => 'document', 'related_person' => ['account' => 'acct_nope', 'person' => 'person_nope']]));
                    $story->tell('no person', fn () => $sessions->create(['type' => 'document', 'related_person' => ['account' => 'acct_nope']]));
                }
                if (! Version::isBefore('2026-02-25')) {
                    $story->tell('unknown account of a customer', fn () => $sessions->create(['type' => 'document', 'related_customer_account' => 'acct_nope']));
                }
            },
            'ask for a verification with a mistake' => function (Story $story): void {
                $sessions = $story->stripe->identity->verificationSessions;
                $story->tell('no type', fn () => $sessions->create(['metadata' => ['a' => 'b']]));
                $story->tell('unknown type', fn () => $sessions->create(['type' => 'nope']));
                $story->tell('options of a document', fn () => $sessions->create(['type' => 'id_number', 'options' => ['document' => ['require_matching_selfie' => true]]]));
                $story->tell('unknown document', fn () => $sessions->create(['type' => 'document', 'options' => ['document' => ['allowed_types' => ['nope']]]]));
                $story->tell('address without a scheme', fn () => $sessions->create(['type' => 'document', 'return_url' => 'nope']));
                $story->tell('unknown session', fn () => $sessions->retrieve('vs_nope'));
                $story->tell('unknown report', fn () => $story->stripe->identity->verificationReports->retrieve('vr_nope'));
                $story->tell('reports of nothing', fn () => $story->stripe->identity->verificationReports->all(['verification_session' => 'vs_nope']));
            },
        ];
    }
}
