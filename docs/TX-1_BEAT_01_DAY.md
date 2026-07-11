# TX-1 · Beat #1 — DAY (FROZEN)

> **Trader Experience series (TX). Beat 1 of 5 of the Decision Spine**
> (`docs/PRODUCT_PRINCIPLE_DECISION_SPINE.md`): **Day → Focus → Trust → Trigger → Self**.
>
> **STATUS: FROZEN — 2026-07-05.** Do not revisit, reopen, or redesign this beat unless **real
> user feedback proves it is failing**. Design-iteration on Beat #1 is closed. Wording and layout
> may be implemented faithfully; the *definition, discipline, and boundaries* below are frozen.

---

## The one question it answers

> **"What kind of day am I walking into — and why does it matter to me?"**

Not "what is today's market regime?" Not should-I-buy/sell. Not which market or strategy. Beat #1
**only establishes the frame** the trader operates inside. It hands a correctly-calibrated trader
to Beat #2 (Focus) to decide where to look.

## Two modes

Beat #1 renders in **glance mode** by default; **explain mode** is behind an explicit `Explain ▸`.

### Glance mode — read in under 3 seconds (headline + short factual bullets, no advice)

**NIFTY**
> **Wider-range day · calm · expiry week**
> - Expected range ~1.4× normal — moves wider than the last two weeks
> - Opened outside yesterday's range — such opens have mostly continued
> - Volatility low — sharp reversals less frequent in this regime
> - Weekly expiry in 2 days — premium decaying faster
>
> ⚠ **Differs from your recent sessions** — widest expected range in 9 days · `[ Explain ▸ ]`

**NAT GAS**
> **Quiet open · character forms tonight**
> - Flat overnight US session — this morning is low-information
> - EIA inventory Thursday evening · `[ Explain ▸ ]`

### Explain mode — on demand, fact-only, still no advice
> **Expected range ~1.4× normal:** options price a ±118-pt day vs an ~85-pt 20-day average — the
> widest implied range in 9 sessions.
> **Opened outside yesterday's range:** printed above yesterday's high; in the last 9 comparable
> opens, price continued in the opening direction in 7.
> **Volatility low:** India VIX in the calmest ~20% of the last three months; large single-bar
> reversals less frequent in that band.
> **Expiry in 2 days:** time-value decay accelerates into expiry; price has gravitated toward the
> highest open-interest strikes as the week closes.

## The frozen design laws

1. **Inform, never instruct.** A fact and its *observable market consequence* are allowed; a
   *prescription for the trader's behaviour* is not. "Moves are wider" ✅ — "so widen your stops" ❌.
   TradeGenome informs; the trader decides. (This is the forbidden-vocabulary doctrine extended
   from *no predictions* to *no instructions* — see the rewrite table below.)
2. **The "So what?" gate.** Every fact must end in an observable consequence that changes how the
   day behaves for the trader. If it can't, it does not belong in Beat #1. Raw numbers with no
   consequence (e.g. "VIX 13") are cut; the *meaning* is kept, the bare number moves to Explain.
3. **Relative, not absolute.** Character is only meaningful against the instrument's own recent
   baseline / percentiles ("1.4× *your* norm", "widest in 9 sessions"). Never absolute-only.
4. **Per-instrument, honest about the clock.** Each market has its own character; NIFTY's is set at
   the 09:15 open, Nat Gas's forms in the evening US session — so Nat Gas at 09:15 is explicitly
   *provisional*. No single blended "market day."
5. **Frame only — never steal Focus.** Beat #1 must not nominate a market, a setup, or where to
   look. The moment a line implies a direction or a shortlist, it has become Focus's job.
6. **Glance first, reasoning behind an explicit expand.** The homepage read is a headline + short
   factual bullets under 3 seconds; longer reasoning lives behind `Explain ▸`.

## Included / excluded

**Included (the minimum facts):** expected range vs baseline · opening context (gap vs yesterday's
range) · volatility regime + percentile · event overlay (expiry / macro / instrument-specific like
EIA) · the "different-from-normal" flag.

**Excluded:** any direction / buy-sell / bullish-bearish · any strategy or market nomination (Focus)
· any prediction of the close · confidence % on outcome · raw data dumps · absolute numbers without
a relative frame · opening breadth (nascent/noise at 09:15 — it belongs to the intraday refresh, not
the open read) · any behavioural instruction.

## The advice → observable discipline (reference)

| Advice (forbidden) | Observable (kept) |
|---|---|
| "your stops are too tight — size down" | "moves are running wider than the last two weeks" |
| "you can trust a move more than usual" | "sharp reversals are less frequent in low-volatility regimes" |
| "fading early strength is dangerous today" | "opens outside the prior range have mostly continued (7 of 9)" |
| "last week's size and stops don't fit today" | "today differs from your recent sessions: widest range in 9 days" |

## Why TradingView cannot replicate it

TV is a canvas with no opinion — it shows VIX, a gap, a chart, and leaves the synthesis to you.
Beat #1 fuses implied-range + structure + calendar into one character read, auto-frames it against
*your instrument's own baseline*, and knows today is EIA-day for Nat Gas / expiry-week for NIFTY.
The synthesis + relative framing + event-awareness is the thing TV structurally does not do.

## Would Beat #1 alone provide value?

Yes. The most common *structural* error a discretionary trader makes is mis-reading the day type —
scalping a trend day, trend-trading chop, holding naked into an event, sizing a compression day like
an expansion day. A reliable "here's the day you're walking into, and here's when it's abnormal" read
prevents that class of error every morning; the abnormal-day flag alone earns its place.

## History

- **2026-07-05** — Frozen. Emerged from the "first 30 seconds" exercise and four refinement passes
  (regime-readout → trader-impact → observable-not-advice → glance/explain split). Owner approved
  and froze Beat #1; design-iteration closed pending real user feedback.
