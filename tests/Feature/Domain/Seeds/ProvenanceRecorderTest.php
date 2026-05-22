<?php

namespace Tests\Feature\Domain\Seeds;

use App\Domain\Seeds\Models\SeedProvenance;
use App\Domain\Seeds\Support\ProvenanceRecorder;
use App\Domain\Strategy\Models\Strategy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class ProvenanceRecorderTest extends TestCase
{
    use RefreshDatabase;

    public function test_records_provenance_with_logical_alias(): void
    {
        $user = User::factory()->create();
        $strategy = Strategy::query()->create(['user_id' => $user->id, 'name' => 'Test']);

        $recorder = app(ProvenanceRecorder::class);
        $row = $recorder->record($strategy, 'averaging_loser', 'carol', ['k' => 'v']);

        $this->assertSame('strategy', $row->entity_type);
        $this->assertSame($strategy->id, (int) $row->entity_id);
        $this->assertSame('sd1', $row->seed_source);
        $this->assertSame('carol', $row->seed_persona);
        $this->assertSame('averaging_loser', $row->seed_scenario);
        $this->assertSame('1.0', $row->seed_version);
        $this->assertSame(['k' => 'v'], $row->payload);
    }

    public function test_recording_same_entity_twice_updates_in_place(): void
    {
        $user = User::factory()->create();
        $strategy = Strategy::query()->create(['user_id' => $user->id, 'name' => 'Test']);

        $recorder = app(ProvenanceRecorder::class);
        $recorder->record($strategy, 'averaging_loser', 'carol');
        $recorder->record($strategy, 'averaging_loser', 'carol', ['updated' => true]);

        $rows = SeedProvenance::query()
            ->where('entity_type', 'strategy')
            ->where('entity_id', $strategy->id)
            ->get();

        $this->assertCount(1, $rows);
        $this->assertSame(['updated' => true], $rows->first()->payload);
    }

    public function test_throws_when_model_lacks_alias(): void
    {
        $user = User::factory()->create();
        $recorder = app(ProvenanceRecorder::class);

        $unregistered = new class extends \Illuminate\Database\Eloquent\Model {
            protected $table = 'users';
            protected $guarded = [];
        };
        $unregistered->forceFill(['id' => $user->id]);
        $unregistered->exists = true;

        $this->expectException(InvalidArgumentException::class);
        $recorder->record($unregistered, 'x');
    }
}
