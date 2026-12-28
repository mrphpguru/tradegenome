<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\StrategyCompiler\Blocks\IrDoctor;
use App\Domain\StrategyCompiler\Blocks\IrValidator;

/**
 * The reading set of an AI draft (SB-4 P3, owner 18 Dec 2026 "go P3"): the AI's own reading first, then one reading per
 * other option of each vague point it named (its choices) and per alternative it proposed, at most MAX. Built by code
 * from ONE Gemini answer (no extra AI call). Each reading is mended (IrDoctor add / move fixes) and checked; a reading
 * with errors left is kept with them, so the owner sees what was tried.
 */
final class BuildReadingSet
{
    public const MAX = 8;

    /** Settings a reading never varies. The market may vary: when the AI is unsure which market the video trades
     * (draft 11: NIFTY or gold), each option is a reading and the factory tests each on its own market's data. */
    private const FIXED = ['tz', 'key', 'name', 'ir_version', 'vocabulary_version', 'source'];

    public function __construct(private readonly IrValidator $validator, private readonly IrDoctor $doctor) {}

    /**
     * @param  list<array{at: string, question?: string, options: list<mixed>}>  $choices
     * @param  list<array{label?: string, changes?: array<string, mixed>}>  $alternatives
     * @return list<array{key: string, label: string, changes: array<string, mixed>, ir: array, errors: list<string>}>
     */
    public function __invoke(array $ir, array $choices, array $alternatives = [], string $first = 'The AI\'s reading of the video'): array
    {
        $out = [$this->reading('A', $first, [], $ir)];
        $variants = [];
        foreach ($alternatives as $alt) {
            if (is_array($alt['changes'] ?? null) && $alt['changes'] !== []) {
                $variants[] = [(string) ($alt['label'] ?? 'An alternative reading'), $alt['changes'], $ir];
            }
        }
        foreach ($this->standard($out[0]['ir']) as [$label, $changes]) {  // tried whatever the AI noticed (owner 18 Dec)
            $variants[] = [$label, $changes, $out[0]['ir']];
        }
        foreach ($choices as $c) {
            $path = (string) ($c['at'] ?? '');
            if ($path === '' || in_array(strtok($path, '.['), self::FIXED, true)) {
                continue;
            }
            foreach (array_slice((array) ($c['options'] ?? []), 1) as $opt) {
                $variants[] = [($c['question'] ?? $path).' → '.(is_scalar($opt) ? (string) $opt : json_encode($opt)), [$path => $opt], $ir];
            }
        }
        $seen = [md5((string) json_encode($out[0]['ir']))];
        foreach ($variants as [$label, $changes, $base]) {
            if (count($out) >= self::MAX) {
                break;
            }
            $r = $base;
            foreach ($changes as $path => $value) {
                if (in_array(strtok((string) $path, '.['), self::FIXED, true)) {
                    continue;
                }
                data_set($r, $this->dotted((string) $path), $this->cast($value));
            }
            $one = $this->reading(chr(ord('A') + count($out)), $label, $changes, $r);
            $h = md5((string) json_encode($one['ir']));
            if (! in_array($h, $seen, true)) {  // two options that end in the same rule are one reading
                $seen[] = $h;
                $out[] = $one;
            }
        }

        return $out;
    }

