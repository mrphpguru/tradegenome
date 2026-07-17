<div class="mx-auto max-w-3xl px-4 py-6 sm:px-6 lg:px-8" @if ($status === 'live') wire:poll.60s @endif>
    <div class="mb-5">
        <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-xl font-semibold text-gray-900 dark:text-gray-100">Options Intelligence Analyst</h1>
            @if ($status === 'live')
                <span class="inline-flex items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-500/10 dark:text-green-300">
                    <span class="h-1.5 w-1.5 rounded-full bg-green-500"></span> Live · updates every minute
                </span>
            @elseif ($status === 'closed')
                <span class="inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-700 dark:bg-amber-500/10 dark:text-amber-300">Today · session closed</span>
            @else
                <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-500 dark:bg-gray-700 dark:text-gray-300">Replay</span>
            @endif
        </div>
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
            An analyst that watches the option chain every minute and speaks only when the structure
            materially changes — a fact, with the numbers behind it. It surfaces what changed; the trade
            decision and the risk are yours. It never calls a bias, gives a signal, or tells you to trade.
        </p>
    </div>

    {{-- Session picker --}}
    <div class="mb-6 flex flex-wrap items-center gap-3">
        <select wire:model.live="underlying" class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
            @foreach ($underlyings as $u)
                <option value="{{ $u }}">{{ $u }}</option>
            @endforeach
        </select>
        <input type="date" wire:model.live="date" class="rounded-md border-gray-300 text-sm shadow-sm focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">
        <div wire:loading class="text-sm text-gray-400">Replaying…</div>
    </div>

    {{-- Expiry selector — one tab per expiry the warehouse holds for this session --}}
    @if (! empty($expiries))
        <div class="mb-6 flex flex-wrap items-center gap-2">
            <span class="text-xs font-medium uppercase tracking-wide text-gray-400 dark:text-gray-500">Expiry</span>
            @php $selected = $result?->expiry; @endphp
            @foreach ($expiries as $e)
                <button type="button" wire:click="$set('expiry', '{{ $e['expiry'] }}')"
                    @class([
                        'rounded-lg border px-3 py-1.5 text-sm font-medium transition',
                        'border-amber-400 bg-amber-50 text-amber-700 dark:border-amber-500/50 dark:bg-amber-500/10 dark:text-amber-300' => $e['expiry'] === $selected,
                        'border-gray-200 text-gray-600 hover:border-gray-300 dark:border-gray-700 dark:text-gray-300 dark:hover:border-gray-600' => $e['expiry'] !== $selected,
                    ])>
                    {{ \Illuminate\Support\Carbon::parse($e['expiry'])->format('d M') }}
                </button>
            @endforeach
            @if (count($expiries) === 1)
                <span class="text-xs text-gray-400 dark:text-gray-500">(only the nearest expiry is captured today)</span>
            @endif
        </div>
    @endif

    @if (! $result || $result->minutesObserved === 0)
        <div class="rounded-lg border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            No captured minutes for {{ $result?->underlying ?? $underlying }} on this date.
        </div>
    @else
        {{-- Watch summary: silence is the headline --}}
        <div class="mb-6 flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg bg-gray-50 px-4 py-3 text-sm dark:bg-gray-800/60">
            <div>
                <span class="font-semibold text-gray-900 dark:text-gray-100">{{ $result->minutesObserved }}</span>
                <span class="text-gray-500 dark:text-gray-400">minutes watched</span>
            </div>
            <div>
                <span class="font-semibold text-gray-900 dark:text-gray-100">{{ $result->spokenCount() }}</span>
                <span class="text-gray-500 dark:text-gray-400">times it spoke</span>
            </div>
            <div>
                <span class="font-semibold text-gray-900 dark:text-gray-100">{{ $result->silentMinutes() }}</span>
                <span class="text-gray-500 dark:text-gray-400">minutes silent</span>
            </div>
            @if ($result->firstAt && $result->lastAt)
                <div class="text-gray-400 dark:text-gray-500">
                    {{ $result->firstAt->timezone('Asia/Kolkata')->format('H:i') }}–{{ $result->lastAt->timezone('Asia/Kolkata')->format('H:i') }} IST
                </div>
            @endif
        </div>

        @if ($result->spokenCount() === 0)
            <div class="rounded-lg border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
                Nothing the analyst judged worth saying this session. It watched {{ $result->minutesObserved }} minutes and stayed silent — that is a valid day.
            </div>
        @else
            {{-- The analyst's voice: one evidenced line per material change --}}
            <ol class="space-y-3">
                @foreach ($result->utterances as $u)
                    <li class="flex gap-3">
                        <div class="w-12 shrink-0 pt-0.5 text-right text-xs font-medium tabular-nums text-gray-400 dark:text-gray-500">
                            {{ $u->at->timezone('Asia/Kolkata')->format('H:i') }}
                        </div>
                        <div class="min-w-0 flex-1 rounded-lg border border-gray-200 px-4 py-3 dark:border-gray-700">
                            <p class="text-sm text-gray-900 dark:text-gray-100">{{ $u->sentence }}</p>
                            @if (! empty($u->evidence))
                                <div class="mt-1.5 flex flex-wrap gap-x-3 gap-y-1 text-xs text-gray-400 dark:text-gray-500">
                                    @foreach ($u->evidence as $fact)
                                        <span>{{ $fact }}</span>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    @endif
</div>
