{{-- split-guard-1 (owner 1 Jan 2027): today's exam days are hidden from every page until the search's exam or paper scores them.
     split-rule-1 (owner's standing rule, 1 Jan 2027: the out-of-sample days are "used strictly for one final evaluation without
     allowing rule modifications based on its results"): a version made after its strategy's exam was used says so. --}}
@props(['hidden' => null, 'after' => null])
@php $day = fn ($d, $y = false) => \Carbon\CarbonImmutable::parse($d)->format($y ? 'j M Y' : 'j M'); @endphp
@if ($hidden)
    <div {{ $attributes->merge(['class' => 'rounded-xl border border-dashed border-slate-300 bg-slate-100 px-4 py-3 text-sm text-slate-600']) }} role="note">
        <b class="font-semibold text-slate-700">Exam days hidden: {{ $day($hidden['from']) }} – {{ $day($hidden['to'], true) }}</b>.
        {{ $hidden['trades'] }} {{ \Illuminate\Support\Str::plural('trade', $hidden['trades']) }} on those days {{ $hidden['trades'] === 1 ? 'is' : 'are' }} kept back, so the numbers and charts here cover the learning days only.
        They show once Find a better version has scored its exam on them, or the strategy goes on paper.
    </div>
@endif
@if ($after)
    <div {{ $attributes->merge(['class' => 'rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900']) }} role="note">
        <b class="font-semibold">No clean exam for this version.</b> It was made after this strategy's exam on {{ $day($after['from']) }} – {{ $day($after['to'], true) }} was used,
        so its results on those days are not out-of-sample. Its first unseen test is paper, or an exam on days after {{ $day($after['to'], true) }}.
    </div>
@endif
