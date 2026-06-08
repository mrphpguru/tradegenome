<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerImport\Decryption\PdftotextDecryptor;
use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Integration test against the real pdftotext binary + the AES-128
 * fixture in tests/Fixtures/BrokerImport (regenerate with
 * generate_fixture.py). Skipped when no binary is on the host, so CI
 * stays green without PDF tooling — per docs/IMP-2 §3, the binary only
 * runs where it exists; everything else mocks ContractNoteDecryptor.
 */
class PdftotextDecryptorTest extends TestCase
{
    private const PASSWORD = 'Fixture@123';
    private const MARKER = 'CONTRACT NOTE';

    private string $binary;
    private string $fixture;

    protected function setUp(): void
    {
        parent::setUp();

        $binary = (new ExecutableFinder())->find('pdftotext');
        if ($binary === null) {
            $this->markTestSkipped('pdftotext binary not available on this host.');
        }

        $this->binary = $binary;
        $this->fixture = __DIR__.'/../../../Fixtures/BrokerImport/kotak-contract-note-encrypted.pdf';
    }

    private function decryptor(): PdftotextDecryptor
    {
        return new PdftotextDecryptor($this->binary, 30);
    }

    public function test_decrypts_and_extracts_text_with_correct_password(): void
    {
        $text = $this->decryptor()->extractText($this->fixture, self::PASSWORD);

        $this->assertStringContainsString(self::MARKER, $text);
        $this->assertStringContainsString('OPTIDX NIFTY 26/MAY/26 23500 CE', $text);
    }

    public function test_wrong_password_throws_without_leaking_the_password(): void
    {
        try {
            $this->decryptor()->extractText($this->fixture, 'definitely-wrong-pw');
            $this->fail('Expected ContractNoteDecryptionException for a wrong password.');
        } catch (ContractNoteDecryptionException $e) {
            // Load-bearing security assertion: the password must never
            // surface in the error message.
            $this->assertStringNotContainsString('definitely-wrong-pw', $e->getMessage());
        }
    }

    public function test_missing_file_throws(): void
    {
        $this->expectException(ContractNoteDecryptionException::class);

        $this->decryptor()->extractText(__DIR__.'/does-not-exist.pdf', self::PASSWORD);
    }
}
