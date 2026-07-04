<?php

namespace Tests\Feature\Library;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Library\Enums\LearningSection;
use App\Domain\Validation\Library\Enums\MediaType;
use App\Domain\Validation\Library\Learning\DTOs\LearningAssetData;
use App\Domain\Validation\Library\Learning\LearningAssetService;
use App\Domain\Validation\Library\Models\StrategyLearningAsset;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Library\Admin\LearningAssetManager;
use App\Livewire\Library\StrategyLibraryDetail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class LearningAssetTest extends TestCase
{
    use RefreshDatabase;

    private function houseEntry(string $name = 'EMA Cross'): StrategyDefinition
    {
        return StrategyDefinition::create([
            'created_by' => null, 'influencer_id' => null, 'name' => $name,
            'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5', 'style' => Style::Intraday,
            'status' => StrategyStatus::Encoded, 'ruleset' => [],
            'metadata_json' => ['library' => [
                'schema_version' => 1, 'family' => ExecutionFamily::SystematicSingle->value,
                'category' => 'Trend', 'difficulty' => 'beginner', 'overview' => ['summary' => 'x'],
            ]],
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_super_admin' => true]);
    }

    // ---- Domain: upload + embed ------------------------------------------------

    public function test_uploading_a_file_stores_it_and_records_an_image_asset(): void
    {
        Storage::fake('public');
        $house = $this->houseEntry();

        $asset = app(LearningAssetService::class)->create(new LearningAssetData(
            strategyId: $house->id,
            section: LearningSection::WinningTrades,
            file: UploadedFile::fake()->image('breakout.png'),
            caption: 'Clean breakout',
        ));

        $this->assertSame(MediaType::Image, $asset->type);
        $this->assertNotNull($asset->path);
        $this->assertSame('public', $asset->disk);
        Storage::disk('public')->assertExists($asset->path);
        $this->assertStringContainsString('library/'.$house->id, $asset->path);
    }

    public function test_a_youtube_url_records_an_embed_and_normalizes_the_player_url(): void
    {
        $house = $this->houseEntry();

        $asset = app(LearningAssetService::class)->create(new LearningAssetData(
            strategyId: $house->id,
            section: LearningSection::VideoLessons,
            url: 'https://youtu.be/dQw4w9WgXcQ',
        ));

        $this->assertSame(MediaType::Youtube, $asset->type);
        $this->assertNull($asset->path);
        $this->assertSame('https://www.youtube.com/embed/dQw4w9WgXcQ', $asset->youtubeEmbedUrl());
    }

    public function test_deleting_an_asset_removes_the_backing_file(): void
    {
        Storage::fake('public');
        $house = $this->houseEntry();
        $service = app(LearningAssetService::class);

        $asset = $service->create(new LearningAssetData(
            strategyId: $house->id, section: LearningSection::Setup,
            file: UploadedFile::fake()->image('setup.png'),
        ));
        $path = $asset->path;

        $service->delete($asset);

        Storage::disk('public')->assertMissing($path);
        $this->assertDatabaseCount('strategy_learning_assets', 0);
    }

    public function test_published_by_section_groups_and_orders_and_hides_unpublished(): void
    {
        $house = $this->houseEntry();
        StrategyLearningAsset::create(['strategy_definition_id' => $house->id, 'type' => 'image', 'section' => 'winning_trades', 'url' => 'x', 'display_order' => 2, 'published' => true]);
        StrategyLearningAsset::create(['strategy_definition_id' => $house->id, 'type' => 'image', 'section' => 'winning_trades', 'url' => 'y', 'display_order' => 1, 'published' => true]);
        StrategyLearningAsset::create(['strategy_definition_id' => $house->id, 'type' => 'image', 'section' => 'setup', 'url' => 'z', 'display_order' => 1, 'published' => false]);

        $grouped = app(LearningAssetService::class)->publishedBySection($house);

        // Only the two published winning-trade assets, ordered by display_order (unpublished setup hidden).
        $this->assertSame(['winning_trades'], $grouped->keys()->all());
        $this->assertSame(['y', 'x'], $grouped['winning_trades']->pluck('url')->all());
    }

    // ---- Security --------------------------------------------------------------

    public function test_manage_route_is_forbidden_for_non_admins(): void
    {
        $this->actingAs(User::factory()->create()); // normal user
        $house = $this->houseEntry();

        $this->get(route('library.manage', $house->id))->assertForbidden();
    }

    public function test_manage_route_is_reachable_by_a_super_admin(): void
    {
        $this->actingAs($this->admin());
        $house = $this->houseEntry();

        $this->get(route('library.manage', $house->id))->assertOk();
    }

    // ---- Admin manager (Livewire) ---------------------------------------------

    public function test_admin_can_add_an_asset_through_the_manager(): void
    {
        Storage::fake('public');
        $this->actingAs($admin = $this->admin());
        $house = $this->houseEntry();

        Livewire::test(LearningAssetManager::class, ['strategy' => $house])
            ->set('section', 'losing_trades')
            ->set('file', UploadedFile::fake()->image('bad-trade.png'))
            ->set('caption', 'What went wrong')
            ->call('addAsset')
            ->assertHasNoErrors();

        $asset = StrategyLearningAsset::where('strategy_definition_id', $house->id)->firstOrFail();
        $this->assertSame(LearningSection::LosingTrades, $asset->section);
        $this->assertSame($admin->id, $asset->uploaded_by);
    }

    public function test_manager_mount_is_blocked_for_a_non_admin(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry();

        Livewire::test(LearningAssetManager::class, ['strategy' => $house])
            ->assertForbidden();
    }

    public function test_toggle_publish_and_delete_from_the_manager(): void
    {
        $this->actingAs($this->admin());
        $house = $this->houseEntry();
        $asset = StrategyLearningAsset::create(['strategy_definition_id' => $house->id, 'type' => 'youtube', 'section' => 'video_lessons', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'published' => true]);

        Livewire::test(LearningAssetManager::class, ['strategy' => $house])
            ->call('togglePublished', $asset->id)
            ->assertHasNoErrors();
        $this->assertFalse($asset->fresh()->published);

        Livewire::test(LearningAssetManager::class, ['strategy' => $house])
            ->call('deleteAsset', $asset->id);
        $this->assertDatabaseCount('strategy_learning_assets', 0);
    }

    // ---- Public detail rendering ----------------------------------------------

    public function test_detail_renders_the_learn_section_only_when_published_assets_exist(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry();

        // No assets → no learn section.
        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertDontSee('Learn this strategy');

        StrategyLearningAsset::create(['strategy_definition_id' => $house->id, 'type' => 'youtube', 'section' => 'video_lessons', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'title' => 'Walkthrough', 'published' => true]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Learn this strategy')
            ->assertSee('Video walkthrough')   // section label
            ->assertSee('Walkthrough');         // asset title
    }

    public function test_unpublished_assets_do_not_render_on_the_public_detail(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry();
        StrategyLearningAsset::create(['strategy_definition_id' => $house->id, 'type' => 'youtube', 'section' => 'video_lessons', 'url' => 'https://youtu.be/dQw4w9WgXcQ', 'title' => 'Hidden Lesson', 'published' => false]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertDontSee('Learn this strategy')
            ->assertDontSee('Hidden Lesson');
    }

    public function test_only_super_admins_see_the_manage_link_on_the_detail_page(): void
    {
        $house = $this->houseEntry();

        $this->actingAs(User::factory()->create());
        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertDontSee('Manage learning assets');

        $this->actingAs($this->admin());
        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Manage learning assets');
    }
}
