<?php

namespace App\Domain\PublicLab\Support;

/**
 * A replayed session (doc 111 §10.20) in the shape the trade player reads (replay contract v1): its bars, the
 * strategy's lines as levels, and plain steps for the session's start, each trade and the end. Past facts only.
 */
final class SessionReplay
{
    private const TF_MS = ['1M' => 60000, '3M' => 180000, '5M' => 300000, '15M' => 900000, '1H' => 3600000];

    public static function fromSession(array $s, ?string $tf = null): array
    {
        $steps = [];
        if (isset($s['start_ms'])) {
            $steps[] = ['ms' => (int) $s['start_ms'], 'step' => ($s['session_name'] ?? 'The session').' opens', 'text' => 'the rule starts watching'];
        }
        foreach ($s['lines'] ?? [] as $l) {
            if (($l['kind'] ?? null) === 'box' && isset($l['to_ms'])) {
                $steps[(int) $l['to_ms']] ??= ['ms' => (int) $l['to_ms'], 'step' => 'Box complete', 'text' => 'the range the rule watches is set'];
            }
        }
        foreach ($s['trades'] ?? [] as $t) {
            if (isset($t['entry_ms'])) {
                $steps[] = ['ms' => (int) $t['entry_ms'], 'step' => 'Trade entered', 'text' => ($t['side'] ?? '') === 'short' ? '▼ short, as the rule is written' : '▲ long, as the rule is written'];
            }
            if (isset($t['exit_ms'])) {
                $r = isset($t['r']) ? (($t['r'] > 0 ? '+' : '').number_format((float) $t['r'], 2).'R after fees') : 'trade closed';
                $steps[] = ['ms' => (int) $t['exit_ms'], 'step' => 'Trade ended', 'text' => $r];
            }
        }
        if (isset($s['end_ms'])) {
            $steps[] = ['ms' => (int) $s['end_ms'], 'step' => 'Session ends', 'text' => (string) ($s['words'] ?? '')];
        }
        $steps = array_values($steps);
        usort($steps, fn ($a, $b) => $a['ms'] <=> $b['ms']);
        $tfMs = self::TF_MS[$tf ?? '1M'] ?? 60000;
        foreach ($steps as $i => &$step) {
            $step += ['tf' => $tf ?? '1M', 'at' => $step['ms'], 'n' => $i + 1, 'phase' => 'forming', 'ring' => false, 'price' => null, 'pos' => 'above'];
        }
        unset($step);
        $lines = array_values(array_map(fn ($l) => ['kind' => $l['kind'] ?? 'box', 'label' => $l['label'] ?? '', 'tip' => $l['tip'] ?? ($l['label'] ?? ''),
            'points' => [[(int) $l['from_ms'], (float) $l['price']], [(int) ($l['to_ms'] ?? $s['end_ms'] ?? $l['from_ms']), (float) $l['price']]]],
            array_filter($s['lines'] ?? [], fn ($l) => isset($l['price'], $l['from_ms']))));

        // the strategy's own story for the session when the publisher gives one; otherwise the plain steps above
        $story = is_array($s['story'] ?? null) ? $s['story'] : [
            'strategy' => $s['id'], 'name' => $s['name'] ?? $s['id'], 'side' => null, 'tf' => $tf ?? '1M', 'tf_ms' => $tfMs,
            'key' => $s['id'].'|'.$s['date'], 'head' => ($s['session_name'] ?? 'Session').' · '.$s['date'],
            'frame' => ['from_ms' => (int) ($s['from_ms'] ?? $s['bars'][0][0]), 'to_ms' => (int) ($s['end_ms'] ?? end($s['bars'])[0])],
            'lines' => $lines, 'touches' => [], 'candles' => [], 'series' => [], 'levels' => [], 'path' => [], 'checks' => [], 'facts' => [],
            'now' => null, 'steps' => $steps, 'phases' => [], 'phase' => 'ended', 'now_text' => (string) ($s['words'] ?? ''), 'numbered' => true,
        ];

        return [
            'kind' => 'replay', 'v' => 1, 'id' => $s['id'], 'market' => $s['market'], 'tf' => $tf ?? '1M', 'tf_ms' => $tfMs,
            'bars' => $s['bars'], 'story' => $story, 'tag' => $s['tag'] ?? null,
        ];
    }
}
