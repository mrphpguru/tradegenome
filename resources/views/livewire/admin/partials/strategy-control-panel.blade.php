{{-- Strategy control panel (mockup 115, owner 14 Dec 2026), inside an approved draft's card. Phase 1: Test now + runs + result + history. --}}
@php
    $pending = $runs->contains(fn ($r) => in_array($r->status->value, ['queued', 'running'], true));
    $irMarket = $version->ir['market'] ?? '';
    $canTest = isset($markets[$irMarket]);
@endphp
<div class="space-y-4" @if ($pending) wire:poll.10s @endif>
    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="rounded-xl border border-slate-200 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Test now</h3>
            <p class="mt-0.5 text-xs text-slate-500">Runs on the T40 within minutes. Fees, 1,000 random same-risk runs, and on the official test the sealed last 2 months and a second market.</p>
            @if ($canTest)
                <div class="mt-3 flex flex-wrap items-end gap-2">
                    <div>
                        <label for="test-period" class="block text-xs text-slate-500">Period</label>
                        <select id="test-period" wire:model.live="testPeriod" class="{{ $input }}">
                            @foreach ($periods as $k => $label)<option value="{{ $k }}">{{ $label }}</option>@endforeach
                        </select>
                    </div>
                    <div>
                        <label for="test-market" class="block text-xs text-slate-500">Market</label>
                        <select id="test-market" wire:model="testMarket" class="{{ $input }}">
                            @foreach ($markets as $k => [$name, $second])
                                <option value="{{ $k === $irMarket ? '' : $k }}">{{ $name }}{{ $k === $irMarket ? ' (the rule\'s market)' : '' }} · 2nd {{ $markets[$second][0] }}</option>
                            @endforeach
                        </select>
                    </div>
                    @if ($testPeriod === 'custom')
                        <div>
                            <label for="test-from" class="block text-xs text-slate-500">From</label>
                            <input id="test-from" type="date" wire:model="testFrom" min="2026-01-01" class="{{ $input }}">
                        </div>
                        <div>
                            <label for="test-to" class="block text-xs text-slate-500">To</label>
                            <input id="test-to" type="date" wire:model="testTo" min="2026-01-01" class="{{ $input }}">
                        </div>
                    @endif
                    <button type="button" class="{{ $btnMain }}" wire:click="testNow" wire:loading.attr="disabled">▶ Test now</button>
                </div>
                <p class="mt-2 text-xs text-slate-500">Our data: CoinDCX 1-minute candles from Jan 2026 (gold from 9 Jan). Only “All our data” gives the official verdict, once per version and market. Explore runs stop where the sealed 2 months begin and never change the verdict. A full 1 year opens in Jan 2027.</p>
            @else
                <p class="mt-2 text-sm text-slate-700">This rule is for {{ strtoupper($irMarket) }}. We have no test data for it in the bench yet (only CoinDCX gold, silver, crude and natural gas).</p>
            @endif
        </div>

        <div class="rounded-xl border border-slate-200 px-4 py-3">
            <h3 class="text-sm font-semibold text-slate-900">Result</h3>
            @if ($official)
                @php $res = $official->result; $badge = \App\Domain\PublicLab\DTOs\LabStrategyPage::badge(['code' => $res['verdict'] ?? null, 'words' => '']); @endphp
                <p class="mt-1 text-sm text-slate-700">
                    @if ($badge)<span class="mr-1 inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $verdictTone($res['verdict'] ?? null) }}">{{ $badge['text'] }}</span>@endif
                    on {{ $res['trades'] ?? 0 }} trades, {{ $r1($res['net_r'] ?? null) }} R after costs.
                    @if (isset($res['sealed']['trades'])) Sealed months: {{ $res['sealed']['trades'] }} trades, {{ $r1($res['sealed']['net_r'] ?? null) }} R.@endif
                    @if (isset($res['second_market']['net_r'])) {{ $markets[$res['second_market']['market'] ?? ''][0] ?? ($res['second_market']['market_name'] ?? 'Second market') }}: {{ $r1($res['second_market']['net_r']) }} R.@endif
                </p>
                @if ($res['verdict_basis'] ?? null)<p class="mt-1 text-xs text-slate-500">{{ $res['verdict_basis'] }}</p>@endif
            @else
                <p class="mt-1 text-sm text-slate-500">No official test yet. Run “All our data” to get the verdict.</p>
            @endif
        </div>
    </div>

    <div class="overflow-hidden rounded-xl border border-slate-200">
        <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50/50 px-4 py-2">
            <h3 class="text-sm font-semibold text-slate-900">Test runs</h3>
            <span class="text-xs text-slate-500">{{ $pending ? 'Checking every 10 s' : 'Newest first' }}</span>
        </div>
        @if ($runs->isEmpty())
            <p class="px-4 py-3 text-sm text-slate-500">None yet.</p>
        @else
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-slate-500">
                        <tr>
                            <th class="whitespace-nowrap px-3 py-2 font-medium">Run</th><th class="whitespace-nowrap px-3 py-2 font-medium">Market · period</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">Trades</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Won</th>
                            <th class="whitespace-nowrap px-3 py-2 text-right font-medium">R net</th><th class="whitespace-nowrap px-3 py-2 text-right font-medium">Beats random</th>
                            <th class="whitespace-nowrap px-3 py-2 font-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($runs as $r)
                            @php $res = $r->result ?? []; @endphp
                            <tr wire:key="run{{ $r->id }}">
                                <td class="whitespace-nowrap px-3 py-2 text-slate-700">{{ $ist($r->created_at) }}</td>
                                <td class="min-w-28 px-3 py-2 text-slate-700">{{ $markets[$r->market][0] ?? $r->market }} · {{ $r->isOfficial() ? 'all data' : ($r->period === 'custom' ? $r->from_date?->format('j M').'–'.$r->to_date?->format('j M') : $r->period) }}@unless ($r->isOfficial()) <span class="text-xs text-slate-500">explore</span>@endunless</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ $res['trades'] ?? '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ isset($res['win_pct']) ? $res['win_pct'].' %' : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums {{ ($res['net_r'] ?? 0) < 0 ? 'text-rose-600' : (($res['net_r'] ?? 0) > 0 ? 'text-emerald-600' : '') }}">{{ array_key_exists('net_r', $res) ? $r1($res['net_r']) : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ isset($res['random_beaten_pct']) ? $res['random_beaten_pct'].' %' : '—' }}</td>
                                <td class="whitespace-nowrap px-3 py-2">
                                    <span class="inline-flex items-center rounded-md px-2 py-0.5 text-xs font-medium {{ $runPill[$r->status->value] }}" @if ($r->error) title="{{ $r->error }}" @endif>{{ $r->status->label() }}</span>
                                    @if ($r->status->value === 'done' && ($res['trades'] ?? 0) < 10) <span class="block text-xs text-slate-500">few trades</span>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <div class="rounded-xl border border-dashed border-slate-200 px-4 py-3 text-slate-500">
            <h3 class="text-sm font-semibold">Paper trade, live alerts, One-click, Auto</h3>
            <p class="mt-1 text-sm">Coming next, in that order. Paper opens after the official test; live alerts after 30 paper trades within the backtest's range; One-click and Auto go through the Auto trade page with your PIN.</p>
        </div>
        <div class="overflow-hidden rounded-xl border border-slate-200">
            <div class="border-b border-slate-100 bg-slate-50/50 px-4 py-2"><h3 class="text-sm font-semibold text-slate-900">History</h3></div>
            <ul class="divide-y divide-slate-100 text-sm">
                @foreach ($history as $h)
                    <li class="px-4 py-2 text-slate-700"><span class="text-slate-500">{{ $ist($h['at']) }} · {{ $h['who'] }} ·</span> {{ $h['what'] }}</li>
                @endforeach
            </ul>
        </div>
    </div>
</div>
