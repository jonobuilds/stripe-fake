<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use Closure;

/**
 * Files that your application uploads, such as the evidence for a dispute, and links to them. The fake keeps their names
 * and sizes, and the local server what is in them too.
 *
 * Checked in Stripe test mode on 2026-12-28.
 *
 * @internal
 *
 * @link https://docs.stripe.com/file-upload
 */
final readonly class Files implements Endpoints
{
    private const PATH = '/v1/files';

    private const LINKS = '/v1/file_links';

    /** Days that Stripe keeps a file, for the purposes where it does not keep it for good. Only dispute evidence was checked. */
    private const DAYS_KEPT = ['dispute_evidence' => 270];

    /** Stripe goes by the ending of the name, and calls these something else. */
    private const TYPES = ['jpeg' => 'jpg'];

    public function __construct(private Library $library, private Events $events) {}

    /** @return array<string, Closure(RecordedRequest, ApiVersion, string, string): Response> */
    public function routes(): array
    {
        return [
            'POST '.self::PATH => $this->upload(...),
            'GET '.self::PATH => fn (RecordedRequest $request, ApiVersion $version): Response => (new Lists($this->library))->list($request, $version, 'GET '.self::PATH, 'file', ['purpose' => 'purpose']),
            'GET '.self::PATH.'/{id}' => function (RecordedRequest $request, ApiVersion $version, string $id): Response {
                Input::read($request, $version, 'GET '.self::PATH.'/{id}');
                $file = $this->library->record('file', $id, $request->account()) ?? throw StripeError::noSuch(404, 'file', $id, 'file');

                return new Response(200, $file->toArray($version));
            },
            ...(new Resource(
                $this->library, $this->events, 'file_link', self::LINKS, 'link', 'link',
                create: fn (array $given, RecordedRequest $request): array => $this->link($given, $request->account()),
                update: function (array $given, Record $link): array {
                    $time = ($given['expires_at'] ?? null) === 'now' ? Clock::now() : $given['expires_at'] ?? $link->values['expires_at'] ?? null;
                    $time = is_numeric($time) ? (int) $time : null;
                    $isOver = $time !== null && $time <= Clock::now();

                    return ['expires_at' => $time, 'expired' => $isOver, 'url' => $isOver ? null : $link->values['url'] ?? null] + Input::merge($link->values, $given);
                },
                filters: ['expired' => 'expired', 'file' => 'file'],
                called: 'file link',
            ))->routes(),
        ];
    }

    private function upload(RecordedRequest $request, ApiVersion $version): Response
    {
        $given = Input::read($request, $version, 'POST '.self::PATH);
        $upload = $request->uploads['file'] ?? throw StripeError::rule('file has to be a file, sent as multipart/form-data.', 'file');
        $purpose = is_string($given['purpose'] ?? null) ? $given['purpose'] : '';
        $id = Id::make('file');
        $ending = strtolower(pathinfo($upload['name'], PATHINFO_EXTENSION));
        $file = $this->keep($id, $request->account(), [
            'expires_at' => isset(self::DAYS_KEPT[$purpose]) ? Clock::now() + self::DAYS_KEPT[$purpose] * 86400 : null,
            'filename' => $upload['name'],
            'purpose' => $purpose,
            'size' => $upload['size'],
            'title' => null,
            'type' => self::TYPES[$ending] ?? ($ending === '' ? null : $ending),
            '_content' => $request->content('file'),
        ]);
        $link = is_array($given['file_link_data'] ?? null) ? $given['file_link_data'] : [];
        if (($link['create'] ?? null) === true) {
            $this->library->add(new Record('file_link', Id::make('link'), $request->account(), $this->link(['file' => $id] + Library::named(array_diff_key($link, ['create' => 1])), $request->account())));
        }

        return new Response(200, $file->toArray($version));
    }

    /** A CSV file that Stripe made. */
    public function make(?string $account, string $purpose, string $filename, string $title, int $size, ?int $expiresAt): Record
    {
        return $this->keep(Id::make('file'), $account, ['expires_at' => $expiresAt, 'filename' => $filename, 'purpose' => $purpose, 'size' => $size, 'title' => $title, 'type' => 'csv']);
    }

    /** A picture that a person took on Stripe's page. */
    public function picture(?string $account, string $purpose, string $report): Record
    {
        $id = Id::make('file');

        return $this->keep($id, $account, ['expires_at' => null, 'filename' => "{$id}.png", 'purpose' => $purpose, 'size' => 1024, 'title' => null, 'type' => 'png', '_report' => $report]);
    }

    /** @param  array<string, mixed>  $values */
    private function keep(string $id, ?string $account, array $values): Record
    {
        return $this->library->add(new Record('file', $id, $account, [
            ...$values,
            'links' => new Contents(fn (): array => array_filter($this->library->records('file_link', $account), fn (Record $link): bool => $link->text('file') === $id), self::LINKS."?file={$id}", hasTotal: false),
            'url' => "https://files.stripe.com/v1/files/{$id}/contents",
        ]));
    }

    /**
     * @param  array<string, mixed>  $given
     * @return array<string, mixed>
     */
    private function link(array $given, ?string $account): array
    {
        $file = is_string($given['file'] ?? null) ? $given['file'] : '';
        $record = $this->library->record('file', $file, $account) ?? throw StripeError::noSuch(400, 'file', $file, 'file');
        // https://docs.stripe.com/identity/access-verification-results
        if ($record->text('_report') !== null && (! is_int($given['expires_at'] ?? null) || $given['expires_at'] > Clock::now() + 30)) {
            throw StripeError::rule('A link to a picture of a document or a face has to expire within 30 seconds.', 'expires_at');
        }
        if (is_int($given['expires_at'] ?? null) && $given['expires_at'] <= Clock::now()) {
            throw StripeError::rule('expires_at has to be in the future.', 'expires_at');
        }

        return [...$given, 'expired' => false, 'url' => 'https://files.stripe.com/links/'.Id::make('fl')];
    }
}
