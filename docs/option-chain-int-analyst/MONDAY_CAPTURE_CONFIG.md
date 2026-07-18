# Monday (2026-07-20) Capture Config — dual-provider instrument split + NIFTY/SENSEX multi-expiry

> Target enablement for Monday's session. Uses ONLY building blocks already built (multi-expiry
> `expiry_count`, `--provider` override, parallel per-session runs). Roll out STAGED under the watch;
> measure at each gate. Intraday OI is non-backfillable.

## The split
| Run (session) | Provider | Instruments | expiry_count | depth | ~legs/min |
|---|---|---|---|---|---|
| `nifty` | **kotak** | NIFTY | **4** (monthly + 3 wk) | full | ~1,814 |
| `sensex` | **kotak** | SENSEX | **4** | full | ~1,480 |
| `nse` | kotak | BANKNIFTY | 1 | full | ~762 |
| `nse_stk` | kotak | RELIANCE, TCS | 1 | full | ~1,050 |
| `nse_sa` | **smartapi** | MIDCPNIFTY, FINNIFTY | 1 | near-ATM | ~600 |
| `mcx` | **smartapi** | GOLD, SILVER, CRUDEOIL, NATURALGAS | 1 | **full** (SmartAPI has full MCX) | ~1,000 |

Each session = its own scheduled `market:capture-chains --session=X --provider=Y` run = own mutex =
concurrent. Kotak carries the priority full-depth NSE (NIFTY/SENSEX ×4 + BANKNIFTY + stocks); SmartAPI
carries MCX (full) + the secondary indices (near-ATM). MIDCPNIFTY/FINNIFTY lose only the far-OTM tail.

## Prerequisites (build over the weekend)
1. **Monthly-pinned expiry resolver** — owner rule is "monthly at any cost + 3 nearest weeklies", which
   differs from plain next-4-by-date in a 5-weekly month (keep the monthly, drop the 4th weekly). Add a
   resolution mode to `AbstractChainCaptureProvider::nextExpiries()` (or a wrapper): always include the
   last expiry of the current calendar month, then fill with the nearest weeklies up to `expiry_count`.
2. Config: NIFTY `expiry_count=4`, SENSEX `expiry_count=4`; move MIDCPNIFTY/FINNIFTY to session `nse_sa`,
   MCX to `--provider=smartapi`; add `nse_sa` to MarketSession + routes foreach.
3. SmartAPI session kept warm (`feed:ensure`) — it now carries real load, not just failover.

## ★ The honest capacity truth (why this is a MEASUREMENT, not a done deal)
Splitting fixes **cadence** (each run is small, can't overrun 60s) — but it does NOT reduce total
**Kotak account** throughput. Full-depth 4-expiry NIFTY+SENSEX is inherently ~3,300 legs/min; even after
shedding MCX + MIDCP/FIN to SmartAPI, Kotak's total load *rises* (~4,672 → ~5,106 legs/min) because the
extra expiries outweigh what moved off. So the open question is the **per-account rate ceiling**, which
we have never measured. Parallelism won't beat it. If Kotak rate-limits at this load, the answer is the
**WebSocket** (push, no per-request limit — see WS_SPIKE_SCOPE.md) or a **third broker**, not more runs.

## Staged rollout (one gate at a time — never all at once)
1. **Verify base clean:** the 12s timeout fix + RELIANCE/TCS from last week hold (low loss). If not, stop and fix.
2. **Shed load to SmartAPI:** move MCX + MIDCPNIFTY/FINNIFTY to `--provider=smartapi`. Watch: Kotak loss should DROP; SmartAPI must carry them (MCX full, indices near-ATM); SmartAPI must not itself time out.
3. **Add NIFTY ×4 (kotak):** enable `nifty` run, expiry_count=4. Watch Kotak loss + cURL-28 rate. Monthly must be 100%.
4. **Add SENSEX ×4 (kotak):** enable `sensex` run. Watch again.
5. **Hold at whatever stays loss-free.** If step 3/4 pushes Kotak into rate-limit loss → that's the WS / third-broker trigger, with numbers to prove it.

**Gate metric each step:** missing-minute % per underlying (target <2%), thin-minute count, cURL-28 rate,
and monthly-expiry completeness = 100%. Back out the last change if any regress.
