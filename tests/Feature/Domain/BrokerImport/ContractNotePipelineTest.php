<?php

namespace Tests\Feature\Domain\BrokerImport;

use App\Domain\BrokerImport\Decryption\PdftotextDecryptor;
use App\Domain\BrokerImport\Parsers\KotakNeoContractNoteParser;
use App\Domain\BrokerImport\Services\FillAggregator;
use App\Domain\BrokerImport\Symbols\KotakContractSymbolParser;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\LegSide;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;

/**
 * End-to-end over the whole front-half against the real binary + AES-128
 * fixture: decrypt (`-raw`) → parse → aggregate (+ summary cross-check).
 * Guards that the parser's assumptions match real extractor output, not
 * just hand-built strings. Skipped when no pdftotext binary is present.
 */
class ContractNotePipelineTest extends TestCase
{
    private const PASSWORD = 'Fixture@123';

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

    private function extractedText(): string
    {
        return (new PdftotextDecryptor($this->binary, 30))->extractText($this->fixture, self::PASSWORD);
    }

    public function test_decrypted_fixture_parses_into_two_fills(): void
    {
        $parsed = (new KotakNeoContractNoteParser())->parse($this->extractedText());

        $this->assertCount(2, $parsed->fills);
        $this->assertSame('OPTIDX NIFTY 26/MAY/26 23500 CE', $parsed->fills[0]->instrument);
        $this->assertSame('NSE', $parsed->fills[0]->exchange);
        $this->assertSame(LegSide::Buy, $parsed->fills[0]->side);
        $this->assertSame('202.8000', $parsed->fills[0]->price);
        $this->assertSame('2026-05-20 11:05:05', $parsed->fills[0]->tradeTime->format('Y-m-d H:i:s'));
        $this->assertSame(LegSide::Sell, $parsed->fills[1]->side);
    }

    public function test_decrypted_fixture_aggregates_into_one_closed_long_reconciled_with_summary(): void
    {
        $parsed = (new KotakNeoContractNoteParser())->parse($this->extractedText());
        $result = (new FillAggregator(new KotakContractSymbolParser()))->aggregate($parsed->fills, $parsed->summary);

        $this->assertSame([], $result->carryForward);
        $this->assertSame([], $result->crossCheck, 'aggregation should reconcile with the broker summary');
        $this->assertCount(1, $result->rows);

        $row = $result->rows[0];
        $this->assertSame('NIFTY', $row->underlying);
        $this->assertSame(23500, $row->strike);
        $this->assertSame('NSE', $row->exchange);
        $this->assertSame(Direction::Long, $row->direction);
        $this->assertSame('1035.00000000', $row->realizedPnl);
        $this->assertSame('2026-05-20 11:05:05', $row->openedAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-05-20 11:20:11', $row->closedAt->format('Y-m-d H:i:s'));
    }
}
