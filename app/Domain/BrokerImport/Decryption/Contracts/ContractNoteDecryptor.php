<?php

namespace App\Domain\BrokerImport\Decryption\Contracts;

use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;

/**
 * Decrypts a password-protected contract-note PDF and returns its
 * extracted plain text. The decrypted PDF is never written to disk —
 * implementations go straight from encrypted file + password to text
 * (D3 in docs/IMP-2_CONTRACT_NOTE_IMPORT.md).
 */
interface ContractNoteDecryptor
{
    /**
     * @param  string  $encryptedPath  absolute path to the encrypted PDF
     * @param  string  $password       user password; never stored or logged
     *
     * @throws ContractNoteDecryptionException  wrong password / unreadable PDF
     */
    public function extractText(string $encryptedPath, string $password): string;
}
