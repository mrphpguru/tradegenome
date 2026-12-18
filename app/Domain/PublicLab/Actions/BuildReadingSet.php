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
    public function __invoke(array $ir, array $choices, array $alternatives = []): array
    {
        $out = [$this->reading('A', 'The AI\'s reading of the video', [], $ir)];
        $variants = [];
        foreach ($alternatives as $alt) {
            if (is_array($alt['changes'] ?? null) && $alt['changes'] !== []) {
                $variants[] = [(string) ($alt['label'] ?? 'An alternative reading'), $alt['changes']];
            }
        }
        foreach ($choices as $c) {
            $path = (string) ($c['at'] ?? '');
            if ($path === '' || in_array(strtok($path, '.['), self::FIXED, true)) {
                continue;
            }
            foreach (array_slice((array) ($c['options'] ?? []), 1) as $opt) {
                $variants[] = [($c['question'] ?? $path).' → '.(is_scalar($opt) ? (string) $opt : json_encode($opt)), [$path => $opt]];
            }
        }
        $seen = [md5((string) json_encode($out[0]['ir']))];
        foreach ($variants as [$label, $changes]) {
            if (count($out) >= self::MAX) {
                break;
            }
            $r = $ir;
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

    private function reading(string $key, string $label, array $changes, array $ir): array
    {
        for ($n = 0; $n < 4; $n++) {
            $fix = collect($this->doctor->diagnose($ir, $this->validator->validate($ir)))
                ->pluck('fix')->filter()->first(fn ($f) => collect($f['ops'])->contains(fn ($o) => in_array($o['op'], ['insert', 'move'], true)));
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
