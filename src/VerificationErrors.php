<?php

declare(strict_types=1);

namespace JonoBuilds\StripeFake;

use JonoBuilds\StripeFake\Exceptions\StripeFakeException;

/**
 * What Stripe can find wrong with a document. The codes are Stripe's, and the words the fake's own.
 *
 * @internal
 *
 * @link https://docs.stripe.com/connect/handling-api-verification#handle-verification-errors
 */
final class VerificationErrors
{
    private const REASONS = [
        'verification_document_address_mismatch' => 'The address on the document is not the one that was given.',
        'verification_document_address_missing' => 'The document has no address.',
        'verification_document_corrupt' => 'The file is damaged.',
        'verification_document_country_not_supported' => 'Documents of this country are not accepted.',
        'verification_document_directors_mismatch' => 'The directors on the document are not the ones that were given.',
        'verification_document_dob_mismatch' => 'The date of birth on the document is not the one that was given.',
        'verification_document_duplicate_type' => 'The same kind of document was sent twice.',
        'verification_document_expired' => 'The document has expired.',
        'verification_document_failed_copy' => 'The document is a copy. A photo of the document itself is needed.',
        'verification_document_failed_greyscale' => 'The picture of the document has no colours.',
        'verification_document_failed_other' => 'The document could not be checked.',
        'verification_document_failed_test_mode' => 'The document is a test that always fails.',
        'verification_document_fraudulent' => 'The document seems to be a forgery.',
        'verification_document_id_number_mismatch' => 'The number on the document is not the one that was given.',
        'verification_document_id_number_missing' => 'The document has no number.',
        'verification_document_incomplete' => 'A part of the document is cut off or missing.',
        'verification_document_invalid' => 'This kind of document is not accepted.',
        'verification_document_issue_or_expiry_date_missing' => 'The document has no date of issue or expiry.',
        'verification_document_manipulated' => 'The document seems to have been changed.',
        'verification_document_missing_back' => 'The back of the document is missing.',
        'verification_document_missing_front' => 'The front of the document is missing.',
        'verification_document_name_mismatch' => 'The name on the document is not the one that was given.',
        'verification_document_name_missing' => 'The document has no name.',
        'verification_document_not_readable' => 'The document cannot be read.',
        'verification_document_not_signed' => 'The document is not signed.',
        'verification_document_not_uploaded' => 'There is no document.',
        'verification_document_photo_mismatch' => 'The photo on the document shows somebody else.',
        'verification_document_too_large' => 'The file is too large.',
        'verification_document_type_not_supported' => 'This kind of file is not accepted.',
    ];

    public static function message(string $code): string
    {
        return self::REASONS[$code] ?? throw new StripeFakeException("'{$code}' is no code for a document. They are: ".implode(', ', array_keys(self::REASONS)).'.');
    }
}
