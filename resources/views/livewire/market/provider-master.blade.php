{{-- Provider / API Master — one card per source. Operational facts only. --}}
<div class="space-y-4">

    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <div>
            <h2 class="text-lg font-semibold text-slate-900">Provider / API Master</h2>
            <p class="text-xs text-slate-500">
                Every configured source. Coverage counts only instruments TradeGenome has onboarded —
                not the provider's catalogue.
            </p>
        </div>
        <span class="text-[11px] text-slate-400">Health from the canonical acquisition path, last 24h</span>
    </div>

    @foreach ($providers as $p)
        @php
            $tone = match ($p['health']) {
                'HEALTHY' => ['border-emerald-200 bg-emerald-50', 'text-emerald-700', 'bg-emerald-500'],
                'DEGRADED' => ['border-amber-200 bg-amber-50', 'text-amber-700', 'bg-amber-500'],
                'UNAVAILABLE' => ['border-rose-200 bg-rose-50', 'text-rose-700', 'bg-rose-500'],
                default => ['border-slate-200 bg-slate-50', 'text-slate-500', 'bg-slate-300'],
            };
        @endphp

        <div class="overflow-hidden rounded-xl border border-slate-200 bg-white">
            {{-- Header: identity + the one state that matters --}}
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 px-5 py-3">
                <div class="flex items-center gap-3">
                    <span class="text-sm font-semibold text-slate-900">{{ $p['label'] }}</span>
                    <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-600">{{ $p['type'] }}</span>

                    @if (! $p['canonical'])
                        <span class="rounded bg-violet-50 px-1.5 py-0.5 text-[11px] font-medium text-violet-700"
                              title="Configured, but no adapter is wired into canonical acquisition yet">
                            not canonical yet
                        </span>
                    @endif
                    @if (($p['lane'] ?? null) && $p['lane'] !== 'collection')
                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-500">{{ $p['lane'] }} lane</span>
                    @endif
                </div>

                <div class="flex items-center gap-3">
                    <span class="text-[11px] text-slate-500">
                        auth
                        <span class="font-medium {{ $p['auth'] === 'OK' ? 'text-emerald-700' : ($p['auth'] === 'FAILED' ? 'text-rose-700' : 'text-slate-500') }}">
                            {{ $p['auth'] }}
                        </span>
                    </span>
                    <span class="inline-flex items-center gap-1.5 rounded-full border px-2 py-0.5 text-xs font-medium {{ $tone[0] }} {{ $tone[1] }}">
                        <span class="h-1.5 w-1.5 rounded-full {{ $tone[2] }}"></span>{{ $p['health'] }}
                    </span>
                </div>
            </div>

            <div class="grid gap-5 px-5 py-4 md:grid-cols-3">

                {{-- Coverage + activity --}}
                <div class="space-y-3">
                    <div>
                        <div class="text-[11px] uppercase tracking-wide text-slate-400">Mapping coverage</div>
                        <div class="mt-1 flex items-baseline gap-2">
                            <span class="text-lg font-semibold text-slate-900">{{ $p['mapping']['mapped'] }}</span>
                            <span class="text-xs text-slate-500">of {{ $p['mapping']['onboarded'] }} onboarded instruments</span>
                        </div>
                        <div class="mt-1.5 h-1.5 w-full overflow-hidden rounded-full bg-slate-100">
                            <div class="h-full rounded-full bg-slate-400" style="width: {{ min(100, $p['mapping']['percent']) }}%"></div>
                        </div>
                    </div>

                    <div class="text-[11px] text-slate-500">
                        <div>last canonical write ·
                            <span class="font-mono">{{ $p['last_success'] ?? '—' }}</span>
                        </div>
                        <div>last routed success ·
                            <span class="font-mono">{{ $p['last_routed_success'] ?? '—' }}</span>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-1.5 text-[11px]">
                        <span class="rounded bg-emerald-50 px-1.5 py-0.5 text-emerald-700">served {{ $p['recent']['used'] }}</span>
                        <span class="rounded {{ $p['recent']['rate_limited'] > 0 ? 'bg-amber-50 text-amber-700' : 'bg-slate-50 text-slate-500' }} px-1.5 py-0.5">
                            rate-limited {{ $p['recent']['rate_limited'] }}
                        </span>
                        <span class="rounded {{ $p['recent']['failed'] > 0 ? 'bg-rose-50 text-rose-700' : 'bg-slate-50 text-slate-500' }} px-1.5 py-0.5">
                            failed {{ $p['recent']['failed'] }}
                        </span>
                        <span class="rounded bg-slate-50 px-1.5 py-0.5 text-slate-500">skipped {{ $p['recent']['skipped'] }}</span>
                    </div>

                    @if ($p['last_failure'])
                        <div class="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-[11px] text-slate-600">
                            <span class="font-medium text-slate-700">last failure</span>
                            · {{ $p['last_failure']['outcome'] }}
                            <span class="font-mono text-slate-400">{{ $p['last_failure']['at'] }}</span>
                            @if ($p['last_failure']['detail'])
                                <div class="mt-0.5 text-slate-500">{{ $p['last_failure']['detail'] }}</div>
                            @endif
                        </div>
                    @endif
                </div>

                {{-- Capabilities --}}
                <div>
                    <div class="text-[11px] uppercase tracking-wide text-slate-400">Capabilities</div>
                    @forelse ($p['capabilities'] as $c)
                        <div class="mt-1.5 flex items-start justify-between gap-2 text-xs">
                            <span class="text-slate-700">
                                {{ $c['fact'] }}
                                @if ($c['venue'] !== '*')<span class="text-slate-400">· {{ $c['venue'] }}</span>@endif
                            </span>
                            <span @class([
                                'shrink-0 rounded px-1.5 py-0.5 text-[11px] font-medium',
                                'bg-emerald-50 text-emerald-700' => $c['status'] === 'SUPPORTED',
                                'bg-amber-50 text-amber-700' => $c['status'] === 'UNVERIFIED',
                                'bg-slate-100 text-slate-500' => $c['status'] === 'UNSUPPORTED',
                            ])>{{ $c['status'] }}</span>
                        </div>
                        @if ($c['note'])
                            <div class="text-[11px] text-slate-400">{{ $c['note'] }}</div>
                        @endif
                    @empty
                        <p class="mt-1.5 text-xs text-slate-400">No capabilities declared — nothing is routable here.</p>
                    @endforelse
                </div>

                {{-- Limits + demerits --}}
                <div class="space-y-3">
                    <div>
                        <div class="text-[11px] uppercase tracking-wide text-slate-400">Known limits</div>
                        @forelse ($p['limits'] as $l)
                            <div class="mt-1 flex items-baseline justify-between gap-2 text-xs">
                                <span class="text-slate-600">{{ str_replace('_', ' ', $l['name']) }}</span>
                                <span class="font-mono text-slate-800">{{ $l['value'] }}
                                    <span class="font-sans text-[10px] text-slate-400">{{ $l['source'] }}</span>
                                </span>
                            </div>
                        @empty
                            <p class="mt-1 text-xs text-slate-400">None established — capacity unknown, not unlimited.</p>
                        @endforelse
                        @if ($p['requests'])
                            <div class="mt-3 text-[11px] uppercase tracking-wide text-slate-400">Requests sent</div>
                            @foreach ([['last minute', 'last_minute'], ['busiest second, last minute', 'peak_second'], ['today (UTC)', 'today']] as [$label, $k])
                                <div class="mt-1 flex items-baseline justify-between gap-2 text-xs">
                                    <span class="text-slate-600">{{ $label }}</span>
                                    <span class="font-mono text-slate-800">{{ number_format($p['requests'][$k]) }}</span>
                                </div>
                            @endforeach
                        @endif
                    </div>

                    @if ($p['demerits'] !== [])
                        <div>
                            <div class="text-[11px] uppercase tracking-wide text-slate-400">Known limitations</div>
                            <ul class="mt-1 space-y-1">
                                @foreach ($p['demerits'] as $d)
                                    <li class="flex gap-1.5 text-[11px] leading-snug text-slate-600">
                                        <span class="text-slate-300">·</span><span>{{ $d }}</span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            </div>
        </div>
    @endforeach
</div>
