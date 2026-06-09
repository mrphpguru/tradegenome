<div class="mx-auto max-w-6xl space-y-6 px-4 py-6">

    {{-- ============================================
         Header
         ============================================ --}}
    <header class="space-y-1">
        <p class="text-xs uppercase tracking-wide text-slate-500">Phase IMP-1 · Broker Import</p>
        <h1 class="text-2xl font-semibold text-slate-900">Import broker trades</h1>
        <p class="text-sm text-slate-600">
            Upload a Kotak Neo Positions CSV, organize the rows into trades, and import them as native executions.
        </p>
    </header>

    {{-- Step indicator --}}
    <ol class="flex items-center gap-2 text-xs font-medium text-slate-500">
        <li class="flex items-center gap-1.5 {{ $step === 'upload' ? 'text-primary-700' : '' }}">
            <span class="flex h-5 w-5 items-center justify-center rounded-full {{ $step === 'upload' ? 'bg-primary-600 text-white' : 'bg-slate-200 text-slate-600' }}">1</span>
            Upload
        </li>
        <span class="text-slate-300">›</span>
        <li class="flex items-center gap-1.5 {{ $step === 'compose' ? 'text-primary-700' : '' }}">
            <span class="flex h-5 w-5 items-center justify-center rounded-full {{ $step === 'compose' ? 'bg-primary-600 text-white' : 'bg-slate-200 text-slate-600' }}">2</span>
            Compose trades
        </li>
        <span class="text-slate-300">›</span>
        <li class="flex items-center gap-1.5 {{ $step === 'done' ? 'text-primary-700' : '' }}">
            <span class="flex h-5 w-5 items-center justify-center rounded-full {{ $step === 'done' ? 'bg-primary-600 text-white' : 'bg-slate-200 text-slate-600' }}">3</span>
            Done
        </li>
    </ol>

    {{-- ============================================
         Step 1: UPLOAD
         ============================================ --}}
    @if ($step === 'upload')
        <section class="rounded-2xl border border-slate-200 bg-white p-6 shadow-sm">

            {{-- Source toggle --}}
            <div class="mb-6 inline-flex rounded-lg border border-slate-200 p-1 text-sm">
                <button type="button" wire:click="$set('uploadMode', 'csv')"
                    class="rounded-md px-4 py-1.5 font-medium transition {{ $uploadMode === 'csv' ? 'bg-primary-600 text-white' : 'text-slate-600 hover:text-slate-900' }}">
                    Positions CSV
                </button>
                <button type="button" wire:click="$set('uploadMode', 'pdf')"
                    class="rounded-md px-4 py-1.5 font-medium transition {{ $uploadMode === 'pdf' ? 'bg-primary-600 text-white' : 'text-slate-600 hover:text-slate-900' }}">
                    Contract note PDF
                </button>
                <button type="button" wire:click="$set('uploadMode', 'broker')"
                    class="rounded-md px-4 py-1.5 font-medium transition {{ $uploadMode === 'broker' ? 'bg-primary-600 text-white' : 'text-slate-600 hover:text-slate-900' }}">
                    Fetch from broker
                </button>
            </div>

            @if ($uploadMode === 'csv')
                <form wire:submit="parseAndContinue" class="space-y-6">

                    <p class="text-xs text-slate-500">
                        A CSV typically spans multiple strategies (NSE intraday, MCX swing, etc.) — strategy is assigned per trade in the next step.
                    </p>

                    {{-- Trading date --}}
                    <div class="space-y-2">
                        <label for="tradingDate" class="text-sm font-medium text-slate-900">Trading date</label>
                        <input
                            id="tradingDate"
                            type="date"
                            wire:model="tradingDate"
                            class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 sm:w-64"
                        >
                        <p class="text-xs text-slate-500">CSV has no timestamps, so this date stamps each trade. Open defaults to 09:15, close to 15:30 IST.</p>
                        @error('tradingDate') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- CSV file --}}
                    <div class="space-y-2">
                        <label for="csvFile" class="text-sm font-medium text-slate-900">Kotak Neo Positions CSV</label>
                        <input
                            id="csvFile"
                            type="file"
                            wire:model="csvFile"
                            accept=".csv,text/csv"
                            class="block w-full text-sm text-slate-700 file:mr-4 file:rounded-lg file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-slate-700 hover:file:bg-slate-200"
                        >
                        <div wire:loading wire:target="csvFile" class="text-xs text-slate-500">Uploading…</div>
                        @error('csvFile') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="flex justify-end">
                        <button
                            type="submit"
                            class="rounded-lg bg-primary-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-700 disabled:opacity-50"
                            wire:loading.attr="disabled"
                        >
                            <span wire:loading.remove wire:target="parseAndContinue">Parse and continue →</span>
                            <span wire:loading wire:target="parseAndContinue">Parsing…</span>
                        </button>
                    </div>
                </form>
            @elseif ($uploadMode === 'pdf')
                <form wire:submit="parseContractNote" class="space-y-6">

                    <p class="text-xs text-slate-500">
                        Upload the password-protected Kotak Neo contract note. It is decrypted in memory only — the PDF and password are never stored. Trade date and fill times are read from the note.
                    </p>

                    {{-- PDF file --}}
                    <div class="space-y-2">
                        <label for="pdfFile" class="text-sm font-medium text-slate-900">Kotak Neo contract note PDF</label>
                        <input
                            id="pdfFile"
                            type="file"
                            wire:model="pdfFile"
                            accept="application/pdf,.pdf"
                            class="block w-full text-sm text-slate-700 file:mr-4 file:rounded-lg file:border-0 file:bg-slate-100 file:px-4 file:py-2 file:text-sm file:font-semibold file:text-slate-700 hover:file:bg-slate-200"
                        >
                        <div wire:loading wire:target="pdfFile" class="text-xs text-slate-500">Uploading…</div>
                        @error('pdfFile') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    {{-- Password --}}
                    <div class="space-y-2">
                        <label for="password" class="text-sm font-medium text-slate-900">PDF password</label>
                        <input
                            id="password"
                            type="password"
                            wire:model.blur="password"
                            autocomplete="off"
                            class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 sm:w-64"
                        >
                        <p class="text-xs text-slate-500">Used once to decrypt, then discarded. Leave blank if the note is not encrypted.</p>
                        @error('password') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="flex justify-end">
                        <button
                            type="submit"
                            class="rounded-lg bg-primary-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-700 disabled:opacity-50"
                            wire:loading.attr="disabled"
                        >
                            <span wire:loading.remove wire:target="parseContractNote">Decrypt and continue →</span>
                            <span wire:loading wire:target="parseContractNote">Reading…</span>
                        </button>
                    </div>
                </form>
            @else
                {{-- Fetch from broker (SA-2b automation path) --}}
                <div class="space-y-6">
                    @if ($brokerConnected)
                        <div class="flex items-center gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs font-medium text-emerald-700">
                            <span class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span> Broker connected
                        </div>
                    @else
                        <div class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                            No broker connected. Connect a broker (a Trading API key is required) to fetch trades automatically. Manual CSV / PDF upload always works.
                        </div>
                    @endif

                    {{-- Operator note: keep the Kotak feed connected across reboots / overnight token expiry. --}}
                    <details class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-xs text-slate-600">
                        <summary class="cursor-pointer font-medium text-slate-700">Keep the broker connected (Windows · run once as Administrator)</summary>
                        <p class="mt-2">
                            The Kotak sidecar session is in-memory and Kotak tokens expire overnight. A logon shortcut is already installed; for an
                            automatic daily re-login, open <span class="font-medium">PowerShell as Administrator</span> and run this once to register a
                            scheduled task (logon + daily 08:15):
                        </p>
                        <pre class="mt-2 overflow-x-auto rounded bg-slate-900 p-3 text-[11px] leading-relaxed text-slate-100"><code>$script = 'C:\laragon\www\tradegenome\sidecar\ensure-kotak-connected.ps1'
