# TradeGenome — MSC Phase 1 Final Architecture Review

> **The development-authorization gate for the Market Structure Coach.** Read before writing
> the first line of MSC Phase 1 code. Reconciles the full seven-document stack
> (`MK-1_MARKET_STRUCTURE_COACH`, `_ARCHETYPE_ENGINE`, `_SALIENCE_ENGINE`,
> `_PHASE1_BUILD_PACKAGE`, `_PHASE1_READINESS_REVIEW`, `_ARCHETYPE_VALIDATION`,
> `_PRIMITIVE_LAYER_V2`) into one consistent, buildable picture, lists the amendments the
> earlier docs need, and gives the final GO/NO-GO.
>
> Verdict in one line: **Conditional GO. Begin Primitive Layer + Registry + Stamping now, in
> parallel with MSC-0 capture continuity; do not *surface* any archetype until the band
> constants are calibrated.**

---

## 1 · Documents partially superseded by Primitive Layer v2

| Doc | Superseded part | By |
|---|---|---|
| `MK-1_ARCHETYPE_ENGINE` §3 | Primitive *definitions* — wall ("nearest dominant CE-OI strike"), `concentration`, `spotPos`, and the "**all derivable today**" claim | `PRIMITIVE_LAYER_V2` §1–5 (directional + band-relative + `gap=0` guard); multi-session primitives are **not** derivable today |
| `MK-1_ARCHETYPE_ENGINE` §3 | Threshold defaults (`diffuse<0.40`, `±15%` cover/defend, zones `0.75/0.25`) | `ARCHETYPE_VALIDATION` §6 (0.40 proven wrong; ±15% must be per-segment) + `PRIMITIVE_LAYER_V2` §7 |
| `MK-1_ARCHETYPE_ENGINE` §4–5 | The 8-active-archetype set + cascade as the *Phase-1* shape | `ARCHETYPE_VALIDATION` §8–9 (MVA = 4 active, merge breaking/intact, defer expansion) |
| `MK-1_SALIENCE_ENGINE` §3 | `strength = OI / maxOI **on the board**` and `proximity / halfChannel` | Must become **band-relative** (full-board maxOI inherits the exact far-OTM dilution bug PL-v2 fixes) and null-safe when `gap=0` |
| `MK-1_PHASE1_BUILD_PACKAGE` §2 | The registry's `primitives` list semantics + single version concept | PL-v2 splits versioning into `primitives_version` **and** `band_config_version`; stamps must carry both |
| `MK-1_MARKET_STRUCTURE_COACH` §4–5 | STATE/Layer examples that lead on `Compression … narrowing 3 sessions` | Compression is **shadow-logged until ≥20 sessions** (validation §9) — not an active Phase-1 STATE |

Not superseded — and worth stating: `ARCHETYPE_ENGINE` §10 ("treat archetypes as theory until
the data speaks") and `MARKET_STRUCTURE_COACH` §0/§8 (doctrine, capture-before-surface, phase
plan) **survive intact**. The validation is the fulfilment of §10, not a contradiction of it.

## 2 · Thresholds / examples / assumptions to amend

Concrete edits the earlier docs need (this review does not silently rewrite them):

1. **`ARCHETYPE_ENGINE` §3** — replace the primitive block with a pointer to `PRIMITIVE_LAYER_V2`;
   mark `diffuse<0.40`, `±15%`, zone bounds as **uncalibrated/superseded**; strike the "all
   derivable today" line (multi-session primitives are not).
2. **`ARCHETYPE_ENGINE` §5** — the cascade's rule #1 (`pinned … AND compressed`) references a
   Phase-1-uncomputable condition; drop the `compressed` clause from the Phase-1 pinned rule
   (or shadow it). Note the active cascade in Phase 1 is the **4-archetype MVA**, full 8 in shadow.
3. **`SALIENCE_ENGINE` §3** — redefine `strength` and `proximity` band-relative; add a `gap=0
   → null` guard; add a note that `breaking` reuses PL-v2 §6 covering detection.
