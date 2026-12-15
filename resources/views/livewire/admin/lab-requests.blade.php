@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    $btnMain = 'inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700';
    $input = 'rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
    $pill = ['queued' => 'bg-slate-100 text-slate-700', 'testing' => 'bg-primary-50 text-primary-700', 'tested' => 'bg-emerald-50 text-emerald-700', 'declined' => 'bg-rose-50 text-rose-700'];
    $draftPill = ['pending' => 'bg-amber-50 text-amber-800', 'needs_person' => 'bg-rose-50 text-rose-700', 'approved' => 'bg-emerald-50 text-emerald-700', 'rejected' => 'bg-slate-100 text-slate-700'];
    $btnOk = 'inline-flex min-h-9 items-center rounded-xl bg-emerald-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-emerald-700';
    $open = $draft && in_array($draft->status->value, ['pending', 'needs_person'], true);
    $stepNames = ['Draft', 'Approved', 'Backtest', 'Paper', 'Live: alerts', 'One-click', 'Auto'];
    $runPill = ['queued' => 'bg-slate-100 text-slate-700', 'running' => 'bg-primary-50 text-primary-700', 'done' => 'bg-emerald-50 text-emerald-700', 'failed' => 'bg-rose-50 text-rose-700'];
    $verdictTone = fn ($c) => match ($c) { 'held_up' => 'bg-emerald-50 text-emerald-700', 'did_not_hold_up' => 'bg-rose-50 text-rose-700', default => 'bg-amber-50 text-amber-800' };
    $ist = fn ($t) => $t?->timezone('Asia/Kolkata')->format('j M, g:i A');
    $r1 = fn ($v) => $v === null ? '—' : (($v > 0 ? '+' : ($v < 0 ? '−' : '')).number_format(abs((float) $v), 1));
@endphp

