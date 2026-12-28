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
    /** @return array{ir: array, said: list<string>, cannot: list<string>}|null */
    public static function convert(array $ir): ?array
    {
        $said = $cannot = [];
        $tz = (string) ($ir['tz'] ?? 'UTC');
        $setup = $ir['setup'] ?? [];
        foreach ($setup as $k => $s) {  // clock windows that mean a catalog session (THUMB RULE SC-1 R17)
            $w = $s['window'] ?? null;
            if (isset($w['from'], $w['to']) && ($m = SessionCatalog::matchWindow($w['from'], $w['to'], $tz, $ir['market'] ?? null)) !== null) {
                $setup[$k]['window'] = $m;
                $said[] = "{$w['from']}–{$w['to']} in the video is ".SessionCatalog::words($m, $tz).' in the session list.';
            }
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
            'box' => isset($range['window']['session']) && ! isset($range['window']['minutes']) ? ['session:'.$range['window']['session']] : null,
            'marks' => $range['params']['items'] ?? null,
            default => null,
        };
        if (! $items) {
            return null;
        }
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

        return ['ir' => $out, 'said' => $said, 'cannot' => $cannot];
    }
}
