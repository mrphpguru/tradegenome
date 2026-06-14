# Pillar 1 — The Trader Workspace (design only, no code)

> **Status: design only.** Pillar 1 (Journal & Learning). This designs the
> trader's **command center — not the strategy's.** The Strategy Lab is where a
> *strategy* is built, proven, and tracked. The Trader Workspace is where the
> *person* runs their book: what their capital is doing, what decisions are
> waiting, what deserves their attention today, and whether their judgement is
> getting better. It sits **above** the Lab. No code, no migrations, no UI code.

## The one distinction that defines this document

| Strategy Lab (Pillar 3) | Trader Workspace (Pillar 1) |
|---|---|
| "Does *this strategy* deserve capital?" | "What should *I* do with my capital and attention right now?" |
| strategy-centric: registry, backtest, forward, compare | person-centric: my book, my decisions, my pipeline, my calibration |
| you drill *into* a strategy | you start *here* every morning and drill *out* |
| answers per-strategy | aggregates across everything I run, and across my career |

A trader does not open software to look at one strategy. They open it to answer:
**"Am I winning, what needs a decision, and am I improving?"** The Strategy Lab
can't answer that — it has no concept of *me*. This workspace is that concept.

## The four questions it opens to answer

Every panel must serve at least one, or it doesn't exist:

1. **Am I making money?** (capital, after costs, vs the FD hurdle)
2. **What decision is waiting for me?** (deploy / scale / cut / kill — with money on it)
3. **What's about to hurt me?** (a strategy breaching its own kill-switches, a feed gone stale, an edge deteriorating)
4. **Am I getting better?** (calibration, edge profile, blind spots — from the Learning Ledger)

If a screen doesn't move the trader toward a money or self-improvement decision,
it's noise, and noise is what makes traders stare at charts instead of acting.

---

## 1. Information architecture — four organs, not a strategy list

The workspace is built from four standing concerns of a working PM. Everything on
it is an aggregate over surfaces that already exist (forward-test snapshots,
locked theses, the Learning Ledger, drafts) — **a composition layer, not a new
engine.**

```
                         ┌──────────── TRADER WORKSPACE ────────────┐
   CAPITAL   ─ what my money is doing ──────────────────────────────┤  "the book"
   ATTENTION ─ what's about to hurt me ─────────────────────────────┤  "the alarms"
   DECISIONS ─ what money decision is waiting ──────────────────────┤  "the queue"
   PIPELINE  ─ where my research stands (draft→validated) ──────────┤  "the funnel"
   LEARNING  ─ am I improving (calibration / edges / blind spots) ──┘  "the mirror"
                         drill out ↓ into the Strategy Lab for any one strategy
```

---

## 2. The surfaces (each drives a decision)

### 2.1 Capital at a glance — "Am I making money?"
- **Trader Goal:** see my whole book in one line of sight.
- **Inputs:** every active forward test (deployed capital, net return, drawdown),
  their thesis capital plans.
- **Outputs:** total deployed · total at risk · free capital · **aggregate net vs
  the FD hurdle** · count winning / losing / deteriorating.
- **Decision made:** is my book healthy, and is my risk-on capital actually beating
  risk-free?
- **Next action:** drill into any deteriorating line.
- **Money risk if wrong:** running a book that, in aggregate, underperforms an FD —
  the silent killer no single-strategy view reveals.

### 2.2 The Decision Queue — "What's waiting for my money decision?"
The heart of the workspace. Concrete, ranked capital decisions, each pre-resolved
against the trader's *own* declared thesis so it's a confirmation, not a fresh
deliberation:

```
┌ DECISIONS WAITING ───────────────────────────────────────────────────────┐
│ ▸ KILL    EMA Scalp NIFTY    breached DD 25% > your 15% kill-switch       │
│ ▸ KILL    RSI MR BankNifty   net −9% < FD; your "beat FD" switch tripped  │
│ ▸ SCALE   OI Migration NIFTY forward +14% over 60 trades, tracks backtest │
│ ▸ DEPLOY  NatGas Trend       backtested, passes thesis — no forward yet   │
│ ▸ FINISH  3 drafts           incomplete pre-registration, resume to test  │
└───────────────────────────────────────────────────────────────────────────┘
```

