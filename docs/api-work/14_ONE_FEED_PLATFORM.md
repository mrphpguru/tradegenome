# 14 · One feed platform for every market (TradeGenome + Sentinel)

**Status: plan, no code (owner, 21 Nov 2026).** Owner's words, the brief:

> NIFTY / BANK NIFTY stay in Laravel as TradeGenome, and Sentinel stays — think of it that way. Laravel has the feed
> pulling mechanism and many brokers connected (Fyers, Kotak, Angel One…). Think broader, one combined project: a
> user can see a BANK NIFTY chart the Sentinel way. A trader can trade any market. If India bans crypto I must switch
> to NIFTY, so be ready.

Read with: `PLATFORM_ARCHITECTURE.md` (the identity / storage / acquisition / quality planes), `13_DATA_COLLECTION_AND_STORAGE.md`
(what is built), `LIVE_CANDLE_INGESTION.md`, Sentinel doc 92 (the viewers) and the industry-standard pipeline in the
owner's to-do (item 6e).

---

## 1 · The idea in one picture

```
 VENUES / BROKERS        FEED HANDLERS (one process each)     BUS (live)          STORE (history)        ENGINES
 ───────────────         ─────────────────────────────        ──────────          ───────────────        ───────
 CoinDCX  ──────────────► CoinDCX feed  ──┐                                                               Sentinel engine
 Kotak Neo ─────────────► Kotak sidecar ──┤  standard record   ┌──────────┐    ┌────────────────────┐    (charts, facts,
 Angel SmartAPI ────────► SmartAPI feed ──┼──────────────────► │  Redis   │──► │ instrument_bars    │──► bias, zones,
 Fyers ─────────────────► Fyers sidecar ──┤  keyed by          │ streams  │    │ (one writer,       │    alerts, coach)
 Twelve Data, CSV … ────► …             ──┘  instruments.id    └────┬─────┘    │  revisions kept)   │
                                                                    │          └────────────────────┘    TradeGenome
                                                                    └─────────────────────────────────►  (journal, today,
                                                                                                          analytics, MSC)
```

**Three rules carry everything:**
1. **Laravel's market-data platform is the one source of market data for both products.** Brokers are adapters at
   its edge (already its principle). CoinDCX becomes one more adapter, not a separate world.
2. **Sentinel is the engine, for every market.** It never knows which broker a bar came from; it asks for an
   instrument (`instruments.id`) and gets standard bars, history from the store, live from the bus.
3. **No market is special.** Gold, BTC, NIFTY, BANK NIFTY all travel the same path. Switching a trader from crypto to
   NIFTY is a configuration change for the data, never a rebuild.

---

## 2 · What exists today (verified 21 Nov 2026)

| Part | Laravel (TradeGenome) | Sentinel |
|---|---|---|
| Identity | ✅ `instruments` (16,854), `provider_instrument_map`, canonical keys, futures / continuous / options | ❌ per-market `instrument/profile.py` (pair, tick, sessions, units) |
| Brokers | ✅ SmartAPI, Kotak (sidecar), Fyers (sidecar), Twelve Data, CSV, Bhavcopy; `provider_capabilities` matrix, verified | CoinDCX only |
| Routing | ✅ `ProviderRouter`: precedence + fallback, every decision logged | — |
| History store | ✅ `instrument_bars` (one writer, `BarWriter`, revisions, conflict rule); `instrument_quotes`; option chains | gated JSON caches per market + MySQL archive (gold) |
| Live | quotes + chains polled; bars every 2 min; the live websocket is UI-only | REST poll every 10 s inside each viewer; recording files; alerts read the files |
| Calendar | `trading_calendar` (identity plane) | `data/sessions.py` (OANDA-style windows, CoinDCX) |
| Running on the T40 | ❌ **the scheduler is not running: NSE / MCX collection stopped since Sep / Oct** | ✅ six markets live |
| Engine | analytics, journal, MSC design | ✅ charts, facts, bias, zones, entry zones, alerts, coach, saved past days |

So: **Laravel has the plumbing, Sentinel has the engine.** Neither needs rebuilding; they need one contract between them.

---

## 3 · The contract: the standard record

Every feed handler, whatever the broker, emits the same shapes, keyed by `instruments.id`:

| Record | Fields |
|---|---|
| **bar** | instrument_id · granularity (1m) · open time (UTC) · O H L C · volume · open interest (if any) · provider · received_at · state `provisional` / `final` · revision |
| **quote** | instrument_id · time · LTP · bid / ask (+ sizes) · OI · provider · received_at |
| **trade (tick)** | instrument_id · time · price · size · side (if known) · provider · received_at |

- **Final means final:** a bar is `final` only after the venue's settle rule (CoinDCX: 20 s after the close, today's
  measured rule; each venue gets its own, measured). A later different copy is a **revision**: kept, counted, never
  silently applied, exactly as Sentinel and `BarWriter` both already do.
- **The shapes are written once** (a JSON schema) and both PHP and Python read the same file, so the two products
  can never drift.

---

## 4 · The parts (industry standard, to-do 6e)

