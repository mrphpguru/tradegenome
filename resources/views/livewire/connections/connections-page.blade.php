@php
    $card = 'rounded-2xl border border-slate-200 bg-white';
    $ist = static fn ($t) => $t ? \Carbon\CarbonImmutable::parse($t)->setTimezone('Asia/Kolkata')->format('j M H:i') : null;
@endphp

<div class="space-y-6" wire:poll.20s>
    <div>
        <p class="text-xs font-semibold uppercase tracking-[0.18em] text-primary-600">Settings</p>
        <h1 class="mt-1 text-2xl font-semibold tracking-tight text-slate-900 sm:text-3xl">Connections</h1>
        <p class="mt-1 max-w-2xl text-sm text-slate-500">
            Every API key TradeGenome and Sentinel use, whether it works, and where it is kept. A saved key is never shown again, not even to you: only its last 4 characters.
        </p>
    </div>

    @if (session('connections_saved'))
        <p class="rounded-xl bg-emerald-50 px-4 py-2.5 text-sm text-emerald-700" role="status">{{ session('connections_saved') }}</p>
    @endif

    @if ($health['ip'])
        <p class="text-sm text-slate-600">This line's public IP now: <span class="font-semibold text-slate-900">{{ $health['ip'] }}</span>. An IP-bound key works only when its allowed IP on the broker's site is this one.</p>
    @endif

    <section class="{{ $card }} divide-y divide-slate-100" aria-label="API keys">
        @foreach ($slots as $slot => $s)
            @php
                $h = $s['health'] ? ($health['keys'][$s['health']] ?? null) : null;
                $row = $saved[$slot] ?? null;
            @endphp
            <div class="p-4 sm:p-5" wire:key="slot-{{ $slot }}">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <h2 class="text-base font-semibold text-slate-900">{{ $s['label'] }}</h2>
                        <p class="text-sm text-slate-600">{{ $s['used_for'] }}</p>
                        <p class="mt-1 text-xs text-slate-500">
                            @if ($s['managed'] && $row)
                                Kept in TradeGenome · ····{{ $row->key_last4 }} · saved {{ $ist($row->updated_at) }} IST
                            @elseif ($s['managed'])
                                Still read from {{ $s['env'] }} until you save it here
                            @else
                                Kept in {{ $s['env'] }}
                            @endif
                            @if ($s['ip_bound']) · bound to one IP on the broker's site @endif
                        </p>
                    </div>
                    <div class="shrink-0 text-sm">
                        @if ($h === null && $s['health'])
                            <span class="text-slate-500">○ not checked yet</span>
                        @elseif ($h !== null && ($h['ok'] ?? false))
                            <span class="font-medium text-emerald-700">🟢 works</span>
                        @elseif ($h !== null)
                            <span class="font-medium text-rose-700">🔴 refused{{ ! empty($h['since']) ? ' since '.$ist($h['since']).' IST' : '' }}</span>
                        @else
                            <span class="text-slate-500">status on its feed's health (phase 2)</span>
                        @endif
                    </div>
                </div>
                @if ($h !== null && ! ($h['ok'] ?? false) && ! empty($h['why']))
                    <p class="mt-2 break-words rounded-xl bg-rose-50 px-3 py-2 text-xs text-rose-800">{{ $h['why'] }}</p>
                @endif

                @if ($s['managed'])
                    @if ($editing === $slot)
                        <div class="mt-3 grid gap-3 rounded-xl border border-primary-200 bg-primary-50 p-4">
                            @foreach ($s['fields'] as $field => $label)
                                <div>
                                    <label for="v-{{ $slot }}-{{ $field }}" class="text-sm font-medium text-slate-900">{{ $label }}</label>
                                    <input id="v-{{ $slot }}-{{ $field }}" type="password" wire:model="values.{{ $field }}" autocomplete="off" spellcheck="false"
                                           class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 font-mono text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500">
                                </div>
                            @endforeach
                            @error('values') <p class="text-sm text-rose-600" role="alert">{{ $message }}</p> @enderror
                            <div>
                                <label for="pw-{{ $slot }}" class="text-sm font-medium text-slate-900">Your password, to save</label>
                                <input id="pw-{{ $slot }}" type="password" wire:model="password" wire:keydown.enter="save" autocomplete="current-password"
                                       class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500">
                                @error('password') <p class="mt-1 text-sm text-rose-600" role="alert">{{ $message }}</p> @enderror
                            </div>
                            <p class="text-xs text-slate-600">Paste the key and secret from the broker's site. Never send them in a chat. After saving, nobody can read them back here.</p>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" wire:click="save" class="min-h-[2.75rem] rounded-xl bg-primary-600 px-4 py-2 text-sm font-medium text-white hover:bg-primary-700">Save key</button>
                                <button type="button" wire:click="cancel" class="min-h-[2.75rem] rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
                            </div>
                        </div>
                    @else
                        <button type="button" wire:click="edit('{{ $slot }}')" class="mt-3 min-h-[2.75rem] rounded-xl border border-slate-200 bg-white px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Replace key…</button>
                    @endif
                @endif
            </div>
        @endforeach
    </section>

    @if ($health['checked_at'])
        <p class="text-xs text-slate-500">Status from the Feed Guard's key check, {{ $ist($health['checked_at']) }} IST (every minute).@if (($health['age_s'] ?? 0) > 300) <span class="font-medium text-amber-700"> The check is {{ intdiv($health['age_s'], 60) }} min old: is the Feed Guard running?</span>@endif</p>
    @endif

    <section class="{{ $card }} p-4 sm:p-5" aria-labelledby="hist-h">
        <h2 id="hist-h" class="text-base font-semibold text-slate-900">History</h2>
        @if ($history->isEmpty())
            <p class="mt-2 text-sm text-slate-500">No key changed here yet.</p>
        @else
            <ul class="mt-2 space-y-1 text-sm text-slate-700">
                @foreach ($history as $c)
                    <li>{{ $ist($c->created_at) }} IST · {{ $slots[$c->slot]['label'] ?? $c->slot }} · {{ $c->old_last4 ? '····'.$c->old_last4 : 'from .env' }} → ····{{ $c->new_last4 }} · {{ $c->channel }}</li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
