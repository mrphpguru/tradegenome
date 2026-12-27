{{-- The final exam a version sat, apart from its backtest (owner 27 Dec 2026): the answer first, then the two parts on one line, then the numbers it rests on. $exam from ExamDays. --}}
@php
    use App\Domain\PublicLab\Support\RuleDraftList;

    $e = $exam['read'];
    $u = $e['unit'] ?? '₹';
    $m = fn ($v, $signed = true) => RuleDraftList::money((float) $v, $u, $signed);
    $cell = fn ($row, $v) => $v === null ? '—' : (is_string($v) ? $v : $m($v, $row['key'] !== 'fall'));
    $dot = ['good' => 'bg-emerald-600', 'open' => 'bg-amber-500', 'bad' => 'bg-rose-600'];
    $yes = '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.25" class="h-4 w-4 text-emerald-600" role="img" aria-label="good"><path d="m4 10.5 4 4 8-9"/></svg>';
    $no = '<svg viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="2.25" class="h-4 w-4 text-rose-600" role="img" aria-label="weak"><path d="m5 5 10 10M15 5 5 15"/></svg>';
    $onPaper = collect($paper)->first(fn ($p) => $p['stage']?->value === 'paper');
    $paperN = (int) ($onPaper['record']['summary']['trades'] ?? 0);
    $lead = 'text-base font-medium leading-snug text-pretty text-slate-900';
