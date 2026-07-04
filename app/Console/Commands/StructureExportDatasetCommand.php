<?php

namespace App\Console\Commands;

use App\Domain\MarketData\Structure\Models\FactReview;
use App\Domain\MarketData\Structure\Models\StructureFact;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Exports the reviewed facts as the canonical validation dataset (docs/smc-engine-clasic/37, Validation
 * Lab Priority 6). Each entry pairs a human verdict with the full fact envelope, so the export is the
 * regression suite every future detector version is scored against. Engine-agnostic (filter by
 * --engine); Price Structure is the first through it.
 *
 *   php artisan structure:export-dataset
 *   php artisan structure:export-dataset --verdict=correct --out=datasets/price_structure_v1.json
 */
class StructureExportDatasetCommand extends Command
{
    protected $signature = 'structure:export-dataset {--engine=price_structure} {--verdict=} {--out=}';

    protected $description = 'Export reviewed facts + verdicts as the canonical validation dataset (regression suite).';

    public function handle(): int
    {
        $reviews = FactReview::query()
            ->where('engine', $this->option('engine'))
            ->when($this->option('verdict'), fn ($q) => $q->where('verdict', $this->option('verdict')))
            ->orderBy('symbol')->orderBy('timeframe')->orderBy('fact_type')
            ->get();

        if ($reviews->isEmpty()) {
            $this->warn('No reviewed facts to export yet. Review some in the Validation Lab first.');

            return self::SUCCESS;
        }

        $facts = StructureFact::query()->whereIn('fact_id', $reviews->pluck('fact_id'))->get()->keyBy('fact_id');

        $entries = $reviews->map(function (FactReview $r) use ($facts) {
            $f = $facts->get($r->fact_id);

            return [
                'fact_id' => $r->fact_id,
                'engine' => $r->engine,
                'verdict' => $r->verdict,
                'comment' => $r->comment,
                'symbol' => $r->symbol,
                'timeframe' => $r->timeframe,
                'fact_type' => $r->fact_type,
                'detector_version' => $r->detector_version,
                'params_version' => $r->params_version,
                'formed_at' => ['index' => $f?->formed_at_index, 'ts' => optional($f?->formed_at_ts)->toDateTimeString()],
                'confirmed_at' => ['index' => $f?->confirmed_at_index, 'ts' => optional($f?->confirmed_at_ts)->toDateTimeString()],
                'direction' => $f?->direction?->value,
                'price_ref' => $f?->price_ref,
                'attributes' => $f?->attributes,
                'reviewed_at' => $r->reviewed_at->toDateTimeString(),
            ];
        })->values();

        $payload = json_encode([
            'engine' => $this->option('engine'),
            'exported_at' => now()->toDateTimeString(),
            'count' => $entries->count(),
            'entries' => $entries,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        $out = $this->option('out') ?: 'datasets/'.$this->option('engine').'_'.now()->format('Ymd_His').'.json';
        Storage::disk('local')->put($out, $payload);

        $this->info("Exported {$entries->count()} reviewed facts → storage/app/{$out}");
        $this->table(['Verdict', 'Count'], $reviews->groupBy('verdict')->map(fn ($g, $v) => [$v, $g->count()])->values());

        return self::SUCCESS;
    }
}
