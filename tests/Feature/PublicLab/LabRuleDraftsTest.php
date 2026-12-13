<?php

namespace Tests\Feature\PublicLab;

use App\Domain\PublicLab\Actions\DecideRuleDraft;
use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Feature\StrategyCompiler\RuleBlocksTest;
use Tests\TestCase;

/** SB-3: AI rule drafts are imported, checked, changed by the owner and approved into a stored version. */
class LabRuleDraftsTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().'/tg-drafts-'.uniqid();
        File::ensureDirectoryExists($this->dir);
        $this->app->useStoragePath($this->dir.'/storage');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function draftFile(array $over = []): string
    {
        $path = $this->dir.'/request-12.json';
        File::put($path, json_encode($over + [
            'draft_version' => 1, 'request_id' => 12, 'url' => 'https://youtu.be/ci24AdpcRaA', 'model' => 'gemini-2.5-flash',
            'summary' => 'Trade the London open in the Asia trend after a pullback.',
            'ir' => RuleBlocksTest::londonPullback(),
            'choices' => [['at' => 'target.params.r', 'question' => 'Target: the video says "at least 1R"', 'options' => [1, 1.5, 2], 'mark' => '9:02']],
            'marks' => ['setup[0]' => '1:05', 'entry' => '6:12'],
            'not_fitting' => [],
        ]));

        return $path;
    }

    public function test_a_good_draft_waits_for_the_owner_and_importing_twice_keeps_one(): void
    {
        $file = $this->draftFile();
        $this->artisan('lab:draft-import', ['files' => [$file]])->assertSuccessful();
        $this->artisan('lab:draft-import', ['files' => [$file]])->assertSuccessful();

        $this->assertSame(1, LabRuleDraft::count());
        $d = LabRuleDraft::first();
        $this->assertSame(LabDraftStatus::Pending, $d->status);
        $this->assertSame(12, $d->request_id);
        $this->assertSame([], $d->errors);
    }

    public function test_a_draft_that_does_not_fit_needs_a_person(): void
    {
        $ir = RuleBlocksTest::londonPullback();
        $ir['setup'][0]['block'] = 'volume_profile';
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile(['ir' => $ir, 'not_fitting' => ['Only when volume is above average']])]])->assertSuccessful();

        $d = LabRuleDraft::first();
        $this->assertSame(LabDraftStatus::NeedsPerson, $d->status);
        $this->assertSame(['Only when volume is above average'], $d->not_fitting);
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertFailed();
        $this->assertSame(0, StrategyVersion::count());
    }

    public function test_approve_stores_a_fixed_version_and_writes_it_for_the_nightly_test(): void
    {
        User::factory()->create(['is_super_admin' => true]);
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();
        app(DecideRuleDraft::class)->change($d, 'target.params.r', 2);
        $this->assertSame(2, $d->fresh()->ir['target']['params']['r']);

        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertSuccessful();

        $d->refresh();
        $v = $d->version;
        $this->assertSame(LabDraftStatus::Approved, $d->status);
        $this->assertSame(2, $v->ir['target']['params']['r']);
        $this->assertSame(64, strlen($v->ir_hash));
        $this->assertStringContainsString('Target: 2 R', $v->entry_rules);
        $files = File::glob(DecideRuleDraft::exportDir().'/london-pullback.v*.json');
        $this->assertCount(1, $files);
        $out = json_decode(File::get($files[0]), true);
        $this->assertSame($v->id, $out['version_id']);
        $this->assertSame($v->ir_hash, $out['ir_hash']);
        $this->assertSame(12, $out['request_id']);

        $this->expectException(\LogicException::class);
        $v->update(['ir' => ['changed' => true]]);
    }

    public function test_a_decided_draft_cannot_be_decided_or_changed_again(): void
    {
        $this->artisan('lab:draft-import', ['files' => [$this->draftFile()]])->assertSuccessful();
        $d = LabRuleDraft::first();
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'reject', '--note' => 'needs order flow'])->assertSuccessful();
        $this->assertSame(LabDraftStatus::Rejected, $d->fresh()->status);
        $this->artisan('lab:draft-decide', ['id' => $d->id, 'decision' => 'approve'])->assertFailed();
    }
}