- **Decision made:** the five capital verbs — **deploy / scale / cut / kill /
  observe** — each backed by *the trader's own pre-registered criteria* breaching
  or passing.
- **Next action:** one tap → the relevant Lab surface to execute.
- **Money risk if wrong:** the whole point — a breached kill-switch nobody acted
  on is a ruined account; a proven edge nobody scaled is money left on the table.
- **Hard rule:** a hard kill-switch breach is always top of the queue, regardless
  of how green the rest of the book looks.

### 2.3 Attention / Alarms — "What's about to hurt me?"
- **Inputs:** forward tests approaching (not yet breaching) a kill-switch; feed
  staleness (FT-1's hard dependency); frequency/holding drift vs the thesis.
- **Outputs:** early-warning chips — *"EMA Trend drawdown 13% (kill at 15%),"
  "NatGas feed stale 3 days," "RSI trading 3× its expected frequency."*
- **Decision made:** pre-empt — tighten, reduce, or investigate before the breach.
- **Money risk if wrong:** you find out at the breach instead of before it.
- **Honesty:** if there's nothing to flag, it says **"All clear"** — never invents
  urgency.

### 2.4 Research Pipeline — "Where does my research stand?"
- **Inputs:** every study by stage (Draft → Encoded → Data-Ready → Backtested →
  Forward → Validated).
- **Outputs:** the funnel — how many ideas are stuck where, what's ready to
  advance.
- **Decision made:** where to spend research time; what's been sitting as a draft
  for weeks (finish or discard).
- **Next action:** open the wizard / backtest / deploy for the stuck item.
- **Money risk if wrong:** ideas die in drafts; or half-tested studies get
  deployed because the pipeline wasn't visible.

### 2.5 The Mirror — "Am I getting better?" (from the Learning Ledger)
- **Inputs:** the Pillar-1 ledger aggregates — calibration bias, edge profile,
  regime-read accuracy, blame-vs-cause, sizing discipline.
- **Outputs:** the headline self-knowledge — *"Over-confident by +3.3 pts,"
  "Trend & OI pay you; MR doesn't," "You blame the market; it's usually costs."*
- **Decision made:** how to *behave* today — start new edges at half size, stop
  testing MR, demand more evidence on NatGas.
- **Money risk if wrong:** repeating the same behavioral leak for years.
- **Gate:** sample-size limited — shows *"not enough studies yet (n=X)"* until the
  aggregates mean something.

### 2.6 Operating-Manual nudge — "Remember who you are before you act"
A single, contextual line from the trader's own operating manual, surfaced beside
the Decision Queue: *"Before deploying: you over-size fresh edges — this is a new
study, start at half."* Their own evidence, at the moment of the decision. Never
generic advice; always traceable to the studies that earned it.

---

## 3. The daily operating loop

The workspace is built to be opened **once a day, for five minutes, and acted on
— not stared at.**

```
   MORNING (5 min):
     1. Capital line — am I green vs FD?            (§2.1)
     2. Decisions waiting — clear the queue          (§2.2)  ← the only thing that must happen
     3. Alarms — anything about to breach?          (§2.3)
     4. Mirror — one calibration reminder            (§2.5/2.6)
   ACT: deploy / scale / cut / kill / finish a draft — then close the app.
   EVENING: nothing to fabricate. Snapshots advance themselves (FT-1);
            the workspace reflects, it doesn't demand busywork.
```

This is the discipline a profitable trader already has and an unprofitable one
lacks: **decide deliberately, in the morning, against pre-committed criteria — not
reactively, intraday, against a P&L blotter.**

---

## 4. Decision framework — how the workspace ranks attention

Finite attention is the trader's scarcest resource, so the workspace **orders by
money-at-risk and reversibility**, not recency:

1. **Hard kill-switch breaches** (capital actively bleeding past a pre-set line) — always first.
2. **Deteriorating live edges** (forward drifting from backtest, drawdown nearing the kill line).
3. **Proven edges awaiting scale** (sufficient sample, tracking thesis) — money left on the table.
4. **Deploy candidates** (backtested, thesis-passing, no forward yet).
5. **Pipeline hygiene** (stuck drafts) — last, lowest money-at-risk.

The trader should be able to act on #1 and stop, every single day, and know the
account is safe.

---

## 5. What this workspace is NOT

- **Not another strategy list.** If it reads like the Strategy Lab Home, it has
  failed — that view is strategy-centric and lives one level down.
- **Not a P&L blotter to stare at.** It surfaces *decisions*, not a live ticker
  that invites reactive trading.
- **Not auto-trading or AI advice.** It ranks and reflects; the trader pulls every
  trigger. The "nudges" are the trader's own evidence, not a model's opinion.
- **Not a place to fake activity.** Empty queue = "all clear, nothing to do" — and
  that is a *good* day, not a screen to fill.

---

## 6. Relationship to the existing surfaces

```
   TRADER WORKSPACE  (Pillar 1) ─ the person's command center · allocation + learning
        │  drill into a strategy ↓                       ↑ feeds back graded verdicts
   STRATEGY LAB     (Pillar 3) ─ build · backtest · forward · compare one strategy
        │
   TODAY COCKPIT / JOURNAL (execution loop) ─ the discretionary daily trade journal
```

The Workspace **composes** the Lab and the Ledger; it owns no new engine. A
strategy's detail still lives in the Lab; an execution's journal still lives in
the Today cockpit; this is the altitude above both where a trader operates as a
**portfolio manager of their own ideas**, not a tinkerer with one strategy.

---

## 7. Workspace wireframe (the morning view)

```
┌ Good morning. Here's your book. ─────────────────────────────────────────────┐
│ CAPITAL   deployed ₹6.5L · at risk ₹6.5L · free ₹3.5L                         │
│           net this month +2.1%  vs FD ~0.6%   ✓ beating risk-free             │
│           4 live · 1 winning · 2 deteriorating · 1 flat                       │
├──────────────────────────────────────────────────────────────────────────────┤
│ DECISIONS WAITING (act on these, then close)                                  │
│  ▸ KILL   EMA Scalp NIFTY   DD 25% > your 15%          [review →]             │
│  ▸ SCALE  OI Migration      +14% / 60 trades, on-thesis [review →]            │
│  ▸ DEPLOY NatGas Trend      backtested, passes          [review →]            │
│  💡 You over-size fresh edges — start NatGas at half.                          │
├───────────────────────────────────┬──────────────────────────────────────────┤
│ ALARMS                            │ YOU (last 63 studies)                    │
│  • NatGas feed stale 3d            │  Calibration  +3.3  ⚠ over-confident      │
│  • RSI trading 3× expected freq    │  Your edges   OI +26% · Trend +18%        │
│  All other systems clear.          │  Blind spot   you blame market; it's costs│
├───────────────────────────────────┴──────────────────────────────────────────┤
│ PIPELINE   Draft 3 · Backtested 2 · Forward 4 · Validated 1   [open funnel →] │
└──────────────────────────────────────────────────────────────────────────────┘
```

Notice what's absent: no strategy grid, no JSON, no live ticker, no vanity
metrics. Four reads — *book · decisions · alarms · me* — and the only mandatory
action is clearing the queue.

---

## 8. Honest constraints & boundaries

- **Composition, not new analytics.** Every number is an aggregate of existing
  outputs (forward snapshots, theses, the ledger). If a source is empty it shows
  **"Not yet available,"** never a placeholder figure.
- **Decision-first, sample-gated.** The Mirror panel respects the ledger's
  sample-size gates; the Decision Queue only raises a SCALE/DEPLOY when the
  evidence is sufficient (small forward sample → it waits, or recommends observe).
- **Auditable.** Every decision and nudge traces to the thesis and the evidence
  behind it — the trader can always ask *"why is this in my queue?"* and see it.
- **Calm by design.** An all-clear morning is the goal, not a failure to fill the
  screen. The workspace exists to make a trader act deliberately and rarely, then
  go run their day.

---

*Design only — the trader's command center. No code, no migrations, no UI. This
is the altitude the whole product was climbing toward: not a better strategy
tool, a better trader.*