$action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$script`""
$settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 5)
$triggers = @((New-ScheduledTaskTrigger -AtLogOn), (New-ScheduledTaskTrigger -Daily -At 8:15AM))
Register-ScheduledTask -TaskName 'TradeGenome Kotak Connect' -Action $action -Trigger $triggers -Settings $settings -RunLevel Limited -Force</code></pre>
                        <p class="mt-2">
                            If a fetch ever shows "No broker connected", run <code class="rounded bg-slate-200 px-1">sidecar\ensure-kotak-connected.ps1</code>
                            or <code class="rounded bg-slate-200 px-1">php artisan kotak:connect</code> to re-establish the session.
                        </p>
                    </details>

                    <p class="text-xs text-slate-500">
                        Pulls the day's closed positions straight from your broker — no CSV export. They land in the same compose screen, and positions you already imported are skipped automatically.
                    </p>

                    <div class="space-y-2">
                        <label for="brokerDate" class="text-sm font-medium text-slate-900">Trading date</label>
                        <input
                            id="brokerDate"
                            type="date"
                            wire:model="tradingDate"
                            class="w-full rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 sm:w-64"
                        >
                        <p class="text-xs text-slate-500">The broker's position book is current-day; older days still use CSV / contract-note import.</p>
                        @error('tradingDate') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="flex justify-end">
                        <button
                            type="button"
                            wire:click="fetchFromBroker"
                            @disabled(! $brokerConnected)
                            wire:loading.attr="disabled"
                            wire:target="fetchFromBroker"
                            class="rounded-lg bg-primary-600 px-5 py-2 text-sm font-semibold text-white shadow-sm hover:bg-primary-700 disabled:opacity-50"
                        >
                            <span wire:loading.remove wire:target="fetchFromBroker">Fetch from broker →</span>
                            <span wire:loading wire:target="fetchFromBroker">Fetching…</span>
                        </button>
                    </div>
                </div>
            @endif

            @if ($parserError)
                <div class="mt-6 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">
                    {{ $parserError }}
                </div>
            @endif
        </section>

    {{-- ============================================
         Step 2: COMPOSE
         ============================================ --}}
    @elseif ($step === 'compose')
        @if (! empty($carryForward))
            <div class="rounded-2xl border border-amber-200 bg-amber-50/60 px-5 py-3 text-sm text-amber-800">
                <p class="font-semibold">Carry-forward positions skipped</p>
                <p class="mt-0.5 text-xs text-amber-700">
                    These did not close within the note and are not importable as closed trades:
                </p>
                <ul class="mt-1.5 space-y-0.5 font-mono text-[11px]">
                    @foreach ($carryForward as $cf)
                        <li>{{ $cf['instrument'] }} — net {{ strtoupper($cf['side']) }} {{ $cf['net_quantity'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if (! empty($crossCheck))
            <div class="rounded-2xl border border-rose-200 bg-rose-50/60 px-5 py-3 text-sm text-rose-800">
                <p class="font-semibold">Reconciliation check</p>
                <p class="mt-0.5 text-xs text-rose-700">
                    The reconstructed trades did not match the broker's printed summary for:
                </p>
                <ul class="mt-1.5 space-y-0.5 font-mono text-[11px]">
                    @foreach ($crossCheck as $warning)
                        <li>{{ $warning }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @if ($newRowCount === 0 && count($parsedRows) > 0)
            <div class="rounded-2xl border border-slate-200 bg-slate-50 px-5 py-4 text-sm text-slate-700">
                <p class="font-semibold">Nothing new to import</p>
                <p class="mt-0.5 text-xs text-slate-500">
                    All {{ count($parsedRows) }} position(s) in this file are already imported — there is nothing new to compose.
                </p>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">

            {{-- LEFT: parsed rows --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">Parsed rows</h2>
                        <p class="text-xs text-slate-500">{{ count($parsedRows) }} rows · {{ $newRowCount }} new · select rows then "New trade from selected"</p>
                    </div>
                    <button type="button" wire:click="backToUpload"
                        class="text-xs font-medium text-slate-500 hover:text-slate-800">← Re-upload</button>
                </header>

                <div class="divide-y divide-slate-100">
                    @foreach ($rowClusters as $clusterKey => $rowIndexes)
                        <div class="px-6 py-3">
                            <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-slate-500">
                                @if ($clusterKey === '__unparseable')
                                    Unparseable
                                @else
                                    {{ str_replace(' ', ' · ', $clusterKey) }}
                                    <span class="ml-1 font-normal normal-case tracking-normal text-slate-400">({{ count($rowIndexes) }} rows)</span>
                                @endif
                            </p>
                            <ul class="space-y-1.5">
                                @foreach ($rowIndexes as $rowIndex)
                                    @php
                                        $row = $parsedRows[$rowIndex];
                                        $isAssigned = in_array($rowIndex, $assignedRowSet, true);
                                        $alreadyImported = ! empty($row['already_imported']);
                                        $pnl = floatval($row['realized_pnl']);
                                        $rowLabel = $row['symbol_raw'];
                                    @endphp
                                    <li class="grid grid-cols-[auto_1fr_auto] items-center gap-3 rounded-lg px-2 py-2 text-sm {{ $isAssigned || $alreadyImported ? 'bg-slate-50 text-slate-400' : ($row['unparseable'] ? 'bg-rose-50/40 text-rose-700' : 'hover:bg-slate-50') }}">
                                        @if (! $row['unparseable'] && ! $isAssigned && ! $alreadyImported)
                                            <input
                                                type="checkbox"
                                                value="{{ $rowIndex }}"
                                                wire:model.live="selectedRowIndexes"
                                                class="rounded border-slate-300 text-primary-600 focus:ring-primary-500"
                                            >
                                        @else
                                            <span class="inline-block h-4 w-4"></span>
                                        @endif

                                        <div class="min-w-0">
                                            <div class="flex items-center gap-2">
                                                <span class="font-semibold tabular-nums">{{ $rowLabel }}</span>
                                                @if ($isAssigned)
                                                    <span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] uppercase text-slate-600">in trade</span>
                                                @endif
                                                @if ($alreadyImported)
                                                    <span class="rounded bg-slate-200 px-1.5 py-0.5 text-[10px] uppercase text-slate-500" title="This position was imported in a previous batch">already imported</span>
                                                @endif
                                            </div>
                                            @if (! $row['unparseable'])
                                                <div class="font-mono text-[11px] text-slate-500">
                                                    buy {{ $row['buy_qty'] }} × {{ $row['buy_avg_price'] }} → sell {{ $row['sell_qty'] }} × {{ $row['sell_avg_price'] }}
                                                </div>
                                            @endif
                                        </div>

                                        <span class="w-24 text-right font-mono text-xs tabular-nums {{ $pnl >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                                            {{ $pnl > 0 ? '+' : '' }}{{ number_format($pnl, 2) }}
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endforeach
                </div>

                <footer class="flex flex-wrap items-center gap-2 border-t border-slate-100 px-6 py-3">
                    <button
                        type="button"
                        wire:click="newTradeFromSelected"
                        @disabled(empty($selectedRowIndexes))
                        class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-40"
                    >
                        + New trade from selected ({{ count($selectedRowIndexes) }})
                    </button>
                    <button
                        type="button"
                        wire:click="autoPairByStrike"
                        class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-medium text-slate-700 hover:bg-slate-50"
                    >
                        ↔ Auto-pair by strike
                    </button>
                </footer>
            </section>

            {{-- RIGHT: composed trades --}}
            <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
                <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                    <div>
                        <h2 class="text-base font-semibold text-slate-900">Trades</h2>
                        <p class="text-xs text-slate-500">{{ count($trades) }} trade(s) composed</p>
                    </div>
                </header>

                <div class="divide-y divide-slate-100">
                    @forelse ($trades as $tradeIndex => $trade)
                        @php
                            $missingStrategy = empty($trade['strategy_version_id']);
                            $inCreate = $creatingStrategyForTradeIndex === $tradeIndex;
                        @endphp
                        <article class="space-y-2 px-6 py-4 {{ $missingStrategy ? 'bg-amber-50/40' : '' }}">
                            <div class="flex items-center justify-between gap-2">
                                <input
                                    type="text"
                                    value="{{ $trade['name'] }}"
                                    wire:change="renameTrade({{ $tradeIndex }}, $event.target.value)"
                                    class="flex-1 rounded-lg border-slate-200 text-sm font-semibold text-slate-900 focus:border-primary-500 focus:ring-primary-500"
                                >
                                <button type="button"
                                    wire:click="dissolveTrade({{ $tradeIndex }})"
                                    wire:confirm="Dissolve this trade and return its legs to the parsed rows?"
                                    class="rounded-md px-2 py-1 text-[11px] font-medium text-slate-500 hover:bg-rose-50 hover:text-rose-700">
                                    Dissolve
                                </button>
                            </div>

                            {{-- Per-card strategy picker --}}
                            <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                                <label class="text-[11px] font-semibold uppercase tracking-wide text-slate-500 sm:w-20">Strategy</label>
                                @if ($inCreate)
                                    <input
                                        type="text"
                                        wire:model="newStrategyName"
                                        placeholder="e.g. NIFTY intraday scalp"
                                        class="flex-1 rounded-lg border-slate-300 text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500"
                                    >
                                    <button type="button" wire:click="createStrategyForTrade"
                                        class="rounded-lg bg-primary-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-700">
                                        Create
                                    </button>
                                    <button type="button" wire:click="cancelCreateStrategy"
                                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
                                        Cancel
                                    </button>
                                @else
                                    <select
                                        wire:change="setTradeStrategy({{ $tradeIndex }}, $event.target.value)"
                                        class="flex-1 rounded-lg text-sm shadow-sm focus:border-primary-500 focus:ring-primary-500 {{ $missingStrategy ? 'border-amber-400' : 'border-slate-300' }}"
                                    >
                                        <option value="" @selected($missingStrategy)>— Select a strategy —</option>
                                        @foreach ($strategyVersions as $sv)
                                            <option value="{{ $sv['id'] }}" @selected((int) ($trade['strategy_version_id'] ?? 0) === (int) $sv['id'])>
                                                {{ $sv['label'] }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="button" wire:click="openCreateStrategyForTrade({{ $tradeIndex }})"
                                        class="rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-medium text-slate-700 hover:bg-slate-50">
                                        + New
                                    </button>
                                @endif
                            </div>
                            @if ($inCreate)
                                @error('newStrategyName') <p class="ml-[5.25rem] text-xs text-rose-600">{{ $message }}</p> @enderror
                            @endif

                            <ul class="space-y-1.5">
                                @foreach ($trade['legs'] as $legIndex => $leg)
                                    @php
                                        $row = $parsedRows[$leg['row_index']];
                                        $pnl = floatval($row['realized_pnl']);
                                        $legLabel = $row['symbol_raw'];
                                    @endphp
                                    <li class="grid grid-cols-[1fr_auto_auto_auto] items-center gap-3 rounded-lg bg-slate-50 px-3 py-2 text-sm">
                                        <div class="min-w-0">
                                            <div class="font-semibold tabular-nums">{{ $legLabel }}</div>
                                            <div class="font-mono text-[11px] text-slate-500">
                                                buy {{ $row['buy_qty'] }} × {{ $row['buy_avg_price'] }} → sell {{ $row['sell_qty'] }} × {{ $row['sell_avg_price'] }}
                                            </div>
                                        </div>
                                        <select
                                            wire:change="setLegDirection({{ $tradeIndex }}, {{ $legIndex }}, $event.target.value)"
                                            class="rounded-md border-slate-300 py-1 text-xs"
                                        >
                                            <option value="long" @selected($leg['direction'] === 'long')>long</option>
                                            <option value="short" @selected($leg['direction'] === 'short')>short</option>
                                        </select>
                                        <span class="w-20 text-right font-mono text-xs tabular-nums {{ $pnl >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                                            {{ $pnl > 0 ? '+' : '' }}{{ number_format($pnl, 2) }}
                                        </span>
                                        <button type="button" wire:click="removeLeg({{ $tradeIndex }}, {{ $legIndex }})"
                                            class="rounded p-1 text-slate-400 hover:bg-rose-50 hover:text-rose-700" title="Remove leg">×</button>
                                    </li>
                                @endforeach
                            </ul>

                            @php
                                $tradePnl = 0;
                                foreach ($trade['legs'] as $l) { $tradePnl += floatval($parsedRows[$l['row_index']]['realized_pnl']); }
                            @endphp
                            <p class="text-right text-xs font-semibold tabular-nums text-slate-700">
                                Net: <span class="{{ $tradePnl >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">{{ number_format($tradePnl, 2) }}</span>
                            </p>
                        </article>
                    @empty
                        <p class="px-6 py-10 text-center text-sm text-slate-500">
                            No trades composed yet. Select rows on the left and click <em>New trade from selected</em>.
                        </p>
                    @endforelse
                </div>

                <footer class="space-y-2 border-t border-slate-100 px-6 py-4">
                    @php
                        $anyMissingStrategy = false;
                        foreach ($trades as $t) {
                            if (empty($t['strategy_version_id'])) { $anyMissingStrategy = true; break; }
                        }
                    @endphp

                    @if ($importError)
                        <div class="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                            {{ $importError }}
                        </div>
                    @elseif ($anyMissingStrategy && ! empty($trades))
                        <p class="text-xs text-amber-700">
                            Assign a strategy to every trade card before importing.
                        </p>
                    @endif

                    <button
                        type="button"
                        wire:click="import"
                        @disabled(empty($trades) || $anyMissingStrategy)
                        wire:loading.attr="disabled"
                        wire:target="import"
                        class="w-full rounded-lg bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm hover:bg-primary-700 disabled:opacity-40"
                    >
                        <span wire:loading.remove wire:target="import">
                            Import {{ count($trades) }} trade(s)
                        </span>
                        <span wire:loading wire:target="import">Importing…</span>
                    </button>
                </footer>
            </section>
        </div>

    {{-- ============================================
         Step 3: DONE
         ============================================ --}}
    @elseif ($step === 'done')
        <section class="rounded-2xl border border-emerald-200 bg-emerald-50/30 p-8 text-center shadow-sm">
            <div class="mx-auto mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">
                <svg viewBox="0 0 20 20" fill="currentColor" class="h-6 w-6"><path fill-rule="evenodd" d="M16.704 5.296a1 1 0 010 1.414l-7.5 7.5a1 1 0 01-1.414 0l-3.5-3.5a1 1 0 011.414-1.414L8.5 12.09l6.79-6.794a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>
            </div>
            <h2 class="text-xl font-semibold text-slate-900">Import complete</h2>
            <p class="mt-2 text-sm text-slate-600">
                {{ $resultGroupCount }} trade(s) imported · {{ $resultExecutionCount }} execution leg(s) · {{ $resultLegCount }} fills
            </p>
            <p class="mt-1 text-sm">
                Net P&amp;L:
                <span class="font-mono font-semibold tabular-nums {{ floatval($resultPnl) >= 0 ? 'text-emerald-700' : 'text-rose-700' }}">
                    {{ number_format(floatval($resultPnl), 2) }}
                </span>
            </p>
            <p class="mt-1 font-mono text-[10px] text-slate-400">batch · {{ $resultBatchId }}</p>

            <div class="mt-6 flex justify-center gap-3">
                <a href="{{ route('workspace') }}"
                    class="rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700">
                    View in workspace →
                </a>
                <a href="{{ route('broker-import.index') }}"
                    class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">
                    Import another CSV
                </a>
            </div>
        </section>
    @endif
</div>
