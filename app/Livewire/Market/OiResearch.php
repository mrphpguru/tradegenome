<?php

namespace App\Livewire\Market;

use App\Domain\MarketData\Services\CommentaryValidation;
use App\Domain\MarketData\Services\IntelligenceScorecard;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * MD-3 Phase 4D — Research Scorecard. TradeGenome's report card: commentary / pattern /
 * alert / market-structure accuracy → a transparent Intelligence Score, confidence
 * calibration, and trend. Answers "can the market interpretation be trusted?".
 */
#[Layout('layouts.terminal')]
class OiResearch extends Component
{
    #[Url]
    public string $instrument = '';

    public function setInstrument(string $i): void
    {
        $this->instrument = $i;
    }

    public function exportCsv(CommentaryValidation $validation)
    {
        $instruments = $this->instrument
            ? [$this->instrument]
            : collect(config('marketdata.capture.underlyings', []))->pluck('name')->all();

        $rows = [['Instrument', 'Date', 'Time', 'Commentary', 'Confidence', 'Expectation', 'Ret30%', 'RetClose%', 'Result']];
        foreach ($instruments as $i) {
            foreach ($validation->series($i) as $o) {
                $rows[] = [$i, $o->date, $o->time, $o->headline, $o->confidence, $o->expectation, $o->ret30, $o->retClose, $o->result];
            }
        }

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, 'tradegenome-research-'.now()->format('Ymd-His').'.csv');
    }

    public function render(IntelligenceScorecard $scorecard)
    {
        $instruments = collect(config('marketdata.capture.underlyings', []))->pluck('name');

        return view('livewire.market.oi-research', [
            'instruments' => $instruments,
            'card' => $scorecard->build($this->instrument ?: null),
        ]);
    }
}
