<div wire:poll.30s class="mx-auto max-w-7xl space-y-6 px-4 py-6 sm:px-6 lg:px-8">
    @php
        $m = $c->match;
        $coldStart = $m->isColdStart();
        $score = $m->score;
        $band = $score === null ? 'slate' : ($score >= 60 ? 'emerald' : ($score >= 40 ? 'amber' : 'rose'));
        $arcColor = ['emerald' => 'text-emerald-500', 'amber' => 'text-amber-500', 'rose' => 'text-rose-500', 'slate' => 'text-slate-300'][$band];
        $scoreColor = ['emerald' => 'text-emerald-600', 'amber' => 'text-amber-600', 'rose' => 'text-rose-600', 'slate' => 'text-slate-900'][$band];
        $accentBar = ['emerald' => 'from-emerald-500/0 via-emerald-500/50 to-emerald-500/0', 'amber' => 'from-amber-500/0 via-amber-500/50 to-amber-500/0', 'rose' => 'from-rose-500/0 via-rose-500/50 to-rose-500/0', 'slate' => 'from-slate-300/0 via-slate-300/50 to-slate-300/0'][$band];
        $noTrade = $coldStart || ($score !== null && $score < 40);
        $circ = 263.894; // 2·π·42
        $offset = $score === null ? $circ : $circ * (1 - $score / 100);
        $progress = $m->needed > 0 ? min(100, round($m->sampleSize / $m->needed * 100)) : 0;
        $dirLabel = fn ($d) => ['bull' => 'Bullish', 'bear' => 'Bearish', 'neutral' => 'Neutral'][$d] ?? ucfirst($d);
        $tierClass = [
            'High' => 'bg-emerald-50 text-emerald-700 ring-emerald-200',
            'Medium' => 'bg-sky-50 text-sky-700 ring-sky-200',
            'Low' => 'bg-slate-50 text-slate-500 ring-slate-200',
            'Validating' => 'bg-amber-50 text-amber-700 ring-amber-200',
        ];
        $base = 'livewire.market.partials.cockpit';
    @endphp

    {{-- Top bar --}}
    <div class="flex items-center justify-between gap-2">
        <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 text-sm font-medium text-slate-400 transition hover:text-slate-700">‹ Markets</a>
        <div class="flex items-center gap-2">
            <span class="text-lg font-bold tracking-tight text-slate-900">{{ $c->symbol }}</span>
            <span @class([
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-semibold ring-1',
                'bg-emerald-50 text-emerald-700 ring-emerald-200' => $c->marketOpen,
                'bg-slate-50 text-slate-500 ring-slate-200' => ! $c->marketOpen,
            ])>
                <span @class(['h-1.5 w-1.5 rounded-full', 'animate-pulse bg-emerald-500' => $c->marketOpen, 'bg-slate-400' => ! $c->marketOpen])></span>
                {{ $c->mode }}
            </span>
        </div>
        <div class="inline-flex rounded-full bg-slate-100 p-0.5 text-xs">
            <button wire:click="setView('simple')" @class(['rounded-full px-3 py-1 font-semibold transition', 'bg-white text-slate-900 shadow-sm' => $this->view === 'simple', 'text-slate-400' => $this->view !== 'simple'])>Simple</button>
            <button wire:click="setView('pro')" @class(['rounded-full px-3 py-1 font-semibold transition', 'bg-white text-slate-900 shadow-sm' => $this->view === 'pro', 'text-slate-400' => $this->view !== 'pro'])>Pro</button>
        </div>
    </div>

    @if ($this->view === 'pro')
        {{-- PRO — trader-left / market-right (§2). Density rises on the market side only. --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-5 lg:items-start">
            <div class="space-y-6 lg:col-span-2">
                <div class="px-1 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-400">You</div>
                @include($base.'.status-hero')
                @include($base.'.edge-here')
                @include($base.'.no-trade')
            </div>
            <div class="space-y-6 lg:col-span-3">
                <div class="px-1 text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-400">The market</div>
                @include($base.'.market-gps')
                @include($base.'.focused-chain')
                @include($base.'.active-setups')
            </div>
        </div>
    @else
        {{-- SIMPLE — hero-dominant column + market/setups side rail; single stack on mobile. --}}
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3 lg:items-start">
            <div class="space-y-6 lg:col-span-2">
                @include($base.'.status-hero')
                @include($base.'.no-trade')
                @include($base.'.edge-here')
            </div>
            <div class="space-y-6">
                @include($base.'.market-gps')
                @include($base.'.active-setups')
            </div>
        </div>
    @endif

    {{-- Drill-downs --}}
    <div class="flex flex-wrap items-center gap-2 px-1">
        <a href="{{ route('oi-terminal') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm transition hover:border-slate-300 hover:text-slate-900">OI terminal ›</a>
        <a href="{{ route('markets') }}" class="inline-flex items-center gap-1 rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-xs font-medium text-slate-600 shadow-sm transition hover:border-slate-300 hover:text-slate-900">Market watch ›</a>
    </div>
</div>
