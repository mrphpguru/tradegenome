<?php

namespace App\Domain\PublicLab\Actions;

use App\Domain\PublicLab\Enums\LabDraftStatus;
use App\Domain\PublicLab\Models\LabRuleDraft;
use App\Domain\PublicLab\Models\LabRuleDraftDeletion;
use App\Domain\StrategyCompiler\Blocks\IrDoctor;
use App\Domain\StrategyCompiler\Blocks\IrValidator;
use InvalidArgumentException;

/**
 * Stores one AI draft file (contracts/rule_draft.schema.json). Importing the same file twice keeps one row. A draft
 * whose rule doesn't fit the blocks is kept as "needs a person" with the reasons, never dropped.
 */
final class ImportRuleDraft
{
    public function __construct(private readonly IrValidator $validator, private readonly IrDoctor $doctor,
        private readonly BuildReadingSet $readings)
    {
    }

    /**
     * The AI's slips a program can mend safely (owner 17 Dec 2026, draft 11: it pointed at a "box" it never added): a
     * missing step it names, or a step in the wrong order. Each mend is kept as a choice marked auto, so the builder
     * shows it as "added for you". Numbers the video does not give are never invented here.
     *
     * @return array{0: array, 1: list<array>}
     */
    private function mend(array $ir): array
    {
        $ir = $this->doctor->defaults($ir);
        $done = [];
        // an entry at a step's range with no side named (30 Dec 2026, video 5: "at": "pair"): the side the stop does not use
        $at = $ir['entry']['params']['at'] ?? null;
        $ids = array_column($ir['setup'] ?? [], 'id');
        if (is_string($at) && in_array($at, $ids, true)) {
            $stopAt = (string) ($ir['stop']['params']['level'] ?? '');
            $ir['entry']['params']['at'] = $at.($stopAt === $at.'.far' ? '.near' : '.far');
        }
        foreach ($ir['setup'] ?? [] as $k => $step) {  // an older read put within_bars inside the window (30 Dec 2026, video 3)
            $w = $step['window'] ?? null;
            if (is_array($w) && array_keys($w) === ['within_bars']) {
                unset($ir['setup'][$k]['window']);
                $ir['setup'][$k]['within_bars'] = $w['within_bars'];
            }
        }
        for ($n = 0; $n < 4; $n++) {
            $fix = collect($this->doctor->diagnose($ir, $this->validator->validate($ir)))
                ->pluck('fix')->filter()->first(fn ($f) => collect($f['ops'])->contains(fn ($o) => in_array($o['op'], ['insert', 'move'], true)
                    || ($o['op'] === 'set' && is_array($o['value'] ?? null) && isset($o['value']['session']))  // a past-midnight window -> its catalog session (28 Dec)
                    || ($o['op'] === 'set' && ($o['path'] ?? null) === 'direction_from')));  // the step that gives buy or sell (30 Dec 2026, video 5)
            if ($fix === null) {
                break;
            }
            $ir = $this->doctor->apply($ir, $fix);
            $at = collect($fix['ops'])->first(fn ($o) => $o['op'] === 'insert');
            $done[] = ['at' => $at ? 'setup['.$at['at'].']' : 'setup', 'question' => 'The AI left this out, so the program did it: '.$fix['label'].'. Check it against the video.',
                'options' => [$fix['label']], 'auto' => true];
        }

        return [$ir, $done];
    }