@endphp
<section class="{{ $card }}" aria-labelledby="exam-h" @if ($exam['waits']) wire:poll.2s @endif>
    <div class="flex flex-wrap items-baseline justify-between gap-x-3 px-4 pt-3">
        <h2 id="exam-h" class="text-sm font-semibold text-slate-900">Exam days</h2>
        <p class="text-xs text-slate-500">{{ $exam['dates'] }}</p>
    </div>
    @if ($e)
        <div class="grid grid-cols-1 gap-x-6 px-4 pb-4 @4xl:grid-cols-2">
            <div class="min-w-0">
                <p class="{{ $lead }} mt-1.5 grid grid-cols-[auto_minmax(0,1fr)] gap-2"><span class="mt-1.5 h-2.5 w-2.5 rounded-full {{ $dot[$e['verdict']['tone']] }}" aria-hidden="true"></span>{{ $e['verdict']['text'] }}</p>
                @if ($e['why'] !== '')<p class="mt-1 text-sm text-pretty text-slate-600">{{ $e['why'] }}</p>@endif
                <div class="tg-find !mt-0" wire:ignore wire:key="exam-line-{{ md5(json_encode($e['chart'])) }}"><div data-exam="{{ json_encode($e['chart']) }}"></div></div>
            </div>
            <div class="min-w-0 @4xl:col-start-2 @4xl:row-span-2 @4xl:row-start-1">
                <table class="mt-3 w-full text-sm">
                    <thead><tr class="text-xs text-slate-500"><th scope="col" class="pb-1 text-left font-medium"><span class="sr-only">Number</span></th><th scope="col" class="pb-1 pl-2 text-right font-medium">Backtest<span class="block font-normal">{{ $e['before_count'] }} trades</span></th><th scope="col" class="pb-1 pl-2 text-right font-medium text-slate-900">Exam days<span class="block font-normal text-slate-500">{{ $e['count'] }} trades</span></th><th scope="col" class="w-6"><span class="sr-only">Good or weak</span></th></tr></thead>
                    <tbody class="divide-y divide-slate-100 border-t border-slate-200">
                        @foreach ($e['rows'] as $row)
                            <tr>
                                <th scope="row" class="py-2 text-left font-normal text-slate-700">{{ $row['label'] }}</th>
                                <td class="whitespace-nowrap py-2 pl-2 text-right font-mono tabular-nums text-slate-500">{{ $cell($row, $row['before']) }}</td>
                                <td class="whitespace-nowrap py-2 pl-2 text-right font-mono tabular-nums {{ in_array($row['key'], ['net', 'each', 'rest'], true) ? $tone($row['exam']) : 'text-slate-900' }}">{{ $cell($row, $row['exam']) }}</td>
                                <td class="py-2 pl-2">{!! $row['ok'] === null ? '' : ($row['ok'] ? $yes : $no) !!}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($r = $e['rival'])
                <div class="min-w-0">
                    <h3 class="mt-4 text-sm font-semibold text-slate-900">Against version {{ $exam['other'] }} on the same days</h3>
                    <p class="mt-1 text-sm text-pretty text-slate-600">{{ $r['says'] }}</p>
                    <dl class="mt-2 grid grid-cols-[minmax(0,1fr)_auto_auto] gap-x-4 gap-y-1 text-sm [&_dd]:text-right [&_dd]:font-mono [&_dd]:tabular-nums">
                        <dt class="text-xs text-slate-500"></dt><dd class="!font-sans text-xs text-slate-500">Version {{ $exam['other'] }}</dd><dd class="!font-sans text-xs text-slate-900">Version {{ $exam['n'] }}</dd>
                        <dt class="text-slate-700">Result</dt><dd class="{{ $tone($r['net']) }}">{{ $m($r['net']) }}</dd><dd class="{{ $tone($e['rows'][0]['exam']) }}">{{ $m($e['rows'][0]['exam']) }}</dd>
                        <dt class="text-slate-700">Worst fall</dt><dd class="text-slate-900">{{ $m($r['fall'], false) }}</dd><dd class="text-slate-900">{{ $m($e['fall'], false) }}</dd>
                    </dl>
                </div>
            @endif
        </div>
        <div class="flex flex-wrap gap-2 border-t border-slate-100 px-4 py-3">
            @foreach ($exam['runs'] as $i => $run)
                <button type="button" x-data x-on:click="$dispatch('open-modal', 'run-trades-{{ $run->id }}')" class="{{ $btn }} flex-1 sm:flex-none">{{ $i === 0 ? 'See its '.$e['count'].' exam trades' : 'Version '.$exam['other'].'’s '.$e['rival']['count'].' trades' }}</button>
            @endforeach
        </div>
        <p class="border-t border-slate-100 px-4 py-2.5 text-sm text-pretty text-slate-600"><b class="font-semibold text-slate-900">Next:</b> @if ($onPaper) paper trading decides, on days nobody has seen. {{ $paperN }} of {{ $paperGoal }} trades done.@else {{ $e['verdict']['tone'] === 'bad' ? 'change the rule before you spend paper days on it.' : $paperGoal.' trades on paper, on days nobody has seen.' }}@endif</p>
    @else
        <div class="px-4 pt-1.5 pb-4">
            <p class="{{ $lead }}">Version {{ $exam['n'] }} made <span class="font-mono tabular-nums {{ $tone($exam['net']) }}">{{ $m($exam['net']) }}</span> on days no search had seen before.@if ($exam['other_net'] !== null) Version {{ $exam['other'] }} made <span class="font-mono tabular-nums {{ $tone($exam['other_net']) }}">{{ $m($exam['other_net']) }}</span>.@endif</p>
            @if ($exam['waits'])
                <p class="mt-2 text-sm text-slate-600" role="status">Pricing each exam trade. This takes a few seconds.</p>
            @elseif ($exam['ask'])
                @if ($exam['error'])<p class="mt-2 text-sm text-rose-700">{{ $exam['error'] }}</p>@endif
                <button type="button" wire:click="examDays" wire:loading.attr="disabled" class="{{ $btn }} mt-3">{{ $exam['error'] ? 'Try again' : 'Show every exam trade' }}</button>
            @endif
        </div>
    @endif
</section>
@foreach ($exam['runs'] as $r)
    @include('livewire.admin.partials.run-trades', ['r' => $r, 'list' => $examLists[$r->id]])
@endforeach
