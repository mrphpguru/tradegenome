@php
    $card = 'overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm';
    $btn = 'inline-flex min-h-9 items-center rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50';
    $btnMain = 'inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700';
    $input = 'rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-900 placeholder:text-slate-400 focus:border-primary-500 focus:ring-primary-500';
    $pill = ['review' => 'bg-amber-50 text-amber-700', 'accepted' => 'bg-emerald-50 text-emerald-700', 'kept' => 'bg-slate-100 text-slate-700', 'new' => 'bg-amber-50 text-amber-700', 'answered' => 'bg-emerald-50 text-emerald-700'];
    $when = static fn ($t) => $t?->timezone('Asia/Kolkata')->format('j M, g:i A');
@endphp

<div class="space-y-6">
    <div>
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Strategy Lab</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Corrections</h1>
        <p class="mt-1 max-w-2xl text-sm text-slate-500">Visitors' rule flags and creators' page claims. Accept a flag once the rule sheet is fixed in a new version (the page then credits the visitor). Otherwise keep the rule with a short public reply.</p>
    </div>

    @if ($done)
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ $done }}</p>
    @endif

    <section class="{{ $card }}">
        <div class="border-b border-slate-100 bg-slate-50/50 px-5 py-4">
            <h2 class="text-sm font-semibold text-slate-900">Rule flags</h2>
            <p class="text-xs text-slate-500">Open ones first. {{ $flags->count() }} {{ \Illuminate\Support\Str::plural('flag', $flags->count()) }}.</p>
        </div>
        @if ($flags->isEmpty())
            <x-empty-state title="No flags yet" description="Flags appear here when a visitor says a rule differs from its source." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($flags as $f)
                    <li class="space-y-3 px-5 py-4" wire:key="fl{{ $f->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900">{{ $names[$f->strategy_key] ?? $f->strategy_key }}</p>
                                <p class="text-xs text-slate-500">#{{ $f->id }} · step {{ $f->step }} · version {{ $f->version }} · {{ $when($f->created_at) }}@if ($f->credit_name) · {{ $f->credit_name }}@endif</p>
                            </div>
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $pill[$f->status->value] ?? 'bg-slate-100 text-slate-700' }}">{{ $f->status->label() }}@if ($f->fixed_in_version) · {{ $f->fixed_in_version }}@endif</span>
                        </div>
                        <blockquote class="rounded-xl border-l-4 border-slate-200 bg-slate-50 px-4 py-2.5 text-sm text-slate-700">“{{ $f->source_says }}”@if ($f->video_time) <span class="text-slate-500">· ▶ {{ $f->video_time }}</span>@endif</blockquote>
                        @if ($f->owner_note)<p class="text-sm text-slate-500"><span class="font-medium text-slate-700">Reply:</span> {{ $f->owner_note }}</p>@endif
                        <div class="flex flex-wrap items-center gap-2">
                            <input type="text" class="{{ $input }} w-28" wire:model="version.{{ $f->id }}" placeholder="Version" aria-label="Fixed in version for flag {{ $f->id }}">
                            <input type="text" class="{{ $input }} min-w-48 flex-1" wire:model="note.{{ $f->id }}" maxlength="300" placeholder="Short public reply (optional)" aria-label="Reply to flag {{ $f->id }}">
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="{{ $btnMain }}" wire:click="answer({{ $f->id }}, 'accepted')">Accepted: fixed</button>
                            <button type="button" class="{{ $btn }}" wire:click="answer({{ $f->id }}, 'kept')">Rule kept</button>
                            <button type="button" class="{{ $btn }}" wire:click="answer({{ $f->id }}, 'review')">Back to review</button>
                        </div>
                        @error('version.'.$f->id)<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    <section class="{{ $card }}">
        <div class="border-b border-slate-100 bg-slate-50/50 px-5 py-4">
            <h2 class="text-sm font-semibold text-slate-900">Creator claims</h2>
            <p class="text-xs text-slate-500">Creators asking about the page on their strategy. New ones first.</p>
        </div>
        @if ($claims->isEmpty())
            <x-empty-state title="No claims yet" description="Claims appear here when a creator writes in about their page." />
        @else
            <ul class="divide-y divide-slate-100">
                @foreach ($claims as $c)
                    <li class="space-y-2 px-5 py-4" wire:key="cl{{ $c->id }}">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold text-slate-900">{{ $c->name }} · {{ $names[$c->strategy_key] ?? $c->strategy_key }}</p>
                                <p class="text-xs text-slate-500">#{{ $c->id }} · {{ $when($c->created_at) }}</p>
                            </div>
                            <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $pill[$c->status] ?? 'bg-slate-100 text-slate-700' }}">{{ ucfirst($c->status) }}</span>
                        </div>
                        <p class="flex flex-wrap gap-x-3 text-sm">
                            <a class="break-all font-medium text-primary-600 hover:text-primary-700" href="{{ $c->profile_url }}" target="_blank" rel="noopener nofollow">{{ $c->profile_url }}</a>
                            <a class="font-medium text-primary-600 hover:text-primary-700" href="mailto:{{ $c->email }}">{{ $c->email }}</a>
                        </p>
                        @if ($c->message)<p class="text-sm text-slate-700">{{ $c->message }}</p>@endif
                        @if ($c->status === 'new')
                            <button type="button" class="{{ $btn }}" wire:click="claimDone({{ $c->id }})">Mark answered</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
