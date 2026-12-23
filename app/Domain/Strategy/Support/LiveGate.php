<?php

namespace App\Domain\Strategy\Support;

/**
 * THE gate from paper to live (config/strategy_stages.json › live_gate), the same for every market and strategy.
 */
final class LiveGate
{
    private static ?array $gate = null;

    /** @return array{min_paper_trades: int, paper_close_to_backtest: bool, grades: list<string>, then?: string} */
    public static function get(): array
    {
        return self::$gate ??= json_decode((string) file_get_contents(base_path('config/strategy_stages.json')), true, 512, JSON_THROW_ON_ERROR)['live_gate'];
    }

    /** @return list<string> the gate in plain words, one line per condition */
    public static function lines(): array
    {
        $g = self::get();
        $grades = $g['grades'];
        $last = array_pop($grades);

        return array_values(array_filter([
            $g['min_paper_trades'].' trades on paper',
            $g['paper_close_to_backtest'] ? 'the paper result is close to the backtest' : null,
            $last === null ? null : 'grade '.($grades === [] ? $last : implode(', ', $grades).' or '.$last),
        ]));
    }
}
