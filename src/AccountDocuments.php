<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

/**
 * The files that prove who a business or a person is, on accounts below /v2.
 *
 * Checked in Stripe test mode on 2026-12-30.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/handling-api-verification
 */
final readonly class AccountDocuments
{
    private const PRIMARY = 'identity_document';

    public function __construct(private Library $library) {}

    /**
     * @param  array<array-key, mixed>  $documents
     * @param  string  $path  Where they are in the request.
     */
    public function ensureValid(array $documents, string $path, ?Record $account, bool $isBusinessKnown): void
    {
        foreach ($documents as $name => $document) {
            if (! is_array($document)) {
                continue;
            }
            foreach (Tree::map($document, 'front_back') as $side => $id) {
                $param = "{$path}.{$name}.front_back.{$side}";
                $file = $this->file($id, $account) ?? throw self::unknown($param);
                if ($file->text('purpose') !== self::PRIMARY) {
                    throw StripeError::belowV2(400, 'document_purpose_invalid', 'The file was not uploaded with the correct purpose parameter. Try uploading a new file with a valid purpose '.self::PRIMARY.'.', ['param' => $param]);
                }
            }
            $sides = array_filter(Tree::map($document, 'front_back'), is_string(...));
            if (count(array_unique($sides)) < count($sides)) {
                throw StripeError::belowV2(400, null, 'Error: Duplicate document detected. Please submit unique documents.');
            }
            foreach (Tree::map($document, 'files') as $id) {
                if ($this->file($id, $account) === null) {
                    throw StripeError::belowV2(400, null, 'Error: No such file upload: \''.(is_string($id) ? $id : '').'\'');
                }
            }
            $signer = Tree::get($document, 'signer.person');
            if ($signer !== null && ($account === null || ! is_string($signer) || $this->library->record(CorePersons::KIND, $signer, $account->id) === null)) {
                throw self::unknown("{$path}.{$name}.signer.person");
            }
        }
        if ($documents !== [] && ! $isBusinessKnown) {
            throw StripeError::invalidFields([$path => 'This field can only be set if the Account is configured as a Merchant or Recipient']);
        }
    }

    /** One of yours, or one of the account itself. */
    private function file(mixed $id, ?Record $account): ?Record
    {
        return is_string($id) ? $this->library->record('file', $id, null) ?? ($account === null ? null : $this->library->record('file', $id, $account->id)) : null;
    }

    private static function unknown(string $param): StripeError
    {
        return StripeError::belowV2(400, 'document_invalid', 'The provided file tokens are either invalid, not found, deleted, or belong to another account. Please try uploading a new file.', ['param' => $param]);
    }
}
