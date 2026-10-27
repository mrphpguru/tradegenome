# 37 · Page layout: header, chart footer, analysis column — 2026-10-25

Owner: "journal, alerts etc. not required in the right panel. The right panel is only for analysis tools to help the
trader. If in a trade, the position P&L in short, no extra."

## Where things live

| Area | What it holds |
|---|---|
| **Header** | Mode, day, feed state, plus two drawer buttons: **📒 Trades** (badge: trades on the day · closed P&L) and **🔔 Alerts** (badge: alerts fired today; amber for 5 min after one fires). |
| **Trades drawer** | CoinDCX account (position, open orders, fills) and the journal (trade list, selected trade detail, ticket). |
| **Alerts drawer** | The whole alert panel: fired list with "show", pause, channels, setups, key levels, open-trade alerts, price / zone alerts. |
| **Chart footer** | Replay clock (Replay only; hidden in Live), the selection actions (Replay from here, Log a trade, 🔔 Alert, Return to Live), the **day line** (trades · closed P&L · last alert with "show"), and **ⓘ Legend** (the chart legend, which used to sit under the chart). |
| **Right column** | Analysis only. On top, while a position is open, **one short position line**: side, quantity, entry, open P&L, SL / TP with their distance from the price, and Liq (CoinDCX in Live; the journal's position at the clock in Replay). |

## The right column

- **Trading view:** the Now set only, in this order:
  1. **Now · Stage A**: the decision, with the chain inside it as "Why · the Stage A chain" (collapsed); its chart legend ("On this chart") and closing note sit behind the ⓘ in its title (hover). Compact: the
     decision's note is cut to two lines (in full on hover); a setup shows Setup / Entry / Stop / Target with its steps
     folded ("Setup steps (n ✓)"); each entry zone is one line (tag, range, formed time), its step reason in the tooltip;
  2. **Bias · multi-timeframe**: its timeframe and agreement settings behind ⚙. Compact:
     - the headline only (`▼ BEARISH bias 3/3`, the agreeing votes of the selected timeframes); the reason, the rule
       and its sources, the mode (Replay / Live) and the legacy context rule are behind the ⓘ beside it;
     - one line per timeframe: the label, any flags (stale / changed / unverified), and its vote (▲ / ▼ / no vote); the
       details (the label's rule, run, volatility, ATR, closed bar, next close, structure, why there is no vote) are
       in the row's tooltip;
     - "Label changes, last 4 h (n)" is folded;
  3. **Liquidity taken**: its settings behind ⚙. Compact: the headline (`✓ Liquidity step passes for short` / `WAIT`)
     with the reason, the rule in force and the event note behind its ⓘ; then one line per side (▲ long / ▼ short,
     ✓ or ✗ and the reason cut to fit), the full reason in the line's tooltip.
- **Analysis view:** tabs, one shown at a time (the choice is remembered per browser):

| Tab | Panels |
|---|---|
| Now | the Trading view set |
| Facts | Facts near price, Fact inspector |
| Zones | zone-0.1 |
| Evidence | Execution refinement |
| Research | P6 trade review, P4 candidates, Candidate inspector, Your review of this day |

- In every panel, settings are behind a **⚙** in its title and long explanations behind an **ⓘ** (hover): Facts near
  price (filters; how to use the list), Zones (draw on chart, timeframes, filters; the layer and marker legend),
  Execution refinement (style, entry / exit, evidence kinds), P4 candidates (modules, ended, run, days; the
  ◂ event / event ▸ / Review register buttons stay visible).
- Rule versions (regime-0.2, lqtaken-0.1, …) are no longer in the panel titles: they are in tooltips and in ⓘ Dataset.

Every panel keeps its element ids, so the code that fills them is unchanged; only where they sit moved
(`index.html`, and `initLayout` / `applySideTab` / `renderPos` / `renderHdr` in `app.js`).

## 2026-10-27 · Opening state and phone fixes (owner, from a phone screenshot over Tailscale)

- **Every page opens on Live, in Analysis view**, on the desktop and the phone. Replay opens only from `?mode=replay`
  or a replay link (`?date=`, `?at=`, `?zone=`, `?trade=`); `?view=trading` opens Trading view. The view switch is no
  longer remembered between visits.
- **Phone (≤ 760 px) only:**
  - the level labels on the price scale show **the price only**, for the **3 nearest distinct levels above and 3 below
    price** (one label per price; the selected level always keeps its label). Every line is still drawn;
  - the drawing tools sit behind **one ✎ button** in the chart's top-left corner (tap again to close; closing ends any
    tool in use);
  - the page cannot be dragged sideways (`overflow-x: clip`).
- Code: `phoneLabels()`, `drawBar()` / `drawAction("@pen")` and the start-up in `app.js`; `TV.DEFAULT_VIEW` in
  `tradeview.js`; phone CSS in `index.html`. Tests: `test_sentinel_trade_view.py`.
