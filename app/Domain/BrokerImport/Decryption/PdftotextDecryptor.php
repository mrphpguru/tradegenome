<?php

namespace App\Domain\BrokerImport\Decryption;

use App\Domain\BrokerImport\Decryption\Contracts\ContractNoteDecryptor;
use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Decrypts + extracts in a single pdftotext call:
 *
 *     pdftotext -upw <password> -raw -enc UTF-8 <encryptedPath> -
 *
 * The decrypted PDF never lands on disk — text streams to stdout.
 * `-raw` (content-stream order) is used, not `-layout`: real Kotak
 * notes pack the dense multi-fill blocks in a way `-layout` scrambles,
 * whereas `-raw` lays each fill out as a regular block the parser can
 * read. Both poppler and Xpdf support `-raw`.
 *
 * Security: pdftotext takes the password as a CLI argument (it offers no
 * stdin/env channel), so it is briefly visible in the OS process list.
 * Acceptable for a single-tenant local app; documented in
 * docs/IMP-2_CONTRACT_NOTE_IMPORT.md §3. We never surface the command
 * line: Symfony's ProcessFailedException (which embeds args, including
 * the password) is deliberately NOT used — exit code + stderr are
 * inspected by hand and only fixed, password-free messages are thrown.
 */
final class PdftotextDecryptor implements ContractNoteDecryptor
{
    public function __construct(
        private readonly string $binaryPath,
        private readonly int $timeoutSeconds,
    ) {
    }

    public function extractText(string $encryptedPath, string $password): string
    {
        if (! is_file($encryptedPath) || ! is_readable($encryptedPath)) {
            throw ContractNoteDecryptionException::unreadable('file is missing or unreadable');
        }

        $process = new Process(
            [$this->binaryPath, '-upw', $password, '-raw', '-enc', 'UTF-8', $encryptedPath, '-'],
        );
        $process->setTimeout((float) $this->timeoutSeconds);

        try {
            $process->run();
        } catch (Throwable) {
            // Never attach the caught exception as `previous`: its message
            // carries the command line, which carries the password.
            throw ContractNoteDecryptionException::unreadable('PDF text extractor could not be started');
        }

        if ($process->isSuccessful()) {
            return $process->getOutput();
        }

        // pdftotext reports a wrong/absent user password as a non-zero exit
        // with "Incorrect password" on stderr (verified against Xpdf 4.00).
        if (stripos($process->getErrorOutput(), 'password') !== false) {
            throw ContractNoteDecryptionException::wrongPassword();
        }

        throw ContractNoteDecryptionException::unreadable('the extractor reported an error');
    }
}
