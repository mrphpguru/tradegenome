<?php

namespace Tests\Feature\Domain\Strategy;

use App\Domain\Strategy\Models\StrategySetupStep;
use App\Domain\Strategy\Services\SetupStepIngest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** doc 96 W2b: Sentinel's setup steps (its alert outbox) copied once each into strategy_setup_steps, proven identical. */
class SetupStepIngestTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().'/tg-setup-steps-'.uniqid();
        File::ensureDirectoryExists($this->root.'/xau');
        config(['sentinel.alerts_root' => $this->root]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function write(array $rows): void
    {
        file_put_contents($this->root.'/xau/fired.jsonl', implode('', array_map(fn ($r) => json_encode($r, JSON_UNESCAPED_UNICODE)."\n", $rows)), FILE_APPEND);
    }

    private function step(string $id, string $name, array $extra = []): array
    {
        return ['id' => $id, 'kind' => 'ema5', 'at_utc' => '2026-11-20T21:15:00+00:00', 'title' => 'TradeGenome · GOLD SELL', 'text' => "🔴 SELL GOLD: EMA5 {$name}",
            'url' => 'http://127.0.0.1:8766/', 'at_ms' => 1795209120000, 'tf' => '3M', 'event' => 'ready', 'card' => 'ema5|short|1795209120000',
            'step' => ['name' => $name, 'ready' => $name === 'Setup ready', 'after' => false, 'end' => null, 'head' => 'GOLD · EMA5 · SELL'],
            'notified' => ['telegram' => 'sent'], ...$extra];
    }

    public function test_a_setup_is_stored_forming_to_result_once_and_proven_identical(): void
    {
        $this->write([$this->step('a', 'Forming'), $this->step('b', 'Setup ready'),
            ['id' => 'lvl', 'kind' => 'level', 'at_utc' => '2026-11-20T21:16:00+00:00', 'title' => 'x', 'text' => 'x', 'url' => '', 'notified' => []],
            $this->step('c', 'Result', ['step' => ['name' => 'Result', 'ready' => false, 'after' => true, 'end' => 'done', 'head' => null]])]);
        $ingest = app(SetupStepIngest::class);

        $this->assertSame(3, $ingest->ingest('xau')['inserted']);   // the level alert is not a strategy step
        $this->assertSame(0, $ingest->ingest('xau')['inserted']);   // once only
        $steps = StrategySetupStep::query()->where('market', 'xau')->where('setup_key', 'ema5|short|1795209120000')->orderBy('id')->get();
        $this->assertSame(['Forming', 'Setup ready', 'Result'], $steps->pluck('step')->all());
        $this->assertSame('short', $steps[0]->side);
        $this->assertTrue($steps[1]->is_ready);
        $this->assertSame('done', $steps[2]->ends);
        $this->assertSame('2026-11-20 21:15:00', $steps[0]->recorded_at->format('Y-m-d H:i:s'));

        $this->assertSame(['market' => 'xau', 'file' => 3, 'table' => 3, 'missing' => 0, 'different' => 0, 'extra' => 0], $ingest->verify('xau'));
        $this->artisan('strategy:ingest-setup-steps', ['--verify' => true])->assertSuccessful();
    }

    public function test_an_old_step_without_card_or_step_name_is_kept_and_a_broken_line_is_counted(): void
    {
        $this->write([['id' => 'old', 'kind' => 'ema5', 'at_utc' => '2026-11-02T01:54:27+00:00', 'title' => 't', 'text' => 'forming', 'url' => '', 'notified' => []]]);
        file_put_contents($this->root.'/xau/fired.jsonl', "{not json\n", FILE_APPEND);

        $r = app(SetupStepIngest::class)->ingest('xau');

        $this->assertSame([1, 1], [$r['inserted'], $r['broken']]);
        $row = StrategySetupStep::query()->sole();
        $this->assertNull($row->setup_key);
        $this->assertNull($row->is_ready);
    }

    public function test_verify_fails_when_the_table_differs_from_the_outbox(): void
    {
        $this->write([$this->step('a', 'Forming')]);
        app(SetupStepIngest::class)->ingest('xau');
        StrategySetupStep::query()->update(['payload' => json_encode(['id' => 'a', 'changed' => true])]);

        $this->artisan('strategy:ingest-setup-steps', ['--verify' => true])->assertFailed();
    }
}
