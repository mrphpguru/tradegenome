@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    $btnMain = 'inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700';
    $input = 'rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500';
    $pill = ['queued' => 'bg-slate-100 text-slate-700', 'testing' => 'bg-primary-50 text-primary-700', 'tested' => 'bg-emerald-50 text-emerald-700', 'declined' => 'bg-rose-50 text-rose-700'];
@endphp

<div class="space-y-6">
    <div>
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Strategy Lab</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Test requests</h1>
        <p class="mt-1 max-w-xl text-sm text-slate-500">What visitors asked to be tested, most votes first. Mark one tested and pick its page: that page then says "tested because N of you asked".</p>
    </div>

    @if ($done)
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ $done }}</p>
    @endif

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
