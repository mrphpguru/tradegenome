# MK-1 Instrument Cockpit — Wireframes & Information Hierarchy

> Companion to `docs/MARKETS_INSTRUMENT_COCKPIT.md`. **Presentation only — no new
> features.** Every block here is a section already specced (① GPS, ② Match, ③ edge,
> ④ setups, ⑤ translator, ⑥ playbook, ⑦ no-trade, ⑧ DEBRIEF) or a re-composition of
> them (the **YOUR STATUS** hero = ② + ③ + behavioural signals + discipline, §1a).
> The job of this doc is to fix **what the user sees in the first 10 seconds** and
> the component hierarchy for Simple / Pro / DEBRIEF. Layout follows the **User →
> Market** north star (§1a): the trader first, the market below.

## 0. Design constraints (the rules the layout must satisfy)

| Constraint | Layout consequence |
|---|---|
| **< 30s on page; decide in 10s** | One hero answer above the fold; everything else is scannable, collapsed, or below. |
| **User → Market** | The top card is about *the trader*, not the index. |
| **Behavioural coaching, not grading** | Descriptive copy only ("rules followed 4/5"), never "Good/bad". |
| **Cold-start honesty** | Every personal card has a degraded "building your profile" state; never a fake number. |
| **Mobile-first** | Single column, thumb-reachable actions, max one horizontal scroll (the chain, in Pro). |
| **Habit loop** | Open = "is this my market?"; Close = "how did I trade it?" — both must be the visual climax of their mode. |

**Visual-priority legend:** `P1` = the 10-second answer (largest, top). `P2` =
supporting glance. `P3` = on-demand / below fold / collapsed.

---

## 1. SIMPLE VIEW — mobile (the default)

### 1a. Warm state (user has history)

```
┌──────────────────────────────────────┐
│ ‹ Markets      NIFTY  ●LIVE   [Simple▾]│  ← top bar  P2
│ 24,180.50   +112.30 (+0.47%)           │     price strip P2
├──────────────────────────────────────┤
│ ╔══════════════════════════════════╗ │
│ ║  YOUR STATUS TODAY               ║ │  ← HERO  P1
│ ║                                  ║ │
│ ║      MARKET MATCH   82 / 100     ║ │     ← biggest element on screen
│ ║      ▰▰▰▰▰▰▰▰▱▱  your kind of day ║ │
│ ║                                  ║ │
│ ║  Environment   Trending          ║ │
│ ║  Rules followed 4/5 · last 10     ║ │
│ ║  Watch-outs (your history):      ║ │
│ ║   • entered <2 min of open 3/5   ║ │
│ ║   • added to a loser 2/5         ║ │
│ ╚══════════════════════════════════╝ │
├──────────────────────────────────────┤
│ YOUR EDGE HERE                    P2 │
│ Long  +0.4R · 22 trades   ▰▰▰▰▱     │  ← edge traffic light (your record)
│ Short −0.1R · 14 trades   ▰▰▱▱▱     │     descriptive, per regime
├──────────────────────────────────────┤
│ WORTH WATCHING NOW                P2 │
│ ● Pullback Continuation  · High      │  ← Active Setups (tier only, MVP)
│ ● Short-Covering Expand   · Med      │
│ ○ Range Reversal          · validating(n=4)
├──────────────────────────────────────┤
│ THE MARKET (GPS)                  P3 │  ← market now BELOW the trader
│ "Balancing 24,000 put wall ↔ 24,400  │     one-line read
│  call wall. PCR 0.91, neutral."      │
│  ┌── level ladder ──┐                 │
│  24,400 ── call wall                 │
│  24,180 ◀ price                       │
│  24,000 ── put wall  (invalidates ↓) │
├──────────────────────────────────────┤
│  Open full chain ›   OI migration ›  │  ← drill-down to /terminal labs P3
└──────────────────────────────────────┘
```

**Component hierarchy (Simple, warm):**

```
InstrumentCockpit (Simple)
├─ TopBar           [back · symbol · LIVE/DEBRIEF · view toggle]      P2
├─ PriceStrip       [ltp · change]                                    P2
├─ StatusHero ★     [Match /100 · environment · rules · watch-outs]   P1   (② + ③ + signals)
├─ EdgeLight        [long / short record in regime]                   P2   (③)
├─ ActiveSetups     [firing setups + tier chip]                       P2   (④ lightweight)
├─ MarketGps        [one-liner + level ladder]                        P3   (① )
└─ DrillLinks       [full chain · OI migration]                       P3   (⑨)
```

