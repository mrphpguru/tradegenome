<?php

namespace App\Domain\BrokerImport\Decryption;

use App\Domain\BrokerImport\Decryption\Contracts\ContractNoteDecryptor;
use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;

/**
 * Test double for ContractNoteDecryptor — returns canned text without
 * touching the pdftotext binary, so the suite runs on CI where no PDF
 * tooling is installed. Records calls so tests can assert the password
 * was passed through.
 */
final class FakeDecryptor implements ContractNoteDecryptor
{
    /** @var list<array{path: string, password: string}> */
    private array $calls = [];

    public function __construct(
        private readonly string $text = '',
        private readonly ?ContractNoteDecryptionException $failure = null,
    ) {
    }

    public static function returning(string $text): self
    {
        return new self(text: $text);
    }

    public static function failingWith(ContractNoteDecryptionException $failure): self
    {
        return new self(failure: $failure);
    }

    public function extractText(string $encryptedPath, string $password): string
    {
        $this->calls[] = ['path' => $encryptedPath, 'password' => $password];

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->text;
    }

    /** @return list<array{path: string, password: string}> */
    public function calls(): array
    {
        return $this->calls;
    }
}
