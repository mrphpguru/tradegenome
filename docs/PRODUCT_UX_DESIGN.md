# TradeGenome — Product UX Design

> Source: `docs/archive/backfronttest.md` (owner reply). Scope: **product experience only — no code,
> no database tables.** Grounded in the *shipped* architecture: Dataset Context (SSOT candles/OI
> for NIFTY · BANKNIFTY · FINNIFTY · SENSEX · CRUDEOIL · NATURALGAS) and Validation **Mode B**
> (calls → scored → metrics → regime split → report → leaderboard). Supersedes the surface sketch
> in `docs/RESEARCH_WORKSPACE_DESIGN.md` with the current build reality.

## 0. The product in one line

**"Which trading ideas actually work — proven on out-of-sample data, by market regime, with
enough samples to believe it?"** The wedge is the loud YouTube influencer: TradeGenome turns
their public calls into evidence. The same engine later validates your own codified strategies.

Every surface obeys three rules already baked into the engine:
- **Regime-conditioned, not a single number** ("58% overall; 71% trending, 42% ranging").
- **Sample-honest** — every metric shows its scored sample + a confidence tier (Low/Med/High).
- **Descriptive, never advice** — "PF 1.21 over 187 scored calls (Medium)", not "buy this".

### What's backed today vs. gated on Mode A (be honest in the UI)

| Surface | Backed by shipped capability? |
|---|---|
| **Influencer Validation Dashboard** | ✅ Mode B (`validation:report`, `validation:leaderboard`, CSV import) |
| **Market Dataset Explorer** | ✅ Dataset catalog/coverage (`dataset:scan`, ingest/backfill) |
| **Strategy Comparison** (influencers) | ✅ leaderboard/report; (codified strategies → Mode A) |
| **Trade Replay Environment** | ◑ ReplayFrameStream + MD-4 candles + MD-3 OI panels (exists for OI; strategy/call overlays add on) |
| **Forward Testing Cockpit** | ◑ Mode B "live" = a rolling report as new calls arrive; codified-strategy paper-forward → Mode A |
| **Strategy Explorer** (codified) | ◑ catalog (strategy_definitions exists); rule evaluation → Mode A |
| **Backtesting Workspace** | ✗ needs Mode A (StrategyEvaluator + run engine) |

The UI **labels** anything not yet backed ("Backtest — coming with strategy rules") rather than
faking it. This is the product's credibility.

---

## 1. Information Architecture

A research workbench, not a broker terminal. Two spaces over the shared engine, plus the
existing trader journal (out of scope here).

```
TradeGenome
├── VALIDATE   (the wedge — what's live)
│   ├── Leaderboard            ranked influencers (the home / "is this interesting?")
│   ├── Influencer             profile → report → calls ledger (claim→video→outcome)
│   └── Strategy Explorer      catalog of strategies (influencer + your own)
│
└── RESEARCH   (the tools)
    ├── Datasets               coverage of candles/OI by instrument (what data exists)
    ├── Replay                 scrub a session: candles + OI + the call/strategy overlay
    ├── Backtest               run a codified strategy over history        (Mode A)
    ├── Forward Test           paper-forward a strategy / track live calls
    └── Compare                N influencers or strategies, side-by-side, by regime
```

**Shell (all surfaces):** three panes — left **nav tree + saved views**, center **one focused
object**, right **inspector** (metadata, the regime split, notes). A **⌘K command palette**
jumps to any influencer / strategy / instrument / report. Dark, data-dense, Bloomberg-calm.

---

## 2. Navigation Structure

```
┌ TradeGenome ─────────────────────────────────────────────────────────────────────┐
│ ⌘K  Search influencers · strategies · instruments …                    [+ Import] │
├───────────────┬───────────────────────────────────────────────┬───────────────────┤
│ VALIDATE      │                                               │  INSPECTOR        │
│  ★ Leaderboard│            (focused workspace)                │  context for the  │
│  ◍ Influencers│                                               │  selected object: │
│  ▤ Strategies │                                               │  sample · regime  │
│ RESEARCH      │                                               │  split · notes    │
│  ◳ Datasets   │                                               │                   │
│  ⤺ Replay     │                                               │                   │
│  ⟲ Backtest   │                                               │                   │
│  ▶ Forward    │                                               │                   │
│  ⇌ Compare    │                                               │                   │
│ ───────────── │                                               │                   │
│ SAVED VIEWS   │                                               │                   │
│  · NIFTY gurus│                                               │                   │
│  · Watching 4 │                                               │                   │
└───────────────┴───────────────────────────────────────────────┴───────────────────┘
```
- **Object → run** pattern: an *influencer* opens a *report*; a *strategy* opens a *backtest /
  forward / replay*. The crumb bar always returns to the owning object.
