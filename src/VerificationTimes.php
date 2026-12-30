<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What happens to a verification session on Stripe's page, where a person shows a document or gives an ID number.
 *
 * Each method returns the event that Stripe sends about it.
 *
 * @link https://docs.stripe.com/identity/handle-verification-outcomes
 */
final readonly class VerificationTimes
{
    private const ADDRESS = ['city' => 'San Francisco', 'country' => 'US', 'line1' => '1234 Main St.', 'line2' => null, 'postal_code' => '94111', 'state' => 'CA'];

    /** The person of Stripe's documentation. */
    private const PERSON = ['first_name' => 'Jenny', 'last_name' => 'Rosen', 'dob' => ['day' => 1, 'month' => 1, 'year' => 1990]];

    private const CONTACTS = ['email' => 'jenny.rosen@example.com', 'phone' => '+15555550123'];

    /** @link https://docs.stripe.com/identity/handle-verification-outcomes#event-error-codes */
    private const REASONS = [
        'abandoned' => 'The person left before the end.',
        'consent_declined' => 'The person declined to be verified by Stripe.',
        'country_not_supported' => 'Stripe does not verify people from this country.',
        'device_not_supported' => 'The device cannot be used for this.',
        'document_expired' => 'The document is expired.',
        'document_type_not_supported' => 'This type of document is not accepted.',
        'document_unverified_other' => 'The document could not be verified.',
        'email_unverified_other' => 'The email address could not be verified.',
        'email_verification_declined' => 'The person did not show that the email address is theirs.',
        'id_number_insufficient_document_data' => 'The document does not have enough data to compare with the ID number.',
        'id_number_mismatch' => 'The information does not match the ID number.',
        'id_number_unverified_other' => 'The ID number could not be verified.',
        'phone_unverified_other' => 'The phone number could not be verified.',
        'phone_verification_declined' => 'The person did not show that the phone number is theirs.',
        'selfie_document_missing_photo' => 'The document has no picture of a face.',
        'selfie_face_mismatch' => 'The face does not match the document.',
        'selfie_manipulated' => 'The picture of the face was changed.',
        'selfie_unverified_other' => 'The selfie could not be verified.',
        'under_supported_age' => 'Stripe does not verify people of this age.',
    ];

    /** @internal */
    public function __construct(private Identity $identity, private Events $events, private Record $session) {}

    /** The person sent everything, and Stripe is still checking it. */
    public function submits(): WebhookEvent
    {
        $this->ensure(['requires_input']);
        $this->identity->submit($this->session);

        return $this->last();
    }

    /**
     * Every check passed.
     *
     * @param  array<string, mixed>  $outputs  What the check found, by the names of verified_outputs: first_name, last_name, dob, address, email, id_number, id_number_type, phone, sex. The rest is Jenny Rosen of Stripe's documentation.
     */
    public function verifies(array $outputs = []): WebhookEvent
    {
        $known = ['address', 'dob', 'email', 'first_name', 'id_number', 'id_number_type', 'last_name', 'phone', 'sex'];
        $unknown = array_diff(array_keys($outputs), $known);
        if ($unknown !== []) {
            throw new StripeFakeException('A verification does not find '.implode(', ', $unknown).'. It can find: '.implode(', ', $known).'.');
        }
        $checks = $this->checks();
        $this->process();
        $isNumber = isset($checks['id_number']);
        $contacts = [];
        foreach (self::CONTACTS as $name => $example) {
            if (isset($checks[$name])) {
                $contacts[$name] = $outputs[$name] ?? $this->session->map('_provided')[$name] ?? $example;
                $checks[$name] += [$name => $contacts[$name]];
            } elseif (isset($outputs[$name])) {
                throw new StripeFakeException("The session {$this->session->id} does not check the {$name}. A verification flow can.");
            }
        }
        $found = [...self::PERSON, 'address' => isset($checks['document']) ? self::ADDRESS : null, 'id_number' => $isNumber ? '0000' : null, 'id_number_type' => $isNumber ? 'us_ssn' : null, ...$contacts, ...$outputs];
        $sensitive = [];
        if (isset($checks['document'])) {
            $checks['document'] += array_intersect_key($found, ['address' => 1, 'first_name' => 1, 'last_name' => 1, 'sex' => 1]) + [
                'issued_date' => ['day' => 1, 'month' => 1, 'year' => 2020],
                'issuing_country' => 'US',
                'type' => $this->documentType(),
            ];
            $sensitive += ['document.dob' => $found['dob'], 'document.expiration_date' => ['day' => 1, 'month' => 1, 'year' => (int) date('Y', Clock::now()) + 5], 'document.number' => '000000000'];
        }
        if ($isNumber) {
            $checks['id_number'] += array_intersect_key($found, ['first_name' => 1, 'last_name' => 1, 'id_number_type' => 1]);
            $sensitive += ['id_number.dob' => $found['dob'], 'id_number.id_number' => $found['id_number']];
        }
        $this->identity->verify($this->session, [...$checks, ...$sensitive], [
            'verified_outputs' => array_diff_key($found, ['dob' => 1, 'id_number' => 1]),
            'verified_outputs.dob' => $found['dob'],
            'verified_outputs.id_number' => $found['id_number'],
        ]);

        return $this->last();
    }

    /**
     * A check failed, so the session needs the person again.
     *
     * @link https://docs.stripe.com/identity/handle-verification-outcomes#event-error-codes
     *
     * @param  string  $code  One of Stripe's error codes, such as document_expired or selfie_face_mismatch.
     */
    public function fails(string $code = 'document_unverified_other'): WebhookEvent
    {
        $reason = self::REASONS[$code] ?? throw new StripeFakeException("'{$code}' is not one of the error codes of a verification that the fake knows. It knows: ".implode(', ', array_keys(self::REASONS)).'.');
        $error = ['code' => $code, 'reason' => $reason];
        $checks = $this->checks();
        $failed = preg_match('/^(document|email|id_number|phone|selfie)_/', $code, $of) === 1 ? $of[1] : null;
        if ($failed !== null && ! isset($checks[$failed])) {
            throw new StripeFakeException("The session {$this->session->id} does not check this, so it cannot fail with {$code}. It checks: ".implode(', ', array_keys($checks)).'.');
        }
        if ($failed === null) { // The person never got as far as a check.
            $this->ensure(['requires_input']);
            $this->identity->fail($this->session, $error, null);

            return $this->last();
        }
        $this->process();
        $checks[$failed] = ['status' => 'unverified', 'error' => $error];
        $this->identity->fail($this->session, $error, $checks);

        return $this->last();
    }

    /** The person left the page before the end. Stripe asks again, and tells why with the code abandoned. */
    public function isAbandoned(): WebhookEvent
    {
        return $this->fails('abandoned');
    }

    /** Stripe deleted what it knew about the person, after your application asked for that. There is no other event. */
    public function isRedacted(): void
    {
        if (($this->session->map('redaction')['status'] ?? null) !== 'processing') {
            throw new StripeFakeException("Nobody asked Stripe to redact the verification session {$this->session->id}, or that is done.");
        }
        $this->identity->finishRedaction($this->session);
    }

    /** @return array<string, array<string, mixed>> The checks that the session asks for, all of them passed. */
    private function checks(): array
    {
        $flow = $this->session->map('_checks');
        $options = $this->session->map('options')['document'] ?? null;
        $options = is_array($options) ? $options : [];
        $isDocument = $flow === [] ? $this->session->text('type') === 'document' : isset($flow['document']);

        return array_map(fn (): array => ['status' => 'verified', 'error' => null], array_filter([
            'document' => $isDocument,
            'email' => isset($flow['email']),
            'id_number' => ($flow === [] ? ! $isDocument : isset($flow['id_number'])) || ($options['require_id_number'] ?? false) === true,
            'phone' => isset($flow['phone']),
            'selfie' => $isDocument && ($options['require_matching_selfie'] ?? false) === true,
        ]));
    }

    private function documentType(): string
    {
        $options = $this->session->map('options')['document'] ?? null;
        $allowed = is_array($options) ? $options['allowed_types'] ?? null : null;

        return is_array($allowed) && is_string($allowed[0] ?? null) ? $allowed[0] : 'driving_license';
    }

    private function process(): void
    {
        $this->ensure(['requires_input', 'processing']);
        if ($this->session->text('status') === 'requires_input') {
            $this->identity->submit($this->session);
        }
    }

    /** @param  list<string>  $statuses */
    private function ensure(array $statuses): void
    {
        $status = $this->session->text('status');
        if (! in_array($status, $statuses, true)) {
            throw new StripeFakeException("The verification session {$this->session->id} has the status {$status}. This needs ".implode(' or ', $statuses).'.');
        }
    }

    private function last(): WebhookEvent
    {
        return $this->events->sent[array_key_last($this->events->sent) ?? 0];
    }
}
