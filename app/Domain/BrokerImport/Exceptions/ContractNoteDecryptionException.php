<?php

namespace App\Domain\BrokerImport\Exceptions;

use RuntimeException;

/**
 * Raised when a contract-note PDF cannot be decrypted or read.
 *
 * Security invariant: the password MUST NEVER appear in the message,
 * and the underlying pdftotext command line (which carries the password
 * as an argument) must never be attached as a previous exception.
 * Construct only via the named factories.
 */
final class ContractNoteDecryptionException extends RuntimeException
{
    public static function wrongPassword(): self
    {
        return new self('The password did not unlock this contract note. Check it and try again.');
    }

    public static function unreadable(string $reason): self
    {
        return new self('Could not read this contract note PDF: '.$reason);
    }
}
