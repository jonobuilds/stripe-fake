<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;
use JonoBuilds\StripeFake\Exceptions\UnsupportedRequest;
use stdClass;

/**
 * Asking people to prove who they are: verification sessions and the reports about them.
 *
 * What an application sends and reads was checked in Stripe test mode on 2026-12-29. What a check says follows the documentation,
 * because only a person on Stripe's page can finish one.
 *
 * @internal
 *
 * @link https://docs.stripe.com/identity/how-sessions-work
 */
final readonly class Identity implements Endpoints
{
    public const SESSION = 'identity.verification_session';

    public const REPORT = 'identity.verification_report';

    private const FLOW = 'identity.verification_flow';

    private const PATH = '/v1/identity/verification_';

    /** What takes the place of personal details. @link https://docs.stripe.com/identity/how-sessions-work#redacting-a-verificationsession */
    private const REDACTED = '[redacted]';

    private const PERSONAL = [
        'city', 'email', 'first_name', 'id_number', 'last_name', 'line1', 'line2', 'number', 'phone', 'postal_code', 'sex', 'state',
        'unparsed_place_of_birth', 'unparsed_sex',
    ];

    private Resource $sessions;

    private Resource $reports;

    public function __construct(private Library $library, private Events $events, private Files $files)
    {
        $this->sessions = new Resource(
            $library, $events, self::SESSION, self::PATH.'sessions', 'vs', 'session',
            create: $this->create(...), without: ['update'], called: 'VerificationSession', announced: ['created'],
            handled: ['provided_details', 'return_url'],
            filters: ['client_reference_id' => 'client_reference_id', 'related_customer' => 'related_customer', 'related_customer_account' => 'related_customer_account', 'status' => 'status'],
        );
        $this->reports = new Resource(
            $library, $events, self::REPORT, self::PATH.'reports', 'vr', 'report',
            create: fn (array $given): array => $given, without: ['create', 'update', 'delete'], called: 'VerificationReport',
            filters: ['client_reference_id' => 'client_reference_id', 'type' => 'type', 'verification_session' => 'verification_session'],
        );
    }

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            ...$this->sessions->routes(),
            ...$this->reports->routes(),
            'POST '.self::PATH.'sessions/{id}' => $this->update(...),
            'POST '.self::PATH.'sessions/{id}/cancel' => $this->cancel(...),
            'POST '.self::PATH.'sessions/{id}/redact' => $this->redact(...),
        ];
    }

    /**
     * @link https://docs.stripe.com/api/identity/verification_sessions/create
     *
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function create(array $given, RecordedRequest $request): array
    {
        $flow = $given['verification_flow'] ?? null;
        if (is_string($flow)) {
            $checks = $this->library->record(self::FLOW, $flow, null)?->map('checks') ?? throw StripeError::noSuch(400, 'VerificationFlow', $flow, 'verification_flow');
        }
        if (isset($given['type']) === is_string($flow)) {
            throw StripeError::rule('Send exactly one of type and verification_flow.');
        }
        $customer = $given['related_customer'] ?? null;
        if (is_string($customer) && $this->library->find('customer', $customer, $request->account()) === null) {
            throw StripeError::noSuchCustomer($customer, 400, 'related_customer');
        }
        $this->ensurePerson($given['related_person'] ?? null);
        $customerAccount = $given['related_customer_account'] ?? null;
        if (is_string($customerAccount)) {
            CoreAccounts::ensureCustomer($this->library, $customerAccount, 'related_customer_account');
        }
        StripeError::ensureReturnUrl($given['return_url'] ?? null, needsHttps: false);
        self::ensureEmail($given);
        if (is_string($flow) && isset($given['options'])) {
            throw UnsupportedRequest::detail($request->method, $request->path, 'the options parameter together with verification_flow');
        }
        $id = Id::make('vs');
        $given['_provided'] = $given['provided_details'] ?? null;
        unset($given['provided_details'], $given['return_url']);

        return [
            ...$given, ...self::access($id), 'id' => $id, 'status' => 'requires_input',
            ...(isset($checks) ? ['type' => 'verification_flow', 'options' => self::shown($checks), '_checks' => $checks] : ['options' => self::options([], $given)]),
        ];
    }

    /**
     * The options as Stripe shows them. A check without any has an empty object.
     *
     * @param  array<array-key, mixed>  $checks
     * @return array<array-key, mixed>
     */
    private static function shown(array $checks): array
    {
        return array_map(fn (mixed $options): mixed => $options === [] ? new stdClass : $options, $checks);
    }

    /** What a session of this flow checks. */
    public function addFlow(Record $flow): string
    {
        return $this->library->add($flow)->id;
    }

    /** The errors about the account were checked in Stripe test mode on 2026-12-30. */
    private function ensurePerson(mixed $given): void
    {
        if (! is_array($given)) {
            return;
        }
        $account = is_string($given['account'] ?? null) ? $given['account'] : throw StripeError::missingParameter('related_person[account]');
        $person = is_string($given['person'] ?? null) ? $given['person'] : throw StripeError::missingParameter('related_person[person]');
        if ($this->library->onAnyAccount('account', $account) === null) {
            throw StripeError::rule("Your platform has no connected account {$account}.");
        }
        if ($this->library->record('person', $person, $account) === null) {
            throw StripeError::noSuch(400, 'person', $person, 'related_person[person]');
        }
    }

    /** @link https://docs.stripe.com/api/identity/verification_sessions/update */
    private function update(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH.'sessions/{id}');
        $session = $this->session($id, $request->account());
        if ($session->map('redaction') !== []) {
            throw StripeError::rule("The VerificationSession '{$id}' was redacted, so it cannot be changed any more.", 'session', 'resource_missing');
        }
        $status = $session->text('status');
        if ($status !== 'requires_input' && array_diff_key($given, ['metadata' => 1]) !== []) {
            throw StripeError::rule("This VerificationSession has the status {$status}. Only its metadata can change, because the rest needs the status requires_input.");
        }
        self::ensureEmail($given);
        if (isset($given['provided_details'])) {
            $session->values['_provided'] = $given['provided_details'];
        }
        unset($given['provided_details']);
        $values = Input::merge($session->values, array_diff_key($given, ['options' => 1]));
        $session->values = [...$values, 'options' => self::options($session->map('options'), $given + ['type' => $session->text('type')])];

        return new Response(200, $session->toArray($version));
    }

    /** @link https://docs.stripe.com/api/identity/verification_sessions/cancel */
    private function cancel(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'sessions/{id}/cancel');
        $session = $this->session($id, $request->account());
        $status = $session->text('status');
        if (! in_array($status, ['requires_input', 'canceled'], true)) {
            throw StripeError::rule("This VerificationSession has the status {$status}. Only one with the status requires_input can be canceled.");
        }
        $this->change($session, ['status' => 'canceled', 'client_secret' => null, 'url' => null], 'canceled');

        return new Response(200, $session->toArray($version));
    }

    /**
     * The event describes the session as it was before.
     *
     * @link https://docs.stripe.com/api/identity/verification_sessions/redact
     */
    private function redact(RecordedRequest $request, ApiVersion $version, string $id): Response
    {
        Input::read($request, $version, 'POST '.self::PATH.'sessions/{id}/redact');
        $session = $this->session($id, $request->account());
        $status = $session->text('status');
        if ($status === 'processing') {
            throw StripeError::rule('This VerificationSession has the status processing. Wait until the checks are done before you redact it.');
        }
        if ($session->map('redaction') === []) {
            $this->events->record(self::SESSION.'.redacted', $session);
            $report = $this->library->record(self::REPORT, $session->text('last_verification_report') ?? '', $request->account());
            if ($report !== null) {
                foreach ($this->library->records('file', $request->account()) as $file) {
                    if ($file->text('_report') === $report->id) {
                        $file->values = [...$file->values, '_content' => null, 'size' => 0, 'url' => null]; // Its content is gone.
                    }
                }
                $report->values = Library::named(self::hide($report->values));
            }
            $session->values = [
                ...Library::named(self::hide($session->values)),
                'status' => $status === 'verified' ? 'verified' : 'canceled',
                'client_secret' => null, 'url' => null, 'metadata' => [], 'redaction' => ['status' => 'processing'], '_provided' => null,
            ];
        }

        return new Response(200, $session->toArray($version));
    }

    public function session(string $id, ?string $account): Record
    {
        return $this->library->record(self::SESSION, $id, $account) ?? throw StripeError::noSuch(404, 'VerificationSession', $id, 'session');
    }

    public function named(string $id): ?Record
    {
        return $this->library->onAnyAccount(self::SESSION, $id);
    }

    /** Stripe says that this takes up to 7 days. The event about it was sent when the application asked. */
    public function finishRedaction(Record $session): void
    {
        $session->values['redaction'] = ['status' => 'redacted'];
    }

    /** The person sent what Stripe asked for. */
    public function submit(Record $session): void
    {
        $this->events->afterwards(fn () => $this->change($session, ['status' => 'processing', 'client_secret' => null, 'url' => null], 'processing'));
    }

    /**
     * @param  array<string, mixed>  $report  The checks, by name.
     * @param  array<string, mixed>  $outputs
     */
    public function verify(Record $session, array $report, array $outputs): void
    {
        $values = ['status' => 'verified', 'last_error' => null, 'last_verification_report' => $this->report($session, $report)->id];
        $this->events->afterwards(fn () => $this->change($session, [...$values, ...$outputs], 'verified'));
    }

    /**
     * @param  array{code: string, reason: string}  $error
     * @param  array<string, mixed>|null  $report  Null when Stripe checked nothing.
     */
    public function fail(Record $session, array $error, ?array $report): void
    {
        $values = ['status' => 'requires_input', 'last_error' => $error];
        if ($report !== null) {
            $values['last_verification_report'] = $this->report($session, $report)->id;
        }
        $this->events->afterwards(fn () => $this->change($session, $values, 'requires_input'));
        // The event has no address yet. An application asks for the session again to get a new one.
        $session->values = [...$session->values, ...self::access($session->id)];
    }

    /** @param  array<string, mixed>  $checks */
    private function report(Record $session, array $checks): Record
    {
        $id = Id::make('vr');

        return $this->library->add(new Record(self::REPORT, $id, $session->account, [
            ...$this->withPictures($checks, $session, $id),
            'client_reference_id' => $session->text('client_reference_id'),
            'options' => $session->values['options'] ?? new stdClass,
            'type' => $session->text('type'),
            'verification_flow' => $session->text('verification_flow'),
            'verification_session' => $session->id,
        ]));
    }

    /**
     * The person took these. A passport has one side.
     *
     * @link https://docs.stripe.com/identity/access-verification-results
     *
     * @param  array<string, mixed>  $checks
     * @return array<string, mixed>
     */
    private function withPictures(array $checks, Record $session, string $report): array
    {
        $take = fn (string $purpose): string => $this->files->picture($session->account, $purpose, $report)->id;
        $document = $checks['document'] ?? null;
        if (is_array($document)) {
            $files = ($document['type'] ?? null) === 'passport' ? [$take('identity_document')] : [$take('identity_document'), $take('identity_document')];
            $checks['document'] = $document + ['files' => $files];
            if (is_array($checks['selfie'] ?? null)) {
                $checks['selfie'] += ['document' => $files[0], 'selfie' => $take('selfie')];
            }
        }

        return $checks;
    }

    /** @param  array<string, mixed>  $values */
    private function change(Record $session, array $values, string $event): void
    {
        $before = clone $session;
        $session->values = [...$session->values, ...$values];
        $this->events->changed(self::SESSION.".{$event}", $before, $session);
    }

    /** @return array{client_secret: string, url: string} */
    private static function access(string $id): array
    {
        $secret = substr(Id::make(''), 1);

        return ['client_secret' => "{$id}_secret_test_{$secret}", 'url' => "https://verify.stripe.com/start/test_{$secret}"];
    }

    /**
     * An id_number session has no options for documents.
     *
     * @param  array<array-key, mixed>  $before
     * @param  array<string, mixed>  $given
     * @return array<array-key, mixed>|stdClass
     */
    private static function options(array $before, array $given): array|stdClass
    {
        $new = is_array($given['options'] ?? null) ? $given['options'] : [];
        if ($given['type'] !== 'document') {
            if (is_array($new['document'] ?? null) && $new['document'] !== []) {
                throw StripeError::rule('The document options only go with a document verification.', 'options');
            }
            unset($before['document']);
        }
        $options = array_filter([...$before, ...$new], fn (mixed $option): bool => $option !== null && $option !== []);

        return $options === [] ? new stdClass : $options;
    }

    /** @param  array<string, mixed>  $given */
    private static function ensureEmail(array $given): void
    {
        $email = is_array($given['provided_details'] ?? null) ? $given['provided_details']['email'] ?? null : null;
        if (is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw StripeError::invalidEmail($email, 'provided_details[email]');
        }
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    private static function hide(array $values): array
    {
        foreach ($values as $name => $value) {
            $last = substr(strrchr(".{$name}", '.') ?: '', 1);
            $values[$name] = match (true) {
                $value === null => null,
                $name === 'options' => $value,
                in_array($last, ['dob', 'expiration_date', 'issued_date'], true) => ['day' => 1, 'month' => 1, 'year' => 1],
                in_array($last, self::PERSONAL, true) && is_string($value) => self::REDACTED,
                is_array($value) => self::hide($value),
                default => $value,
            };
        }

        return $values;
    }
}