    /**
     * Standard variations the engine always tries on a rule (owner 18 Dec 2026, draft 11: "this strategy is for both
     * sides, why engine not able to identify it"): a sweep / break watching ONE side of a range also tried on both
     * sides; a one-direction rule also tried both ways; a level target also tried at 2 R; a one-candle stop also tried
     * at 1 ATR. Paths are on the mended rule.
     *
     * @return list<array{0: string, 1: array<string, mixed>}>
     */
    private function standard(array $ir): array
    {
        $out = [];
        foreach ($ir['setup'] ?? [] as $i => $s) {
            $lvl = $s['params']['level'] ?? null;
            if (in_array($s['block'] ?? '', ['sweep', 'break'], true) && is_string($lvl) && preg_match('/^(.+)\.(high|low)$/', $lvl, $m)) {
                // the trade's own exits follow the side: a sell rule's "low" target is the FAR side once buys come in too
                $sell = ($s['block'] === 'sweep') === ($m[2] === 'high');
                $side = $sell ? ['low' => 'far', 'high' => 'near'] : ['high' => 'far', 'low' => 'near'];
                $changes = ["setup[{$i}].params.level" => $m[1]];
                foreach (['entry' => 'at', 'stop' => 'level', 'target' => 'level'] as $part => $key) {
                    $v = $ir[$part]['params'][$key] ?? null;
                    if (is_string($v) && preg_match('/^'.preg_quote($m[1], '/').'\.(high|low)$/', $v, $o)) {
                        $changes["{$part}.params.{$key}"] = $m[1].'.'.$side[$o[1]];
                    }
                }
                $out[] = ['Both sides: step '.($i + 1).' watches the high and the low, so buys and sells', $changes];
            }
        }
        if (in_array($ir['side'] ?? 'both', ['long', 'short'], true) && ($ir['direction_from'] ?? null) !== null) {
            $out[] = ['Both directions (the rule had '.($ir['side'] === 'long' ? 'buys' : 'sells').' only)', ['side' => 'both']];
        }
        $tl = (string) ($ir['target']['params']['level'] ?? '');
        if (($ir['target']['params']['kind'] ?? '') === 'level' && str_ends_with($tl, '.near')) {
            // 19 Dec 2026 (draft 13): "near" is the side the trade starts from, so a target there is never reached;
            // the video almost always means the other side of the range
            $out[] = ['Target the far side of the range instead of the near side', ['target.params.level' => substr($tl, 0, -5).'.far']];
        }
        if (($ir['target']['params']['kind'] ?? '') === 'level') {
            $out[] = ['Target 2 R instead of the level', ['target.params' => ['kind' => 'r', 'r' => 2]]];
        }
        if (($ir['stop']['params']['at'] ?? '') === 'signal_candle') {
            $out[] = ['Stop 1 ATR from the entry instead of one candle', ['stop.params' => ['at' => 'atr', 'atr_mult' => 1, 'offset_pts' => 0]]];
        }

        return $out;
    }

    private function reading(string $key, string $label, array $changes, array $ir): array
    {
        $ir = $this->doctor->defaults($ir);
        if (($shape = \App\Domain\StrategyCompiler\Blocks\StartShape::convert($ir)) !== null && $this->validator->validate($shape['ir']) === []) {
            $ir = $shape['ir'];  // every reading in the builder's one-start shape too (28 Dec 2026)
        }
        for ($n = 0; $n < 4; $n++) {
            $fix = collect($this->doctor->diagnose($ir, $this->validator->validate($ir)))
                ->pluck('fix')->filter()->first(fn ($f) => collect($f['ops'])->contains(fn ($o) => in_array($o['op'], ['insert', 'move'], true)
                    || ($o['op'] === 'set' && is_array($o['value'] ?? null) && isset($o['value']['session']))));  // a past-midnight window -> its catalog session (28 Dec)
            if ($fix === null) {
                break;
            }
            $ir = $this->doctor->apply($ir, $fix);
        }

        return ['key' => $key, 'label' => mb_substr($label, 0, 200), 'changes' => $changes, 'ir' => $ir, 'errors' => $this->validator->validate($ir)];
    }

    /** "setup[1].window.to" → "setup.1.window.to" (data_set's dots). */
    private function dotted(string $path): string
    {
        return (string) preg_replace('/\[(\d+)\]/', '.$1', $path);
    }

    private function cast(mixed $v): mixed
    {
        if (is_string($v) && is_numeric($v)) {
            return str_contains($v, '.') ? (float) $v : (int) $v;
        }

        return $v;
    }
}
