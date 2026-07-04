# 09 · Layer 1 · Swing Engine

## 1 · Purpose

Detect the foundational pivots of price — **swing highs and swing lows** — and classify each as
**Internal** (minor) or **External** (major). Every higher layer is defined in terms of swings; this
is the bedrock fact type.

## 2 · Why this exists

Structure, liquidity, imbalance and order flow all reference swings ("break of a *swing* high",
"equal *swing* lows", "order block anchored to a *swing*"). Detecting swings once, deterministically,
as stored facts means no higher layer — and no consumer — ever re-derives them from candles.

## 3 · What belongs here

Fact types emitted (`swing.*`):

- `swing.high`, `swing.low` — a strict fractal pivot: `high[i]` strictly greater than the highs of
  the `k` bars on each side (mirror for lows). Strictness excludes plateaus.
- Scope classification **Internal / External** via two strengths: a pivot clearing the external
  strength is External; one clearing only the internal strength is Internal. Classified once, by the
  highest strength it satisfies.
- Envelope stamps: `formed_at` = the pivot bar; `confirmed_at` = `formed_at + k` (the no-look-ahead
  key — a pivot needs `k` right-side bars to confirm).

Parameters (versioned): `internal_strength` (default 2), `external_strength` (default 5), per
`(symbol, timeframe)` overridable.

## 4 · What explicitly does NOT belong here

- Trend, HH/HL/LH/LL labels, BOS/CHoCH — those are Layer 2 (`10`); a swing is direction-agnostic.
- Liquidity meaning of a swing (equal highs, sweeps) — Layer 3 (`11`).
- Any interpretation ("strong/weak" beyond the deterministic strength measure).
- Multi-timeframe swing reconciliation — a query concern (`16`).

## 5 · MVP implementation

- `swing.high` / `swing.low` with Internal/External scope and confirmation lag, one `(symbol,
  timeframe)` per run, on the existing candle warehouse.
- Pure detector: `(bars, params@version) → Fact[]`; deterministic; idempotent by content-hash id.
- A validated reference spike already exists (strict-fractal + internal/external + no-look-ahead) and
  informs this spec; production detector is written to this document, not the spike.

## 6 · Future evolution

- **Phase 2:** additional scope tiers or ATR-normalized strength if validation shows fixed-bar
  strength misclassifies across volatility regimes.
- **Future:** streaming/incremental confirmation for live bars (re-derivation on a growing series) —
  addable without changing the fact shape (CTO rule → Future only).

## 7 · Dependencies

Candles (ingestion) · `03` Fact Model · `06` Store · `07` Query Engine. Foundation for `10`–`13`.

## 8 · Risks

- **Strength choice** over/under-detects pivots. Mitigation: per-instrument params, versioned; tune
  by validation, coexisting versions.
- **Repaint on live edge** — a near-edge pivot flips scope as bars arrive. Mitigation: `confirmed_at`
  gates visibility; scope is fixed once confirmed.
- **Flat markets** produce plateaus. Mitigation: strict inequality yields no pivot (honest null).

## 9 · Acceptance criteria

- Deterministic: identical bars + params → identical swing facts (byte-identical ids).
- No look-ahead: no pivot within `k` bars of the series end is emitted; `confirmed_at = formed_at+k`.
- Plateau (equal highs) yields no pivot.
- Internal vs External classification matches the two-strength rule on golden fixtures.
- A swing low mirrors a swing high on inverted fixtures.
