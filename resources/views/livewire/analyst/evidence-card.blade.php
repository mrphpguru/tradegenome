{{--
    The Evidence Card. docs/option-chain-int-analyst/EVIDENCE_CARD.md.

    This view computes NOTHING. Every sentence below was generated in the domain, because phrasing
    is a domain rule (the vocabulary law), not a presentation choice.

    Deliberately absent, and to stay absent:
      · no tick / badge / colour that reads as a per-line verdict
      · no summary, no score, no count of which way the evidence leans
      · nothing after the last line — the trader decides
--}}
<div class="mx-auto max-w-3xl px-4 py-6 sm:px-6 lg:px-8">

    {{-- Subject picker. The trader chooses the strike; the card never suggests one. --}}
    <div class="mb-6 flex flex-wrap items-end gap-3">
        <div>
            <label class="block text-xs text-gray-500 dark:text-gray-400">Underlying</label>
            <select wire:model.live="underlying"
                    class="mt-1 rounded-md border-gray-300 bg-white text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                @foreach ($underlyings as $u)
                    <option value="{{ $u }}">{{ $u }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label class="block text-xs text-gray-500 dark:text-gray-400">Expiry</label>
            <select wire:model.live="expiry"
                    class="mt-1 rounded-md border-gray-300 bg-white text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                @foreach ($expiries as $e)
                    <option value="{{ $e }}">{{ \Carbon\CarbonImmutable::parse($e)->format('j M') }}</option>
                @endforeach
            </select>
        </div>
        {{--
            The picker shows the terrain: which strikes carry top-rank OI on the chosen side, and
            which side of spot each sits on. Orientation, not suggestion — the same facts the
            Structure line states. Nothing here ranks a strike or marks one as worth selling.
        --}}
        <div>
            <label class="block text-xs text-gray-500 dark:text-gray-400">Strike</label>
            @php
                $spotRef = $strikes['spot'] ?? null;
                $rows = $strikes['rows'] ?? [];
                $above = array_values(array_filter($rows, fn ($r) => $r['aboveSpot']));
                $below = array_reverse(array_values(array_filter($rows, fn ($r) => ! $r['aboveSpot'])));
                // Lead with the side the chosen right is sold into.
                $groups = $right === 'CE' ? ['Above spot' => $above, 'Below spot' => $below]
                                          : ['Below spot' => $below, 'Above spot' => $above];
                $option = fn ($r) => number_format($r['strike']).($r['isWall'] ? '  ·  wall' : '');
            @endphp
            <select wire:model.live="strike"
                    class="mt-1 rounded-md border-gray-300 bg-white font-mono text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                <option value="">Choose…</option>
                @if ($spotRef === null)
                    @foreach ($rows as $r)
                        <option value="{{ $r['strike'] }}">{{ $option($r) }}</option>
                    @endforeach
                @else
                    @foreach ($groups as $heading => $group)
                        @if ($group !== [])
                            <optgroup label="{{ $heading }} {{ number_format($spotRef, 2) }}">
                                @foreach ($group as $r)
                                    <option value="{{ $r['strike'] }}">{{ $option($r) }}</option>
                                @endforeach
                            </optgroup>
                        @endif
                    @endforeach
                @endif
            </select>
        </div>
        <div>
            <label class="block text-xs text-gray-500 dark:text-gray-400">Right</label>
            <select wire:model.live="right"
                    class="mt-1 rounded-md border-gray-300 bg-white text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                <option value="CE">CE</option>
                <option value="PE">PE</option>
            </select>
        </div>
        {{-- Replay: the same compiler with a different asOf, not a separate code path. --}}
        <div>
            <label class="block text-xs text-gray-500 dark:text-gray-400">Session</label>
            <select wire:model.live="session"
                    class="mt-1 rounded-md border-gray-300 bg-white text-sm dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100">
                <option value="">Live</option>
                @foreach ($sessions as $s)
                    <option value="{{ $s }}">{{ \Carbon\CarbonImmutable::parse($s)->format('D j M') }}</option>
                @endforeach
            </select>
        </div>
    </div>

    @if ($subject === null || $snapshot === null)
        <div class="rounded-lg border border-dashed border-gray-300 p-8 text-center text-sm text-gray-500 dark:border-gray-700 dark:text-gray-400">
            Choose a strike.
        </div>
    @else
        @php
            $ist = \Carbon\CarbonImmutable::parse($snapshot->asOf)->setTimezone('Asia/Kolkata');
            $time = $snapshot->observation(\App\Domain\Analyst\Evidence\Enums\ObservationKind::Time);
            $minutesLeft = $time?->minutesRemaining;
        @endphp

        <div class="overflow-hidden rounded-lg border border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-900">

            {{-- Header: the subject, and the moment this reading was taken. --}}
            <div class="flex flex-wrap items-baseline justify-between gap-2 border-b border-gray-200 px-5 py-3 dark:border-gray-700">
                <div class="text-lg font-semibold tracking-tight text-gray-900 dark:text-gray-100">
                    {{ $subject->label() }}
                </div>
                {{-- Always show the reading's date when it isn't today, so a replayed session can
                     never be mistaken for the live one. --}}
                <div class="text-xs tabular-nums text-gray-500 dark:text-gray-400">
                    @if ($ist->toDateString() !== now('Asia/Kolkata')->toDateString())
                        {{ $ist->format('D j M') }} ·
                    @endif
                    {{ $ist->format('g:i A') }}
                    @if ($minutesLeft !== null)
                        · {{ $minutesLeft }} min left
                    @endif
                </div>
            </div>

            {{-- The one question. The card never answers it. --}}
            <div class="border-b border-gray-200 px-5 py-3 text-sm text-gray-700 dark:border-gray-700 dark:text-gray-300">
                Can the market reach {{ number_format($subject->strike) }} before the bell?
            </div>

            {{-- The six lines. All six always render; unknown is stated, never hidden. --}}
            <dl class="divide-y divide-gray-100 dark:divide-gray-800">
                @foreach ($lines as $line)
                    <div class="flex flex-col gap-1 px-5 py-3 sm:flex-row sm:gap-4">
                        <dt class="w-full shrink-0 text-xs font-medium uppercase tracking-wide text-gray-500 sm:w-36 sm:pt-0.5 dark:text-gray-400">
                            {{ $line->label }}
                        </dt>
                        <dd @class([
                            'text-sm leading-relaxed',
                            'text-gray-900 dark:text-gray-100' => $line->isKnown(),
                            'text-gray-500 dark:text-gray-400' => ! $line->isKnown(),
                        ])>
                            {{ $line->statement() }}
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>

        {{-- Data completeness, when the reading is thinner than it looks. --}}
        @if (! $snapshot->completeness->isComplete() && $snapshot->completeness->gaps !== [])
            <p class="mt-2 text-xs text-gray-500 dark:text-gray-400">
                Capture gaps this session: {{ implode(', ', $snapshot->completeness->gaps) }}
            </p>
        @endif
    @endif

    {{--
        The invitation. Polls slowly and on its own — the card above stays frozen as read, because
        it IS the reading. States the staleness, never the change: ReReadInvitation carries no
        delta, so nothing here could leak one.
    --}}
    <div wire:poll.60s class="mt-4">
        @if ($invitation !== null)
            <button type="button"
                    wire:click="openSubject('{{ $invitation->subject->underlying }}', '{{ $invitation->subject->expiry->toDateString() }}', {{ $invitation->subject->strike }}, '{{ $invitation->subject->right }}')"
                    class="flex w-full items-center justify-between rounded-lg border border-gray-200 px-5 py-3 text-left text-sm text-gray-700 transition hover:border-gray-300 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:border-gray-600 dark:hover:bg-gray-800/50">
                <span>
                    You read {{ $invitation->subject->label() }} at
                    {{ $invitation->readAt->setTimezone('Asia/Kolkata')->format('g:i') }} — worth another look
                </span>
                <span aria-hidden="true" class="text-gray-400">&rarr;</span>
            </button>
        @endif
    </div>
</div>