### 1b. No-Trade state (edge thin) — the hero changes, not the layout

```
║  YOUR STATUS TODAY                   ║
║                                      ║
║   MARKET MATCH   31 / 100            ║   ← amber, not red (descriptive)
║   Not your usual environment         ║
║                                      ║
║   Your edge here: unproven           ║
║   (n=3, need 15)                     ║
║                                      ║
║   ▸ Waiting is a position.           ║   ← No-Trade ⑦, first-class
║     Log "stood aside today" ›        ║   ← one tap → behavioural data
╚══════════════════════════════════════╝
```

### 1c. Cold-start state (new user, no history) — honesty over theatre

```
║  YOUR STATUS TODAY                   ║
║   Building your profile…             ║
║   12 / 15 trades needed before a     ║
║   Market Match can be shown.         ║
║   Environment today: Trending        ║   ← market facts still available
╚══════════════════════════════════════╝
   ↓ (market sections render normally below)
```

**First-10-seconds test (Simple):** the eye lands on **one number (Match /100)** and
**one verb** (trade / wait / stand aside). Everything else is glanceable support.

---

## 2. PRO VIEW — desktop (two-column, trader-left / market-right)

The User→Market priority is preserved as **left = you, right = market**, with the
status bar spanning the top. Density rises but the hero still wins the top-left.

```
┌────────────────────────────────────────────────────────────────────────┐
│ ‹ Markets   NIFTY 24,180.50 +0.47%   ●LIVE        [Simple | ▮Pro]        │ P2
├──────────────────────────────┬─────────────────────────────────────────┤
│  YOU                         │  THE MARKET                              │
│ ╔══════════════════════════╗ │  GPS  "Balancing 24,000 ↔ 24,400.        │ P2
│ ║ MARKET MATCH  82/100  P1 ║ │        PCR 0.91, neutral."                │
│ ║ Trending · rules 4/5     ║ │  ┌─ option chain (focused ±5 strikes) ─┐ │ P2
│ ╚══════════════════════════╝ │  │ strike  CE-OI Δ   PE-OI Δ   buildup  │ │  (horiz scroll)
│  EDGE BY DIRECTION       P2  │  │ 24,400  +40% ███   −5%       call wall│ │
│   Long  +0.4R · 22           │  │ 24,180  …                            │ │
│   Short −0.1R · 14           │  │ 24,000  −8%       +52% ███  put wall  │ │
│   Opt-buy +0.2R · 9          │  └──────────────────────────────────────┘ │
│   Opt-sell −0.3R · 6         │  ACTIVE SETUPS (deep)                  P2 │
│  WATCH-OUTS (history)    P2  │   Pullback Cont. · 71% · +0.5R · High      │  (④ deep)
│   • entered <2m open 3/5     │   Short-Cover Exp. · 64% · +0.3R · Med     │
│   • added to loser  2/5      │  STRUCTURE CHANGES (today)             P3 │
│  PLAYBOOK (scaffold)     P3  │   "CE-OI at 24,400 +40% since 11:00;       │  (⑤)
│   Bull ▸ trigger/inv/tgt/RR  │    24,400 now holds largest call OI."      │
│   Bear ▸ trigger/inv/tgt/RR  │                                           │
├──────────────────────────────┴─────────────────────────────────────────┤
│  Drill-downs:  Full chain ›   OI migration ›   Replay ›   Patterns ›    │ P3
└────────────────────────────────────────────────────────────────────────┘
```

**Component hierarchy (Pro):**

```
InstrumentCockpit (Pro)
├─ TopBar / PriceStrip                                  P2
├─ Grid 2-col
│   ├─ LEFT  "YOU"      : StatusHero ★ · EdgeLight(4-way) · WatchOuts · Playbook   (②③⑥ + signals)
│   └─ RIGHT "MARKET"   : MarketGps · ChainFocus · ActiveSetupsDeep · StructureTranslator (①④⑤)
└─ DrillLinks (full width)                              P3
```

**Rule:** Pro adds *density on the market side only*. The trader column stays calm —
more data must never crowd out the "is this my market?" answer.

---

## 3. DEBRIEF VIEW — post-close (the learning climax)

Mode auto-flips after the session closes (`MarketSession::isOpen` false). The hero
inverts from "is this my market?" to **"how did I trade it?"** — the close half of
the habit loop. Mobile shown; Pro is the same spine, wider.

