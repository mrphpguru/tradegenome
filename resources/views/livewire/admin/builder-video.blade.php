{{-- Start from a video (SB-3 §4f): the link → Sentinel's builder job → the new draft opens in the builder. --}}
<div @if ($job) wire:poll.2s="tick" @endif>
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="vid-h">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
            <h2 id="vid-h" class="text-xs font-semibold uppercase tracking-[0.14em] text-slate-500">Start from a video</h2>
            <span class="text-xs text-slate-500">{{ $left }} of 5 left today</span>
        </div>
        <form wire:submit="read" class="flex flex-wrap items-end gap-2 px-5 py-4">
            <div class="flex min-w-0 grow flex-col gap-1">
                <label for="f-video" class="text-xs text-slate-500">YouTube link</label>
                <input id="f-video" type="url" inputmode="url" wire:model="url" placeholder="https://youtu.be/…" class="min-h-9 rounded-xl border border-slate-200 bg-white px-3 py-1.5 text-sm text-slate-900 focus:border-primary-500 focus:ring-primary-500 w-full" @disabled($job)>
            </div>
            <button type="submit" class="inline-flex min-h-9 items-center rounded-xl bg-primary-600 px-3 py-1.5 text-sm font-medium text-white shadow-sm transition hover:bg-primary-700 disabled:opacity-50" @disabled($job || $left === 0)>{{ $job ? 'Reading…' : 'Read the video' }}</button>
            @if ($note !== '')<p class="w-full text-sm text-slate-600" role="status">{{ $note }}</p>@endif
            <p class="w-full text-xs text-slate-500">The AI writes the video's rules as steps and opens them here, with the video's words and times. Nothing is tested until you approve.</p>
        </form>
    </section>
</div>