    public function __invoke(string $json): LabRuleDraft
    {
        $d = json_decode($json, true);
        if (! is_array($d) || ($d['draft_version'] ?? null) !== 1 || ! is_array($d['ir'] ?? null)) {
            throw new InvalidArgumentException('Not a rule draft v1 (draft_version 1 with an ir object).');
        }
        $hash = hash('sha256', $json);
        $existing = LabRuleDraft::where('file_hash', $hash)->first();
        if ($existing) {
            return $existing;
        }
        // the owner deleted it: a visitor's request never brings the same video back; his own link may (he asked again)
        $gone = LabRuleDraftDeletion::where('file_hash', $hash)
            ->when(is_int($d['request_id'] ?? null) && is_string($d['url'] ?? null), fn ($q) => $q->orWhere('source_url', mb_substr($d['url'], 0, 500)))
            ->latest('id')->first();
        if ($gone) {
            throw new InvalidArgumentException('Deleted by the owner on '.$gone->created_at->timezone('Asia/Kolkata')->format('j M Y').': '.$gone->name.'.');
        }
        // builder screen 1 from the video (owner 28 Dec 2026): its instrument placed on our market list (the AI names the rule)
        if (is_array($d['instrument'] ?? null) && ($m = \App\Domain\StrategyCompiler\Blocks\MarketPacks::fromVideo($d['instrument'])) !== null) {
            $d['ir']['market'] = $m['market'];
            $d['ir']['tf'] = $m['tf'];
            $d['ir']['source'] = ['instrument' => $d['instrument'] + ['pack' => $m['pack'], 'asset' => $m['asset'], 'trade' => $m['trade'], 'said' => $m['said']]]
                + (is_array($d['ir']['source'] ?? null) ? $d['ir']['source'] : []);
        }
        [$ir, $mended] = $this->mend($d['ir']);
        // video times as YouTube writes them ("01:04" -> "1:04"; reads before 29 Dec kept the leading zero)
        $d['marks'] = array_map(fn ($v) => is_string($v) && preg_match('/^0(\d:\d{2})$/', $v, $m) ? $m[1] : $v, is_array($d['marks'] ?? null) ? $d['marks'] : []);
        $marks = $d['marks'];
        // the builder's own shape (owner 28 Dec 2026: "every strategy must fall under one" start): said on screen 2
        if (($shape = \App\Domain\StrategyCompiler\Blocks\StartShape::convert($ir)) !== null && $this->validator->validate($shape['ir']) === []) {
            $ir = $shape['ir'];
            $ir['source']['steps'] = ['start' => $shape['said']];
            $d['not_fitting'] = [...(array) ($d['not_fitting'] ?? []), ...$shape['cannot']];
            // the kept start was the AI's last step: its video time moves with it (and the AI's "ways[n]" times stay)
            $marks['setup[0]'] = $marks['setup['.$shape['from'].']'] ?? ($marks['setup[0]'] ?? null);
        }
        if (is_array($ir['setup'] ?? null) && $ir['setup'] !== [] && $this->validator->validate($ir) === []) {
            // screen 2 always says the start in the rule sheet's own words, with its video time (29 Dec 2026); a rule of
            // several steps the builder could not make one start says each step (30 Dec 2026, video 3)
            $lines = collect(app(\App\Domain\StrategyCompiler\Blocks\IrRenderer::class)->lines($ir));
            $said = [];
            foreach (array_keys($ir['setup']) as $k) {
                $line = $lines->firstWhere('label', 'Step '.($k + 1))['text'] ?? null;
                if ($line !== null) {
                    $said[] = (count($ir['setup']) === 1 ? 'Start' : 'Step '.($k + 1)).(! empty($marks["setup[{$k}]"]) ? ' ('.$marks["setup[{$k}]"].')' : '').': '.$line;
                }
            }
            $ir['source']['steps']['start'] = [...$said, ...($ir['source']['steps']['start'] ?? [])];
        }
        // screens 3 and 4 (owner 29 Dec 2026): the way, its checks and the size, said with the video's times
        if (is_array($ir['setup'] ?? null) && $ir['setup'] !== []) {
            $ws = \App\Domain\StrategyCompiler\Blocks\StartShape::waySize($ir, $marks, is_array($d['money'] ?? null) ? $d['money'] : null);
            if ($this->validator->validate($ws['ir']) === [] || $this->validator->validate($ir) !== []) {
                $ir = $ws['ir'];
            }
            $ir['source']['steps'] = ($ir['source']['steps'] ?? []) + array_filter(['way' => $ws['way'], 'size' => $ws['size'],
                'exit' => $this->validator->validate($ir) === [] ? \App\Domain\StrategyCompiler\Blocks\StartShape::exitSaid($ir, $marks) : []]);
        }
        $errors = $this->validator->validate($ir);
        $notFitting = array_values(array_filter((array) ($d['not_fitting'] ?? []), 'is_string'));
        $url = is_string($d['url'] ?? null) ? mb_substr($d['url'], 0, 500) : null;
        $raw = is_string($d['raw'] ?? null) ? $d['raw'] : null;
        $transcript = array_values(array_filter((array) ($d['transcript'] ?? []), fn ($t) => is_array($t) && is_string($t['text'] ?? null)
            && (! isset($t['at']) || is_string($t['at']))));
        // the video's example trades (SB-4 P4): kept as Sentinel cleaned them, for the fidelity check
        $examples = array_values(array_filter((array) ($d['examples'] ?? []), fn ($e) => is_array($e) && in_array($e['side'] ?? null, ['long', 'short'], true)));

        // The same reading of the same video again (e.g. re-sent with its raw reply): update the undecided draft.
        $same = $url === null ? null : LabRuleDraft::where('source_url', $url)
            ->whereIn('status', [LabDraftStatus::Pending, LabDraftStatus::NeedsPerson])->latest('id')->get()
            ->first(fn ($x) => $x->ir == $ir);
        if ($same) {
            $same->update(['file_hash' => $hash, 'raw' => $raw ?? $same->raw, 'transcript' => $transcript ?: $same->transcript, 'examples' => $examples ?: $same->examples, 'summary' => is_string($d['summary'] ?? null) ? $d['summary'] : $same->summary]);

            return $same;
        }

        return LabRuleDraft::create([
            'request_id' => is_int($d['request_id'] ?? null) ? $d['request_id'] : null,
            'source_url' => $url,
            'raw' => $raw,
            'transcript' => $transcript,
            'examples' => $examples,
            'model' => is_string($d['model'] ?? null) ? mb_substr($d['model'], 0, 80) : null,
            'file_hash' => $hash,
            'summary' => is_string($d['summary'] ?? null) ? $d['summary'] : null,
            'ir' => $ir,
            'family' => is_string($d['family'] ?? null) ? mb_substr($d['family'], 0, 40) : null,
            // built from the AI's own ir: its choices' paths point into it; each reading is mended afterwards
            'readings' => ($this->readings)($d['ir'], array_values(array_filter((array) ($d['choices'] ?? []), 'is_array')),
                array_values(array_filter((array) ($d['alternatives'] ?? []), 'is_array'))),
            'choices' => [...$mended, ...array_values(array_filter((array) ($d['choices'] ?? []), fn ($c) => is_array($c) && isset($c['at'], $c['question'], $c['options'])))],
            'marks' => is_array($d['marks'] ?? null) ? $d['marks'] : [],
            'not_fitting' => $notFitting,
            'errors' => $errors,
            'status' => ($errors === [] && $notFitting === []) ? LabDraftStatus::Pending : LabDraftStatus::NeedsPerson,
        ]);
    }
}
