<?php

namespace Tests\Unit\Domain\BrokerImport;

use App\Domain\BrokerImport\Decryption\FakeDecryptor;
use App\Domain\BrokerImport\Exceptions\ContractNoteDecryptionException;
use PHPUnit\Framework\TestCase;

class FakeDecryptorTest extends TestCase
{
    public function test_returns_canned_text(): void
    {
        $fake = FakeDecryptor::returning('extracted body');

        $this->assertSame('extracted body', $fake->extractText('/tmp/note.pdf', 'pw'));
    }

    public function test_records_each_call_with_path_and_password(): void
    {
        $fake = FakeDecryptor::returning('t');

        $fake->extractText('/tmp/a.pdf', 'secret');
        $fake->extractText('/tmp/b.pdf', 'other');

        $this->assertSame([
            ['path' => '/tmp/a.pdf', 'password' => 'secret'],
            ['path' => '/tmp/b.pdf', 'password' => 'other'],
        ], $fake->calls());
    }

    public function test_throws_configured_failure(): void
    {
        $fake = FakeDecryptor::failingWith(ContractNoteDecryptionException::wrongPassword());

        $this->expectException(ContractNoteDecryptionException::class);

        $fake->extractText('/tmp/a.pdf', 'bad');
    }
}
