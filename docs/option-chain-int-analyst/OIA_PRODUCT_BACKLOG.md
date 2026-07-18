# Options Intelligence Analyst (OIA) — Charter + Executable Backlog

> **Status: READY FOR DELIVERY 2026-07-16.** The first hire, instantiated against
> `FIRM_OPERATING_MODEL.md`. This document is the product backlog the team executes.
> It inherits every law, KPI, and DoR/DoD from the operating model by construction —
> those are not restated per story.

---

## Part 1 — The Charter (all 19 fields)

| # | Field | OIA |
|---|---|---|
| 1 | **Name** | Options Intelligence Analyst |
| 2 | **Mission** | Watch the option chain every minute so the trader stops opening it — speaking only when the structure materially changes, in evidence, never in advice. |
| 3 | **Working Hours** | Per underlying's session in market time (NSE/BSE 09:15–15:30 IST; MCX 09:00–23:30 IST). Silent outside its underlyings' hours. |
| 4 | **Inputs** | Existing warehouse only: per-minute chain captures + strikes, OI-migration & wall detectors, historical baseline. Borrowed facts: regime (← Market Analyst), "did the trader trade this" (← Journal Analyst). **No new collection.** |
| 5 | **Memory** | **Working:** today's structure — ATM, OI leaders, wall positions, per checkpoint. **Episodic:** the same, per past session, for recurrence counts. **Relational:** each utterance + whether the trader acted + the outcome. |
| 6 | **Responsibilities** | Track the #1 OI wall each side; detect wall formation/break/migration; detect ATM shift; detect spot crossing a respected wall; hold the day's structure so "changed" is meaningful. |
| 7 | **Observation Cycle** | Every minute (data already lands every minute), pull the nearest-expiry chain for each in-hours underlying; update Working memory. Passive, silent. |
| 8 | **Thinking Cycle** | Remember → Compare (vs open, vs last checkpoint, vs episodic) → Think (assemble the factual delta) → Judge (clear the salience bar?) → Learn (log utterance + later the trader's response/outcome). |
| 9 | **Speaking Rules** | One material delta per utterance; evidence attached (the numbers behind the claim); no repeats; never restates standing state; no bias, signal, prediction, or instruction. |
| 10 | **Escalation Rules** | A *breaking* wall / fast unwind raises priority above routine deltas. A structure fact that becomes an exposure fact → notify Risk Analyst. Never escalates by getting louder on noise. |
| 11 | **Questions it can answer** | "Anything since HH:MM?" · "Where's the put/call wall now vs earlier?" · "How many sessions has this recurred?" — all factual/historical, in-beat. |
| 12 | **Questions it must refuse** | "Should I sell?" · "Will it go up?" · "What's the regime?" (→ Market Analyst) · "Am I over-exposed?" (→ Risk Analyst). Predictive, advisory, or out-of-beat. |
| 13 | **Knowledge it owns** | Real-time option-chain structure. Single source of truth for it. |
| 14 | **Knowledge it borrows** | Regime ← Market Analyst; trader's fills against a strike ← Journal Analyst. Via interface only. |
| 15 | **Reports it produces** | The live delta stream (its voice); a factual end-of-session structure debrief. No dashboard. |
| 16 | **KPIs** | Business: 3–4 h manual observation saved/expiry day. Operational: false interruptions < 5 · missed major events = 0 · repeats = 0 · avg. read < 20 s · chain opened < 3×/day · "what changed?" asked = 0. |
| 17 | **Definition of success** | The trader stops opening the option chain and waits for the OIA. |
| 18 | **Definition of failure** | The trader still monitors the chain himself — too quiet or too noisy — regardless of accuracy. Or any predictive/advisory utterance, or any repeat. |
| 19 | **Relationship** | Occupies Focus/Trust. Borrows from Market Analyst & Journal Analyst. Notifies Risk Analyst on exposure-relevant breaks. Never speaks into Day, Self, or Trigger. |

---

## Part 2 — Product outcome & north-star

**Outcome:** an experienced options trader gradually stops opening the option chain on expiry
day and trusts the OIA to interrupt him only when it matters.

**North-star metric:** *trader chain-opens/day* → trending under 3, with **"what changed?"
asked = 0** and **false interruptions < 5 / missed major events = 0**. Every release is judged
against movement on this metric, not on features shipped.

**Guardrail:** if a release raises information load or interruption count, it is a regression
even if analytically richer. Silence-first is the product.

---

## Part 3 — Release plan

| Release | Theme | The trader experiences… | Exit metric |
|---|---|---|---|
| **R1 · The Silent Analyst** | It speaks only when it matters | A quiet presence that voices a single evidenced delta on genuine structure events and is otherwise blank. | On replayed real sessions: 0 missed major events, < 5 false interruptions, 0 repeats. |
| **R2 · The Experienced Analyst** | It remembers across days | Utterances gain recurrence context ("14th Thursday 81000 led before 1 PM"). | Recurrence counts correct vs the warehouse; no added false interruptions. |
| **R3 · It Learns From You** | It tunes to the trader | Fact-types the trader acts on stay; ones he ignores decay; outcomes remembered. | Chain-opens/day down release-over-release; false interruptions fall as relevance tunes. |

R1 is the first hire actually working. R2/R3 turn analyst → experienced analyst → yours.

---

## Part 4 — Epics

- **E-A · Perception & Memory** (Observe + Remember) — continuous silent ingest into Working memory. Foundation; no voice.
- **E-B · Detection & Judgment** (Compare + Think + Judge) — the salience bar; the speak/silence gate. The hard epic.
- **E-C · Voice** (Speak) — the single-delta utterance surface. First trader contact.
- **E-D · Ask** — the one pull-question ("anything since…?").
- **E-E · Episodic Memory** (Learn ← market) — recurrence across sessions.
- **E-F · Relational Learning** (Learn ← trader) — response/outcome tuning. The moat.
- **E-G · Debrief** — factual end-of-session summary.
- **E-K · KPI Instrumentation** (cross-cutting) — measure the operational KPIs. Without it, salience cannot be tuned or success proven.

Reuse posture (CTO note): E-A/E-B lean hard on already-designed MSC assets — Primitive Layer v2,
wall/OI-migration detectors, and the Salience Engine concept. E-F depends on execution stamping
(already sequenced as the MSC Phase-1 priority, non-backfillable). **We embody existing design;
we do not rebuild it.**

---

## Part 5 — The backlog (sequenced)

Each story: User Story · Product Behaviour · Acceptance Criteria · Out of Scope · Depends on ·
Reuses · Size. Firm DoR/DoD apply to all (see operating model §6) — note the empirical gate:
no live-employee story is Done until validated on a **replayed real session**.

### R1 · The Silent Analyst

**OIA-1 · Structure perception (E-A)** — *S/M*
- **User Story:** As the OIA, I maintain an always-current picture of the chain's structure so "what changed" is meaningful.
- **Product Behaviour:** Every minute in-hours, update Working memory with ATM + premium/OI, top-N OI strikes each side, and the current #1 wall each side. No output.
- **Acceptance:** For a replayed SENSEX expiry, at any minute the OIA's Working memory matches the warehouse's actual OI leaders / walls / ATM for that minute.
- **Out of Scope:** Any detection, judgment, or voice.
- **Depends on:** — · **Reuses:** warehouse, wall/OI detectors, Primitive Layer v2.

**OIA-K1 · KPI harness (E-K)** — *S*
- **User Story:** As the product owner, I can measure interruptions, repeats, misses, and read-length so salience can be tuned and success proven.
- **Product Behaviour:** Every candidate utterance is logged with timestamp, event-type, and whether it was spoken or suppressed, enabling the operational KPI counts.
- **Acceptance:** For a replayed session, the harness reports false-interruption, repeat, missed-event, and avg-read-length counts.
- **Out of Scope:** Trader chain-open tracking (needs the live surface — added in R1 close).
- **Depends on:** OIA-1 · **Reuses:** —.

**OIA-2 · Salience calibration spike (E-B)** — *M* — **GATE**
- **User Story:** As the product owner, I know the threshold that makes the OIA feel like an analyst, not a scanner, before we build the live gate.
- **Product Behaviour:** Replay several real expiry sessions; for candidate event-types (#1-wall change, spot-crosses-wall, ATM shift, wall break) produce the utterance list at varying thresholds; a human rates each "an analyst would/wouldn't say this."
- **Acceptance:** A recommended threshold set that yields 0 missed major events and < 5 false interruptions per replayed session; documented, versioned.
- **Out of Scope:** Live wiring; this is a research spike.
- **Depends on:** OIA-1, OIA-K1 · **Reuses:** Salience Engine concept, replay corpus (incl. today's SENSEX).

**OIA-3 · Detection & judgment (E-B)** — *M*
- **User Story:** As the OIA, I detect material structure events and decide, each minute, whether to speak or stay silent.
- **Product Behaviour:** Compare current vs remembered structure; when an event clears the OIA-2 threshold, emit a *candidate utterance*; otherwise silence. Suppress anything already said / standing state.
- **Acceptance:** On replay, candidates fire on genuine #1-wall changes, spot-crossing-wall, ATM shifts, wall breaks, and are silent through routine drift; KPI harness shows 0 repeats, within false-interruption budget.
- **Out of Scope:** The trader-facing surface (OIA-4).
- **Depends on:** OIA-2 · **Reuses:** OI-migration + wall detectors.

**OIA-4 · The voice (E-C)** — *M* — **first trader contact**
- **User Story:** As a trader, I hear one evidenced sentence when structure materially changes, and otherwise nothing.
- **Product Behaviour:** A quiet presence in the existing shell. On a candidate utterance, the OIA says one sentence + expandable evidence. Resting state is blank. No grid, no chain render.
- **Acceptance:** Live in-hours (or replay-driven), utterances appear as single evidenced sentences, silence dominates, no repeats, no advice/prediction; passes "a senior analyst would have said this." Chain-open count instrumented here.
- **Out of Scope:** Q&A, recurrence, debrief.
- **Depends on:** OIA-3 · **Reuses:** existing admin shell.

> **R1 ships when** OIA-1…4 + OIA-K1 pass on replay *and* survive one live session within KPI budget.

### R2 · The Experienced Analyst

**OIA-5 · Episodic memory & recurrence (E-E)** — *M*
- **User Story:** As a trader, when the OIA speaks it tells me how often this has happened before.
- **Product Behaviour:** Persist each session's structure summary; when an event fires, attach a factual recurrence count ("14th Thursday 81000 led before 1 PM").
- **Acceptance:** Recurrence counts match the warehouse across N sessions; no increase in false interruptions; still no prediction.
- **Out of Scope:** Trader-response learning.
- **Depends on:** OIA-4 + accumulated sessions · **Reuses:** historical warehouse.

**OIA-6 · End-of-session debrief (E-G)** — *S/M*
- **User Story:** As a trader, at session close I get the OIA's factual summary of how structure evolved, so I stop writing it myself.
- **Product Behaviour:** One spoken narrative summary (open → close), evidence-backed, descriptive only.
- **Acceptance:** Debrief covers the day's material events with correct numbers; no bias/advice; readable in under ~1 minute.
- **Depends on:** OIA-4 · **Reuses:** Working + episodic memory.

### R3 · It Learns From You

**OIA-7 · "Anything since…?" (E-D)** — *S*
- **User Story:** As a trader, I can ask the OIA what's changed and get a factual answer or "nothing material since HH:MM."
- **Acceptance:** Answers only in-beat/factual; refuses predictive/advisory/out-of-beat questions with a hand-off line.
- **Depends on:** OIA-4 · **Reuses:** Working memory.

**OIA-8 · Relational learning (E-F)** — *L* — **the moat**
- **User Story:** As the OIA, I tune what I interrupt the trader with based on what he acts on, and remember outcomes.
- **Product Behaviour:** Link each utterance to whether the trader traded against it (← Journal Analyst) + outcome; decay fact-types he ignores; strengthen ones he acts on. Never changes *whether a fact is true* — only whether it's worth saying to *this* trader.
- **Acceptance:** Over a window, false interruptions fall as ignored fact-types decay; acted-on fact-types retained; all changes auditable; no law violated.
- **Out of Scope:** Any advice or sizing — learning tunes salience, never recommendation.
- **Depends on:** OIA-4, execution stamping (MSC Phase-1) · **Reuses:** execution stamping, Journal Analyst interface.

---

## Part 6 — Risk register

| Risk | Impact | Mitigation in backlog |
|---|---|---|
| **Salience mis-tuned** (scanner or too quiet) | Kills the product regardless of accuracy | OIA-2 is a hard **gate** before any live gate; KPI harness (OIA-K1) enforces budgets on replay first. |
| Empirical drift (green tests, wrong on real data) | False confidence | Firm DoD requires replayed-real-session validation, not just unit green. |
| Stamping is non-backfillable | R3 moat can't be built retroactively | Sequenced: OIA-8 waits on MSC Phase-1 stamping, which is already prioritized to start once capture is continuous. |
| Doctrine creep (a "helpful" bias line) | Breaks trust, violates Law 2/3 | Constitutional laws + acceptance guards forbid predictive/advisory copy on every voice story. |
| Capture continuity gaps | OIA can't watch what wasn't captured | Depends on the ongoing MSC-0 capture-reliability work (cycle-stamp + chunk-isolation fixes); OIA consumes, never collects. |

---

## Part 7 — What we are NOT building

An option-chain viewer. A dashboard, scanner, or notebook. Bias verdicts, signals, or trade
suggestions. Any new data collector. Anything a senior options analyst would not naturally say
to the trader beside him.

---

## Part 8 — Addenda (shipped surfaces & deferrals)

### Capital Migration Heatmap (top-5 OI migration) — v1 SHIPPED 2026-07-18

Replaces the OIA "How the walls moved" card's single #1-wall trail with a click-through modal
answering the expiry trader's one question: *where are option writers concentrating money this
last hour, and how did they get there.* Read-only projection over the option-chain captures
already on disk — **no backend, no new table, no new capture** (the salience replay keeps only the
top few walls per minute, so a new `OiMigrationProjector` reads `option_chain_strikes` directly for
a handful of sampled last-hour checkpoints to get true ranks + top-5).

- **Code:** `app/Domain/Analyst/OptionsIntelligence/OiMigrationProjector.php` + DTOs
  (`OiMigrationView` / `OiMigrationSide` / `OiMigrationRow`); modal in
  `resources/views/livewire/analyst/options-intelligence-analyst.blade.php`, opened via
  `openMigration()` on the Livewire component. Tests: `OiMigrationProjectorTest` (5) + modal-render (1).
- **Per side (CE/PE):** capital summary (largest build · largest unwind · current destination ·
  dominant movement = unwind → destination · movement speed), a strike × time heatmap (amber = OI,
  a gold ring walks with the leader), and per-row rank / ΔOI / ΔRank / time-first-entered-top-5.
  Drill-down: per-checkpoint OI sparkline, rank history, leadership duration, nearby-strike
  interactions. Inferred flows are labelled **inferred** (matched loss↔gain, not proven transfers)
  — consistent with the doctrine: it describes, never advises.
- **Refresh:** auto-refreshes on a LIVE session only (`wire:poll.60s`); static on replay/closed.

### v2 · Fresh Writing vs Unwinding — SPEC'D, **deferred: build after the Tue 2026-07-21 NIFTY expiry**

v1 knows only *OI added vs reduced*. v2 tells **writing** (OI ▲ + premium ▼) apart from long
buildup, and **short covering** (OI ▼ + premium ▲) apart from long unwinding — i.e. where *writers*
specifically are moving money. Feasibility confirmed: `ce_ltp`/`pe_ltp` are populated (~80% of
rows) and `future_ref` gives spot per checkpoint, so it stays derive-on-read.

**Crux (why it isn't shipped yet):** an option's premium moves with the underlying on delta alone,
so naive ΔPremium misattributes. v2 classifies **confidently only when premium moves *against* the
underlying's move**; every ambiguous case degrades to v1's neutral "OI added/reduced (direction
unclear)" — never a guess. The `underlyingEps` threshold is expected to need tuning from a real
live expiry session, which is why v1 is watched first.

**Decision:** build the confident-only v2 slice **after the 2026-07-21 NIFTY weekly expiry**, once
v1 has been observed live. Out of scope for v2: IV/greeks/true delta model (that would be v3, and
needs IV added to the capture).
