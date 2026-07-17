# Multi-Expiry Capture — capability + enablement plan

> **Status: capability BUILT (config-gated, default OFF) 2026-07-17. NOT enabled.**
> Enable only after a live session proves the current single-expiry pipeline clean, and roll out
> incrementally per §3. Intraday OI is non-backfillable — a botched rollout permanently loses data.

## 0 · Owner requirement
A weekly/monthly options trader needs more than the nearest expiry:
- **NIFTY & SENSEX** (weekly instruments): the **next 4 weeklies captured every minute**; further-out
  expiries every ~5 min.
- **BANKNIFTY, MIDCPNIFTY, FINNIFTY, MCX** (GOLD/SILVER/CRUDEOIL/NATURALGAS): **monthly only (nearest)**.

## 1 · What was built (the capability — safe, dormant)
- **`config/marketdata.php` → per-underlying `expiry_count`** (optional, default **1** = nearest only,
  byte-identical to the historic path). Set to N to capture the next N expiries.
- **`OptionChainCaptureService::captureAll()`** resolves the next N expiries per underlying (via the
  primary provider's `nextExpiries()`) and captures each into its own `expiry_date` row (the
  `capture_unique` key keeps them distinct within a minute). `expiry_count` 1/absent → `[null]` →
  unchanged single-nearest behaviour.
- **`AbstractChainCaptureProvider::captureChain()`** honours an injected `spec['expiry']`; new
  `nextExpiries(spec, limit)` lists the roster.
- **`market:capture-chains --provider=kotak|smartapi`** pins a run to a provider (the other stays as
  failover) — the hook for the dual-provider split.
- Tests: `MultiExpiryCaptureTest` (default=nearest, expiry_count=N, nextExpiries order, provider
  preference) + existing capture suite + chunk-isolation, all green.

**Nothing is active:** every underlying is still at the implicit `expiry_count = 1`, and no per-provider
runs are scheduled. Deploying these files changes no behaviour.

## 2 · Why it can't just be "expiry_count = 4 on the nse run"
Capturing all near expiries multiplies the per-run leg load. Measured (kotak master, 2026-07-17):
NSE index set nearest-only ≈ **2,622 legs/min**; all-within-45-days ≈ **8,582 (3.3×)**. The current
2,622-leg `nse` run already throws cURL-28 timeouts under the 60s cadence, so N× in ONE serial run
overruns → `withoutOverlapping` drops the next minute → the **front weekly** (the one traded) loses
minutes. Naive "capture everything" captures LESS.

## 3 · Enablement plan — three multipliers, rolled out under the watch
Capacity comes from **parallelism + tiering + dual-provider**, not from a bigger serial run.

### 3a · Parallel per-instrument runs (the `nse_stk` pattern)
Each distinct `market:capture-chains --session=X` command is its own mutex, so runs execute
concurrently and each stays under 60s. Split the heavy weekly instruments out:

| Run (concurrent) | Underlyings | expiry_count | cadence |
|---|---|---|---|
| `--session=nifty --provider=kotak` | NIFTY | 4 | every minute |
| `--session=sensex --provider=kotak` | SENSEX | 4 | every minute |
| `--session=nse` | BANKNIFTY, MIDCPNIFTY, FINNIFTY | 1 | every minute |
| `--session=mcx` | GOLD, SILVER, CRUDEOIL, NATURALGAS | 1 | every minute |

Requires giving NIFTY and SENSEX their own `session` keys in config + `MarketSession` (both share NSE
hours 09:15–15:30, like `nse_stk` shares them today) and their own `Schedule::command(...)` lines
(timezone() BEFORE between(), per the known gotcha).

### 3b · Tiered cadence (front 1-min, tail 5-min)
The 4 near weeklies at `expiry_count=4` on the 1-min run. A SEPARATE `*/5` run captures the further-out
expiries (a `--tier=back` or a higher expiry_count on a 5-min command) so back months are covered
without loading every minute.

### 3c · Dual-provider load-split
Kotak = full-tail chains (front weeklies we want deep). SmartAPI = near-ATM chains (structure-complete:
covers ATM ±~10%, every wall; omits the far-OTM tail) for load relief / extra expiries. Assign via
`--provider`. **Stamp source + coverage** on each capture so analysis never compares a full chain to a
near-ATM one. SmartAPI caveats: its own rate limits + session staleness (keep warm); MUST measure
whether it ALSO times out under concurrent load.

## 4 · Rollout order (each step = one live session under the OIA/capture watch)
1. Verify current single-expiry session clean (front weekly correct post scrip-fix). ← today.
2. Add the `nifty` run at `expiry_count=4`, Kotak. Watch a full session: cadence, cURL-28 rate, all 4
   weeklies present, front chain never drops a minute. If it holds →
3. Add the `sensex` run. Watch. →
4. Add the 5-min back-tier. →
5. Introduce SmartAPI on a subset (dual-provider), measure its timeout behaviour. →
6. Widen only as each step proves clean.

**Never enable a step without watching the one before it.** Non-backfillable.

See [[project-multi-expiry-capture]] for the running state.
