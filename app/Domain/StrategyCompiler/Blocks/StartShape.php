<?php

namespace App\Domain\StrategyCompiler\Blocks;

use App\Domain\MarketData\Sessions\SessionCatalog;

/**
 * An AI draft in the builder's own shape (owner 28 Dec 2026: "every strategy must fall under one" start; "do not write for this
 * video only, it must be global"). The step builder's screen 2 holds ONE start (at a time / session, an indicator, a price
 * action piece) plus "only if" checks and "which way". AI drafts often write the same idea as several steps; the shapes here
 * are turned into that one start, with plain words of what was read:
 *   - a clock window that means a catalog session becomes that session, or its first N minutes (SessionCatalog::matchWindow);
 *   - a range (box on a session, or Mark levels) then a sweep / break of it [then a confirming candle] becomes
 *     Price action › Level › sweep / break of today's session (or the marked levels); the sweep's own close back inside
 *     is the rejection candle, a further "next candle closes the trade's way" is said as not held.
 * A rule that refers to the range's own sides (a target at its far side) is left as it is: the level start has no such output.
 */
final class StartShape
{
    /**
     * A confirming candle step as Only-if lines on the start's own candle: a shape the library knows (rejection, engulfing,
     * strong, inside then a break) in the trade's direction, or "closes the trade's way" = a red candle for a sell, a green
     * one for a buy. Null for anything else.
     *
     * @return array{checks: list<array{side: string, check: array}>, said: string}|null
     */
    private static function confirmCheck(array $step): ?array
    {
        $p = $step['params'] ?? [];
        $tf = ($step['block'] ?? '') === 'candle' ? (($p['tfs'] ?? [])[0] ?? null) : ($p['tf'] ?? null);
        $kind = ($step['block'] ?? '') === 'candle_shape' ? ($p['what'] ?? '') : (($step['block'] ?? '') === 'candle' ? ($p['pattern'] ?? '') : '');
        if ($tf === null) {
            return null;
        }
        if (in_array($kind, ['rejection', 'engulfing', 'strong', 'inside_break', 'bald'], true)) {
            return ['checks' => [['side' => 'any', 'check' => ['block' => 'candle_side', 'params' => ['tf' => $tf, 'what' => $kind, 'side' => 'with_direction']]]],
                'said' => "The confirming candle is a check on the start's own candle: a {$kind} candle the trade's way."];
        }
        if ($kind === 'close_with_direction') {
            return ['checks' => [['side' => 'long', 'check' => ['block' => 'candle_colour', 'params' => ['tf' => $tf, 'colour' => 'green']]],
                ['side' => 'short', 'check' => ['block' => 'candle_colour', 'params' => ['tf' => $tf, 'colour' => 'red']]]],
                'said' => "The confirming candle is a check on the start's own candle: it closes the trade's way (red for a sell, green for a buy)."];
        }

        return null;
    }

    /** Lines added to the Buy-if / Sell-if / Trade-if boxes, one box per side (a box that exists gets the line). */
    private static function addCheck(array $ways, array $checks): array
    {
        foreach ($checks as $c) {
            $k = collect($ways)->search(fn ($w) => ($w['side'] ?? 'any') === $c['side']);
            if ($k === false) {
                $ways[] = ['side' => $c['side'], 'all' => [$c['check']]];
            } else {
                $ways[$k]['all'][] = $c['check'];
            }
        }

        return $ways;
    }

