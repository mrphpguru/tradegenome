# Technical Debt Register — Market Data Platform

> Permanent, living log of everything **intentionally deferred** while building Market Data v1.
> Nothing here is a bug to hide — each is a conscious "not now" with the reason and the trigger to
> revisit. Add a row the moment something is deferred; never delete, mark `RESOLVED` with the commit.

| # | Item | Deferred because | Revisit trigger | Status |
|---|---|---|---|---|
| TD-1 | **Sidecar + `schedule:work` unsupervised** (nohup, not systemd) | predates this program; worked well enough manually | **Step 4** (part of standing up the WS gateway) | OPEN — scheduled for Step 4 |
| TD-2 | **`DatasetId` Option-A cleanup** (drop `source` from DatasetId / `datasets` catalog / coverage) | not required for correctness — `source` stays a column, invariant makes null-source reads safe | if it becomes a hard prerequisite, or after v1 | OPEN — deprioritized by owner (capabilities over cleanup) |
| TD-3 | **Step 3 provenance columns** (`capture_method`, `lifecycle_state`, `revision`) | owner reprioritized Neo WS ingestion (Step 4) ahead of it | after Step 4 soak PASS | OPEN — reordered |
| TD-4 | **Retained revision history** (separate history table) | in-row `revision` counter suffices until corrections actually occur; a history table now would be premature (Flag B) | Steps 5–6 when repair/cert write corrections | OPEN |
| TD-5 | **`instrument_id` NOT-NULL backfill + tighten candle key to `(instrument_id, granularity, ts)`** | `instrument_id` is 100% NULL today; string key `(instrument, granularity, contract_expiry, ts)` is the safe canonical now | when instrument_id is backfilled | OPEN |
| TD-6 | **SmartAPI live-WS failover** (2nd live source) | we hold a Historical key, not a Market-Feeds key → live WS is key-gated | if a Market-Feeds key is obtained | OPEN — entitlement-blocked |
| TD-7 | **Tick WAL sub-second loss on hard power loss** (group-commit fsync) | per-tick fsync is I/O-heavy; certification is the backstop for candle correctness | if tick-exact durability is ever required | ACCEPTED limitation |
| TD-8 | **Candle grade-guarded merge + lifecycle enforcement** | today candles are single-source → `CandleWriter` is correctly last-writer-wins | when multi-source writers exist (Steps 4–5) | OPEN — lands with the writers |
| TD-9 | **Option-chain canonical identity** (chains still have `source` in the unique key) | different lifecycle (timestamped observations); owner decoupled from candles | own justification later, if ever | OPEN — deliberately out of scope |
| TD-10 | **MCX bhavcopy bot-blocked** (no EOD certify source for MCX) | exchange blocks automated bhavcopy pulls | if a licensed MCX EOD source appears | OPEN — MCX leans on live failover |
| TD-11 | **`broker:status` enum mismatch** (`kotakneo` ≠ `BrokerProvider` value) throws | capture uses a separate provider chain, so it still works | low-priority cleanup | OPEN — cosmetic |
| TD-12 | **Dedicated Market Data broker accounts** (separate Production vs Staging/Validation Neo credentials) | today one Neo account is single-session — can't run destructive chaos without risking prod capture; validation limited to passive WS discovery + soak | before destructive chaos testing; enables safe long-term testing | OPEN — **removes the single biggest operational constraint** |

**Legend:** OPEN = deferred, will revisit at trigger · ACCEPTED = a permanent, understood limitation ·
RESOLVED = fixed (annotate with the commit).
