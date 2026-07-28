# TradeGenome — MSC Phase 1 Architecture Readiness Review + Build Order

> **Canonical for the go/no-go on building the Market Structure Coach Phase 1.** Read before
> writing any registry, classifier, stamping, event, or salience code. Companion to
> `MK-1_PHASE1_BUILD_PACKAGE.md` (the *design*); this doc is the *readiness gate* answering
> the one question that precedes code: **do we actually have the data?**
>
> Assessment date: 2026-06-23. Re-run the queries in §2 before acting — capture data accrues
> daily and the verdict is data-dependent.
>
> **STATUS UPDATE 2026-07-27 (audit F6):** the "one dense session, 2 instruments" verdict below
> is a month stale. Re-verified against production: **~11 consecutive dense NIFTY sessions
> (2026-07-13 → 2026-07-27) at ≥89% minute coverage, 82k captures, 15M strike rows.** Gate 0
> (capture continuity) has been passed for two weeks — the table in §2 is historical record, not
> current state. MSC is no longer blocked on capture continuity; it's blocked on the timebase
> (F2) and missing spot/OI-baseline facts (F4/MF-15/MF-16), both smaller problems — see
> `docs/audit/2026-07-27-market-data-warehouse-audit.md`.

---

## Verdict

**The architecture is ready. The data is not yet — and the gap is operational uptime, not
code or schema.**

The pipeline `OptionChainCapture → Primitives → Archetypes → Events → Salience → Stamps` is
sound at every layer in principle. But the warehouse everything hangs off currently holds
**one real intraday session, for 2 of 6 instruments**. The engines can be built now; they
cannot yet be validated against a real corpus, and the one non-backfillable layer (execution
stamping) has almost nothing to stamp against.

**Implication:** the blocker is not engineering. It is making the capture loop run
continuously. Build the data-independent engines now; gate the data-dependent layers on
capture continuity; ship stamping early because it is the only layer that loses history
permanently.

---

## 1 · Why the data is the gate

The entire MSC depends on `OptionChainCapture`. If that is weak, everything downstream
collapses:

```
OptionChainCapture  →  Primitives  →  Archetypes  →  Events  →  Salience  →  Execution Stamps  →  Mirror
```

Each layer's data dependency differs, which is what makes the build order non-obvious:

| Layer | Needs | Backfillable? |
|---|---|---|
| Primitives (spot, walls, gap, concentration, dte, maxPainDistance) | a **single** capture | yes — pure function of capture |
| Archetypes | primitives (single capture) | yes — pure function of (capture, registry version) |
| Structure Events | **consecutive** captures (diff) | yes — recomputable from immutable capture pairs |
| Salience | events + surfacing context | yes |
| Execution Stamps | a capture **near a real fill** | **NO** — a trade taken on an un-captured day is unstampable forever |

The `capture_id` spine makes everything except stamping re-derivable from immutable captures.
So the real sequencing constraints reduce to two: **(a) make capture continuous**, and
**(b) ship stamping before more trades go un-stamped.**

---

## 2 · Empirical state of the warehouse (as of 2026-06-23)

Source queries: `OptionChainCapture` / `option_chain_strikes`.

**Schema & capture quality — strong.**

- 116 captures total, **all `status=ok`** (no degraded captures in the store).
- Strike depth is wide enough for wall detection + max-pain on every underlying:
  NIFTY ~460 legs, BANKNIFTY ~812, FINNIFTY ~522, SENSEX ~372, CRUDEOIL ~404,
  NATURALGAS ~182.
- The 2026-06-12 commodity series proves the **~5-min intraday cadence works end-to-end.**

**Temporal coverage — thin and bursty.**

Forward (Kotak) captures, per underlying·day:

| Underlying | Day | n | Window |
|---|---|---|---|
| CRUDEOIL | 2026-06-12 | 34 | 09:48 → 13:00 (dense) |
| NATURALGAS | 2026-06-12 | 42 | 09:48 → 13:10 (dense) |
| NIFTY / BANKNIFTY / FINNIFTY / SENSEX | 2026-06-12 | 4 each | 09:48 → 10:00 only, then stopped |
| CRUDEOIL / NATURALGAS | 2026-06-16 | 2 each | 11:07 → 11:54 |

