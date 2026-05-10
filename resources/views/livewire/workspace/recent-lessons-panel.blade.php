<section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
    <header class="flex items-center justify-between border-b border-slate-100 px-5 py-4">
        <div>
            <h2 class="text-base font-semibold text-slate-900">Recent Lessons</h2>
            <p class="text-xs text-slate-500">What your last reviews asked you to remember</p>
        </div>
    </header>

    @if ($lessons->isEmpty())
        <div class="px-5 py-8 text-center">
            <div class="mx-auto flex h-10 w-10 items-center justify-center rounded-xl bg-slate-100 text-slate-400">
                <i class="fas fa-lightbulb"></i>
            </div>
            <p class="mt-3 text-sm font-semibold text-slate-800">No lessons yet</p>
            <p class="mt-1 text-sm text-slate-500">Submitted review lessons will collect here.</p>
        </div>
    @else
        <div class="divide-y divide-slate-100">
            @foreach ($lessons as $lesson)
                <article class="px-5 py-4">
                    <p class="text-sm leading-6 text-slate-700">{{ \Illuminate\Support\Str::limit($lesson->lesson_learned, 150) }}</p>
                    <div class="mt-2 flex items-center justify-between gap-3 text-xs text-slate-500">
                        <span>{{ optional($lesson->submitted_at)->format('M j · H:i') }}</span>
                        @if ($lesson->review?->execution)
                            <a href="{{ route('executions.show', $lesson->review->execution) }}" wire:navigate class="font-semibold text-primary-600 hover:text-primary-700">
                                {{ $lesson->review->execution->symbol }}
                            </a>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</section>
