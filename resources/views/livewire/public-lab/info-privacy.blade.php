<div>
    <x-tg.lab-top><span>{{ $title }}</span></x-tg.lab-top>
    <main class="lab-main lab-prose">
        <section class="lab-card">
            <h1>{{ $title }}</h1>
            <p class="m3">Last updated 12 December 2026</p>
            <h2>What we keep</h2>
            <ul>
                <li><b>A random visitor number</b> in a cookie, so your guess, answers and votes count once. We store only a scrambled form of it. It is not linked to your name, email or phone.</li>
                <li><b>What you choose to send:</b> guesses, "Would you take it?" answers, rule flags, test requests and comments, with the name you type, if any.</li>
                <li><b>Your light or dark choice</b>, kept in your own browser only.</li>
                <li><b>If you claim a page as its creator:</b> your name, profile link and email, seen only by us and used only to reply.</li>
                <li><b>Daily counts</b>: how many pages were viewed and share buttons pressed each day, and how many different visitor numbers came by. Counts only, used to see what people find useful.</li>
                <li><b>Server logs</b> (address, time, page) for security, kept up to 14 days.</li>
            </ul>
            <h2>What we do not do</h2>
            <ul>
                <li>No sign-up and no payment details. No email or phone number asked, except an email from a creator claiming their page.</li>
                <li>No advertising, no tracking pixels, no selling or sharing of data.</li>
                <li>No trading account of yours is ever connected here.</li>
            </ul>
            <h2>Comments</h2>
            <p>Comments are public. Links, group invites, handles and phone numbers are refused. A comment reported by three visitors is hidden until we review it.</p>
            <h2>Your choices</h2>
            <p>You can clear the cookie in your browser at any time. To have a comment or request removed, write to us from the <a href="{{ route('publiclab.info', ['page' => 'contact']) }}">contact page</a> with its text and date.</p>
            <h2>Who we are</h2>
            <p>TradeGenome Lab, an education project run from India. Questions about this notice go through the <a href="{{ route('publiclab.info', ['page' => 'contact']) }}">contact page</a>.</p>
        </section>
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} <x-tg.lab-links /></footer>
</div>