- **Global actions:** `+ Import` (CSV calls), `⌘K` palette, window/horizon/regime filters that
  persist across surfaces (a chosen 5-day horizon stays as you move influencer → compare).

---

## 3. Screen Hierarchy (depth capped at 3)

```
L0  Leaderboard  (VALIDATE home)
└── L1  Influencer  ─ profile · validated edge · regime split · calls ledger
    └── L2  Report run   (window/horizon view, exportable)        ← Mode B, live
    └── L2  Call detail  → Replay (claim → source video → outcome)
L0  Strategy Explorer
└── L1  Strategy  ─ overview · rules · validation summary
    └── L2  Backtest report      (Mode A)
    └── L2  Forward test (paper)  (Mode A)
    └── L2  Replay
L0  Datasets
└── L1  Dataset (instrument × kind × granularity) — coverage + gaps
L0  Compare  (multi-select from Leaderboard/Explorer → side-by-side)
```

---

## 4. Desktop Wireframes

### 4.1 Leaderboard — the VALIDATE home (✅ live: `validation:leaderboard`)
```
┌ Validate ▸ Leaderboard ───────────────────────────────────────────────────────────┐
│ Window 2026-01-01 → 2026-06-13 · horizon [5d ▾] · sort [Profit factor ▾] · min 20 │
├────┬──────────────┬───────┬───────┬───────┬────────────┬───────────────────────────┤
│ #  │ Influencer   │  PF   │ Win%  │ Calls │ Confidence │ Best / worst regime        │
│ 1  │ @ProTraderXY │ 1.42  │ 58%   │ 214   │ ● High     │ ↑Trend 71% · →Range 44%   │
│ 2  │ @OptionGuru  │ 1.21  │ 61%   │ 187   │ ● High     │ ↓Trend 66% · Volatile 39%  │
│ 3  │ @MomoMike    │ 0.82  │ 52%   │ 133   │ ◑ Medium   │ ↑Trend 60% · →Range 31%   │
│ …  │              │       │       │       │            │                            │
├────┴──────────────┴───────┴───────┴───────┴────────────┴───────────────────────────┤
│ "Calls" = scored sample behind the metrics. Confidence reflects that sample size.   │
│ [ Compare selected ▸ ]   [ + Import calls (CSV) ]                                   │
└─────────────────────────────────────────────────────────────────────────────────────┘
```
The honest signal at a glance: PF + win% + **sample** + **confidence** + the **best/worst
regime** so strength is never oversold. Click a row → Influencer (L1).

### 4.2 Influencer Validation Dashboard — flagship (✅ live: `validation:report`)
```
┌ Validate ▸ @OptionGuru ───────────────────────────────────────────────────────────┐
│ @OptionGuru · YouTube · 187 calls · window 2026-01→06 · horizon 5d · basis Percent │
├───────────────────────────────────────────────────────────────────────────────────┤
│ VALIDATED EDGE              SAMPLE        CONFIDENCE      PROFIT FACTOR             │
│ +0.21 / call (avg)          187 scored    ● High          1.21                      │
│                                                                                     │
│ ACCURACY BY REGIME  (the headline — never a lone number)                            │
│ Trending Down  ████████████░░  66%  n=58  ● enough                                  │
│ Trending Up    ██████████░░░░  58%  n=44  ● enough                                  │
│ Range Bound    ███████░░░░░░░  44%  n=51  ● enough                                  │
│ Volatile       █████░░░░░░░░░  39%  n=22  ◑ thin                                    │
│ Low Volatility —                  n=12  ⚠ too few                                  │
│                                                                                     │
│ CALLS LEDGER                                  exit/MFE/MAE · regime · source video  │
│ 06-11  BANKNIFTY ▲  ✓ +1.2%  ↓Trend  ▶ "Bank Nifty breakout" (06-11)  → Replay      │
│ 06-10  NIFTY     ▼  ✗ +0.6%  →Range  ▶ "Nifty short setup" (06-10)    → Replay      │
│ …                                                                                   │
│ Read: 187 scored calls · win 61% · PF 1.21 · High confidence. Strong in trend,      │
│       weak in range/volatile.  (descriptive — evidence, not advice)                 │
└─────────────────────────────────────────────────────────────────────────────────────┘
```
Every call links **claim → source video → outcome** (the metadata video_url). The regime split
+ sample tiers are the trust spine.

