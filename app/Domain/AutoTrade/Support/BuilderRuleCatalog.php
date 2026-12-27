<?php

namespace App\Domain\AutoTrade\Support;

use App\Domain\Strategy\Enums\StrategyStage;
use App\Domain\Strategy\Models\StrategyStageChange;
use App\Domain\Strategy\Support\LiveGate;
use App\Domain\Strategy\Support\PaperRecord;
use App\Domain\StrategyCompiler\Blocks\OpenFor;

/**
 * The owner's own rules from the strategy builder that run on paper with option or future legs on NSE and MCX (doc 115):
 * what the Auto trade page can switch to One-click beside Sentinel's strategies (owner 27 Dec 2026: "settings page for
 * auto trade … must be used to control everything"). One id per rule version, so a changed rule starts at Off again.
 */
final class BuilderRuleCatalog
{
    public const PREFIX = 'rule-';

    public const WALLET = 'INR';

    private ?array $rules = null;

    public static function owns(string $id): bool
    {
        return str_starts_with($id, self::PREFIX);
    }

    /** @return array<string, array{name: string, markets: array<string, string>, paper_trades: array<string, int>, overnight: bool}> */
    public function rules(): array
    {
        if ($this->rules !== null) {
            return $this->rules;
        }
        $out = [];
        $latest = StrategyStageChange::with('version')
            ->whereIn('id', StrategyStageChange::selectRaw('max(id)')->groupBy('strategy_version_id', 'market'))
            ->orderBy('id')->get();
        foreach ($latest as $c) {
            $ir = $c->version?->ir;
            if ($c->stage !== StrategyStage::Paper || empty($ir['position']['legs'])) {
                continue;
            }
            $id = self::PREFIX.$c->strategy_version_id;
            $out[$id] ??= ['name' => (string) ($ir['name'] ?? $id), 'markets' => [], 'paper_trades' => [], 'overnight' => ! OpenFor::closesByClock($ir)];
            $out[$id]['markets'][$c->market] = strtoupper($c->market);
            $out[$id]['paper_trades'][$c->market] = (int) (PaperRecord::read($c->strategy_version_id, $c->market)['summary']['trades'] ?? 0);
        }

        return $this->rules = $out;
    }

    public function has(string $id, string $market): bool
    {
        return isset($this->rules()[$id]['markets'][$market]);
    }

    /** Why this rule cannot go to One-click yet, or null. The rest of the gate is Sentinel's check before every order. */
    public function whyNotAutomatable(string $id, string $market, string $wallet): ?string
    {
        if (! $this->has($id, $market)) {
            return 'not on paper on this market';
        }
        if ($wallet !== self::WALLET) {
            return 'NSE and MCX trade in rupees only';
        }
        if ($this->rules()[$id]['overnight']) {  // the leg trader's stops and checks for a night, a holiday and the expiry are not built (docs/TODO.md L1 to L6)
            return 'it has no closing time, so a trade can stay open overnight. Real orders for that are still being built';
        }
        $n = $this->rules()[$id]['paper_trades'][$market];
        $need = (int) LiveGate::get()['min_paper_trades'];

        return $n < $need ? $n.' of '.$need.' paper trades done' : null;
    }
}
