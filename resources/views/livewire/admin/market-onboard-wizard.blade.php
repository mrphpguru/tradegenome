{{-- Onboard wizard · Alpine owns every tick (instant); Livewire runs only on search + Review/Save --}}
@php
    use App\Domain\MarketData\MarketServices\StorageEstimator;

    $tile = 'flex w-full items-start gap-2.5 rounded-lg border px-3.5 py-3 text-left transition';
    $tileOn = 'border-primary-300 bg-primary-50 text-primary-800';
    $tileOff = 'border-slate-200 bg-white text-slate-700 hover:border-slate-300 hover:bg-slate-50';

    $chip = 'rounded-full border px-3 py-1 text-xs font-medium transition';
    $chipOn = 'border-primary-300 bg-primary-50 text-primary-700';
    $chipOff = 'border-slate-200 bg-white text-slate-600 hover:bg-slate-50';

    $seg = 'rounded-md px-2.5 py-1 text-xs font-medium transition';
    $segOn = 'bg-white text-primary-700 shadow-sm';
    $segOff = 'text-slate-500 hover:text-slate-800';

    $label = 'text-xs font-medium uppercase tracking-wide text-slate-500';
    $inset = 'rounded-lg border border-slate-200 bg-slate-50/60 p-3';
@endphp

{{-- No `overflow-hidden` here: the results list is absolutely positioned and overflows the card
     by design. `relative z-20` lifts the whole wizard above the cards that follow it, otherwise
     the list paints underneath "Currently collecting". --}}
