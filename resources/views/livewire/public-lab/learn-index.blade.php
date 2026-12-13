<div>
    <x-tg.lab-top><span>Learn</span></x-tg.lab-top>
    <main class="lab-main lab-prose">
        <section class="lab-card">
            <h1>Learn the ideas behind the tests</h1>
            <p class="m2">Short lessons on the ideas our tested rules use, each shown on a real past trade, with a 3-question quiz.</p>
        </section>
        @forelse ($lessons as $l)
            <a class="lab-card lab-lesson" href="{{ route('publiclab.learn', ['slug' => $l['slug']]) }}"><b>📘 {{ $l['title'] }}</b><span class="m2">{{ $l['summary'] ?? '' }}</span></a>
        @empty
            <p class="lab-empty">Lessons are on their way.</p>
        @endforelse
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} <x-tg.lab-links /></footer>
</div>
