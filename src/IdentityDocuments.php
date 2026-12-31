<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The files that show who a connected account belongs to, for custom accounts, where your application sends them.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/handling-api-verification#acceptable-verification-documents
 * @link https://docs.stripe.com/connect/testing-verification#test-file-tokens
 */
final readonly class IdentityDocuments
{
    /** Each makes a new file. */
    private const TOKENS = [
        'file_identity_document_success' => 'identity_document', 'file_identity_document_failure' => 'identity_document',
        'file_relationship_document_success' => 'account_requirement', 'file_relationship_document_invalid' => 'account_requirement',
        'file_relationship_document_mismatch' => 'account_requirement', 'file_relationship_document_invalid_signer' => 'account_requirement',
    ];

    private const IDENTITY = ['identity_document', 'document_provider_identity_document'];

    public function __construct(private Library $library, private Files $files) {}

    /**
     * Checks the files in the verification and the documents of a person or an account. Stripe shows the first, and never the second.
     *
     * @param  array<array-key, mixed>  $given  What a request said about the person, the company or the account.
     * @param  string  $of  The parameter that they are in, such as individual, or an empty text.
     * @param  Record|null  $person  Whom they are about, when that person is known already.
     * @return array<array-key, mixed> Without documents, and with a real file in place of each test token.
     */
    public function place(Record $account, array $given, string $of, RecordedRequest $request, ?Record $person = null): array
    {
        foreach (Tree::map($given, 'documents') as $kind => $document) {
            $this->ensureProof($account, (string) $kind, is_array($document) ? $document : [], $request);
        }
        unset($given['documents']);
        $verification = Tree::map($given, 'verification');
        foreach ($verification as $kind => $sides) {
            $sides = is_array($sides) ? $sides : [];
            $names = array_filter(['front' => $sides['front'] ?? null, 'back' => $sides['back'] ?? null], is_string(...));
            if (count($names) === 2 && count(array_unique($names)) === 1 && ! isset(self::TOKENS[(string) reset($names)])) {
                throw StripeError::rule('The front and the back of a document are two files. The same one was sent for both.');
            }
            foreach ($names as $side => $name) {
                $file = $this->file($name, "{$kind}[{$side}]", $request);
                $purposes = $of === 'company' ? [...self::IDENTITY, 'additional_verification'] : self::IDENTITY;
                $inside = $of === '' ? 'verification' : "{$of}[verification]";
                self::ensurePurpose($file, $purposes, "{$inside}[{$kind}[{$side}]]");
                $owner = $file->text('_account');
                if ($owner !== null && $owner !== $account->id) {
                    throw StripeError::rule('The file belongs to another account already. Upload it again for this one.', "[verification][{$kind}[{$side}]]");
                }
                $file->values['_account'] = $account->id;
                $given = Tree::set($given, "verification.{$kind}.{$side}", $file->id);
            }
            if ($names !== []) {
                // Stripe looks at what it asked for, and does not ask for it again.
                $isOwner = $of === 'individual' || ($person?->map('relationship')['representative'] ?? null) === true;
                $called = array_filter([$person?->id, $isOwner ? 'individual' : null, $isOwner ? 'representative' : null, $of === 'company' ? 'company' : null]);
                $account->values['is_checking'] = [...$account->map('is_checking'), ...array_values(array_map(fn (string $who): string => "{$who}.verification.{$kind}", $called))];
            }
        }

        return $given;
    }

    /**
     * What an update leaves of a verification: the sides that it does not name stay.
     *
     * @param  array<array-key, mixed>  $old
     * @param  array<array-key, mixed>  $new
     * @return array<array-key, mixed>
     */
    public static function merge(array $old, array $new): array
    {
        foreach ($new as $kind => $sides) {
            $before = is_array($old[$kind] ?? null) ? $old[$kind] : [];
            $old[$kind] = is_array($sides) ? $sides + ['details' => null, 'details_code' => null] + $before : $sides;
        }

        return $old;
    }

    /** @param  array<array-key, mixed>  $document */
    private function ensureProof(Record $account, string $kind, array $document, RecordedRequest $request): void
    {
        foreach (Tree::words($document, 'files') as $at => $name) {
            self::ensurePurpose($this->file($name, 'document', $request), ['account_requirement'], "documents[{$kind}][{$at}]");
        }
        $signer = Tree::get($document, 'signer.person');
        if (is_string($signer) && $this->library->record('person', $signer, $account->id) === null) {
            throw StripeError::noSuch(400, 'person', $signer, "documents[{$kind}][signer][person]");
        }
    }

    /** One that your platform uploaded, or the account itself. */
    private function file(string $name, string $param, RecordedRequest $request): Record
    {
        if (isset(self::TOKENS[$name])) {
            return $this->files->picture($request->account(), self::TOKENS[$name]);
        }

        return $this->library->onAnyAccount('file', $name) ?? throw StripeError::noSuch(400, 'file upload', $name, $param);
    }

    /** @param  list<string>  $allowed */
    private static function ensurePurpose(Record $file, array $allowed, string $param): void
    {
        if (! in_array($file->text('purpose'), $allowed, true)) {
            throw StripeError::rule("The file {$file->id} was uploaded for another purpose. Upload it with the purpose ".implode(' or ', $allowed).'.', $param);
        }
    }
}
