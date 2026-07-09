{{-- Risk & Management. Expects $profile. --}}
<section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
    <h2 class="text-sm font-semibold text-slate-900">Risk &amp; Management</h2>
    <div class="mt-3 space-y-3">
        @if ($profile->stopLoss())
            <div><dt class="text-[11px] font-semibold uppercase tracking-wide text-rose-500">Stop loss</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->stopLoss() }}</dd></div>
        @endif
        @if ($profile->target())
            <div><dt class="text-[11px] font-semibold uppercase tracking-wide text-emerald-600">Target</dt><dd class="mt-0.5 text-sm text-slate-600">{{ $profile->target() }}</dd></div>
        @endif
        @foreach (['Trade management' => $profile->tradeManagement(), 'Exit rules' => $profile->exitRules()] as $label => $items)
            @if ($items)
                <div>
                    <h3 class="text-[11px] font-semibold uppercase tracking-wide text-slate-400">{{ $label }}</h3>
                    <ul class="mt-1 space-y-1 text-sm text-slate-600">
                        @foreach ($items as $item)
                            <li class="flex gap-2"><span class="mt-1.5 h-1 w-1 shrink-0 rounded-full bg-slate-300"></span>{{ $item }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @endforeach
    </div>
</section>