<div class="space-y-6">
    <div>
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Truth Lab</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Test requests</h1>
        <p class="mt-1 max-w-xl text-sm text-slate-500">What visitors asked to be tested, most votes first. Overnight the AI writes each video's rules as blocks; nothing is tested until you approve a draft.</p>
    </div>

    @if ($done)
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ $done }}</p>
    @endif

    @error('draft')<p class="rounded-xl bg-rose-50 px-4 py-2.5 text-sm text-rose-700" role="alert">{{ $message }}</p>@enderror

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_18rem]">
        <section class="{{ $card }}" aria-labelledby="draft-h">
            @if (! $draft)
                <x-empty-state title="No rule drafts yet" description="The night after a request arrives, the AI reads the video and writes its rules as blocks. The draft appears here and on Telegram." />
            @else
                <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
                    <h2 id="draft-h" class="text-sm font-semibold text-slate-900">
                        {{ $draft->request_id ? 'Request #'.$draft->request_id : 'Draft #'.$draft->id }}
                        <span class="ml-1 inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $draftPill[$draft->status->value] }}">{{ $draft->status->label() }}</span>
                    </h2>
                    <span class="flex items-center gap-2 text-xs text-slate-500">
                        Draft #{{ $draft->id }}@if ($draft->model) · {{ $draft->model }}@endif · {{ $draft->created_at->timezone('Asia/Kolkata')->format('j M, g:i A') }} IST
                        @if ($draft->raw)
                            <button type="button" x-data x-on:click="$dispatch('open-modal', 'draft-raw-{{ $draft->id }}')" title="The AI's reply as it came back"
                                    class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-slate-200 bg-white text-slate-600 transition hover:bg-slate-50" aria-label="Show the AI's reply as it came back">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" class="h-4 w-4" aria-hidden="true"><path d="M8 4H6a2 2 0 0 0-2 2v4l-2 2 2 2v4a2 2 0 0 0 2 2h2M16 4h2a2 2 0 0 1 2 2v4l2 2-2 2v4a2 2 0 0 1-2 2h-2"/></svg>
                            </button>
                        @endif
                    </span>
                </div>
                @if ($draft->raw)
                    <x-modal name="draft-raw-{{ $draft->id }}" maxWidth="2xl">
                        <div class="flex items-center justify-between border-b border-slate-100 px-5 py-3">
                            <h3 class="text-sm font-semibold text-slate-900">The AI's reply as it came back</h3>
                            <button type="button" x-on:click="$dispatch('close-modal', 'draft-raw-{{ $draft->id }}')" class="rounded-lg px-2 py-1 text-sm text-slate-500 hover:bg-slate-50" aria-label="Close">✕</button>
                        </div>
                        <div class="px-5 py-4">
                            <p class="text-xs text-slate-500">{{ $draft->model ?: 'AI' }} · draft #{{ $draft->id }}. The blocks above were read from this reply and checked; nothing here is tested until you approve.</p>
                            <pre class="mt-3 max-h-[65vh] overflow-auto whitespace-pre-wrap break-words rounded-xl border border-slate-200 bg-slate-50 p-3 font-mono text-xs leading-relaxed text-slate-800">{{ $draft->raw }}</pre>
                        </div>
                    </x-modal>
                @endif
                <div class="space-y-4 px-5 py-4">
                    @if ($draft->status->value !== 'rejected')
                        <ol class="flex gap-1.5 overflow-x-auto pb-1 text-xs" aria-label="Stage">
                            @foreach ($stepNames as $i => $name)
                                @php $n = $i + 1; $isDone = $n <= $stage; $isNow = $n === $stage + 1; @endphp
                                <li class="shrink-0 whitespace-nowrap rounded-lg border px-2.5 py-1 font-medium {{ $isDone ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : ($isNow ? 'border-primary-300 bg-primary-50 text-primary-700' : 'border-slate-200 text-slate-500') }}" @if ($isNow) aria-current="step" @endif>{{ $isDone ? '✓' : $n }} {{ $name }}@if ($n === 2 && $version) {{ $version->version_number }}@endif</li>
                            @endforeach
                        </ol>
                    @endif
                    @if ($draft->source_url)
                        <p class="text-sm text-slate-500">▶ <a href="{{ $draft->source_url }}" target="_blank" rel="noopener nofollow" class="break-all font-medium text-primary-600 hover:text-primary-700">{{ $draft->ir['name'] ?? $draft->source_url }}</a>@if ($draft->ir['source']['creator'] ?? null) · {{ $draft->ir['source']['creator'] }}@endif</p>
                    @endif
                    @if ($draft->summary)
                        <p class="rounded-xl border border-slate-200 bg-slate-50/60 px-4 py-3 text-sm leading-relaxed text-slate-800">{{ $draft->summary }}</p>
                    @endif
                    @if ($draft->transcript)
                        <details class="rounded-xl border border-slate-200" open>
                            <summary class="cursor-pointer px-4 py-2.5 text-sm font-semibold text-slate-900">What the video says <span class="font-normal text-slate-500">· {{ count($draft->transcript) }} rules as the AI heard them, with the video time</span></summary>
                            <ol class="divide-y divide-slate-100 border-t border-slate-100 text-sm">
                                @foreach ($draft->transcript as $t)
                                    @php
                                        $secs = preg_match('/^(\d{1,3}):([0-5]\d)$/', $t['at'] ?? '', $mm) ? $mm[1] * 60 + $mm[2] : null;
                                        $jump = $secs !== null && $draft->source_url ? $draft->source_url.(str_contains($draft->source_url, '?') ? '&' : '?').'t='.$secs.'s' : null;
                                    @endphp
                                    <li class="flex gap-3 px-4 py-2">
                                        <span class="w-12 shrink-0 font-mono text-xs tabular-nums text-slate-500">@if ($jump)<a href="{{ $jump }}" target="_blank" rel="noopener nofollow" class="text-primary-600 hover:text-primary-700">{{ $t['at'] }}</a>@else{{ $t['at'] ?? '' }}@endif</span>
                                        <span class="min-w-0 break-words text-slate-800">{{ $t['text'] }}</span>
                                    </li>
                                @endforeach
                            </ol>
                        </details>
                    @endif

                    @if ($lines)
                        <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200">
                            @foreach ($lines as $l)
                                <div class="grid grid-cols-1 gap-1 px-4 py-2.5 sm:grid-cols-[6rem_minmax(0,1fr)_auto] sm:items-baseline sm:gap-3 {{ $l['guess'] ? 'bg-amber-50' : '' }}" wire:key="ln-{{ $l['key'] }}">
                                    <dt class="text-xs font-semibold uppercase tracking-wider text-slate-500">{{ $l['label'] }}</dt>
                                    <dd class="text-sm text-slate-900">{{ $l['text'] }}@if ($l['guess'])<span class="ml-2 inline-flex items-center rounded-md bg-amber-100 px-1.5 py-0.5 text-xs font-medium text-amber-800">AI's choice</span>@endif</dd>
                                    <dd class="font-mono text-xs tabular-nums text-slate-500">@if ($l['mark'])▶ {{ $l['mark'] }}@endif</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif

                    @if ($draft->errors)
                        <div class="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3">
                            <p class="text-sm font-semibold text-rose-700">The blocks don't check out yet</p>
                            <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-rose-700">@foreach ($draft->errors as $e)<li class="break-words">{{ $e }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if ($draft->not_fitting)
                        <div class="rounded-xl border border-slate-200 px-4 py-3">
                            <p class="text-sm font-semibold text-slate-900">Rules our blocks can't say yet</p>
                            <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-slate-700">@foreach ($draft->not_fitting as $t)<li>{{ $t }}</li>@endforeach</ul>
                        </div>
                    @endif

                    @if ($draft->choices)
                        <div>
                            <h3 class="text-sm font-semibold text-slate-900">Where the video is vague</h3>
                            <ul class="mt-2 space-y-3">
                                @foreach ($draft->choices as $ci => $c)
                                    @php $now = data_get($draft->ir, preg_replace('/\[(\d+)\]/', '.$1', $c['at'])); @endphp
                                    <li class="text-sm text-slate-700" wire:key="ch{{ $ci }}">
                                        <p>{{ $c['question'] }}@if ($c['mark'] ?? null) <span class="font-mono text-xs text-slate-500">▶ {{ $c['mark'] }}</span>@endif</p>
                                        <div class="mt-1.5 flex flex-wrap gap-2" role="group" aria-label="Options">
                                            @foreach ($c['options'] as $oi => $o)
                                                @php $picked = $now === $o; @endphp
                                                <button type="button" @disabled(! $open) wire:click="pick({{ $ci }}, {{ $oi }})" aria-pressed="{{ $picked ? 'true' : 'false' }}"
                                                        class="rounded-xl px-3 py-1.5 text-sm font-medium transition disabled:opacity-60 {{ $picked ? 'bg-amber-100 text-amber-900 ring-1 ring-amber-300' : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50' }}">{{ is_scalar($o) ? (is_bool($o) ? ($o ? 'yes' : 'no') : $o) : json_encode($o) }}</button>
                                            @endforeach
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif


                    @if ($open)
                        <div class="space-y-2 border-t border-slate-100 pt-4">
                            <label for="draft-note" class="sr-only">Note</label>
                            <input id="draft-note" type="text" wire:model="note" placeholder="Note (optional): why" class="{{ $input }} w-full sm:max-w-md">
                            <div class="flex flex-wrap gap-2">
                                @if ($draft->status->value === 'pending')
                                    <button type="button" class="{{ $btnOk }}" wire:click="decide('approve')">✓ Approve</button>
                                @endif
                                <a href="{{ route('system.strategy-builder', ['draft' => $draft->id]) }}" class="{{ $btn }}" wire:navigate>✎ Change in the builder</a>
                                @if ($draft->status->value === 'pending')
                                    <button type="button" class="{{ $btn }}" wire:click="decide('needs_person')">Needs a person</button>
                                @endif
                                <button type="button" class="{{ $btn }}" wire:click="decide('reject')" wire:confirm="Mark this draft as not testable as written?">Not testable as written</button>
                            </div>
                            <p class="text-xs text-slate-500">Approving fixes these rules as a new version before any result is seen. The rule sheet on the public page is written from these blocks, word for word.</p>
                        </div>
                    @elseif ($draft->status->value === 'approved' && $draft->version)
                        <p class="border-t border-slate-100 pt-4 text-sm text-slate-500">Stored as {{ $draft->version->strategy?->name }} version {{ $draft->version->version_number }}{{ $draft->decided_at ? ', '.$draft->decided_at->timezone('Asia/Kolkata')->format('j M, g:i A').' IST' : '' }}.{{ $draft->note ? ' Note: '.$draft->note : '' }}
                            <a href="{{ route('system.strategy-builder', ['draft' => $draft->id]) }}" class="ml-1 font-medium text-primary-700 underline-offset-2 hover:underline" wire:navigate>Change it in the builder</a> (saves a new draft; this version stays as it is).</p>
                        @include('livewire.admin.partials.strategy-control-panel')
                    @elseif ($draft->status->value === 'rejected')
                        <div class="flex flex-wrap items-center gap-2 border-t border-slate-100 pt-4">
                            <p class="text-sm text-slate-500">Marked not testable as written{{ $draft->decided_at ? ', '.$draft->decided_at->timezone('Asia/Kolkata')->format('j M, g:i A').' IST' : '' }}.{{ $draft->note ? ' Note: '.$draft->note : '' }}</p>
                            <button type="button" class="{{ $btn }}" wire:click="reopen">↺ Reopen this draft</button>
                        </div>
                    @elseif ($draft->note)
                        <p class="border-t border-slate-100 pt-4 text-sm text-slate-500">Note: {{ $draft->note }}</p>
                    @endif
                </div>
            @endif
        </section>

        <section class="{{ $card }} self-start" aria-labelledby="drafts-h">
            <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50/50 px-5 py-3">
                <h2 id="drafts-h" class="text-sm font-semibold text-slate-900">Rule drafts</h2>
                <span class="text-xs text-slate-500">5 a night at most</span>
            </div>
            @if ($drafts->isEmpty())
                <p class="px-5 py-4 text-sm text-slate-500">None yet.</p>
            @else
                <ul class="divide-y divide-slate-100">
                    @foreach ($drafts as $d)
                        <li wire:key="dr{{ $d->id }}">
                            <button type="button" wire:click="openDraft({{ $d->id }})" aria-current="{{ $draft?->id === $d->id ? 'true' : 'false' }}"
                                    class="flex w-full flex-col items-start gap-1 px-5 py-3 text-left transition hover:bg-slate-50 {{ $draft?->id === $d->id ? 'bg-primary-50/60' : '' }}">
                                <span class="text-sm text-slate-900"><b>{{ $d->request_id ? '#'.$d->request_id : 'Draft '.$d->id }}</b> {{ \Illuminate\Support\Str::limit($d->ir['name'] ?? 'Untitled', 32) }}</span>
                                <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $draftPill[$d->status->value] }}">{{ $d->status->label() }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>
    </div>

    <section class="{{ $card }}">
        @if ($requests->isEmpty())
            <x-empty-state title="No requests yet" description="Requests appear here when visitors ask for a strategy to be tested." />
        @else
            <div class="border-b border-slate-100 bg-slate-50/50 px-5 py-3">
                <p class="text-sm text-slate-500"><span class="font-semibold text-slate-700">{{ $requests->count() }}</span> {{ \Illuminate\Support\Str::plural('request', $requests->count()) }}</p>
            </div>
            <ul class="divide-y divide-slate-100">
                @foreach ($requests as $r)
                    <li class="space-y-3 px-5 py-4" wire:key="rq{{ $r->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <a href="{{ $r->url }}" target="_blank" rel="noopener nofollow" class="break-all text-sm font-semibold text-primary-600 hover:text-primary-700">{{ $r->url }}</a>
                                <p class="text-xs text-slate-500">#{{ $r->id }}@if ($r->credit_name) · {{ $r->credit_name }}@endif @if ($r->strategy_key) · Page: {{ $strategies[$r->strategy_key] ?? $r->strategy_key }}@endif</p>
                            </div>
                            <div class="flex items-center gap-2 text-xs">
                                <span class="inline-flex items-center rounded-md px-2 py-0.5 font-medium {{ $pill[$r->status->value] ?? 'bg-slate-100 text-slate-700' }}">{{ $r->status->label() }}</span>
                                <span class="font-mono tabular-nums text-slate-500">{{ $r->votes }} {{ \Illuminate\Support\Str::plural('vote', $r->votes) }}</span>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $r->id }}, 'testing')">Being tested</button>
                            <select class="{{ $input }}" wire:model="link.{{ $r->id }}" aria-label="Strategy page for request {{ $r->id }}">
                                <option value="">Strategy page…</option>
                                @foreach ($strategies as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </select>
                            <button type="button" class="{{ $btnMain }}" wire:click="setStatus({{ $r->id }}, 'tested')">Tested</button>
                            <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $r->id }}, 'declined')">Not testable</button>
                            <button type="button" class="{{ $btn }}" wire:click="setStatus({{ $r->id }}, 'queued')">Back to queue</button>
                        </div>
                        @error('link.'.$r->id)<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
