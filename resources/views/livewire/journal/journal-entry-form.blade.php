<div>
    <form wire:submit="save" autocomplete="off">
        <section class="rounded-2xl border border-slate-200 bg-white shadow-sm">
            <header class="flex items-center justify-between border-b border-slate-100 px-6 py-4">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-lg bg-primary-50 text-primary-600 ring-1 ring-primary-100">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M9 4.804A7.968 7.968 0 005.5 4c-1.255 0-2.443.29-3.5.804v10A7.969 7.969 0 015.5 14c1.669 0 3.218.51 4.5 1.385A7.962 7.962 0 0114.5 14c1.255 0 2.443.29 3.5.804v-10A7.968 7.968 0 0014.5 4c-1.255 0-2.443.29-3.5.804V12a1 1 0 11-2 0V4.804z"/></svg>
                    </span>
                    <div>
                        <h3 class="text-base font-semibold text-slate-900">Journal entry</h3>
                        <p class="text-xs text-slate-500">Capture the why behind this trade</p>
                    </div>
                </div>
                @if ($saved)
                    <span class="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 ring-1 ring-emerald-100" wire:transition.duration.500ms>
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-3.5 w-3.5"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>
                        Saved
                    </span>
                @endif
            </header>

            <div class="space-y-5 px-6 py-5">
                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <div class="space-y-1.5">
                        <label class="text-sm font-medium text-slate-700">Setup type</label>
                        <select wire:model="setup_type"
                            class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('setup_type') border-rose-400 @enderror">
                            <option value="">— select setup —</option>
                            @foreach ($setupTypes as $s)
                                <option value="{{ $s->value }}">{{ $s->label() }}</option>
                            @endforeach
                        </select>
                        @error('setup_type') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    <div class="space-y-1.5">
                        <label class="text-sm font-medium text-slate-700">Confidence (1–10)</label>
                        <div class="flex items-center gap-3">
                            <input type="range" wire:model.live="confidence_rating" min="1" max="10" step="1" class="h-2 flex-1 cursor-pointer appearance-none rounded-full bg-slate-200 accent-primary-600">
                            <span class="inline-flex h-8 w-12 items-center justify-center rounded-lg bg-primary-50 text-sm font-semibold text-primary-700 ring-1 ring-primary-100">{{ $confidence_rating ?? '—' }}</span>
                        </div>
                        @error('confidence_rating') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <div class="space-y-1.5">
                        <label class="text-sm font-medium text-slate-700">Emotion before</label>
                        <select wire:model="emotion_before"
                            class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('emotion_before') border-rose-400 @enderror">
                            <option value="">— how did you feel entering? —</option>
                            @foreach ($emotions as $e)
                                <option value="{{ $e->value }}">{{ $e->label() }}</option>
                            @endforeach
                        </select>
                        @error('emotion_before') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="text-sm font-medium text-slate-700">Emotion after</label>
                        <select wire:model="emotion_after"
                            class="block w-full rounded-xl border-slate-200 bg-white py-2.5 pl-3.5 pr-10 text-sm text-slate-900 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('emotion_after') border-rose-400 @enderror">
                            <option value="">— how did you feel after? —</option>
                            @foreach ($emotions as $e)
                                <option value="{{ $e->value }}">{{ $e->label() }}</option>
                            @endforeach
                        </select>
                        @error('emotion_after') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div class="space-y-1.5">
                    <label class="text-sm font-medium text-slate-700">Execution notes</label>
                    <textarea wire:model.blur="execution_notes" rows="3" maxlength="5000"
                        placeholder="What was the plan? Why this entry, this size, this stop?"
                        class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('execution_notes') border-rose-400 @enderror"></textarea>
                    @error('execution_notes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <div class="space-y-1.5">
                        <label class="flex items-center gap-1.5 text-sm font-medium text-rose-600">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495zM10 5a.75.75 0 01.75.75v3.5a.75.75 0 01-1.5 0v-3.5A.75.75 0 0110 5zm0 9a1 1 0 100-2 1 1 0 000 2z" clip-rule="evenodd"/></svg>
                            Mistakes
                        </label>
                        <textarea wire:model.blur="mistakes" rows="4" maxlength="5000"
                            placeholder="What did you do wrong? Sizing, timing, discipline?"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('mistakes') border-rose-400 @enderror"></textarea>
                        @error('mistakes') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="space-y-1.5">
                        <label class="flex items-center gap-1.5 text-sm font-medium text-emerald-600">
                            <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M3.5 3A1.5 1.5 0 002 4.5v.793c.026.009.051.02.076.032L7.674 8.51c.206.1.446.1.652 0l5.598-3.184A.91.91 0 0114 5.293V4.5A1.5 1.5 0 0012.5 3h-9z"/><path d="M14 6.873l-4.658 2.65a2 2 0 01-1.984 0L2.7 6.873A1.5 1.5 0 002 7.5v8a1.5 1.5 0 001.5 1.5h9a1.5 1.5 0 001.5-1.5v-8a1.5 1.5 0 00-.7-1.275z"/></svg>
                            Lessons
                        </label>
                        <textarea wire:model.blur="lessons" rows="4" maxlength="5000"
                            placeholder="What will you do differently next time?"
                            class="block w-full rounded-xl border-slate-200 bg-white px-3.5 py-2.5 text-sm text-slate-900 placeholder:text-slate-400 shadow-sm focus:border-primary-500 focus:ring-2 focus:ring-primary-500/30 @error('lessons') border-rose-400 @enderror"></textarea>
                        @error('lessons') <p class="text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                </div>
            </div>

            <footer class="flex items-center justify-end border-t border-slate-100 bg-slate-50/50 px-6 py-4">
                <button type="submit" wire:loading.attr="disabled" wire:target="save"
                    class="inline-flex items-center gap-2 rounded-xl bg-primary-600 px-5 py-2.5 text-sm font-semibold text-white shadow-sm shadow-primary-600/20 transition hover:bg-primary-700 disabled:cursor-not-allowed disabled:opacity-70">
                    <span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2">
                        <svg viewBox="0 0 20 20" fill="currentColor" class="h-4 w-4"><path d="M7.707 10.293a1 1 0 10-1.414 1.414l3 3a1 1 0 001.414 0l7-7a1 1 0 00-1.414-1.414L10 12.586l-2.293-2.293z"/></svg>
                        Save journal
                    </span>
                    <span wire:loading wire:target="save" class="inline-flex items-center gap-2">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-90" fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z"></path>
                        </svg>
                        Saving…
                    </span>
                </button>
            </footer>
        </section>
    </form>
</div>
