<x-app-layout>
    @php
        // Sprint 001 — static only. No AI, no DB. Dummy data below is illustrative.
        $examples = [
            'Buy NIFTY after first 15-minute ORB',
            'Improve my EMA Pullback strategy',
            'ICT London Kill Zone',
            'Why is my Gold strategy losing?',
            'Build a Bank Nifty Iron Condor',
        ];

        $recent = [
            ['title' => 'EMA Pullback',        'meta' => 'Backtested · 2d ago'],
            ['title' => 'ICT Liquidity Sweep', 'meta' => 'Forward test · 5d ago'],
            ['title' => 'Natural Gas Breakout', 'meta' => 'Draft · 1w ago'],
            ['title' => 'ORB Strategy',         'meta' => 'Ready · 2w ago'],
        ];

        // Strategy Progress ladder (static). status: done | active | pending
        $progress = [
            ['label' => 'Idea',          'status' => 'done'],
            ['label' => 'Understanding', 'status' => 'active'],
            ['label' => 'Strategy',      'status' => 'pending'],
            ['label' => 'Backtest',      'status' => 'pending'],
            ['label' => 'Forward Test',  'status' => 'pending'],
            ['label' => 'Ready',         'status' => 'pending'],
        ];

        $breakoutOptions = ['Candle Close', 'Wick Break', 'Volume Confirmation', 'Something Else'];
    @endphp

    <div x-data="{ started: false, idea: '', pick: 'Candle Close' }"
         class="mx-auto max-w-6xl px-4 py-6 sm:px-6">

        {{-- ══════════════ HERO (before Build Strategy) ══════════════ --}}
        <div x-show="!started" class="mx-auto flex min-h-[70vh] max-w-2xl flex-col justify-center">
            <div class="text-center">
                <div class="mx-auto mb-6 flex h-14 w-14 items-center justify-center rounded-2xl bg-gradient-to-br from-primary-500 to-primary-700 text-white shadow-lg shadow-primary-600/25">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-7 w-7"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.75" d="M12 3v1.5m6.364 1.136-1.06 1.06M21 12h-1.5M6.697 6.697l-1.06-1.06M4.5 12H3m6.257 6h5.486M9.75 21h4.5M8.5 15.5a5.5 5.5 0 1 1 7 0c-.86.7-1.5 1.35-1.5 2.5h-4c0-1.15-.64-1.8-1.5-2.5Z"/></svg>
                </div>
                <h1 class="text-4xl font-semibold tracking-tight text-slate-900">TradeGenome Strategy OS</h1>
                <p class="mt-3 text-lg text-slate-500">Turn your trading idea into a tested strategy.</p>
            </div>

            {{-- Input --}}
            <div class="mt-8 rounded-3xl border border-slate-200 bg-white p-2 shadow-sm ring-1 ring-slate-900/5 transition focus-within:border-primary-400 focus-within:ring-primary-500/20">
                <textarea x-model="idea" rows="3"
                          placeholder="What trading idea are you thinking about today?"
                          class="block w-full resize-none border-0 bg-transparent px-4 py-3 text-[15px] text-slate-900 placeholder:text-slate-400 focus:outline-none focus:ring-0"></textarea>
                <div class="flex items-center gap-2 px-2 pb-1.5">
                    <button type="button" class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium text-slate-500 hover:bg-slate-100 hover:text-slate-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M10 2a3 3 0 0 0-3 3v5a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z"/><path d="M5.5 9.5a.75.75 0 0 0-1.5 0 6 6 0 0 0 5.25 5.954V17.5H7.75a.75.75 0 0 0 0 1.5h4.5a.75.75 0 0 0 0-1.5H10.75v-2.046A6 6 0 0 0 16 9.5a.75.75 0 0 0-1.5 0 4.5 4.5 0 0 1-9 0z"/></svg>
                        Voice
                    </button>
                    <button type="button" class="inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium text-slate-500 hover:bg-slate-100 hover:text-slate-700">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M15.621 4.379a3 3 0 0 0-4.242 0l-7 7a5 5 0 1 0 7.072 7.072L18.5 8.44a.75.75 0 1 1 1.06 1.06L12.51 16.55a6.5 6.5 0 0 1-9.192-9.192l7-7a4.5 4.5 0 0 1 6.364 6.364l-7.005 7.005a2.5 2.5 0 0 1-3.536-3.536l6.15-6.15a.75.75 0 1 1 1.06 1.06l-6.15 6.15a1 1 0 0 0 1.415 1.415l7.005-7.005a3 3 0 0 0 0-4.243z" clip-rule="evenodd"/></svg>
                        Upload Chart
                    </button>
                    <button type="button" x-on:click="started = true"
                            class="ml-auto inline-flex items-center gap-1.5 rounded-full bg-primary-600 px-5 py-2 text-sm font-semibold text-white shadow-sm transition hover:bg-primary-700">
                        Build Strategy
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M2 10a.75.75 0 0 1 .75-.75h11.69L9.72 4.53a.75.75 0 1 1 1.06-1.06l5.5 5.5a.75.75 0 0 1 0 1.06l-5.5 5.5a.75.75 0 1 1-1.06-1.06l4.72-4.72H2.75A.75.75 0 0 1 2 10z" clip-rule="evenodd"/></svg>
                    </button>
                </div>
            </div>

            {{-- Examples --}}
            <div class="mt-6">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Examples</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach ($examples as $ex)
                        <button type="button" x-on:click="idea = @js($ex)"
                                class="rounded-full border border-slate-200 bg-white px-3.5 py-1.5 text-sm text-slate-600 transition hover:border-slate-300 hover:bg-slate-50">
                            {{ $ex }}
                        </button>
                    @endforeach
                </div>
            </div>

            {{-- Recent Conversations --}}
            <div class="mt-10">
                <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">Recent Conversations</p>
                <div class="mt-3 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    @foreach ($recent as $r)
                        <button type="button" class="group flex items-center gap-3 rounded-2xl border border-slate-200 bg-white p-4 text-left transition hover:border-slate-300 hover:shadow-sm">
                            <span class="flex h-9 w-9 flex-none items-center justify-center rounded-xl bg-slate-100 text-slate-400 group-hover:bg-primary-50 group-hover:text-primary-600">
                                <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M10 3c-4.31 0-8 2.69-8 6 0 1.4.68 2.68 1.82 3.66-.13.86-.5 1.68-1.06 2.34a.5.5 0 0 0 .42.83c1.3-.09 2.52-.5 3.56-1.16A9.6 9.6 0 0 0 10 15c4.31 0 8-2.69 8-6s-3.69-6-8-6z" clip-rule="evenodd"/></svg>
                            </span>
                            <span class="min-w-0">
                                <span class="block truncate text-sm font-semibold text-slate-900">{{ $r['title'] }}</span>
                                <span class="block truncate text-xs text-slate-400">{{ $r['meta'] }}</span>
                            </span>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        {{-- ══════════════ STARTED (fake conversation + progress) ══════════════ --}}
        <div x-show="started" x-cloak class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_260px]">

            {{-- Conversation --}}
            <div>
                <button type="button" x-on:click="started = false"
                        class="mb-6 inline-flex items-center gap-1.5 text-sm font-medium text-slate-500 hover:text-slate-700">
                    <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M12.79 5.23a.75.75 0 0 1 0 1.06L9.06 10l3.73 3.71a.75.75 0 1 1-1.06 1.06l-4.25-4.24a.75.75 0 0 1 0-1.06l4.25-4.24a.75.75 0 0 1 1.06 0z" clip-rule="evenodd"/></svg>
                    New idea
                </button>

                <div class="space-y-6">
                    {{-- You --}}
                    <div class="flex justify-end">
                        <div class="max-w-lg rounded-2xl rounded-tr-sm bg-primary-600 px-4 py-3 text-[15px] text-white shadow-sm">
                            <span x-text="idea || 'Buy NIFTY after first 15 minute ORB.'"></span>
                        </div>
                    </div>

                    {{-- Mentor --}}
                    <div class="flex gap-3">
                        <span class="flex h-9 w-9 flex-none items-center justify-center rounded-full bg-gradient-to-br from-primary-500 to-primary-700 text-white shadow-sm">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" class="h-4.5 w-4.5"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.5 15.5a5.5 5.5 0 1 1 7 0c-.86.7-1.5 1.35-1.5 2.5h-4c0-1.15-.64-1.8-1.5-2.5Z"/></svg>
                        </span>
                        <div class="min-w-0 flex-1">
                            <p class="text-xs font-semibold text-slate-500">TradeGenome Mentor</p>
                            <div class="mt-1.5 max-w-lg rounded-2xl rounded-tl-sm border border-slate-200 bg-white px-4 py-3 text-[15px] leading-relaxed text-slate-700 shadow-sm">
                                <p>I understand your idea.</p>
                                <p class="mt-2">Before I build your strategy I need one thing.</p>
                                <p class="mt-2 font-medium text-slate-900">How do you define a valid breakout?</p>

                                <div class="mt-4 space-y-2">
                                    @foreach ($breakoutOptions as $opt)
                                        <label class="flex cursor-pointer items-center gap-3 rounded-xl border px-3.5 py-2.5 text-sm transition"
                                               :class="pick === @js($opt) ? 'border-primary-400 bg-primary-50 text-primary-800 ring-1 ring-primary-500/20' : 'border-slate-200 bg-white text-slate-700 hover:border-slate-300'">
                                            <span class="flex h-4 w-4 flex-none items-center justify-center rounded-full border"
                                                  :class="pick === @js($opt) ? 'border-primary-600' : 'border-slate-300'">
                                                <span class="h-2 w-2 rounded-full bg-primary-600" x-show="pick === @js($opt)"></span>
                                            </span>
                                            <input type="radio" class="sr-only" name="breakout" x-model="pick" value="{{ $opt }}">
                                            {{ $opt }}
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Strategy Progress rail --}}
            <aside class="lg:sticky lg:top-24 lg:h-fit">
                <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 class="text-xs font-semibold uppercase tracking-wide text-slate-400">Strategy Progress</h2>
                    <ol class="mt-4 space-y-1">
                        @foreach ($progress as $step)
                            <li class="flex items-center gap-3 py-1.5">
                                @if ($step['status'] === 'done')
                                    <span class="flex h-5 w-5 flex-none items-center justify-center rounded-full bg-emerald-500 text-white">
                                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3 w-3"><path fill-rule="evenodd" d="M16.7 5.3a1 1 0 0 1 0 1.4l-7.5 7.5a1 1 0 0 1-1.4 0l-3.5-3.5a1 1 0 1 1 1.4-1.4l2.8 2.79 6.8-6.79a1 1 0 0 1 1.4 0z" clip-rule="evenodd"/></svg>
                                    </span>
                                    <span class="text-sm font-medium text-slate-900">{{ $step['label'] }}</span>
                                @elseif ($step['status'] === 'active')
                                    <span class="relative flex h-5 w-5 flex-none items-center justify-center">
                                        <span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-amber-400 opacity-60"></span>
                                        <span class="relative h-3 w-3 rounded-full bg-amber-400 ring-2 ring-amber-200"></span>
                                    </span>
                                    <span class="text-sm font-semibold text-amber-600">{{ $step['label'] }}</span>
                                @else
                                    <span class="flex h-5 w-5 flex-none items-center justify-center">
                                        <span class="h-3 w-3 rounded-full border-2 border-slate-200"></span>
                                    </span>
                                    <span class="text-sm text-slate-400">{{ $step['label'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ol>
                </div>
            </aside>
        </div>
    </div>
</x-app-layout>