### 4.3 Market Dataset Explorer (✅ live: catalog/coverage)
```
┌ Research ▸ Datasets ──────────────────────────────────────────────────────────────┐
│ Coverage of the data every validation rests on.                                     │
│ Instrument   Kind          Granularity  Range              Complete  Health         │
│ NIFTY        candle (spot)  d1           2025-06→2026-06    100%      ● fresh        │
│ NIFTY        option_chain   per-capture  2026-05→2026-06     41%      ◑ partial      │
│ CRUDEOIL     candle (front) d1           2025-12→2026-06     93%      ● fresh        │
│ NATURALGAS   candle (front) d1           —                   0%       ✗ empty        │
│ …                                                                                   │
│ ⚠ A report can only score where candles exist — gaps here = "pending" calls there.  │
│ [ Ingest / backfill ▸ ]                                                             │
└─────────────────────────────────────────────────────────────────────────────────────┘
```
Directly explains *why* some calls score and others don't — the data substrate made visible.

### 4.4 Strategy Comparison (✅ influencers · ◑ strategies)
```
┌ Research ▸ Compare ───────────────────────────────────────────────────────────────┐
│ @ProTraderXY   vs   @OptionGuru   vs   @MomoMike            window · horizon · basis│
│ Metric          ProTraderXY   OptionGuru   MomoMike                                 │
│ Profit factor   1.42          1.21         0.82                                     │
│ Win rate        58%           61%          52%                                      │
│ Scored calls    214 ●High     187 ●High    133 ◑Med                                 │
│ REGIME HEATMAP (win% — green=strong, red=weak)                                      │
│   ↑Trend        71            58           60                                       │
│   ↓Trend        55            66           48                                       │
│   →Range        44            44           31                                       │
│   Volatile      40            39           —                                        │
│ Read: ProTraderXY leads on PF; OptionGuru best in ↓Trend; none survive →Range well. │
└─────────────────────────────────────────────────────────────────────────────────────┘
```
The regime heatmap is the decision surface — pick who survives the most regimes, not the top line.

### 4.5 Trade Replay Environment (◑ OI replay shipped; call/strategy overlay adds on)
```
┌ Replay ▸ @OptionGuru ▸ NIFTY short · 2026-06-10 ──────────────────────────────────┐
│ ◀◀ ◀ ▮▶ ▶ ▶▶   09:47 ●━━━━━━━━○━━━━━━ 15:30   ×4    [show OI ▾]                      │
├──────────────────────────────────────────────┬────────────────────────────────────┤
│ CANDLES + CALL (lightweight-charts, MD-4)     │ EVENT TIMELINE                     │
│        ▼ call 18,402 (short)                   │ 09:47 ▼ call: "Nifty short setup"  │
│   ┃╿┃ ┃┃╽┃ ╿┃ ┃╽   close 18,455 (✗ +0.3%)      │ 09:47 ▸ source video (06-10)       │
│   VWAP ───────────────                         │ 10:31 ◇ window close → Incorrect   │
│ OI panels (MD-3): PCR 1.18→1.04 · ATM 18,400  │ regime: ↓ Trending Down            │
└──────────────────────────────────────────────┴────────────────────────────────────┘
```
The call's claim, the source video, and the realized candles on one timeline — "what actually
happened after they said it."

### 4.6 Backtesting Workspace (✗ Mode A — designed, labeled "coming")
```
┌ Research ▸ Backtest ▸ VWAP Reclaim ───────────────────────────────────────────────┐
│ Strategy rules → run over history → equity curve · per-regime stats · trade ledger  │
│ [ This needs codified strategy rules (Mode A). Currently in design. ]               │
│ ┌ planned layout ┐ equity curve · DD · by-regime table · trades · export            │
└─────────────────────────────────────────────────────────────────────────────────────┘
```

### 4.7 Forward Testing Cockpit (◑ Mode B live-rolling · ✗ paper-strategy Mode A)
```
┌ Research ▸ Forward ▸ @OptionGuru (live) ──────────────────────────────────────────┐
│ Tracking new calls as they arrive · rolling 90-day window                           │
│ This week: 4 new calls · 2 resolved (1✓ 1✗) · 2 pending (awaiting forward candles)  │
│ Rolling edge: PF 1.18 (was 1.21) · win 59% · ◑ trending toward Range exposure        │
│ [ Paper-forward a codified strategy → coming with Mode A ]                           │
└─────────────────────────────────────────────────────────────────────────────────────┘
```

### 4.8 Strategy Explorer (◑ catalog live · evaluation Mode A)
```
┌ Validate ▸ Strategies ────────────────────────────────────────────────────────────┐
│ ▦ grid  ☰ table     filter: instrument · style · status · source                   │
│ ┌ VWAP Reclaim ┐ ┌ PCR Reversal ┐ ┌ Gap-n-Go ┐                                     │
│ │ @ProTraderXY │ │ @OptionGuru  │ │ @MomoMike │                                     │
│ │ NIFTY · 5m   │ │ BANKNIFTY    │ │ NIFTY·1m  │                                     │
│ │ ○ encoded    │ │ ○ draft      │ │ ○ draft   │   status: draft→encoded→validated  │
│ │ edge —       │ │ edge —       │ │ edge —    │   (edge fills in once Mode A runs)  │
│ └──────────────┘ └──────────────┘ └───────────┘   [ + New strategy (paste video) ] │
└─────────────────────────────────────────────────────────────────────────────────────┘
```