4. **Cadence: `5 min`, not `10 min`.** Every design doc says "every 10 min", but the live
   scheduler is `market:capture-chains */5 * * * 1-5` with `CaptureHealth::STALE_MINUTES=12`.
   Amend `SALIENCE_ENGINE` §7, `MARKET_STRUCTURE_COACH` §4/§6, and `PHASE1_BUILD_PACKAGE`
   "Shared principles" to **5-min** (or change the schedule — pick one; the docs and cron must agree).
5. **`MARKET_STRUCTURE_COACH` §5 wireframe** — change the STATE exemplar from `Compression` to
   an **active** MVA archetype (`at_resistance` / `at_support` / `diffuse`); keep compression
   examples only in the Phase-2 Migration section.
6. **Underlying set drift** — capture config has `CRUDEOIL`; the (now-retired) MSC-0 brief
   wanted `MIDCPNIFTY`. Reconcile the watch-list in `config/marketdata.php` when MSC-0 is taken up.

## 3 · Authoritative dependency graph

```
                         ┌─────────────────────────────────────────────┐
[MSC-0] Capture continuity│ prerequisite — runs in parallel, gates 5→8  │
                         └─────────────────────────────────────────────┘
   │ (immutable OptionChainCapture + frozen daily baseline; */5 cadence)
   ▼
① Primitive Layer v2 ......... pure fn(capture, primitives_version, band_config_version)
   │   FROZEN: walls(dir+band), concentration(band), spotPos(gap-safe), gap, defend/cover
   │   EXPERIMENTAL: gapPercentile, migration (need ≥20 sessions)
   ▼
② Archetype Registry ......... code-as-config; 8 ids registered, 4 ACTIVE (MVA), rest shadow
   ▼
③ Classifier ................. pure ordered cascade over registry; Phase-1 = MVA-only active
   ▼
④ Execution Stamping ......... NON-BACKFILLABLE → highest urgency once capture is continuous.
   │   stamp primitives + entry_capture_id ALWAYS; archetype label version-tagged (re-derivable)
   ▼
⑤ Structure Events ........... NEEDS consecutive dense captures → gated on MSC-0
   ▼
⑥ Salience ................... scoring derives-on-read (card slots); LOG table gated on ⑤ + uncalibrated weights
   ▼
⑦ Mirror ..................... Phase 2 surface; depends on ④ stamps accruing (cold-start in Phase 1)
   ▼
   UI (Verdict / Current Structure / Change / Battlefield) — reads ①②③⑥; Migration/Heatmap/Mirror = P2/P3
```

**Hard edges:** ④ depends only on ①②③ (not ⑤⑥) → can ship early. ⑤⑥ depend on MSC-0
continuity. The UI read-surfaces depend on ①②③ + salience *scoring* (not the log table) → can
ship for the 4 active archetypes without ⑤⑥ being populated.

## 4 · Contradictions between Archetype Engine ↔ Validation ↔ Primitive Layer v2

| # | Contradiction | Resolution |
|---|---|---|
| 1 | Engine §3: primitives "all derivable today" ↔ Validation §1–2: walls/concentration/spotPos unreliable, multi-session impossible | **PL-v2 wins.** Split into frozen (single-capture) vs experimental (multi-session). Amend §3. |
| 2 | Engine §3 `concentration<0.40` (diffuse) and `≥0.40` (roof/shelf) ↔ Validation: every board <0.40 on full chain | Internally consistent (same cutoff), **absolutely wrong**. Becomes band-relative; recalibrate the single shared cutoff. |
| 3 | Engine §5 cascade #1 `pinned` requires `compressed` ↔ Validation/PL-v2: compression uncomputable in Phase 1 | Latent only (clause never true → falls through), but **fix the Phase-1 pinned rule** to avoid a dead dependency. |
| 4 | Engine §4 eight active archetypes ↔ Validation §9 four active | **Not a true contradiction** — registry is configurable; all 8 registered, 4 active, rest shadow. Exactly §10's "config prune, not rewrite." |
| 5 | Engine §3 single threshold/version model ↔ PL-v2 two version constants | **PL-v2 wins** — `primitives_version` + `band_config_version`. Update BUILD_PACKAGE §1–2 stamp columns to carry both. |

