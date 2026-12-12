<div>
    <x-tg.lab-top><span>{{ $title }}</span></x-tg.lab-top>
    <main class="lab-main lab-prose">
        <section class="lab-card">
            <h1>{{ $title }}</h1>
            @if ($contact)
                <p>Write to <a href="mailto:{{ $contact }}">{{ $contact }}</a>. We read every message and answer within a few working days.</p>
            @else
                <p>A contact address is coming soon. Until then, use <a href="{{ route('publiclab.home', ['open' => 'queue']) }}">Request a test</a> or the ⚑ flag on any rule step, and we will see it.</p>
            @endif
            <h2>Creators</h2>
            <p>If a strategy here quotes or links your video or post and you want it removed, send the page link. We remove the quote and the link; the test of the written rule may stay without your name.</p>
            <h2>A mistake in a rule or a result</h2>
            <p>Use the ⚑ flag on the rule step. Corrections are reviewed and shown on the page.</p>
            <h2>Removing your comment or request</h2>
            <p>Send its text and date, and we remove it.</p>
        </section>
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} <x-tg.lab-links /></footer>
</div>