| Part | What it is | Built from |
|---|---|---|
| **Feed handler per venue** | its own process; connects, checks, emits standard records; restarts never touch an engine | Kotak and Fyers sidecars exist; **CoinDCX feed moves out of the Sentinel viewers**; SmartAPI feed |
| **Bus** | Redis streams: every engine subscribes; a short history is kept so a reconnecting engine catches up; one connection per venue serves all | new (Redis is already the production target in CLAUDE.md) |
| **Store** | `instrument_bars` for every venue, CoinDCX included, through `BarWriter`; daily reconciliation against each venue's official history | exists; CoinDCX added |
| **Identity + calendar** | every market an `instruments` row; sessions and holidays from `trading_calendar`; Sentinel's calendar reads it | exists; CoinDCX markets added; Sentinel switched over |
| **Engine reader** | one Sentinel interface: `history(instrument, from, to)` + `subscribe(instrument)`; today's files become one implementation, the store + bus the next, proven identical | new seam in Sentinel |
| **Health** | heartbeat, staleness, venue-time → our-time delay, gaps, per venue and instrument; one page, one Telegram rule | feed watch (Sentinel) + provider health events (Laravel), joined |

---

## 5 · Ready to switch (the crypto-ban case)

What "switch to NIFTY" needs, and what this plan delivers:

| Layer | Ready by this plan? |
|---|---|
| Data: NIFTY / BANK NIFTY history and live, same shape as gold | ✅ yes: identity + broker + store + bus |
| Charts the Sentinel way (multi-chart, bias, zones, facts, story, replay, saved past days) | ✅ yes: the engine is market-agnostic once it reads the standard record and the calendar |
| Alerts on descriptive layers (levels, bias changes, zones) | ✅ yes |
| **Strategies with an edge** (EMA5, EMA buy, trend200, FVG…) | ⚠ **not automatic.** An edge measured on gold is not an edge on NIFTY. Each strategy is researched and validated per market (doc 81 lifecycle, doc 76 sessions). The plan makes that research possible on day one; it cannot skip it. |

Market specifics the engine must take from identity, never hard-code: sessions (NSE 09:15–15:30 IST, MCX to 23:30),
holidays, tick size (NIFTY 0.05), lot size, index vs future (an index has no volume and is not tradeable; the
tradeable is the future or option), expiry and roll for continuous futures.

---

## 6 · Phases (each proven before the next; accuracy rule: recorded answers identical, as doc 92 step 2)

| Phase | What | Proof |
|---|---|---|
| **P0** | This plan agreed; owner decisions D1–D5 (§7) | — |
| **P1 · Contract + identity** ✅ 22 Nov (`contracts/`, `marketdata:onboard-coindcx`) | The standard record schema (PHP + Python read one file); the six CoinDCX markets as `instruments` rows, provider map, capabilities, CoinDCX calendar | No behaviour change; schema tests in both languages |
| **P2 · CoinDCX feed handler** ✅ 22 Nov (`live/feed_worker.py`, all six markets) | The polling and recording move out of the six viewers into one CoinDCX feed service; it writes the recordings exactly as today and publishes to the bus; viewers and alerts subscribe | Every viewer's recorded answers identical before / after; a viewer restart no longer gaps the feed |
| **P3 · One store** ✅ 22 Nov (history + live ingest, Sentinel reads `instrument_bars`) | CoinDCX final bars also written to `instrument_bars`; Sentinel's engine reader gets a store + bus implementation beside the files | The store implementation's answers identical to the files' for every market, every saved day |
| **P4 · NSE / MCX live again** | Laravel scheduler and the Kotak / Fyers / SmartAPI feeds running on the T40 (stopped since Sep), publishing standard records | Gaps / coverage report per instrument; health page |
| **P5 · Sentinel on NIFTY and BANK NIFTY** | Profile from identity (calendar, tick, lot, index vs future), 1-minute history backfilled (SmartAPI / Fyers; Kotak has no history), gate report, charts + facts + bias + zones + alerts | Gate report clean; the same engine answers checks as the crypto markets |
| **P6 · Switch drill** | Run one market from a second venue (failover), and one trader day where NIFTY is the only market | A written drill result |

---

## 7 · Owner decisions needed

| # | Decision | Recommendation |
|---|---|---|
| **D1** | The live bus | **Redis streams**: already the production target, replayable, subscriber groups |
| **D2** | The one history store | **`instrument_bars` in MySQL** (exists, one writer, revisions). This raises the priority of moving MySQL to the SSD (to-do 6d): one write path for every venue every minute on the hard disk is the bottleneck to expect |
| **D3** | What a NIFTY / BANK NIFTY chart shows | the **index for the chart and the facts** (the market everyone reads) and the **front future beside it for volume, OI and the tradeable price**; both rows exist in identity |
| **D4** | Primary NSE live broker | **Kotak** (your broker, quotes + depth + OI) live; **SmartAPI or Fyers** for history (Kotak has none); the router falls back |
| **D5** | Order | **P1 → P2 first** (CoinDCX, the markets you trade today, made standard and safer), then P3–P5 |

---

## 8 · Constraints, said plainly

- **The T40:** CPU is the next limit (doc 92 §6: ~2.5 of 4 cores for six markets); NIFTY + BANK NIFTY add about 0.8
  core unless the live rules go bar-by-bar first (to-do 6e part 2). The hard disk limits a busy MySQL (to-do 6d).
- **Broker limits:** Kotak has no historical candles; SmartAPI history is key-gated; Fyers history is documented but
  not yet wired; each broker's settle rule must be measured, not assumed.
- **Secrets** stay where they are (`.env`, secret store); feed handlers read them, engines never do.