No **irreconcilable** contradiction exists — every conflict resolves cleanly in favour of the
later (data-grounded) doc, and the master doctrine is untouched. That is the key readiness fact.

## 5 · True Phase 1 scope (after validation)

**In:** MSC-0 capture continuity (prerequisite) · Primitive Layer v2 §1–6 (frozen) · 5-day
band calibration · Archetype Registry (code-config, 8 registered / 4 active MVA:
`diffuse`, `at_support`, `at_resistance`, `compression`-shadow) · the Classifier (MVA cascade)
· Execution Stamping (primitives + capture_id + version-tagged label) · the **plumbing** for
Structure Events + Salience logging (built, accruing, not validated) · UI read-surfaces:
Current Structure (0.5), Change Engine (0, last-two-capture diff), Battlefield (1) — for the 4
active archetypes + honest diffuse · Verdict card with **cold-start Mirror** ("n=3 / need 8").

**Out / deferred:** Mirror stats (P2), Migration (P2), Heatmap (P3), DEBRIEF + Replay overlay
+ runtime-editable registry (P3), `expansion`/`pinned` activation, ATR-scaled bands, all
multi-session primitives, salience-weight tuning.

Net change from the BUILD_PACKAGE's stated Phase 1: same surfaces, but **archetype activation
is narrowed to the 4-MVA set** and **Events/Salience are "build-but-don't-validate" until
MSC-0**, not validated Phase-1 deliverables.

## 6 · Final GO / NO-GO

| Component | Verdict | Condition / note |
|---|---|---|
| **MSC-0 Reliability** | 🟢 **GO — start now** | Prerequisite; it is the clock for ⑤⑥⑦. Highest priority. |
| **Primitive Layer** | 🟢 **GO — build now** | Implement §1–6 frozen; calibrate constants via the 5-day sweep before freezing registry thresholds. |
| **Archetype Registry** | 🟢 **GO — build now** | Code-config, 8 ids registered, 4 active. Apply §2 amendments to the cascade. |
| **Execution Stamping** | 🟢 **GO — priority** | Non-backfillable. Stamp primitives + `entry_capture_id` always; label version-tagged + re-derivable. Goes live the moment MSC-0 holds. |
| **Structure Events** | 🟡 **BUILD plumbing, NO-GO to validate/surface** | Table + allowlist recorder are safe to build; produce nothing meaningful until MSC-0 continuity. Do not gate UI on the event feed. |
| **Salience** | 🟡 **Scoring GO (band-relative fix first), Logging shadow-only** | Card-slot scoring derives-on-read; log table built but weights uncalibrated → shadow-log, don't tune. |
| **UI** | 🟡 **PARTIAL GO** | Current Structure + Battlefield + Change (last-two diff) for the 4 active archetypes + diffuse. Migration/Heatmap/Mirror remain P2/P3. |

## 7 · Begin now, or does design risk remain?

**Recommendation: authorize implementation now**, scoped to the 🟢 rows (Primitive Layer →
Registry → Classifier → Execution Stamping) **running in parallel with MSC-0**, under one
non-negotiable gate:

> **No archetype is surfaced to a user until its band constants are calibrated from the 5-day
> sweep and the registry thresholds are frozen at a `band_config_version`.** Until then,
> classify and **shadow-log** only.

Residual design risk, and why none blocks *starting*:

- **Uncalibrated constants** — mitigated structurally: the version strategy + shadow-logging
  mean miscalibration is a config bump, never a rewrite or a history corruption.
- **Capture continuity (MSC-0)** — blocks ⑤⑥⑦ and stamping *value*, not the build of ①②③④.
- **Salience `strength` band-relative fix** — a small Salience-doc amendment (§2.3); do it
  before the scoring is wired, not a blocker to the primitive work.
- **Doc drift** (cadence, examples, thresholds) — cosmetic to the build once §2 amendments land;
  apply them so the canon doesn't mislead the implementer.

The architecture is **internally consistent once the §2 amendments are applied** — every
contradiction resolves in favour of the data-grounded layer, the dependency graph is acyclic
with clean gates, and the one irreversible component (stamping) is sequenced first. **Green to
build the foundation; the only true stop is the surfacing gate.**
