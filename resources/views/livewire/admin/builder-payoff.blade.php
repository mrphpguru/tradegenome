{{-- The option cockpit (multi-leg plan M2, mockup 119): the legs on the newest stored chain, the payoff at expiry and
     today, what-if sliders, estimated Greeks, costs, and the chain to pick legs from. Drawn by resources/js/builder-payoff.js. --}}
<div @if ($due > 0 || $job) wire:poll.750ms="tick" @endif>
    <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm" aria-labelledby="pay-h">
        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/50 px-5 py-3">
            <h2 id="pay-h" class="text-sm font-semibold text-slate-900">{{ $compact ? 'Trade numbers' : 'Payoff' }}</h2>
            <span class="text-xs text-slate-500" role="status">{{ $due > 0 || $job ? 'Pricing the legs…' : 'Newest stored prices' }}</span>
        </div>
        @if ($note !== '')<p class="px-5 pt-3 text-sm text-slate-600">{{ $note }}</p>@endif
        <div wire:ignore data-builder-payoff class="tg-pay space-y-3 px-4 py-3">
            <p class="tg-pay-empty text-sm text-slate-500" data-pay-empty>The payoff shows here once your legs are priced.</p>
            <div data-pay-body hidden class="space-y-3">
                <div class="flex flex-wrap items-center gap-2" @if ($compact) hidden @endif>
                    <span class="tg-bseg" data-pay-side role="group" aria-label="Signal" hidden>
                        <button type="button" data-side="up" aria-pressed="true">Up signal</button><button type="button" data-side="down" aria-pressed="false">Down signal</button>
                    </span>
                    <span class="tg-bseg" role="group" aria-label="Show">
                        <button type="button" data-tab="payoff" aria-pressed="true">Payoff</button><button type="button" data-tab="greeks" aria-pressed="false">Greeks</button><button type="button" data-tab="legs" aria-pressed="false">Costs</button><button type="button" data-tab="adjust" aria-pressed="false">Adjust</button><button type="button" data-tab="replay" aria-pressed="false">Replay</button>
                    </span>
                </div>
                <div data-pane="payoff" @if ($compact) hidden @endif>
                    <div class="tg-pay-chart" data-pay-chart role="img" aria-label="Profit or loss by price"></div>
                    <p class="tg-pay-key"><span class="tg-k-exp"></span>At expiry <span class="tg-k-now"></span>Today (with the sliders)</p>
                </div>
                {{-- Trade numbers (owner 21 Dec 2026): under the payoff; on Step 5 the box itself --}}
                <div class="space-y-2" @if ($compact) data-pane-keep @endif>
                    @unless ($compact)<h3 class="text-xs font-semibold uppercase tracking-[0.12em] text-slate-500">Trade numbers</h3>@endunless
                    <dl class="tg-pay-stats" data-pay-stats></dl>
                </div>
                <div data-pane="greeks" hidden><dl class="tg-pay-stats" data-pay-greeks></dl><p class="text-xs text-slate-500">Estimated from the stored prices (Black-76), for the whole position in rupees. Money in tests always uses real prices.</p></div>
                <div data-pane="legs" hidden class="overflow-x-auto"><table class="tg-pay-legs" data-pay-legs></table></div>
                <div data-pane="adjust" hidden class="space-y-2 text-sm text-slate-600"><p><b>IF / THEN adjustments</b> (for example: NIFTY touches a sold strike → close that side) are next to build. Until then, close the whole position on a ₹ or % of premium limit on the next step.</p></div>
                <div data-pane="replay" hidden class="space-y-2 text-sm text-slate-600"><p><b>Replay a day</b> (step through a past session ±15 min, 1 hour, 1 day with these legs) is next to build. Test now already runs these legs over all our stored days.</p></div>
                <div class="tg-pay-sliders" @if ($compact) hidden @endif>
                    <label>Price move <output data-out="move">0%</output><input type="range" min="-5" max="5" step="0.1" value="0" data-slide="move"></label>
                    <label>Days to go <output data-out="days"></output><input type="range" min="0" max="1" step="0.25" value="1" data-slide="days"></label>
                    <label>Volatility <output data-out="iv">+0%</output><input type="range" min="-50" max="50" step="5" value="0" data-slide="iv"></label>
                </div>
                <p class="text-xs text-slate-500" data-pay-asof></p>
            </div>
            <dialog class="tg-chain" data-pay-chain aria-labelledby="chain-h">
                <div class="tg-chain-head"><h3 id="chain-h">Pick from the chain</h3><button type="button" class="tg-bpick" data-close aria-label="Close">✕</button></div>
                <p class="tg-chain-note">Pick an expiry, then tap Buy (B) or Sell (S) on as many prices as you like, across expiries, and add them together. Each leg is saved as a rule (strikes from the at-the-money strike), so it works on any day. IV and delta (Δ) are estimates from the stored prices.</p>
                <div class="tg-chain-tabs" role="group" aria-label="Expiry" data-chain-tabs hidden></div>
                <div class="tg-chain-scroll"><table data-chain-table></table></div>
                <div class="tg-chain-foot">
                    <span data-chain-count class="tg-chain-count" aria-live="polite"></span>
                    <button type="button" class="tg-bpick" data-chain-clear>Clear</button>
                    <button type="button" class="tg-chain-add" data-chain-add disabled>Add the leg</button>
                </div>
            </dialog>
        </div>
    </section>
</div>