    /**
     * Screens 3 (Which way) and 4 (How much) from the video (owner 29 Dec 2026: "fill the step 3 and 4"): what the rule's way
     * and checks are, with the video times the AI gave ($marks: ir path -> "m:ss"), and the size the video states (crypto:
     * config/perp_rules.json via PerpRules) or the builder's default, said as our choice.
     *
     * @return array{ir: array, way: list<string>, size: list<string>}
     */
    public static function waySize(array $ir, array $marks, ?array $money): array
    {
        $vocab = app(Vocabulary::class)->all()['blocks'];
        $at = fn (string $path) => isset($marks[$path]) && $marks[$path] ? ' ('.$marks[$path].')' : '';
        $way = [];
        $start = $ir['setup'][0] ?? null;
        if (($ir['side'] ?? 'both') === 'both' && ($ir['direction_from'] ?? null) === ($start['id'] ?? false)) {
            $way[] = 'With the signal: buy or sell as the start says'.$at('setup[0]').'.';
        } elseif (in_array($ir['side'] ?? '', ['long', 'short'], true)) {
            $way[] = ($ir['side'] === 'long' ? 'Buy only' : 'Sell only').$at('side').'.';
        }
        foreach ($ir['ways'] ?? [] as $i => $w) {
            foreach ($w['all'] ?? [] as $j => $c) {
                $label = $vocab[$c['block'] ?? '']['label'] ?? ($c['block'] ?? '?');
                $side = ['long' => 'Buy if', 'short' => 'Sell if'][$w['side'] ?? 'any'] ?? 'Only if';
                $t = $at("ways[{$i}].all[{$j}]") ?: $at("ways[{$j}]") ?: ($j === 0 ? $at("ways[{$i}]") : '');  // the AI writes either path
                $way[] = "{$side}: {$label}{$t}.";
            }
        }
        $way = array_values(array_unique($way));
        $size = [];
        if ((MarketPacks::ofMarket($ir['market'] ?? null)['pack']['id'] ?? null) === 'crypto') {
            $wallet = strtoupper((string) ($money['currency'] ?? '')) === 'INR' ? 'inr' : (strtoupper((string) ($money['currency'] ?? '')) === 'USD' ? 'usdt' : null);
            $m = PerpRules::defaults($wallet);
            $t = isset($money['at']) && $money['at'] ? ' ('.$money['at'].')' : '';
            if (($money['risk_pct'] ?? null) !== null) {
                $m['size'] = ['mode' => 'pct', 'value' => (float) $money['risk_pct']];
                $size[] = 'From the video: risk '.rtrim(rtrim(number_format((float) $money['risk_pct'], 2), '0'), '.').'% of the account per trade'.$t.'.';
            } elseif (($money['risk_amount'] ?? null) !== null) {
                $m['size'] = ['mode' => 'fixed', 'value' => (float) $money['risk_amount']];
                $size[] = 'From the video: risk '.(PerpRules::wallet($m['wallet'])['symbol'] ?? '').$money['risk_amount'].' per trade'.$t.'.';
            }
            if (($money['leverage'] ?? null) !== null) {
                $m['leverage'] = (int) $money['leverage'] == $money['leverage'] ? (int) $money['leverage'] : (float) $money['leverage'];
                $size[] = 'From the video: '.rtrim(rtrim(number_format((float) $money['leverage'], 1), '0'), '.').'× leverage'.$t.'.';
            }
            if (($bad = PerpRules::errors($m)) === []) {
                $ir['money'] = $m;
            } else {
                $size[] = "The builder can't take the video's size as it is (".implode('; ', $bad).'): its default is kept (our choice).';
            }
            if ($size !== [] && ($wallet === null || ($money['leverage'] ?? null) === null)) {
                $size[] = 'The video does not say '.implode(' or ', array_filter([$wallet === null ? 'the wallet' : null, ($money['leverage'] ?? null) === null ? 'the leverage' : null]))
                    .': '.implode(', ', array_filter([$wallet === null ? (PerpRules::wallet($m['wallet'])['name'] ?? '') : null, ($money['leverage'] ?? null) === null ? $m['leverage'].'× leverage' : null])).' (our choice).';
            }
            if ($size === []) {
                $w = PerpRules::wallet($m['wallet']);
                $size[] = "The video gives no size or risk: the builder's default, {$w['symbol']}".$m['size']['value'].' at risk a trade, '.$m['leverage'].'× leverage (our choice).';
            }
        }

        return ['ir' => $ir, 'way' => $way, 'size' => $size];
    }