---

## 5. Mobile Wireframes

Read-and-monitor; the inspector becomes a bottom sheet; authoring/import stay desktop.

```
Leaderboard                  Influencer                    Forward (live)
┌─────────────────────────┐  ┌─────────────────────────┐   ┌─────────────────────────┐
│ Leaderboard  5d · by PF │  │ @OptionGuru   #2        │   │ @OptionGuru (live)      │
│─────────────────────────│  │ PF 1.21 · ●High · n=187 │   │ wk: 4 new · 2✓✗ · 2 pend│
│ 1 @ProTraderXY 1.42 ●H  │  │─────────────────────────│   │─────────────────────────│
│   214 · ↑71 →44         │  │ BY REGIME               │   │ rolling PF 1.18 (↓0.03) │
│ 2 @OptionGuru  1.21 ●H  │  │ ↓Tr ███████░ 66% n58    │   │ win 59%                 │
│   187 · ↓66 Volat39     │  │ ↑Tr ██████░░ 58% n44    │   │─────────────────────────│
│ 3 @MomoMike    0.82 ◑M  │  │ →Rg ████░░░░ 44% n51 ●  │   │  ⌄ recent calls         │
│   133 · ↑60 →31         │  │ Vol ███░░░░░ 39% n22 ◑  │   │                         │
│─────────────────────────│  │─────────────────────────│   │                         │
│  ⌄ filters              │  │ [ Calls ]  [ Compare ]  │   │                         │
└─────────────────────────┘  └─────────────────────────┘   └─────────────────────────┘
```
Rule on mobile: the **regime split + sample/confidence are the first thing** on every object —
the trustworthiness verdict must survive a glance on a phone.

---

## 6. User Journeys

### ★ The headline flow — discover → validate → forward → backtest → compare
1. **Discover.** A trader sees @OptionGuru's "Nifty short setup" on YouTube. In TradeGenome they
   `+ Import` a CSV row (or type the call): instrument, direction, called_at, **source_url**,
   video_title/url. (Today: CSV/manual — Mode B.)
2. **Validate.** Open **@OptionGuru** → the Influencer Dashboard shows the validated edge over
   their history: PF 1.21, 61% win, **187 scored** calls, **High** confidence — and the regime
   split (66% trending-down, 44% range). Each call links **claim → source video → outcome**.
   The trader now knows *where* this person is reliable, on out-of-sample data.
3. **Forward test.** Add to **Forward (live)** — as new calls arrive they're scored against fresh
   candles; the rolling edge updates. This catches decay ("PF slipping as they take more range
   trades").
4. **Backtest** *(when Mode A lands)*. If the trader wants to encode the *rule* behind the calls
   (e.g. "short Nifty on a failed VWAP reclaim"), they create a **Strategy** and **Backtest** it
   over history for an apples-to-apples, rule-level edge — the same metrics + regime split.
5. **Compare.** Multi-select @OptionGuru vs @ProTraderXY vs the codified strategy → **Compare**:
   the regime heatmap shows who survives the most regimes. Decision made on evidence, by regime,
   with sample sizes — never a single vanity number.

### Supporting journeys
- **J-legit "Is this YouTuber real?"** Leaderboard → Influencer → regime split + confidence. If
  it's all Low-confidence, the UI says so (collect more calls) rather than pretending.
- **J-data "Why didn't my call score?"** Datasets → the instrument shows a coverage gap → the
  call is `pending` until candles exist (ingest/backfill). The data substrate is visible.
- **J-replay "What happened after they said it?"** Call → Replay: candles + OI + the call marker
  on one timeline, beside the source video.
- **J-compare "Who's best in trending markets?"** Compare → sort the regime heatmap by ↑Trend.

---

## 7. Why this sequencing holds

The UI is honest about its own maturity: the **Influencer Validation Dashboard, Leaderboard,
Datasets, and (influencer) Compare are real today**; Backtest and codified-strategy Forward/
Explorer are **labeled as Mode-A-pending**, not faked. That protects the product's one
non-negotiable asset — credibility — and matches the build order: prove Mode B with real calls,
let the leaderboard say whether the data is interesting, *then* invest in Mode A and the heavier
chart surfaces.

> Product experience only — **no code, no database tables.** Deliverable: the IA, navigation,
> screen hierarchy, desktop + mobile wireframes, and the end-to-end journeys, mapped honestly
> onto what the shipped Dataset + Validation Mode B engine can back today.
