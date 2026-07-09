# 16 · Multi-Timeframe & Multi-Symbol

## 1 · Purpose

Define how the platform scopes facts by instrument and timeframe, and how **confluence** across
timeframes/symbols is achieved — as a **query concern**, never a detection concern.

## 2 · Why this exists

Traders reason across timeframes ("HTF bullish OB + LTF CHoCH entry"). If detectors tried to be
multi-timeframe, they would lose determinism and testability. Keeping detection single-scope and
doing confluence at query time preserves both.

## 3 · What belongs here

- **Scoping key** — every fact is `(symbol, timeframe)`-scoped; detectors run one scope at a time
  (`02 §3`).
- **Confluence queries** — the Query Engine (`07`) / UTQL (`30`) join facts across scopes: "as-of this
  m5 bar, is there a `live` bullish OB on h1?" with correct **temporal alignment** (the HTF fact's
  `confirmed_at` mapped to the LTF anchor so no HTF look-ahead leaks).
- **Alignment rules** — how a higher-timeframe bar's confirmation maps onto lower-timeframe anchors,
  and how different symbols' clocks align (session/timezone aware).

## 4 · What explicitly does NOT belong here

- Detection logic (single-scope, per layer docs).
- The query grammar itself (`19`) or UTQL federation across *engines* (`30`) — this is across
  *scopes* within an engine.
- Cross-*engine* alignment (also `30`/`24`), though it reuses these temporal rules.

## 5 · MVP implementation

- Single-scope detection (already the rule). Confluence MVP = a query can request facts for a second
  `(symbol, timeframe)` as-of the primary anchor, with HTF→LTF `confirmed_at` alignment. Start with
  one HTF + one LTF (the common case).

## 6 · Future evolution

- **Phase 2:** arbitrary N-timeframe confluence; symbol baskets (index vs constituents).
- **Future:** correlation/lead-lag facts across symbols — a *new* engine/fact family, not a change
  here (CTO rule → Future).

## 7 · Dependencies

`03` (scope key) · `07` Query Engine · `30` UTQL. Underpins Playbook confluence (`32`).

## 8 · Risks

- **Look-ahead via timeframe mismatch** — reading an HTF fact "confirmed" by a bar not yet closed at
  the LTF anchor. Mitigation: strict `confirmed_at` alignment, enforced in the query layer, golden-
  tested (`25`).
- **Timezone/session bugs** across symbols (NSE vs MCX vs crypto). Mitigation: session-aware clocks,
  explicit per-symbol calendars.

## 9 · Acceptance criteria

- A confluence query never returns an HTF fact whose `confirmed_at` is after the LTF anchor's wall
  time.
- Single-scope determinism is unchanged (no detector reads another scope).
- An HTF-bias + LTF-entry fixture yields the expected joined result and rejects the look-ahead variant.