→ **One genuinely dense intraday session, for the two MCX commodities only. Nothing since
2026-06-16.**

EOD (bhavcopy) captures: 5 trading days (06-09 → 06-15), 1 snapshot/day/underlying across
NIFTY/BANKNIFTY/FINNIFTY/SENSEX. Good for *daily* day-over-day archetype; useless for
*intraday* transitions, ΔOI-vs-prev-capture, or the Change feed.

**Root cause — confirmed, not code.**

- `market:capture-chains` is scheduled `*/5 * * * 1-5` and `config('marketdata.capture.enabled')`
  is `true` (verified via `schedule:list` — next due ~4 min).
- The command only produces data when **both** `schedule:run` is up **and** the Kotak sidecar
  + broker session are live (it skips on "No live broker session and reconnect failed").
- On this dev machine the sidecar is started by hand, so captures exist exactly for the
  windows the operator happened to have it running. Hence the bursty 06-12 / 06-16 pattern.

---

## 3 · Layer-by-layer readiness

1. **Primitives** — `OptionChainAnalytics` already derives PCR (full/ATM/band), max-pain,
   per-strike ΔOI (vs the frozen daily-open baseline), and OI buildup, derive-on-read.
   ✅ **Available on all 116 captures.** Walls = max-CE-OI / max-PE-OI strikes; gap, clarity,
   dte, maxPainDistance all derivable from a single capture.

2. **Archetypes** — a pure function of primitives + registry version. Zero extra data
   dependency. ✅ **Classifiable today** on every capture and on the seed substrate.

3. **Structure Events** — diff consecutive captures, so needs a dense series. ⚠️ **Only
   real-testable against the 06-12 commodity series.** The indices (n=4) yield a handful of
   events, not a feed; EOD bhavcopy yields only day-over-day events.

4. **Salience** — needs events + live surfacing context. Builds after events; meaningful only
   where a series exists. ⚠️

5. **Execution Stamps** — the **only non-backfillable layer**. Needs a capture near a real
   fill. ❌ **Highest risk:** capture ran only on 06-12 / 06-16 (commodities), so unless
   trades landed in those windows there is nothing to stamp, and every un-captured trading day
   is permanently unstampable.

---

## 4 · Build order

**Gate 0 — Data, not code (start immediately, run in parallel with the build).**
Make capture *continuous*: `schedule:run` always up + Kotak sidecar uptime across all 6
underlyings every trading day. This is the single highest-leverage action; layers 3–5 are
built on sand without it, and stamps lose history every day it is down.

Then, ordered by data dependency (lowest first, so nothing waits on the warehouse):

1. **Archetype Registry + classifier** — pure function, no data wait, fully unit-testable on
   the 116 existing captures + seeds. **Build first.**
2. **Execution Stamping** — only needs the registry + a capture lookup. Build right after #1
   and **ship live the moment Gate 0 holds**: it is non-backfillable, so going live early is
   what protects history.
3. **Structure Event Taxonomy + recorder** — develop and test against the 06-12 commodity
   series (a real dense series); goes fully live once capture is continuous. Backfillable from
   immutable captures.
4. **Salience logging** — after the taxonomy. Backfillable.

The `capture_id` spine means 1, 3, and 4 are all re-derivable later, so the only hard
sequencing constraints remain **Gate 0** and **ship stamping early**.

---

## 5 · Recommended next checks before committing to the registry design

- Confirm the archetype primitives compute correctly against the **actual** 06-12 captures
  (not just synthetic fixtures) before fixing the cascade thresholds — calibration values in
  `MK-1_PHASE1_BUILD_PACKAGE.md` §"Open calibration values" want real numbers.
- Decide the Gate 0 operational mechanism (always-on `schedule:work` + sidecar supervisor vs.
  a documented manual ritual) — this determines how fast a real intraday corpus accrues.
