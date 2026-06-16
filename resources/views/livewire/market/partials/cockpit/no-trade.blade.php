{{-- ⑦ No-Trade analysis — shown when the edge here is thin or unproven --}}
@if ($noTrade)
    <div class="flex items-start gap-3 rounded-2xl border border-amber-200 bg-gradient-to-br from-amber-50 to-white p-4 shadow-sm">
        <span class="mt-0.5 flex h-8 w-8 flex-none items-center justify-center rounded-full bg-amber-100 text-amber-600">⏸</span>
        <div>
            <div class="text-sm font-bold text-amber-900">Standing aside is a position</div>
            <p class="mt-0.5 text-xs leading-relaxed text-amber-700">
                @if ($coldStart)
                    Your record in this market type is limited (n={{ $m->sampleSize }}, need {{ $m->needed }}).
                @else
                    Your past outcomes in this market type are low ({{ $score }}/100).
                @endif
                Waiting is a position you can log.
            </p>
        </div>
    </div>
@endif
