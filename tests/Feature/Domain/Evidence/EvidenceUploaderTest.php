<?php

namespace Tests\Feature\Domain\Evidence;

use App\Domain\Evidence\Enums\EvidenceCategory;
use App\Domain\Evidence\Models\ExecutionEvidence;
use App\Domain\Execution\Enums\Direction;
use App\Domain\Execution\Enums\ExecutionStatus;
use App\Domain\Execution\Models\StrategyExecution;
use App\Domain\Strategy\Models\Strategy;
use App\Domain\Strategy\Models\StrategyVersion;
use App\Domain\Trades\Enums\Market;
use App\Livewire\Executions\EvidenceUploader;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class EvidenceUploaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_creates_row_and_stores_file(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $execution = $this->execution($user);
        $this->actingAs($user);

        $file = UploadedFile::fake()->image('chart.png', 800, 600);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->set('upload', $file)
            ->set('category', EvidenceCategory::Setup->value)
            ->set('caption', 'Breakout candle.')
            ->set('captured_at', '2026-05-10T09:14')
            ->call('save')
            ->assertHasNoErrors();

        $evidence = ExecutionEvidence::query()->firstOrFail();

        $this->assertSame($user->id, $evidence->user_id);
        $this->assertSame($execution->id, $evidence->strategy_execution_id);
        $this->assertSame(EvidenceCategory::Setup, $evidence->category);
        $this->assertSame('Breakout candle.', $evidence->caption);
        $this->assertSame('chart.png', $evidence->original_name);
        $this->assertStringStartsWith('evidence/'.$user->id.'/'.$execution->id.'/', $evidence->path);

        Storage::disk('local')->assertExists($evidence->path);
    }

    public function test_delete_removes_row_and_file(): void
    {
        Storage::fake('local');

        $user = User::factory()->create();
        $execution = $this->execution($user);
        $this->actingAs($user);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->set('upload', UploadedFile::fake()->image('a.png'))
            ->set('captured_at', '2026-05-10T09:14')
            ->call('save');

        $evidence = ExecutionEvidence::query()->firstOrFail();
        $path = $evidence->path;
        Storage::disk('local')->assertExists($path);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->call('delete', $evidence->id);

        $this->assertNull(ExecutionEvidence::query()->find($evidence->id));
        Storage::disk('local')->assertMissing($path);
    }

    public function test_apply_moment_preset_fills_category_and_caption(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user);
        $this->actingAs($user);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->call('applyMoment', 'stop_hit')
            ->assertSet('category', EvidenceCategory::Exit->value)
            ->assertSet('caption', 'Stop hit');
    }

    public function test_non_owner_cannot_upload_to_someone_elses_execution(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $execution = $this->execution($owner);
        $this->actingAs($other);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->assertForbidden();
    }

    public function test_non_owner_cannot_delete_someone_elses_evidence(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $execution = $this->execution($owner);
        $this->actingAs($owner);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->set('upload', UploadedFile::fake()->image('a.png'))
            ->set('captured_at', '2026-05-10T09:14')
            ->call('save');

        $evidence = ExecutionEvidence::query()->firstOrFail();

        // Other user attempting delete via the uploader on their own (other) execution
        // should 404 because findForUser scopes by user_id.
        $otherExecution = $this->execution($other);
        $this->actingAs($other);

        Livewire::test(EvidenceUploader::class, ['execution' => $otherExecution])
            ->call('delete', $evidence->id)
            ->assertStatus(404);

        $this->assertNotNull(ExecutionEvidence::query()->find($evidence->id));
    }

    public function test_evidence_file_route_streams_for_owner_and_forbids_others(): void
    {
        Storage::fake('local');

        $owner = User::factory()->create();
        $other = User::factory()->create();
        $execution = $this->execution($owner);
        $this->actingAs($owner);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->set('upload', UploadedFile::fake()->image('a.png'))
            ->set('captured_at', '2026-05-10T09:14')
            ->call('save');

        $evidence = ExecutionEvidence::query()->firstOrFail();

        $this->actingAs($owner)
            ->get(route('evidence.file', $evidence))
            ->assertOk();

        $this->actingAs($other)
            ->get(route('evidence.file', $evidence))
            ->assertForbidden();
    }

    public function test_uploader_validates_image_required(): void
    {
        $user = User::factory()->create();
        $execution = $this->execution($user);
        $this->actingAs($user);

        Livewire::test(EvidenceUploader::class, ['execution' => $execution])
            ->set('captured_at', '2026-05-10T09:14')
            ->call('save')
            ->assertHasErrors(['upload']);
    }

    private function execution(User $user): StrategyExecution
    {
        $strategy = Strategy::create([
            'user_id' => $user->id,
            'name'    => 'Test Strategy',
        ]);
        $version = StrategyVersion::create([
            'strategy_id'    => $strategy->id,
            'version_number' => 1,
            'is_active'      => true,
            'effective_from' => now(),
        ]);

        return StrategyExecution::create([
            'user_id'             => $user->id,
            'strategy_version_id' => $version->id,
            'symbol'              => 'NIFTY',
            'market'              => Market::NSE->value,
            'direction'           => Direction::Long->value,
            'status'              => ExecutionStatus::Open->value,
            'planned_at'          => CarbonImmutable::parse('2026-05-10 09:00:00'),
            'opened_at'           => CarbonImmutable::parse('2026-05-10 09:15:00'),
        ]);
    }
}
