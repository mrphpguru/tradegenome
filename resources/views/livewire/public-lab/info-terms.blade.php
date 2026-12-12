<div>
    <x-tg.lab-top><span>{{ $title }}</span></x-tg.lab-top>
    <main class="lab-main lab-prose">
        <section class="lab-card">
            <h1>{{ $title }}</h1>
            <p class="m3">Last updated 12 December 2026</p>
            <h2>Education only</h2>
            <p>TradeGenome Lab shows how written trading rules did in past tests and on paper. It is not investment advice, research or a recommendation to buy or sell anything. We are not registered with SEBI as an investment adviser or research analyst, and we give no personal advice, signals, paid alerts or copy trading.</p>
            <h2>Past tests</h2>
            <p>Every result is a past test of the rules exactly as written on the page, with the fees and slippage stated there. Past results do not predict future results. Trading can lose more money than you expect.</p>
            <h2>Delayed data</h2>
            <p>Paper trades appear 1 day after they close. Indian market data (NSE, MCX) appears only when it is at least 30 days old, under the <a href="{{ config('public_lab.rule_link') }}" rel="noopener" target="_blank">SEBI circular of 8 May 2026</a>.</p>
            <h2>Creators and sources</h2>
            <p>We test rules as written and never judge people. Quotes and links to public videos are shown to credit the source. A creator can ask us to remove their quote and link from the <a href="{{ route('publiclab.info', ['page' => 'contact']) }}">contact page</a>.</p>
            <h2>Your comments</h2>
            <p>Keep comments about the rules and the tests. No promotion, links, contact details, abuse or other people's private information. We may hide or remove any comment.</p>
            <h2>No warranty</h2>
            <p>The pages are provided as they are. We correct errors when we find them, and rule corrections are shown on the page. We are not liable for any trading decision or loss.</p>
            <h2>Law</h2>
            <p>These terms follow the laws of India.</p>
        </section>
    </main>
    <footer class="lab-foot">{{ config('public_lab.disclaimer') }} <x-tg.lab-links /></footer>
</div>
