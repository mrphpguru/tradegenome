{{-- The builder's first screen (owner 20 Dec 2026: "one builder but different view for different market"): pick the pack,
     then only that pack's assets, what can be traded and the timeframe (config/market_packs.json via MarketPacks). --}}
@php
    $pick = $pickPack !== '' ? collect($packs)->firstWhere('id', $pickPack) : null;
    $asset = $pick ? collect($pick['assets'])->firstWhere('id', $pickAsset) : null;
    $ready = $asset && $asset['status'] === 'built' && $asset['market'] !== null;
    $step = 'text-xs font-semibold uppercase tracking-[0.14em] text-slate-500';
@endphp
<div class="mx-auto max-w-4xl space-y-6">
    <div>
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Step 1 of 2 · Market</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Start building a strategy</h1>
        <p class="mt-1 max-w-2xl text-sm text-slate-500">Pick the market first. The builder then shows only what that market can trade.</p>
    </div>

    <section aria-labelledby="mk1-h" class="space-y-3">
        <h2 id="mk1-h" class="{{ $step }}">1 · Market</h2>
        <div class="grid gap-3 sm:grid-cols-3">
            @foreach ($packs as $p)
                <button type="button" wire:click="choosePack('{{ $p['id'] }}')" aria-pressed="{{ $pickPack === $p['id'] ? 'true' : 'false' }}"
                    @class(['flex min-h-28 flex-col gap-2 rounded-2xl border bg-white p-4 text-left shadow-sm transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary-500',
                        'border-primary-500 ring-2 ring-primary-500/30' => $pickPack === $p['id'],
                        'border-slate-200 hover:border-slate-300' => $pickPack !== $p['id']])>
                    <span class="flex w-full items-center justify-between gap-2">
                        <span class="text-lg font-semibold text-slate-900">{{ $p['name'] }}</span>
                        <span @class(['rounded-md px-2 py-0.5 text-xs font-medium',
                            'bg-primary-50 text-primary-700' => $p['status'] === 'built',
                            'bg-amber-50 text-amber-800' => $p['status'] !== 'built'])>{{ $p['status'] === 'built' ? $p['tag'] : 'Coming' }}</span>
                    </span>
                    <span class="text-sm text-slate-600">{{ $p['words'] }}</span>
                </button>
            @endforeach
        </div>
    </section>

    @php $fromVideo = $ir['source']['instrument'] ?? null; @endphp
    @if ($fromVideo && ! empty($fromVideo['said']))
        {{-- owner 28 Dec 2026: the program fills this screen from the video and says where each pick came from --}}
        <section aria-label="From the video" class="space-y-1 rounded-2xl border border-emerald-200 bg-emerald-50/60 px-4 py-3">
            @foreach ($fromVideo['said'] as $line)
                <p class="text-sm text-emerald-900">{{ $line }}</p>
            @endforeach
            <p class="text-xs text-emerald-800">Change any pick below if the video means something else. <button type="button" wire:click="toCheck" class="font-medium underline">Open the whole rule page</button></p>
        </section>
    @endif

    @if ($pick)
        <section aria-labelledby="mk2-h" class="space-y-5 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm sm:p-5" wire:key="pack-{{ $pick['id'] }}">
            <h2 id="mk2-h" class="sr-only">{{ $pick['name'] }} choices</h2>

            <div class="space-y-2">
                <p class="{{ $step }}" id="mk-asset">2 · {{ $pick['id'] === 'nse' ? 'Index or stock' : ($pick['id'] === 'crypto' ? 'Pair' : 'Commodity') }}</p>
                <div class="flex flex-wrap gap-2" role="group" aria-labelledby="mk-asset">
                    @foreach ($pick['assets'] as $a)
                        <button type="button" class="tg-bpick" wire:click="chooseAsset('{{ $a['id'] }}')" aria-pressed="{{ $pickAsset === $a['id'] ? 'true' : 'false' }}">
                            {{ $a['name'] }}@if ($a['status'] !== 'built')<span class="ml-1 text-xs font-normal text-slate-400">soon</span>@endif
                        </button>
                    @endforeach
                </div>
            </div>

            @if ($ready)
                <div class="space-y-2">
                    <p class="{{ $step }}" id="mk-trade">3 · What you trade</p>
                    <div class="flex flex-wrap gap-2" role="group" aria-labelledby="mk-trade">
                        @foreach ($asset['trades'] as $t)
                            <button type="button" class="tg-bpick" wire:click="chooseTrade('{{ $t }}')" aria-pressed="{{ $pickTrade === $t ? 'true' : 'false' }}">{{ $packTrades[$t]['name'] }}</button>
                        @endforeach
                    </div>
                    @if ($pickTrade !== '')<p class="text-xs text-slate-500">{{ $packTrades[$pickTrade]['words'] }}</p>@endif
                </div>

                @php $sizes = $this->sizes(); @endphp
                @if ($sizes !== [])
                    <div class="space-y-2">
                        <p class="{{ $step }}" id="mk-size">4 · Contract size</p>
                        <div class="flex flex-wrap gap-2" role="group" aria-labelledby="mk-size">
                            @foreach ($sizes as $z)
                                <button type="button" class="tg-bpick" wire:click="chooseSize('{{ $z['id'] }}')" aria-pressed="{{ $pickSize === $z['id'] ? 'true' : 'false' }}">
                                    {{ $z['name'] }} <span class="ml-1 text-xs font-normal text-slate-500">{{ $z['lot_words'] }}</span>
                                </button>
                            @endforeach
                        </div>
                        <p class="text-xs text-slate-500">Every size is priced from the main contract's chart and option chain; only the lot changes the rupees.@if ($pickTrade !== 'futures') Sizes with no options on MCX show under Futures.@endif</p>
                    </div>
                @endif

                <div class="space-y-2">
                    <p class="{{ $step }}" id="mk-tf">{{ $sizes !== [] ? 5 : 4 }} · Chart timeframe</p>
                    <div class="tg-bseg" role="group" aria-labelledby="mk-tf">
                        @foreach ($packTfs as $tf)
                            <button type="button" wire:click="chooseTf('{{ $tf }}')" aria-pressed="{{ $pickTf === $tf ? 'true' : 'false' }}" class="font-mono">{{ strtoupper($tf) }}</button>
                        @endforeach
                    </div>
                </div>

                <div class="space-y-1">
                    <label for="mk-name" class="{{ $step }} block">Name <span class="font-normal normal-case tracking-normal text-slate-400">(optional)</span></label>
                    <input id="mk-name" type="text" wire:model.blur="pickName" maxlength="80" placeholder="{{ $this->autoName() }}"
                        class="min-h-9 w-full rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500 sm:w-96">
                </div>
            @endif

            <p class="text-xs text-slate-500">
                {{ \App\Domain\StrategyCompiler\Blocks\MarketPacks::hoursWords($pick) }}.
                @if ($pick['private']) Results stay private. @endif
            </p>

            @if ($asset && ! $ready)
                <p class="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-800">{{ $pick['planned_why'] ?? 'Not in the builder yet: we have no test data for it.' }}</p>
            @endif

            <button type="button" wire:click="startBuilding" @disabled(! $ready)
                class="inline-flex min-h-10 w-full items-center justify-center rounded-xl bg-primary-600 px-4 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-40 sm:w-auto">
                Start building →
            </button>
        </section>
    @endif

    <section aria-labelledby="mk-or-h" class="space-y-3">
        <h2 id="mk-or-h" class="{{ $step }}">Or start from</h2>
        <div class="flex flex-wrap items-center gap-2">
            <label for="start" class="sr-only">A saved draft or the example</label>
            <select id="start" wire:model.live="start" class="min-h-9 min-w-0 max-w-full rounded-xl border border-slate-200 bg-white px-3 py-1.5 pr-8 text-sm text-slate-900">
                <option value="">A saved draft or the example…</option>
                <option value="sample">Example: London pullback</option>
                @foreach ($drafts as $d)
                    <option value="draft:{{ $d->id }}">Draft #{{ $d->id }} · {{ \Illuminate\Support\Str::limit($d->summary ?: ($d->ir['name'] ?? 'rule'), 48) }}</option>
                @endforeach
            </select>
        </div>
        <livewire:admin.builder-video />
    </section>
</div>