<div class="relative z-20 rounded-xl border border-slate-200 bg-white"
     x-data="marketOnboardWizard(@js(['selected' => $selected, 'prefill' => $prefill]))"
     @market-onboard-reset.window="resetForm()"
     @market-onboard-focus.window="$el.scrollIntoView({ behavior: 'smooth', block: 'start' })">

    {{-- ── Search ─────────────────────────────────────────────────────────── --}}
    <div class="border-b border-slate-100 p-5">
        <h2 class="text-sm font-semibold text-slate-900">
            {{ $prefill ? 'Edit what we collect' : 'Onboard an instrument' }}
        </h2>
        <p class="mt-0.5 text-xs text-slate-500">
            {{ $prefill
                ? 'These are the packages collected today. Change the ticks and save — anything you untick stops, and its history is kept.'
                : 'Search the broker catalogue, choose what to collect, then save.' }}
        </p>

        <div class="relative mt-3" @keydown.escape="activeIndex = -1" @click.outside="activeIndex = -1">
            <svg class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400"
                 fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24" aria-hidden="true">
                <circle cx="11" cy="11" r="7" /><path d="m20 20-3.5-3.5" stroke-linecap="round" />
            </svg>

            <input type="search"
                   wire:model.live.debounce.250ms="onboardQuery"
                   placeholder="Type a name — ACC, Nifty IT, Reliance, CRUDEOIL, Gold…"
                   class="w-full rounded-lg border-slate-200 bg-white py-2.5 pl-9 pr-24 text-sm placeholder:text-slate-400 focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30"
                   autocomplete="off" spellcheck="false"
                   @keydown.arrow-down.prevent="move(1)"
                   @keydown.arrow-up.prevent="move(-1)"
                   @keydown.enter.prevent="choose()" />

            <div class="absolute right-3 top-1/2 flex -translate-y-1/2 items-center gap-2">
                <span wire:loading wire:target="onboardQuery" class="text-xs text-slate-400">Searching…</span>
                @if ($onboardQuery !== '')
                    <button type="button" wire:click="clearSelection"
                            class="rounded p-1 text-slate-400 transition hover:text-slate-700" aria-label="Clear search">
                        <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path d="M18 6 6 18M6 6l12 12" stroke-linecap="round" />
                        </svg>
                    </button>
                @endif
            </div>

            @if ($suggestions !== [])
                <ul x-ref="results"
                    class="absolute z-50 mt-1.5 max-h-80 w-full overflow-auto rounded-lg border border-slate-200 bg-white py-1 shadow-xl">
                    @foreach ($suggestions as $i => $s)
                        <li wire:key="sug-{{ $s['symbol'] }}-{{ $s['venue'] }}">
                            <button type="button" data-suggestion
                                    wire:click="selectSuggestion(@js($s['symbol']), @js($s['venue']))"
                                    @mouseenter="activeIndex = {{ $i }}"
                                    :class="activeIndex === {{ $i }} ? 'bg-slate-50' : ''"
                                    class="flex w-full items-center justify-between gap-3 px-3 py-2.5 text-left">
                                <span class="min-w-0">
                                    <span class="block truncate text-sm font-medium text-slate-900">{{ $s['display_name'] }}</span>
                                    <span class="mt-0.5 flex flex-wrap items-center gap-1.5 text-[11px] text-slate-400">
                                        <span class="font-mono">{{ $s['symbol'] }}</span>
                                        <span>·</span>
                                        <span>{{ $s['venue'] }}</span>
                                        @foreach ([
                                            'Cash' => $s['has_cash'] ?? false,
                                            'Index' => $s['has_index'] ?? false,
                                            'Continuous' => $s['has_continuous'] ?? false,
                                            'Futures' => $s['has_futures'] ?? false,
                                            'Options' => $s['has_options'] ?? false,
                                        ] as $tag => $on)
                                            @if ($on)
                                                <span class="rounded bg-slate-100 px-1.5 py-0.5 font-medium text-slate-500">{{ $tag }}</span>
                                            @endif
                                        @endforeach
                                    </span>
                                </span>
                                <span class="shrink-0 rounded bg-primary-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-primary-700">
                                    {{ $s['market_type'] }}
                                </span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            @elseif (mb_strlen(trim($onboardQuery)) >= 2 && ! $selected)
                <div wire:loading.remove wire:target="onboardQuery"
                     class="absolute z-50 mt-1.5 w-full rounded-lg border border-slate-200 bg-white px-3 py-3 text-xs text-slate-500 shadow-xl">
                    No catalogue match for “{{ trim($onboardQuery) }}”. Names match from the start — try the underlying,
                    e.g. <span class="font-mono">RELIANCE</span>.
                </div>
            @endif
        </div>

        @error('onboard')
            <p class="mt-2 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ $message }}</p>
        @enderror
    </div>

    {{-- ── Selection ──────────────────────────────────────────────────────── --}}
    @if ($selected)
        <div wire:key="sel-{{ $selected['symbol'] }}-{{ $selected['venue'] }}">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/60 px-5 py-3">
                <div class="min-w-0">
                    <div class="flex items-center gap-2">
                        <h3 class="truncate text-sm font-semibold text-slate-900">{{ $selected['display_name'] }}</h3>
                        <span class="rounded bg-primary-50 px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-primary-700">
                            {{ $selected['market_type'] }}
                        </span>
                    </div>
                    <p class="mt-0.5 text-[11px] text-slate-500">
                        <span class="font-mono">{{ $selected['symbol'] }}</span> · {{ $selected['venue'] }}
                        @if ($prefill)
                            · <span class="font-medium text-primary-700">already collecting</span>
                        @endif
                    </p>
                </div>
                <button type="button" wire:click="clearSelection"
                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 transition hover:border-slate-400 hover:text-slate-900">
                    Change
                </button>
            </div>

            @if (! ($selected['onboardable'] ?? true))
                <p class="m-5 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                    {{ $selected['unavailable_reason'] ?? 'Not available yet — needs a data feed' }}
                </p>
            @else
                <div class="space-y-6 p-5">

                    {{-- Spot packages --}}
                    @if (($selected['has_cash'] ?? false) || ($selected['has_index'] ?? false) || ($selected['has_continuous'] ?? false))
                        <section>
                            <div class="{{ $label }}">Price history (OHLC candles)</div>
                            <div class="mt-2 grid gap-2 sm:grid-cols-2">
                                @if ($selected['has_cash'] ?? false)
                                    <button type="button" @click="cash = !cash" :class="cash ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }}">
                                        <span class="mt-0.5" x-html="mark(cash)"></span>
                                        <span>
                                            <span class="block text-sm font-medium">Cash</span>
                                            <span class="block text-xs opacity-75">Equity open/high/low/close</span>
                                        </span>
                                    </button>
                                @endif
                                @if ($selected['has_index'] ?? false)
                                    <button type="button" @click="index = !index" :class="index ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }}">
                                        <span class="mt-0.5" x-html="mark(index)"></span>
                                        <span>
                                            <span class="block text-sm font-medium">Index level</span>
                                            <span class="block text-xs opacity-75">Index open/high/low/close</span>
                                        </span>
                                    </button>
                                @endif
                                @if ($selected['has_continuous'] ?? false)
                                    <button type="button" @click="continuous = !continuous" :class="continuous ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }}">
                                        <span class="mt-0.5" x-html="mark(continuous)"></span>
                                        <span>
                                            <span class="block text-sm font-medium">Continuous series</span>
                                            <span class="block text-xs opacity-75">Stitched front-month commodity OHLC</span>
                                        </span>
                                    </button>
                                @endif
                            </div>

                            <div class="mt-3 {{ $inset }}" x-show="cash || index || continuous" x-cloak>
                                <div class="flex flex-wrap items-center gap-3">
                                    <span class="text-xs font-medium text-slate-700">History</span>
                                    <div class="inline-flex rounded-lg bg-slate-100 p-0.5">
                                        <button type="button" @click="spotHistoryMode = 'forward'"
                                                :class="spotHistoryMode === 'forward' ? '{{ $segOn }}' : '{{ $segOff }}'" class="{{ $seg }}">
                                            From today
                                        </button>
                                        <button type="button" @click="spotHistoryMode = 'backfill'"
                                                :class="spotHistoryMode === 'backfill' ? '{{ $segOn }}' : '{{ $segOff }}'" class="{{ $seg }}">
                                            Also backfill
                                        </button>
                                    </div>
                                    <select x-model="backfillYears" x-show="spotHistoryMode === 'backfill'" x-cloak
                                            class="rounded-lg border-slate-200 bg-white py-1 text-xs focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30">
                                        <option value="1">1 year</option>
                                        <option value="2">2 years</option>
                                        <option value="3">3 years</option>
                                        <option value="4">4 years</option>
                                        <option value="5">5 years</option>
                                    </select>
                                </div>
                                <p class="mt-2 text-[11px] text-slate-500" x-show="cash && spotHistoryMode === 'backfill'" x-cloak>
                                    Backfilled bars are stored raw — corporate actions are applied on read, not on write.
                                </p>
                            </div>
                        </section>
                    @endif

                    {{-- Futures --}}
                    @if ($selected['has_futures'] ?? false)
                        <section>
                            <div class="{{ $label }}">Futures</div>
                            <button type="button" @click="futuresCurrentMonth = !futuresCurrentMonth; onFuturesCurrentMonth()"
                                    :class="futuresCurrentMonth ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }} mt-2">
                                <span class="mt-0.5" x-html="mark(futuresCurrentMonth)"></span>
                                <span>
                                    <span class="block text-sm font-medium">Front month, rolling</span>
                                    <span class="block text-xs opacity-75">Follows the nearest contract automatically as it expires</span>
                                </span>
                            </button>

                            @if (($selected['future_expiries'] ?? []) !== [])
                                <div class="mt-3">
                                    <div class="text-xs text-slate-500">Or pick specific contracts</div>
                                    <div class="mt-1.5 flex flex-wrap gap-1.5">
                                        @foreach ($selected['future_expiries'] as $fe)
                                            <button type="button" @click="toggle('futureExpiries', @js($fe['date']))"
                                                    :class="futureExpiries.includes(@js($fe['date'])) ? '{{ $chipOn }}' : '{{ $chipOff }}'"
                                                    class="{{ $chip }}">{{ $fe['label'] }}</button>
                                        @endforeach
                                    </div>
                                    <p class="mt-1.5 text-[11px] text-slate-400">Dated futures collect forward only — past contracts cannot be backfilled.</p>
                                </div>
                            @endif
                        </section>
                    @endif

                    {{-- Options --}}
                    @if ($selected['has_options'] ?? false)
                        <section>
                            <div class="{{ $label }}">Options</div>
                            <p class="mt-1 text-xs text-slate-500">
                                Stores the option <strong class="font-medium text-slate-700">chain board</strong>, not candles. Forward only.
                            </p>

                            <button type="button" @click="optionsRolling = !optionsRolling"
                                    :class="optionsRolling ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }} mt-2">
                                <span class="mt-0.5" x-html="mark(optionsRolling)"></span>
                                <span>
                                    <span class="block text-sm font-medium">Keep rolling as expiries pass</span>
                                    <span class="block text-xs opacity-75">
                                        Depths follow the position, not the date — whatever you set for the 1st expiry always
                                        applies to the front contract.
                                    </span>
                                </span>
                            </button>

                            <div class="mt-2 flex flex-wrap items-center gap-2" x-show="optionsRolling" x-cloak>
                                <span class="text-xs text-slate-500">Roll to</span>
                                <div class="inline-flex rounded-lg bg-slate-100 p-0.5">
                                    <button type="button" @click="optionsRollMode = 'monthly'"
                                            :class="optionsRollMode === 'monthly' ? '{{ $segOn }}' : '{{ $segOff }}'" class="{{ $seg }}">Monthly</button>
                                    <button type="button" @click="optionsRollMode = 'next'"
                                            :class="optionsRollMode === 'next' ? '{{ $segOn }}' : '{{ $segOff }}'" class="{{ $seg }}">Nearest (incl. weekly)</button>
                                </div>
                            </div>

                            {{-- Per-expiry depth. Each expiry stores its own strike scope, so the front
                                 month can hold the full board while later months stay narrow. --}}
                            @if (($selected['option_expiries'] ?? []) !== [])
                                <div class="mt-3 overflow-hidden rounded-lg border border-slate-200">
                                    <div class="flex items-center justify-between border-b border-slate-100 bg-slate-50/60 px-3 py-2">
                                        <span class="text-xs font-medium text-slate-600">Expiries — set depth per expiry</span>
                                        <span class="text-[11px] text-slate-400" x-text="optionsRolling ? 'positions roll' : 'fixed dates'"></span>
                                    </div>
                                    <div class="divide-y divide-slate-100">
                                        @foreach ($selected['option_expiries'] as $i => $oe)
                                            @php $d = $oe['date']; @endphp
                                            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 px-3 py-2.5">
                                                <button type="button" @click="toggleExpiry(@js($d))"
                                                        class="flex min-w-[190px] items-center gap-2 text-left">
                                                    <span :class="picked(@js($d)) ? 'text-primary-600' : 'text-slate-300'"
                                                          x-html="mark(picked(@js($d)))"></span>
                                                    <span>
                                                        <span class="block text-sm font-medium"
                                                              :class="picked(@js($d)) ? 'text-slate-900' : 'text-slate-500'">
                                                            {{ $oe['label'] }}
                                                        </span>
                                                        <span class="block text-[11px] text-slate-400">
                                                            <span x-text="slotLabel(@js($d))"></span> · {{ number_format($oe['contracts'] ?? 0) }} strikes
                                                        </span>
                                                    </span>
                                                </button>

                                                <div class="flex flex-wrap items-center gap-2" x-show="picked(@js($d))" x-cloak>
                                                    <div class="inline-flex rounded-lg bg-slate-100 p-0.5">
                                                        <button type="button" @click="setMode(@js($d), 'full_chain')"
                                                                :class="mode(@js($d)) === 'full_chain' ? '{{ $segOn }}' : '{{ $segOff }}'"
                                                                class="{{ $seg }}">All strikes</button>
                                                        <button type="button" @click="setMode(@js($d), 'atm_band')"
                                                                :class="mode(@js($d)) === 'atm_band' ? '{{ $segOn }}' : '{{ $segOff }}'"
                                                                class="{{ $seg }}">Near money</button>
                                                    </div>
                                                    <label class="flex items-center gap-1.5 text-xs text-slate-600"
                                                           x-show="mode(@js($d)) === 'atm_band'" x-cloak>
                                                        ATM ±
                                                        <input type="number" min="1" max="50"
                                                               :value="band(@js($d))"
                                                               @input="setBand(@js($d), $event.target.value)"
                                                               class="w-16 rounded-lg border-slate-200 py-1 text-xs focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30" />
                                                    </label>
                                                </div>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                                <p class="mt-1.5 text-[11px] text-slate-400">
                                    “All strikes” on any expiry is the heaviest option and needs an explicit acknowledgement.
                                </p>

                                {{-- Owner 8 Dec 2026: quarterly beside the ticked expiries — the current quarter's expiry, and in
                                     its last month the next quarter's too; an expiry already ticked above is stored once, at the
                                     wider depth. Dates come from the broker's contract list. --}}
                                <button type="button" @click="optionsQuarterly = !optionsQuarterly"
                                        :class="optionsQuarterly ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }} mt-3">
                                    <span class="mt-0.5" x-html="mark(optionsQuarterly)"></span>
                                    <span>
                                        <span class="block text-sm font-medium">Also store quarterly</span>
                                        <span class="block text-xs opacity-75">
                                            Jan–Feb: the March expiry. From 1 March: March and June. Same for every quarter — follows by itself.
                                            Not stored twice when it is already one of the expiries above.
                                        </span>
                                    </span>
                                </button>
                                <label class="mt-2 flex items-center gap-1.5 text-xs text-slate-600" x-show="optionsQuarterly" x-cloak>
                                    Quarterly depth · ATM ±
                                    <input type="number" min="1" max="100" x-model.number="quarterlyBand"
                                           class="w-16 rounded-lg border-slate-200 py-1 text-xs focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30" />
                                    strikes
                                </label>

                                <button type="button" @click="optionsMonthly = !optionsMonthly"
                                        :class="optionsMonthly ? '{{ $tileOn }}' : '{{ $tileOff }}'" class="{{ $tile }} mt-3">
                                    <span class="mt-0.5" x-html="mark(optionsMonthly)"></span>
                                    <span>
                                        <span class="block text-sm font-medium">Also store monthly</span>
                                        <span class="block text-xs opacity-75">
                                            This month's monthly expiry (until it passes) and next month's — follows by itself.
                                            Not stored twice when it is already one of the expiries above.
                                        </span>
                                    </span>
                                </button>
                                <label class="mt-2 flex items-center gap-1.5 text-xs text-slate-600" x-show="optionsMonthly" x-cloak>
                                    Monthly depth · ATM ±
                                    <input type="number" min="1" max="100" x-model.number="monthlyBand"
                                           class="w-16 rounded-lg border-slate-200 py-1 text-xs focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30" />
                                    strikes
                                </label>
                                <p class="mt-1.5 text-[11px] text-slate-400">
                                    An open position's strike outside a stored expiry's band widens that band while the position is open.
                                </p>
                            @endif
                        </section>
                    @endif

                    {{-- Summary + action --}}
                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
                        <p class="text-xs text-slate-500" x-text="summary()"></p>
                        <button type="button"
                                @click="$wire.proposeOnboard(picks())"
                                :disabled="!anyPicked()"
                                wire:loading.attr="disabled" wire:target="proposeOnboard"
                                class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-50">
                            <span wire:loading.remove wire:target="proposeOnboard">{{ $prefill ? 'Review changes' : 'Review & Confirm' }}</span>
                            <span wire:loading wire:target="proposeOnboard">Calculating…</span>
                        </button>
                    </div>

                    {{-- Proposal --}}
                    @if ($onboardProposal)
                        <div class="rounded-xl border border-primary-200 bg-primary-50/40 p-4"
                             x-init="$el.scrollIntoView({ behavior: 'smooth', block: 'nearest' })">
                            <div class="text-[10px] font-semibold uppercase tracking-wide text-primary-700">Impact preview — nothing saved yet</div>
                            <h4 class="mt-1 text-sm font-semibold text-slate-900">{{ $onboardProposal['summary'] }}</h4>
                            <p class="mt-1 text-xs text-slate-600">
                                ~{{ StorageEstimator::humanRows($onboardProposal['estimated_rows_per_day']) }} rows/day ·
                                {{ StorageEstimator::humanBytes($onboardProposal['estimated_bytes_per_day']) }}/day
                            </p>
                            <ul class="mt-2 space-y-1 text-xs text-slate-700">
                                @foreach ($onboardProposal['packages'] as $pkg)
                                    <li class="flex gap-2"><span class="text-slate-400">—</span><span>{{ $pkg }}</span></li>
                                @endforeach
                            </ul>

                            @if ($onboardProposal['requires_budget_ack'] ?? false)
                                <label class="mt-3 flex items-start gap-2 text-xs text-slate-700">
                                    <input type="checkbox" wire:model="acknowledgeOnboardBudget"
                                           class="mt-0.5 rounded border-slate-300 text-primary-600 focus:ring-primary-500" />
                                    <span>I accept the storage impact of this selection.</span>
                                </label>
                                @error('acknowledgeOnboardBudget') <p class="mt-1 text-[11px] text-rose-600">{{ $message }}</p> @enderror
                            @endif

                            <input type="text" wire:model="onboardReason" placeholder="Reason for the audit trail (optional)"
                                   class="mt-3 w-full max-w-md rounded-lg border-slate-200 bg-white text-xs focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30" />

                            <div class="mt-4 flex flex-wrap gap-2">
                                <button type="button"
                                        @click="$wire.confirmOnboard(picks())"
                                        wire:loading.attr="disabled" wire:target="confirmOnboard"
                                        class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-60">
                                    <span wire:loading.remove wire:target="confirmOnboard">{{ $prefill ? 'Save changes' : 'Save & start collecting' }}</span>
                                    <span wire:loading wire:target="confirmOnboard">Saving…</span>
                                </button>
                                <button type="button" wire:click="discardOnboardProposal"
                                        class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 transition hover:border-slate-400">Cancel</button>
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    @endif
</div>

@script
<script>
    Alpine.data('marketOnboardWizard', (boot) => ({
        cash: false,
        index: false,
        continuous: false,
        futuresCurrentMonth: false,
        futureExpiries: [],
        optionsRolling: false,
        optionsRollMode: 'monthly',
        optionsQuarterly: false,
        quarterlyBand: 20,
        optionsMonthly: false,
        monthlyBand: 20,
        // date -> { on, mode, band }. Depth is stored per expiry so the front month can hold the
        // full board while later months stay narrow.
        optionPicks: {},
        spotHistoryMode: 'forward',
        backfillYears: 5,
        selected: boot.selected,
        activeIndex: -1,

        init() {
            this.$watch('$wire.selected', (sel) => {
                this.selected = sel;
                // Livewire applies properties in declaration order, and `selected` is declared
                // BEFORE `prefill` — so reading prefill synchronously here returns the PREVIOUS
                // selection's value (null on a fresh pick). The form was then rebuilt as a blank
                // slate over an instrument that is already collecting, and saving from it would
                // deactivate the very packages it failed to show. Defer a tick so the whole
                // round-trip has landed before the form is rebuilt from it.
                this.$nextTick(() => this.resetPicksForSelection(sel, this.$wire.prefill));
            });
            // Belt and braces: a prefill that lands after its selection must still reach the form.
            // hydrate() is idempotent, so running it twice costs nothing.
            this.$watch('$wire.prefill', (prefill) => {
                if (prefill) {
                    this.hydrate(prefill);
                }
            });
            this.$watch('$wire.suggestions', () => { this.activeIndex = -1; });
            this.resetPicksForSelection(boot.selected, boot.prefill);
        },

        /**
         * Rebuild every tick from what is already collected, so the form is a true picture of the
         * current state rather than a blank slate laid over it.
         */
        hydrate(prefill) {
            this.cash = !!prefill.cash;
            this.index = !!prefill.index;
            this.continuous = !!prefill.continuous;
            this.futuresCurrentMonth = !!prefill.futures_current_month;
            this.futureExpiries = [...(prefill.future_expiries ?? [])];
            this.optionsRolling = !!prefill.options_current_month;
            this.optionsRollMode = prefill.options_roll_mode ?? 'monthly';
            this.optionsQuarterly = !!prefill.options_quarterly;
            this.quarterlyBand = prefill.quarterly_band ?? 20;
            this.optionsMonthly = !!prefill.options_monthly;
            this.monthlyBand = prefill.monthly_band ?? 20;
            this.spotHistoryMode = prefill.spot_history_mode ?? 'forward';
            this.backfillYears = prefill.backfill_years ?? 5;

            // Rolling scopes are ordinal, so they map onto the first N expiries the catalogue is
            // offering right now — which is exactly what slot 1..N means.
            const scopes = prefill.option_expiry_scopes ?? [];
            const dates = this.optionsRolling
                ? (this.selected?.option_expiries ?? []).slice(0, scopes.length).map(e => e.date)
                : scopes.map(s => s.date);

            this.optionPicks = {};
            dates.forEach((date, i) => {
                if (!date) return;
                const scope = scopes[i] ?? {};
                this.optionPicks[date] = {
                    on: true,
                    mode: scope.strike_mode === 'full_chain' ? 'full_chain' : 'atm_band',
                    band: scope.atm_band ?? 10,
                };
            });
        },

        resetPicksForSelection(sel, prefill) {
            this.futuresCurrentMonth = false;
            this.futureExpiries = [];
            this.optionsRolling = false;
            this.optionsRollMode = 'monthly';
            this.optionsQuarterly = false;
            this.quarterlyBand = 20;
            this.optionsMonthly = false;
            this.monthlyBand = 20;
            this.optionPicks = {};
            this.spotHistoryMode = 'forward';
            this.backfillYears = 5;
            this.cash = !!sel && sel.market_type === 'equity' && !!sel.has_cash;
            this.index = !!sel && sel.market_type === 'index' && !!sel.has_index;
            this.continuous = !!sel && sel.market_type === 'commodity' && !!sel.has_continuous;

            if (prefill) {
                this.hydrate(prefill);
            }
        },

        resetForm() {
            this.resetPicksForSelection(this.selected, null);
        },

        mark(on) {
            return on
                ? '<svg class="h-4 w-4" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path d="m5 13 4 4L19 7" stroke-linecap="round" stroke-linejoin="round"/></svg>'
                : '<svg class="h-4 w-4 opacity-40" fill="none" stroke="currentColor" stroke-width="1.75" viewBox="0 0 24 24"><rect x="4" y="4" width="16" height="16" rx="3"/></svg>';
        },

        toggle(list, value) {
            this[list] = this[list].includes(value)
                ? this[list].filter(v => v !== value)
                : [...this[list], value];
        },

        // ── per-expiry option depth ──────────────────────────────────────────
        entry(date) {
            if (!this.optionPicks[date]) {
                this.optionPicks[date] = { on: false, mode: 'atm_band', band: 10 };
            }
            return this.optionPicks[date];
        },
        picked(date) { return !!this.optionPicks[date]?.on; },
        mode(date) { return this.optionPicks[date]?.mode ?? 'atm_band'; },
        band(date) { return this.optionPicks[date]?.band ?? 10; },
        toggleExpiry(date) { const e = this.entry(date); e.on = !e.on; },
        setMode(date, mode) { this.entry(date).mode = mode; },
        setBand(date, value) {
            this.entry(date).band = Math.min(50, Math.max(1, Number(value) || 1));
        },

        /** Ticked expiries in catalogue (chronological) order. */
        chosenExpiries() {
            return (this.selected?.option_expiries ?? [])
                .map(e => e.date)
                .filter(d => this.picked(d));
        },

        slotLabel(date) {
            const i = this.chosenExpiries().indexOf(date);
            if (i < 0) return 'not collected';
            if (!this.optionsRolling) return 'fixed date';
            return ['1st expiry', '2nd expiry', '3rd expiry'][i] ?? `${i + 1}th expiry`;
        },

        /**
         * Rolling scopes are ordinal (slot 1 = front contract) so they survive an expiry roll;
         * fixed scopes carry the literal date and stop when it passes.
         */
        expiryScopes() {
            return this.chosenExpiries().map((date, i) => {
                const e = this.entry(date);
                const scope = {
                    strike_mode: e.mode,
                    atm_band: e.mode === 'atm_band' ? Number(e.band) || 10 : null,
                };
                return this.optionsRolling ? { slot: i + 1, ...scope } : { date, ...scope };
            });
        },

        move(delta) {
            const n = (this.$refs.results?.querySelectorAll('[data-suggestion]') ?? []).length;
            if (!n) return;
            this.activeIndex = (this.activeIndex + delta + n) % n;
        },

        choose() {
            const items = this.$refs.results?.querySelectorAll('[data-suggestion]') ?? [];
            (items[this.activeIndex >= 0 ? this.activeIndex : 0])?.click();
        },

        onFuturesCurrentMonth() {
            if (!this.futuresCurrentMonth) return;
            const first = this.selected?.future_expiries?.[0]?.date;
            if (first && !this.futureExpiries.includes(first)) {
                this.futureExpiries = [...this.futureExpiries, first];
            }
        },

        anyPicked() {
            return this.cash || this.index || this.continuous
                || this.futuresCurrentMonth || this.futureExpiries.length > 0
                || this.chosenExpiries().length > 0;
        },

        summary() {
            const parts = [];
            if (this.cash) parts.push('Cash');
            if (this.index) parts.push('Index');
            if (this.continuous) parts.push('Continuous');
            const futures = this.futureExpiries.length;
            if (futures) parts.push(`${futures} future${futures > 1 ? 's' : ''}`);
            else if (this.futuresCurrentMonth) parts.push('Front-month future');
            for (const date of this.chosenExpiries()) {
                const e = this.entry(date);
                const label = (this.selected?.option_expiries ?? []).find(x => x.date === date)?.label ?? date;
                parts.push(`${label} (${e.mode === 'full_chain' ? 'all strikes' : 'ATM ±' + e.band})`);
            }
            return parts.length ? `Selected: ${parts.join(' · ')}` : 'Nothing selected yet.';
        },

        picks() {
            const expiries = this.chosenExpiries();
            return {
                cash: this.cash,
                index: this.index,
                continuous: this.continuous,
                futures_current_month: this.futuresCurrentMonth,
                future_expiries: this.futureExpiries,
                // Rolling is a modifier on the ticked expiries, never a selection of its own —
                // otherwise toggling it alone would onboard an option package nobody asked for.
                options_current_month: this.optionsRolling && expiries.length > 0,
                option_expiries: expiries,
                option_expiry_scopes: this.expiryScopes(),
                options_roll_mode: this.optionsRollMode,
                options_quarterly: this.optionsQuarterly && expiries.length > 0,
                quarterly_band: Number(this.quarterlyBand) || 20,
                options_monthly: this.optionsMonthly && expiries.length > 0,
                monthly_band: Number(this.monthlyBand) || 20,
                spot_history_mode: this.spotHistoryMode,
                backfill_years: Number(this.backfillYears) || 5,
            };
        },
    }));
</script>
@endscript
