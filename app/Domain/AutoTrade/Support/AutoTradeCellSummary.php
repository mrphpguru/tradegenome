<?php

namespace App\Domain\AutoTrade\Support;

/**
 * One strategy × market × wallet's trade in plain words (owner 27 Nov 2026: "as a trader, what do I want to see while
 * doing settings"; "UI must be easy and understandable"). Built from the values on screen, saved or not, so it changes
 * as the trader types. Facts only: what Sentinel will do, how big, and what it skips.
 */
final class AutoTradeCellSummary
{
    /**
     * @param  array<string, mixed>  $v  the cell's rules and size in force on screen
     * @param  array<string, mixed>  $account  the account limits in force
     * @return array{Trade: string, Skips: string, Then: string} three short lines, read at a glance
     */
    public function sentence(array $v, string $strategy, string $marketLabel, string $unit, string $wallet, array $account, string $mode): array
    {
        $cur = $wallet === 'INR' ? '₹' : '$';
        $maxPct = (string) ($account['max_risk_pct'] ?? '0');
        $riskText = ($v['risk_by'] ?? 'pct') === 'money'
            ? $cur.number_format((float) ($v['risk_money'] ?? 0), $wallet === 'INR' ? 0 : 2).' (at most '.$maxPct.' % of the wallet)'
            : $this->min((string) ($v['risk_pct'] ?? '0'), $maxPct).' % of the wallet';
        $qty = rtrim(rtrim((string) ($v['size_qty'] ?? '0'), '0'), '.') ?: '0';
        $size = match ($v['size_method'] ?? 'risk') {
            'fixed' => 'always '.$qty.' '.$unit.' · skipped if that risks over '.$maxPct.' % of the wallet',
            'fixed_capped' => $qty.' '.$unit.' · less when the SL is far · risk at most '.$riskText,
            default => 'quantity from the SL · risk '.$riskText,
        };
        $do = match ($mode) {
            'one_click' => 'You press Place + PIN',
            'auto' => 'Placed with no question',
            default => 'Automation OFF (this is what it would do)',
        };

        $skips = [];
        $sessions = (array) ($v['sessions'] ?? []);
        if (count($sessions) < 3) {
            $skips[] = 'outside '.($sessions === [] ? 'every session' : implode(' / ', array_map(fn ($x) => ['asia' => 'Asia', 'london' => 'London', 'new_york' => 'New York'][$x] ?? $x, $sessions)));
        }
        if (($v['news_level'] ?? 'off') !== 'off' && (int) ($v['news_min'] ?? 0) > 0) {
            $skips[] = '±'.(int) $v['news_min'].' min of tier-1 news';
        }
        if (($v['chase_level'] ?? 'off') !== 'off') {
            $skips[] = 'price '.$v['chase_r'].' R past entry';
        }
        if (($v['rr_level'] ?? 'off') !== 'off' && (float) ($v['min_rr'] ?? 0) > 0) {
            $skips[] = 'R:R under '.$v['min_rr'];
        }
        $skips[] = 'over '.(int) ($v['max_trades_day'] ?? 0).' trades a day';
        $skips[] = 'after −'.ltrim((string) ($v['daily_loss_r'] ?? '0'), '-').' R today';

        $after = ['SL '.(($v['sl_mode'] ?? 'rule') === 'structure' ? 'at structure' : 'from the rule')];
        $target = (string) ($v['target_r'] ?? '0');
        $after[] = (float) $target > 0 ? 'target '.$target.' R'.(($v['book_half'] ?? 'no') === 'yes' ? ' (book half there)' : '') : 'no fixed target';
        $trail = ['a' => 'trail A · rule', 'b' => 'trail B · R-steps', 'c' => 'trail C · 15M candle', 'd' => 'trail D · 1 R behind best', 'none' => 'no trail'];
        $after[] = $trail[$v['trail'] ?? 'none'] ?? 'no trail';
        if ((int) ($v['time_stop_min'] ?? 0) > 0) {
            $after[] = 'exit after '.(int) $v['time_stop_min'].' min unless +'.$v['time_stop_r'].' R';
        }

        return [
            'Trade' => $do.' · '.$size.' · '.$wallet.' wallet',
            'Skips' => ucfirst(implode(' · ', $skips)),
            'Then' => ucfirst(implode(' · ', $after)),
        ];
    }

    private function min(string $a, string $b): string
    {
        return bccomp($a, $b, 6) <= 0 ? $a : $b;
    }
}
