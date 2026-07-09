<?php

namespace Tests\Feature\Library;

use App\Domain\Validation\Enums\StrategyStatus;
use App\Domain\Validation\Enums\Style;
use App\Domain\Validation\Library\Actions\CloneLibraryStrategyAction;
use App\Domain\Validation\Library\Capability\CapabilityResolver;
use App\Domain\Validation\Library\Catalog\CatalogQuery;
use App\Domain\Validation\Library\Enums\ExecutionFamily;
use App\Domain\Validation\Library\Enums\LibraryTier;
use App\Domain\Validation\Library\Models\ReferenceBacktest;
use App\Domain\Validation\Library\Seeding\LibraryProfileValidator;
use App\Domain\Validation\Models\StrategyDefinition;
use App\Livewire\Library\StrategyLibraryDetail;
use App\Livewire\Library\StrategyLibraryIndex;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class StrategyLibraryTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string,mixed> $library */
    private function houseEntry(string $name, array $library, array $overrides = []): StrategyDefinition
    {
        return StrategyDefinition::create(array_merge([
            'created_by' => null,
            'influencer_id' => null,
            'name' => $name,
            'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm5',
            'style' => Style::Intraday,
            'status' => StrategyStatus::Encoded,
            'ruleset' => [],
            'metadata_json' => ['library' => array_merge([
                'schema_version' => 1,
                'category' => 'Trend Following',
                'difficulty' => 'beginner',
                'overview' => ['summary' => 'A test strategy.'],
            ], $library)],
        ], $overrides));
    }

    public function test_resolver_returns_encyclopedia_when_no_provider_for_family(): void
    {
        $entry = $this->houseEntry('Iron Condor', ['family' => ExecutionFamily::OptionsMultileg->value]);

        $this->assertSame(LibraryTier::Encyclopedia, app(CapabilityResolver::class)->resolve($entry));
    }

    public function test_resolver_returns_encyclopedia_when_ruleset_is_not_expressible(): void
    {
        $entry = $this->houseEntry('ORB 15m', ['family' => ExecutionFamily::SystematicSingle->value], [
            'ruleset' => [
                'indicators' => ['orh' => ['fn' => 'orb_high', 'window' => 15]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'crosses_above', 'right' => 'orh']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'crosses_below', 'right' => 'orh']]]],
            ],
        ]);

        $this->assertSame(LibraryTier::Encyclopedia, app(CapabilityResolver::class)->resolve($entry));
    }

    public function test_resolver_returns_reference_when_expressible_but_no_data(): void
    {
        $entry = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'instrument_scope' => ['NODATAINSTRUMENT'],
            'ruleset' => [
                'indicators' => ['ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema20']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema20']]]],
            ],
        ]);

        $this->assertSame(LibraryTier::Reference, app(CapabilityResolver::class)->resolve($entry));
    }

    public function test_resolver_infers_family_from_shape_for_a_lab_strategy_without_a_profile(): void
    {
        // A hand-authored Lab strategy carries no metadata_json.library — the resolver must still
        // place it by shape so the Lab and the Library agree on "runnable".
        $resolver = app(CapabilityResolver::class);

        $process = StrategyDefinition::create([
            'created_by' => User::factory()->create()->id, 'name' => 'Lab Process',
            'instrument_scope' => ['NODATA'], 'timeframe' => 'm5', 'style' => Style::Intraday,
            'status' => StrategyStatus::Encoded, 'ruleset' => [],
            'process_json' => [
                'direction' => 'bull', 'instrument' => 'NODATA', 'timeframe' => 'm5', 'indicators' => [],
                'steps' => [
                    ['kind' => 'enter_when', 'condition' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'open']]], 'risk' => null, 'anchor' => null],
                    ['kind' => 'exit', 'condition' => null, 'risk' => ['target' => ['r_multiple' => 2.0]], 'anchor' => null],
                ],
                'reset' => null, 'timeout_bars' => null, 'glossary' => [],
            ],
        ]);
        // A valid process with no candles → executable but data-less → Reference (never Encyclopedia).
        $this->assertTrue($resolver->verdict($process)->executable);
        $this->assertSame(LibraryTier::Reference, $resolver->resolve($process));

        // An empty shell (no ruleset, no process) is expressible by nothing → Encyclopedia + a reason.
        $empty = StrategyDefinition::create([
            'created_by' => User::factory()->create()->id, 'name' => 'Empty Lab',
            'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5', 'style' => Style::Intraday,
            'status' => StrategyStatus::Draft, 'ruleset' => [],
        ]);
        $verdict = $resolver->verdict($empty);
        $this->assertFalse($verdict->executable);
        $this->assertNotNull($verdict->reason);
        $this->assertSame(LibraryTier::Encyclopedia, $resolver->resolve($empty));
    }

    public function test_catalog_returns_only_house_entries_with_a_library_profile(): void
    {
        $this->houseEntry('House With Profile', ['family' => ExecutionFamily::SystematicSingle->value]);
        // A house strategy without a library profile — not a catalog entry.
        StrategyDefinition::create([
            'created_by' => null, 'name' => 'Bare House', 'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm5', 'style' => Style::Intraday, 'status' => StrategyStatus::Encoded,
            'ruleset' => [], 'metadata_json' => ['thesis' => ['summary' => 'x']],
        ]);
        // A user-owned strategy — never in the catalog even with a library key.
        StrategyDefinition::create([
            'created_by' => User::factory()->create()->id, 'name' => 'User Owned',
            'instrument_scope' => ['NIFTY'], 'timeframe' => 'm5', 'style' => Style::Intraday,
            'status' => StrategyStatus::Encoded, 'ruleset' => [],
            'metadata_json' => ['library' => ['schema_version' => 1, 'family' => 'systematic_single', 'category' => 'X', 'difficulty' => 'beginner', 'overview' => ['summary' => 'y']]],
        ]);

        $entries = app(CatalogQuery::class)->all();

        $this->assertCount(1, $entries);
        $this->assertSame('House With Profile', $entries->first()->name);
    }

    public function test_deployable_only_filter_excludes_encyclopedia(): void
    {
        $this->houseEntry('Options Thing', ['family' => ExecutionFamily::OptionsMultileg->value]); // encyclopedia
        $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'instrument_scope' => ['NODATA'],
            'ruleset' => [
                'indicators' => ['ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20]],
                'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema20']]],
                'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema20']]]],
            ],
        ]); // reference (cloneable)

        $catalog = app(CatalogQuery::class);
        $this->assertCount(2, $catalog->all());
        $this->assertCount(1, $catalog->all(['deployableOnly' => true]));
    }

    public function test_validator_rejects_forbidden_vocabulary(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(LibraryProfileValidator::class)->validate('Bad', [
            'schema_version' => 1, 'family' => 'systematic_single', 'category' => 'X', 'difficulty' => 'beginner',
            'overview' => ['summary' => 'This strategy is guaranteed to win.'],
        ]);
    }

    public function test_validator_rejects_performance_numbers_in_prose(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(LibraryProfileValidator::class)->validate('Bad', [
            'schema_version' => 1, 'family' => 'systematic_single', 'category' => 'X', 'difficulty' => 'beginner',
            'overview' => ['summary' => 'Delivers a 62% win rate.'],
        ]);
    }

    public function test_validator_accepts_a_clean_profile(): void
    {
        app(LibraryProfileValidator::class)->validate('Good', [
            'schema_version' => 1, 'family' => 'systematic_single', 'category' => 'Trend Following',
            'difficulty' => 'beginner', 'overview' => ['summary' => 'Go long when the fast EMA crosses above the slow EMA.'],
        ]);

        $this->addToAssertionCount(1);
    }

    public function test_index_renders_house_catalog(): void
    {
        $this->actingAs(User::factory()->create());
        $this->houseEntry('Visible Strategy', ['family' => ExecutionFamily::SystematicSingle->value]);

        Livewire::test(StrategyLibraryIndex::class)
            ->assertOk()
            ->assertSee('Visible Strategy');
    }

    private function systematicRuleset(): array
    {
        return [
            'indicators' => ['ema20' => ['fn' => 'ema', 'input' => 'close', 'period' => 20]],
            'entry' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'ema20']]],
            'exit' => ['signal' => ['any' => [['left' => 'close', 'op' => 'lt', 'right' => 'ema20']]]],
        ];
    }

    public function test_clone_creates_a_user_owned_copy_with_provenance(): void
    {
        $user = User::factory()->create();
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'ruleset' => $this->systematicRuleset(),
        ]);

        $clone = app(CloneLibraryStrategyAction::class)->execute($house, $user);

        $this->assertSame($user->id, $clone->created_by);
        $this->assertSame($house->id, $clone->cloned_from_id);
        $this->assertSame('My EMA Cross', $clone->name);
        $this->assertSame($house->ruleset, $clone->ruleset);
    }

    public function test_clone_copies_the_process_for_a_sequential_strategy(): void
    {
        $user = User::factory()->create();
        $process = [
            'direction' => 'bull', 'instrument' => 'NIFTY', 'timeframe' => 'm5', 'indicators' => [],
            'steps' => [
                ['kind' => 'enter_when', 'condition' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'open']]], 'risk' => null, 'anchor' => null],
                ['kind' => 'exit', 'condition' => null, 'risk' => ['target' => ['r_multiple' => 2.0]], 'anchor' => null],
            ],
            'reset' => null, 'timeout_bars' => null, 'glossary' => [],
        ];
        $house = $this->houseEntry('Momentum', ['family' => ExecutionFamily::SequentialProcess->value], [
            'process_json' => $process,
        ]);

        $clone = app(CloneLibraryStrategyAction::class)->execute($house, $user);

        // The clone carries the house entry's process verbatim (both DB-normalized).
        $this->assertSame($house->fresh()->process_json, $clone->process_json);
        $this->assertCount(2, $clone->process_json['steps']);
    }

    public function test_reclone_dedups_the_name(): void
    {
        $user = User::factory()->create();
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'ruleset' => $this->systematicRuleset(),
        ]);
        $action = app(CloneLibraryStrategyAction::class);

        $this->assertSame('My EMA Cross', $action->execute($house, $user)->name);
        $this->assertSame('My EMA Cross 2', $action->execute($house, $user)->name);
        $this->assertSame('My EMA Cross 3', $action->execute($house, $user)->name);
    }

    public function test_clone_rejects_an_unsupported_family(): void
    {
        $this->expectException(HttpException::class);

        $house = $this->houseEntry('Iron Condor', ['family' => ExecutionFamily::OptionsMultileg->value]);
        app(CloneLibraryStrategyAction::class)->execute($house, User::factory()->create());
    }

    public function test_clone_rejects_a_non_house_strategy(): void
    {
        $this->expectException(HttpException::class);

        $user = User::factory()->create();
        $owned = StrategyDefinition::create([
            'created_by' => $user->id, 'name' => 'Mine', 'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm5', 'style' => Style::Intraday, 'status' => StrategyStatus::Encoded,
            'ruleset' => [], 'metadata_json' => ['library' => ['schema_version' => 1, 'family' => 'systematic_single', 'category' => 'X', 'difficulty' => 'beginner', 'overview' => ['summary' => 'z']]],
        ]);

        app(CloneLibraryStrategyAction::class)->execute($owned, $user);
    }

    public function test_detail_clone_button_creates_a_clone_and_redirects(): void
    {
        $this->actingAs($user = User::factory()->create());
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'instrument_scope' => ['NODATA'], // Reference tier — still cloneable
            'ruleset' => $this->systematicRuleset(),
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Clone into Strategy Lab')
            ->call('cloneStrategy')
            ->assertRedirect();

        $clone = StrategyDefinition::where('created_by', $user->id)->first();
        $this->assertNotNull($clone);
        $this->assertSame($house->id, $clone->cloned_from_id);
    }

    public function test_sequential_clone_redirects_into_the_builder(): void
    {
        $this->actingAs($user = User::factory()->create());
        $house = $this->houseEntry('Momentum', ['family' => ExecutionFamily::SequentialProcess->value], [
            'process_json' => [
                'direction' => 'bull', 'instrument' => 'NIFTY', 'timeframe' => 'm5', 'indicators' => [],
                'steps' => [
                    ['kind' => 'enter_when', 'condition' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'open']]], 'risk' => null, 'anchor' => null],
                    ['kind' => 'exit', 'condition' => null, 'risk' => ['target' => ['r_multiple' => 2.0]], 'anchor' => null],
                ],
                'reset' => null, 'timeout_bars' => null, 'glossary' => [],
            ],
        ]);

        $component = Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->call('cloneStrategy');

        // A Process clone lands in the Strategy Builder pre-loaded (03 §5), not on the Detail page.
        $clone = StrategyDefinition::where('created_by', $user->id)->firstOrFail();
        $component->assertRedirect(route('lab.build', ['strategy' => $clone->id]));
    }

    public function test_systematic_clone_redirects_to_the_lab_detail(): void
    {
        $this->actingAs($user = User::factory()->create());
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'instrument_scope' => ['NODATA'], // Reference tier — still cloneable
            'ruleset' => $this->systematicRuleset(),
        ]);

        $component = Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->call('cloneStrategy');

        $clone = StrategyDefinition::where('created_by', $user->id)->firstOrFail();
        $component->assertRedirect(route('lab.strategy', ['strategy' => $clone->id]));
    }

    public function test_encyclopedia_detail_has_no_clone_button(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('Iron Condor', ['family' => ExecutionFamily::OptionsMultileg->value]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertDontSee('Clone into Strategy Lab')
            ->assertSee('Not yet runnable in Lab');
    }

    public function test_detail_renders_method_risk_and_expectation_sections(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('Rich Strategy', [
            'family' => ExecutionFamily::SystematicSingle->value,
            'method' => ['setup_rules' => ['Trend is aligned'], 'entry_rules' => ['long' => ['Cross above the fast EMA']]],
            'risk' => ['stop_loss' => 'Below the swing low', 'target' => '1:2 reward'],
            'expectation' => ['when_it_shines' => 'On a clean trend day.', 'common_mistakes' => ['Chasing late']],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Method')
            ->assertSee('Cross above the fast EMA')
            ->assertSee('Risk & Management')
            ->assertSee('Below the swing low')
            ->assertSee('What to expect')
            ->assertSee('Chasing late');
    }

    public function test_detail_shows_engine_rules_for_a_ruleset_strategy(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'ruleset' => $this->systematicRuleset(),
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('How TradeGenome runs this')
            ->assertSee('ema20');
    }

    public function test_detail_shows_engine_sequence_for_a_process_strategy(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('Momentum', ['family' => ExecutionFamily::SequentialProcess->value], [
            'process_json' => [
                'direction' => 'bull', 'instrument' => 'NIFTY', 'timeframe' => 'm5', 'indicators' => [],
                'steps' => [
                    ['kind' => 'enter_when', 'condition' => ['all' => [['left' => 'close', 'op' => 'gt', 'right' => 'open']]], 'risk' => null, 'anchor' => null],
                    ['kind' => 'exit', 'condition' => null, 'risk' => ['target' => ['r_multiple' => 2.0]], 'anchor' => null],
                ],
                'reset' => null, 'timeout_bars' => null, 'glossary' => [],
            ],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('How TradeGenome runs this')
            ->assertSee('Enter when');
    }

    public function test_encyclopedia_detail_hides_the_engine_panel(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('Iron Condor', ['family' => ExecutionFamily::OptionsMultileg->value]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertDontSee('How TradeGenome runs this');
    }

    /** Force every entry to resolve Deployable so evidence rendering can be tested without warehouse data. */
    private function stubDeployableResolver(): void
    {
        $this->app->bind(CapabilityResolver::class, fn () => new class extends CapabilityResolver
        {
            public function __construct() {}

            public function resolve(StrategyDefinition $strategy): LibraryTier
            {
                return LibraryTier::Deployable;
            }
        });
    }

    private function reference(StrategyDefinition $s, int $trades): ReferenceBacktest
    {
        return ReferenceBacktest::create([
            'strategy_definition_id' => $s->id, 'instrument' => 'NIFTY', 'granularity' => 'm5',
            'window_from' => '2026-01-01', 'window_to' => '2026-06-30', 'candles_count' => 4000,
            'trades' => $trades,
            'metrics' => ['win_rate' => 0.6, 'profit_factor' => 1.4, 'max_drawdown_pct' => 8.1, 'net_return_pct' => 12.0, 'expectancy_pct' => 0.2],
            'engine_version' => 'mode-a-v1', 'computed_at' => now(),
        ]);
    }

    public function test_reference_backtest_verification_gate(): void
    {
        $s = $this->houseEntry('X', ['family' => ExecutionFamily::SystematicSingle->value]);
        $ref = $this->reference($s, 30);

        $this->assertTrue($ref->isVerified(30));   // at the gate
        $this->assertFalse($ref->isVerified(31));  // below the gate
    }

    public function test_catalog_surfaces_a_verified_reference_for_a_deployable_entry(): void
    {
        $this->stubDeployableResolver();
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value]);
        $this->reference($house, 50);

        $entry = app(CatalogQuery::class)->find($house->fresh());

        $this->assertNotNull($entry->reference);
        $this->assertTrue($entry->verified);
    }

    public function test_reference_below_the_gate_is_present_but_not_verified(): void
    {
        $this->stubDeployableResolver();
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value]);
        $this->reference($house, 5);

        $entry = app(CatalogQuery::class)->find($house->fresh());

        $this->assertNotNull($entry->reference);
        $this->assertFalse($entry->verified);
    }

    public function test_reference_is_not_surfaced_for_a_non_deployable_entry(): void
    {
        // Real resolver: systematic + a data-less instrument resolves to Reference, not Deployable.
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'instrument_scope' => ['NODATA'],
            'ruleset' => $this->systematicRuleset(),
        ]);
        $this->reference($house, 50);

        $entry = app(CatalogQuery::class)->find($house->fresh());

        $this->assertSame(LibraryTier::Reference, $entry->tier);
        $this->assertNull($entry->reference); // numbers never surface below Deployable (ADR-004)
        $this->assertFalse($entry->verified);
    }

    public function test_detail_renders_the_evidence_block_when_verified(): void
    {
        $this->stubDeployableResolver();
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'ruleset' => $this->systematicRuleset(),
        ]);
        $this->reference($house, 50);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Reference backtest')
            ->assertSee('Verified')
            ->assertSee('candles');
    }

    public function test_detail_shows_insufficient_sample_copy_below_the_gate(): void
    {
        $this->stubDeployableResolver();
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('EMA Cross', ['family' => ExecutionFamily::SystematicSingle->value], [
            'ruleset' => $this->systematicRuleset(),
        ]);
        $this->reference($house, 5);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Reference backtest')
            ->assertSee('Not enough trades')
            ->assertDontSee('Win rate');
    }

    public function test_setup_diagram_geometry_scales_price_to_pixels(): void
    {
        $diagram = \App\Domain\Validation\Library\DTOs\SetupDiagram::fromIllustration([
            'candles' => [
                ['o' => 100, 'h' => 110, 'l' => 98, 'c' => 108, 'label' => 'mother'],
                ['o' => 106, 'h' => 108, 'l' => 102, 'c' => 104, 'label' => 'inside'],
            ],
            'levels' => [['kind' => 'entry', 'price' => 110, 'text' => 'Enter']],
        ]);

        $this->assertNotNull($diagram);
        $this->assertCount(2, $diagram->candles);
        $this->assertCount(1, $diagram->levels);
        // Higher price → smaller y (SVG origin top-left): the first candle's high sits above its low.
        $this->assertLessThan($diagram->candles[0]['wickBottom'], $diagram->candles[0]['wickTop']);
        $this->assertTrue($diagram->candles[0]['up']);       // 108 close > 100 open
        $this->assertFalse($diagram->candles[1]['up']);      // 104 close < 106 open
    }

    public function test_setup_diagram_is_null_without_candles_or_lines(): void
    {
        $this->assertNull(\App\Domain\Validation\Library\DTOs\SetupDiagram::fromIllustration([]));
        $this->assertNull(\App\Domain\Validation\Library\DTOs\SetupDiagram::fromIllustration(['candles' => [], 'lines' => []]));
    }

    public function test_setup_diagram_builds_line_series_for_a_crossover(): void
    {
        $diagram = \App\Domain\Validation\Library\DTOs\SetupDiagram::fromIllustration([
            'lines' => [
                ['name' => 'EMA 20', 'color' => 'fast', 'points' => [100, 102, 104, 106]],
                ['name' => 'EMA 50', 'color' => 'slow', 'points' => [103, 103, 103, 104]],
            ],
            'levels' => [['kind' => 'entry', 'price' => 103, 'text' => 'Enter']],
        ]);

        $this->assertNotNull($diagram);
        $this->assertCount(2, $diagram->lines);
        $this->assertSame('EMA 20', $diagram->lines[0]['name']);
        // "points" is a ready-to-draw SVG polyline attribute: "x,y x,y …" with one pair per point.
        $this->assertCount(4, explode(' ', $diagram->lines[0]['points']));
        $this->assertMatchesRegularExpression('/^[\d., ]+$/', $diagram->lines[0]['points']);
    }

    public function test_detail_renders_the_setup_diagram_when_present(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('Inside Bar', ['family' => ExecutionFamily::SequentialProcess->value,
            'illustration' => [
                'candles' => [['o' => 104, 'h' => 112, 'l' => 102, 'c' => 110, 'label' => 'mother']],
                'levels' => [['kind' => 'entry', 'price' => 112, 'text' => 'Enter — break of mother high']],
            ],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Learn this strategy')   // the diagram now lives in the combined media hub
            ->assertSeeHtml('<svg')
            ->assertSee('break of mother high');
    }

    public function test_detail_hides_the_diagram_when_absent(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('No Diagram', ['family' => ExecutionFamily::SystematicSingle->value]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertDontSee('Learn this strategy');   // no diagram and no assets → no media hub
    }

    public function test_related_strategies_link_to_their_library_entries(): void
    {
        $this->actingAs(User::factory()->create());
        $target = $this->houseEntry('Target Strat', ['family' => ExecutionFamily::SystematicSingle->value]);
        $source = $this->houseEntry('Source Strat', [
            'family' => ExecutionFamily::SystematicSingle->value,
            'relationships' => ['similar' => ['Target Strat', 'Unseeded Strat']],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $source])
            ->assertSeeHtml('href="'.route('library.strategy', $target->id).'"') // seeded → linked
            ->assertSee('Unseeded Strat');                                        // unseeded → plain text
    }

    public function test_oscillator_diagram_builds_rsi_curve_and_bands(): void
    {
        $d = \App\Domain\Validation\Library\DTOs\OscillatorDiagram::fromIllustration([
            'type' => 'oscillator',
            'rsi' => [45, 30, 25, 35, 60, 72],
            'bands' => [['level' => 70, 'kind' => 'stop', 'text' => 'Overbought'], ['level' => 30, 'kind' => 'entry', 'text' => 'Oversold']],
        ]);

        $this->assertNotNull($d);
        $this->assertCount(6, explode(' ', $d->line));
        $this->assertCount(2, $d->bands);
        // 0–100 axis: the 70 band sits above (smaller y) the 30 band.
        $this->assertLessThan($d->bands[1]['y'], $d->bands[0]['y']);
    }

    public function test_payoff_diagram_builds_curve_zero_line_and_profit_zone(): void
    {
        $d = \App\Domain\Validation\Library\DTOs\PayoffDiagram::fromIllustration([
            'type' => 'payoff',
            'payoff' => [-70, -70, 0, 55, 55, 0, -70, -70],
            'zone' => ['from' => 2, 'to' => 5],
            'labels' => [['atFrac' => 0.5, 'kind' => 'target', 'text' => 'Max profit']],
        ]);

        $this->assertNotNull($d);
        $this->assertCount(8, explode(' ', $d->line));
        $this->assertNotNull($d->profitZone);
        $this->assertGreaterThan(0, $d->profitZone['width']);
        $this->assertCount(1, $d->labels);
    }

    public function test_detail_dispatches_the_oscillator_renderer(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('RSI Demo', ['family' => ExecutionFamily::SystematicSingle->value,
            'illustration' => ['type' => 'oscillator', 'rsi' => [40, 28, 34, 62, 72], 'bands' => [['level' => 30, 'kind' => 'entry', 'text' => 'Oversold — enter']]],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Learn this strategy')
            ->assertSee('Oversold — enter')
            ->assertSeeHtml('<polyline');
    }

    public function test_detail_dispatches_the_payoff_renderer(): void
    {
        $this->actingAs(User::factory()->create());
        $house = $this->houseEntry('Condor Demo', ['family' => ExecutionFamily::OptionsMultileg->value,
            'illustration' => ['type' => 'payoff', 'payoff' => [-70, 0, 55, 0, -70], 'zone' => ['from' => 1, 'to' => 3], 'labels' => [['atFrac' => 0.5, 'kind' => 'target', 'text' => 'Max profit']]],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $house])
            ->assertSee('Learn this strategy')
            ->assertSee('Max profit')
            ->assertSeeHtml('<polyline');
    }

    public function test_detail_404s_for_a_user_owned_strategy(): void
    {
        $this->actingAs($user = User::factory()->create());
        $userStrategy = StrategyDefinition::create([
            'created_by' => $user->id, 'name' => 'Mine', 'instrument_scope' => ['NIFTY'],
            'timeframe' => 'm5', 'style' => Style::Intraday, 'status' => StrategyStatus::Encoded,
            'ruleset' => [], 'metadata_json' => ['library' => ['schema_version' => 1, 'family' => 'systematic_single', 'category' => 'X', 'difficulty' => 'beginner', 'overview' => ['summary' => 'z']]],
        ]);

        Livewire::test(StrategyLibraryDetail::class, ['strategy' => $userStrategy])
            ->assertStatus(404);
    }
}
