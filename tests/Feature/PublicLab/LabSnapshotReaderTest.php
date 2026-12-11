<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Repositories\Contracts\LabSnapshotRepository;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class LabSnapshotReaderTest extends TestCase
{
    use LabFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->publishLab();
    }

    protected function tearDown(): void
    {
        $this->tearDownLab();
        parent::tearDown();
    }

    private function repo(): LabSnapshotRepository
    {
        return app(LabSnapshotRepository::class);
    }

    public function test_reads_the_index_and_a_strategy_page(): void
    {
        $cards = $this->repo()->strategies();
        $this->assertCount(2, $cards);
        $this->assertSame('asiafvg__gold', $cards[0]->key());
        $this->assertSame(22.04, $cards[0]->backtest->netR);

        $page = $this->repo()->strategy('asiafvg', 'gold');
        $this->assertSame('Gold', $page->marketName);
        $this->assertCount(2, $page->paperTrades);
        $this->assertSame('4210.5', $page->paperTrades[0]->entry);
        $this->assertNull($page->tag->ruleLink);
        $this->assertStringContainsString('sebi.gov.in', $this->repo()->strategy('orb', 'nifty')->tag->ruleLink);
    }

    public function test_never_reads_outside_the_published_folder(): void
    {
        File::put(dirname($this->labDir).'/secret__x.json', '{"kind":"strategy","v":1}');
        $this->assertNull($this->repo()->strategy('../secret', 'x'));
        $this->assertNull($this->repo()->strategy('asiafvg', '../../gold'));
        $this->assertNull($this->repo()->strategy('ASIAFVG', 'gold'));
    }

    public function test_a_file_of_another_contract_version_is_not_shown(): void
    {
        $this->publishLab(['v' => 99]);
        $this->assertNull($this->repo()->strategy('asiafvg', 'gold'));
    }

    public function test_serves_only_the_replays_the_strategy_file_lists(): void
    {
        $this->assertSame('replay', $this->repo()->replay('asiafvg', 'gold', 1764900000000)['kind']);
        // the file exists but the publisher did not list it for that trade
        $this->assertNull($this->repo()->replay('asiafvg', 'gold', 1764990000000));
        $this->assertNull($this->repo()->replay('asiafvg', 'gold', 1));
    }

    public function test_no_files_means_an_empty_lab_not_an_error(): void
    {
        config(['public_lab.snapshot_path' => '/nonexistent/lab']);
        $this->app->forgetInstance(LabSnapshotRepository::class);
        $this->assertSame([], $this->repo()->strategies());
        $this->assertNull($this->repo()->publishedAt());
    }
}
