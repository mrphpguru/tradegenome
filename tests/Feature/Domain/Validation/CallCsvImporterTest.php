<?php

namespace Tests\Feature\Domain\Validation;

use App\Domain\Validation\Enums\CallType;
use App\Domain\Validation\Enums\Direction;
use App\Domain\Validation\Imports\CallCsvImporter;
use App\Domain\Validation\Models\Influencer;
use App\Domain\Validation\Models\InfluencerCall;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CallCsvImporterTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
    private function row(array $overrides = []): array
    {
        return array_merge([
            'influencer_handle' => 'abctrader', 'instrument' => 'NIFTY', 'direction' => 'bull',
            'called_at' => '2026-06-10 09:30', 'timeframe' => '5m', 'source_url' => 'https://youtu.be/abc',
        ], $overrides);
    }

    private function importer(): CallCsvImporter
    {
        return new CallCsvImporter;
    }

    public function test_imports_valid_rows_auto_creating_the_influencer(): void
    {
        $report = $this->importer()->import([
            $this->row(['video_title' => 'Nifty Setup', 'video_url' => 'https://youtube.com/x', 'stop' => '24700', 'call_type' => 'live_trade']),
            $this->row(['instrument' => 'CRUDEOIL', 'direction' => 'bear', 'called_at' => '2026-06-11 14:00']),
        ]);

        $this->assertSame(2, $report->imported);
        $this->assertSame(1, $report->createdInfluencers);
        $this->assertSame(0, $report->invalidCount());
        $this->assertDatabaseCount('influencer_calls', 2);

        $call = InfluencerCall::where('instrument', 'NIFTY')->first();
        $this->assertSame(Direction::Bull, $call->direction);
        $this->assertSame(CallType::LiveTrade, $call->call_type);
        $this->assertSame(['video_title' => 'Nifty Setup', 'video_url' => 'https://youtube.com/x'], $call->metadata_json);
    }

    public function test_skips_duplicates_within_file_and_against_the_database(): void
    {
        Influencer::create(['handle' => 'abctrader', 'name' => 'abctrader'])
            ->calls()->create($this->row() + ['instrument' => 'NIFTY', 'direction' => 'bull', 'called_at' => '2026-06-10 09:30']);

        $report = $this->importer()->import([
            $this->row(),                 // duplicate of the existing DB call
            $this->row(['instrument' => 'BANKNIFTY']),
            $this->row(['instrument' => 'BANKNIFTY']), // duplicate within the file
        ]);

        $this->assertSame(1, $report->imported);          // only the first BANKNIFTY
        $this->assertSame(2, $report->skippedDuplicates); // DB dup + in-file dup
        $this->assertDatabaseCount('influencer_calls', 2);
    }

    public function test_reports_invalid_rows_with_reasons(): void
    {
        $report = $this->importer()->import([
            $this->row(['source_url' => '']),        // missing required
            $this->row(['direction' => 'sideways']), // bad direction
            $this->row(['called_at' => 'not-a-date']),
        ]);

        $this->assertSame(0, $report->imported);
        $this->assertSame(3, $report->invalidCount());
        $this->assertStringContainsString('source_url', $report->invalid[0]['reason']);
        $this->assertStringContainsString('direction', $report->invalid[1]['reason']);
        $this->assertSame(2, $report->invalid[0]['row']); // first data row = line 2
    }

    public function test_dry_run_writes_nothing(): void
    {
        $report = $this->importer()->import([$this->row(), $this->row(['instrument' => 'BANKNIFTY'])], dryRun: true);

        $this->assertTrue($report->dryRun);
        $this->assertSame(2, $report->imported); // would-import count
        $this->assertDatabaseCount('influencer_calls', 0);
        $this->assertDatabaseCount('influencers', 0);
    }
}