```
┌──────────────────────────────────────┐
│ ‹ Markets    NIFTY   ◐ CLOSED         │ P2
├──────────────────────────────────────┤
│ ╔══════════════════════════════════╗ │
│ ║  YOUR DAY                        ║ │ P1  ← climax card
│ ║  2 trades · +0.6R · rules 5/5    ║ │
│ ║                                  ║ │
│ ║  ◆ Today aligned with your edge  ║ │   ← APEX closed-loop insight
│ ║    profile — and your executions ║ │     (descriptive, never "mistake")
│ ║    matched it.                   ║ │
│ ╚══════════════════════════════════╝ │
├──────────────────────────────────────┤
│ YOUR TRADES OVER THE DAY          P1 │  ← the un-copyable overlay (⑧)
│ 09:15 ───────────────────── 15:30    │
│  put wall 24,000 ═══════════════      │
│       ▲ you long 24,040              │     market structure + your fills
│              ▼ you exit 24,210       │     on one timeline
│  call wall 24,400 ─────── (held)     │
├──────────────────────────────────────┤
│ HOW THE DAY MOVED (narrative)     P2 │  ← ① over the whole session
│ "Opened balanced → put wall held     │
│  through morning → OI migrated up     │
│  11:00–13:00 → closed near max pain." │
├──────────────────────────────────────┤
│ DECISION QUALITY (per trade)      P3 │  ← G, descriptive breakdown
│ Trade 1  structure ✓ · edge ✓ ·       │     (no grade)
│          risk 1.2R · entry +3m open   │
│ Trade 2  structure ✓ · edge ✓ ·       │
│          risk 0.8R · entry on signal  │
├──────────────────────────────────────┤
│  Open replay ›    See in calendar ›  │ P3  (REF-1A · CAL-1A)
└──────────────────────────────────────┘
```

**Component hierarchy (DEBRIEF):**

```
InstrumentCockpit (DEBRIEF)  /  InstrumentDebrief
├─ DayHero ★        [trades · R · rules · APEX alignment insight]   P1   (⑧+G+F)
├─ TradeOverlay ★   [structure timeline + your fills]               P1   (⑧)
├─ DayNarrative     [commentary across the session]                 P2   (①)
├─ DecisionQuality  [per-trade descriptive breakdown]               P3   (G)
└─ DrillLinks       [replay · calendar]                             P3
```

**No-trade-day DEBRIEF:** if the user stood aside, the hero reads *"You stood aside.
Today's environment: Trending — a type where your record is +0.4R/22"* — reinforcing
the discipline rather than showing an empty P&L. Standing aside is a logged outcome,
so the loop still closes.

---

## 4. Cross-cutting interaction flow

```
 Tap NIFTY tile (LiveMarketWatch)
        │
        ▼
 InstrumentCockpit  ──auto──►  LIVE (open)  ─or─  DEBRIEF (closed)
        │                          │                    │
   [Simple|Pro] toggle        StatusHero(P1)        DayHero(P1)
   (session-persisted)        + market below        + TradeOverlay(P1)
        │                          │                    │
        ▼                          ▼                    ▼
   No-Trade tap → log         Setup tap → /terminal   Trade tap → REF-1A replay
   "stood aside"              lab (deep dive)          / CAL-1A calendar day
```

- **One primary action per state:** Simple-LIVE → *log no-trade / go plan*; DEBRIEF →
  *open replay*. Secondary actions are drill-down links, never competing buttons.
- **Toggle is disclosure, not navigation** — Simple↔Pro never reloads or changes route.
- **Every drill-down leaves the cockpit** into an existing `/terminal` or REF-1A/CAL-1A
  surface; the cockpit itself stays a summary, never a workbench.

## 5. What this pass deliberately did NOT do

- No new metric, query, table, or feature — pure arrangement of specced sections.
- No final visual design (color, type scale, spacing) — that is the build-time Tailwind
  pass; these wireframes fix **hierarchy and density**, the stated risk.
- No Livewire code. Per the instruction, code is the step *after* this hierarchy is
  approved.

## 6. Open layout questions (resolve before build)

- **Status hero height on mobile**: the warm hero (match + environment + rules +
  2 watch-outs) is tall; confirm watch-outs cap at 2, with "more ›" expanding.
- **Pro left-column on tablet** (768–1024px): does "YOU" stay a left rail or stack
  above "MARKET"? Proposed: stack under 1024px, rail above.
- **DEBRIEF availability**: the overlay needs ≥1 execution for the instrument that day;
  if none and the user didn't log a stand-aside, DEBRIEF shows the market-only day
  narrative with a "you didn't trade NIFTY today" note — never a blank hero.