    /**
     * Screen 5 (Exit) from the video (owner 29 Dec 2026: "next left screen"): the stop, the target, every manage / time exit and
     * the day's brakes in the rule sheet's own words, each with the video time the AI gave; a part the video does not give is
     * said as our choice.
     *
     * @return list<string>
     */
    public static function exitSaid(array $ir, array $marks): array
    {
        $lines = app(IrRenderer::class)->lines($ir);
        $at = fn (string $path) => isset($marks[$path]) && $marks[$path] ? ' ('.$marks[$path].')' : ' (our choice: the video does not say)';
        $out = [];
        $n = ['manage' => 0, 'exit' => 0];
        foreach ($lines as $l) {
            if (in_array($l['part'], ['stop', 'target'], true)) {
                $out[] = $l['label'].$at($l['part']).': '.$l['text'];
            } elseif (in_array($l['part'], ['manage', 'exit'], true)) {
                $k = $n[$l['part']]++;
                $out[] = $l['label'].$at("{$l['part']}[{$k}]").': '.$l['text'];
            }
        }
        $max = (int) ($ir['max_trades_per_day'] ?? 1);
        $out[] = 'At most '.$max.' '.($max === 1 ? 'trade' : 'trades').' a day'.(isset($marks['max_trades_per_day']) ? ' ('.$marks['max_trades_per_day'].')' : '').'.';
        foreach ($ir['day_limits'] ?? [] as $k => $v) {
            $n = is_int($v) ? $v : 0;
            $said = match ($k) {
                'max_losses' => 'stop after '.$n.' '.($n === 1 ? 'loss' : 'losses'),
                'max_wins' => 'stop after '.$n.' '.($n === 1 ? 'win' : 'wins'),
                'max_loss_r' => 'stop once the day has lost '.(is_numeric($v) ? $v + 0 : $v).' × the risk of one trade',
                'max_consecutive_losses' => 'stop after '.$n.' losses in a row',
                'wait_after_stop_min' => 'wait '.$n.' minutes after a stop-out',
                default => str_replace('_', ' ', $k),
            };
            $out[] = 'Day brake: '.$said.(isset($marks['day_limits.'.$k]) ? ' ('.$marks['day_limits.'.$k].')' : '').'.';
        }

        return $out;
    }

    /** @return array{ir: array, said: list<string>, cannot: list<string>}|null */
    public static function convert(array $ir): ?array
    {
        $said = $cannot = [];
        $tz = (string) ($ir['tz'] ?? 'UTC');
        $setup = $ir['setup'] ?? [];
        $clock = $setup[0]['window'] ?? null;  // the range's own clock times, kept for a range that is no whole session
        foreach ($setup as $k => $s) {  // clock windows that mean a catalog session (THUMB RULE SC-1 R17)
            $w = $s['window'] ?? null;
            if (isset($w['from'], $w['to']) && ($m = SessionCatalog::matchWindow($w['from'], $w['to'], $tz, $ir['market'] ?? null)) !== null) {
                $setup[$k]['window'] = $m;
                $said[$k] = "{$w['from']}–{$w['to']} in the video is ".SessionCatalog::words($m, $tz).' in the session list.';
            }
        }
        if (count($setup) >= 2 && ($setup[0]['block'] ?? '') === 'marks' && ($setup[1]['block'] ?? '') === 'level') {
            // "mark these levels" then a level start on them: the level start's own items say it (one start)
            $setup[1]['params']['items'] = array_values(array_unique([...($setup[1]['params']['items'] ?? []), ...($setup[0]['params']['items'] ?? [])]));
            array_shift($setup);
            $dropped = 1;
            $said[] = 'The marked levels are the Level start\'s own levels.';
            if (count($setup) === 1) {
                $out = $ir;
                $out['setup'] = $setup;
                $out['direction_from'] = $setup[0]['id'];

                return ['ir' => $out, 'said' => array_values($said), 'cannot' => $cannot, 'from' => 1];
            }
        }
        if (count($setup) === 2 && ($c = self::confirmCheck($setup[1])) !== null && in_array($setup[0]['block'] ?? '', ['level', 'trend_line', 'structure', 'zone', 'candle_shape'], true)) {
            // a start, then a candle that confirms it: the check on the start's own candle (Only if), one start stays
            $out = $ir;
            $out['setup'] = [$setup[0]];
            $out['direction_from'] = $setup[0]['id'];
            $out['ways'] = self::addCheck($out['ways'] ?? [], $c['checks']);
            $said[] = $c['said'];

            return ['ir' => $out, 'said' => array_values($said), 'cannot' => $cannot, 'from' => $dropped ?? 0];
        }
        if (count($setup) < 2 || count($setup) > 3) {
            return null;
        }
        [$range, $event] = [$setup[0], $setup[1]];
        $confirm = $setup[2] ?? null;
        if (! in_array($event['block'] ?? '', ['sweep', 'break'], true)) {
            return null;
        }
        $ref = (string) ($event['params']['level'] ?? '');
        [$rid, $side] = array_pad(explode('.', $ref, 2), 2, null);
        if ($rid !== ($range['id'] ?? null) || ! in_array($side, [null, 'high', 'low'], true)) {
            return null;
        }
        $items = match ($range['block'] ?? '') {
            'box' => isset($range['window']['session']) && ! isset($range['window']['minutes']) ? ['session:'.$range['window']['session']]
                : (isset($clock['from'], $clock['to']) ? ['range:'.$clock['from'].'-'.$clock['to']] : null),  // no whole session: the clock range (28 Dec 2026)
            'marks' => $range['params']['items'] ?? null,
            default => null,
        };
        if (! $items) {
            return null;
        }
        if (str_starts_with((string) $items[0], 'range:')) {
            unset($said[0]);  // the range keeps the video's own clock times: no session to name
        }
        $said = array_values($said);
        $json = json_encode([$ir['entry'] ?? [], $ir['stop'] ?? [], $ir['target'] ?? [], $ir['ways'] ?? []]);
        if (str_contains($json, '"'.$rid.'.') || str_contains($json, '"'.$rid.'"')) {
            return null;  // the trade uses the range's own sides: no level-start output holds them
        }
        if ($confirm !== null) {
            $p = $confirm['params'] ?? [];
            $kind = ($confirm['block'] ?? '') === 'candle_shape' ? ($p['what'] ?? '') : ($p['pattern'] ?? '');
            if (! in_array($kind, ['rejection', 'close_with_direction'], true)) {
                return null;
            }
            $said[] = 'The confirming candle is the sweep candle itself: it goes past the level and closes back inside.';
            if ($kind === 'close_with_direction') {
                $cannot[] = 'A second candle that closes the trade\'s way after the sweep candle (the start trades the sweep candle\'s close).';
            }
        }
        $id = (string) ($event['id'] ?? 's');
        $step = ['id' => $id, 'block' => 'level', 'params' => ['tf' => $event['params']['tf'] ?? ($ir['tf'] ?? '5m'), 'what' => $event['block'], 'items' => array_values($items), 'confirm' => 'first']];
        if (isset($event['window'])) {
            $step['window'] = $event['window'];
        }
        $out = $ir;
        $out['setup'] = [$step];
        $out['direction_from'] = $id;
        foreach (['entry', 'stop', 'target'] as $part) {  // the sweep's far end is the level start's "swing"
            if (($out[$part]['params']['level'] ?? null) === $id.'.extreme') {
                $out[$part]['params']['level'] = $id.'.swing';
            }
        }
        if ($side !== null) {  // only the high (or only the low) of the range: one direction
            $out['side'] = ($event['block'] === 'sweep') === ($side === 'high') ? 'short' : 'long';
        }
        $names = implode(', ', array_map(fn ($x) => MarkCatalog::words((string) $x, $tz), $items));
        array_unshift($said, 'Start: Price action › Level › '.($event['block'] === 'sweep' ? 'a sweep (past the level, then a close back inside)' : 'a close past the level').' of '.$names
            .(isset($step['window']['session']) ? ', during '.SessionCatalog::words($step['window'], $tz) : '').'.');

        return ['ir' => $out, 'said' => $said, 'cannot' => $cannot, 'from' => 1];
    }
}
