# 16 · Everything on the T40 (C1) — and the production server retired

**Owner, 22 Nov 2026:** *"My main server is T40, everything must run on T40. The problem I faced: the feed from Kotak and
others needs a server address, that's why I bought that. If those feeds start working on T40 I will delete the server."*

Status: **plan**. Follows `ONE_PRODUCT_PLAN` (C1 → C2) and `api-work/14` (P1 → P3). To-do: `docs/TODO.md` 0g S6.

---

## 1 · The facts (checked 22 Nov 2026)

| Fact | Evidence |
|---|---|
| The brokers accept API calls only from a registered IP | the SmartAPI 403s on the server began 3 Nov and grow daily (to-do P6); the reason the server was bought |
| The home line's IP has not changed for 20 days, through the 11 Nov power cut | the CoinDCX key is bound to the home IP and the account sync still succeeds (last 21 Nov 19:28 UTC) |
| The T40 runs Sentinel (6 viewers, alerts, trail, decisions, news, account), the Laravel queue, MySQL, the archive copy | `systemctl` |
| The T40 does **not** run the Laravel scheduler, the Kotak / Fyers sidecars or Redis | `systemctl`; `kotak:status` → sidecar unreachable |
| `broker:status` crashed with `BROKER_FEED_DEFAULT=kotakneo` (everywhere) | fixed 22 Nov, `BrokerProvider::fromConfigKey` |
| **The T40 and the server must never both collect into the same tables** | 21 Nov: the T40's own captures (Aug–Oct) took ids the server used; 88 captures + 11,468 strikes were silently skipped and had to be repaired |

## 2 · Getting a fixed address for the brokers

| Way | How | The server |
|---|---|---|
| **A · Static IP at home** (preferred) | the ISP gives the home line a static IP; it is registered in each broker's API settings | deleted |
| **A0 · Register today's home IP** | the same, with the IP the line has now; works until the ISP changes it (then the broker refuses until re-registered: the account-sync failure shows it at once) | deleted |
| **B · Relay** | a small machine with a fixed IP forwards **only the broker API calls** (an HTTPS proxy reachable only over Tailscale, allowed hosts = the broker API hosts); the T40's broker workers send through it; CoinDCX stays direct (its key is bound to the home IP) | shrunk to the relay, or the cheapest VPS |

Per broker, the owner checks the API settings page for the IP field (Angel SmartAPI app, Kotak Neo API, Fyers app)
and registers the chosen IP. B needs one setting per worker (`HTTPS_PROXY` for the Python sidecars; the `proxy` option
on Laravel's HTTP client for SmartAPI); the Kotak live websocket through a proxy must be tested, not assumed.

**Test before anything moves (read-only, market closed):** from the T40, log in and read one quote per broker. A
login from a new address may end the server's session for that broker; on a closed-market day the server's own
morning login renews it.

**22 Nov, result: S0 done — all three brokers work from the T40 with no static IP.** Angel SmartAPI: login with the data key on `apiconnect.angelone.in`, quotes and 1-minute history work (both machines' `.env` had the old host `apiconnect.angelbroking.com`, which refuses data calls).

**22 Nov, Kotak:** done; login and quotes work from the T40, no IP registered.

**22 Nov, Fyers:** done. A Non-trading (market data) app needs no static IP (Fyers docs); login, quotes and 1-minute history all work from the T40.

## 3 · The order

| Stage | What | Proof |
|---|---|---|
| **S0 · Address** | A, A0 or B chosen; IP registered per broker; read-only login + one quote per broker from the T40 | each broker answers from the T40 |
| **S1 · Ready, not collecting** | on the T40: the Kotak and Fyers sidecars and the Laravel scheduler as systemd services, **collection off** (`MARKETDATA_CAPTURE_ENABLED=false`, no collection jobs); Redis installed (D1, used from C2 P2); the memory budget checked (16 GB: viewers ~7.5 GB, MySQL, sidecars, scheduler, Redis) | services up; sessions connect; nothing written to market tables |
| **S2 · Switch-over** (one weekend, market closed) — **DONE 23 Nov 2026** (a trading day, by the owner): the T40 collects alone from 05:50:41 UTC; the server's collection off at 05:56 UTC (its .env flags false, .env.bak-2026-11-23 kept, its data untouched). Night copy of the server's morning by the id plan (`storage/bot-sentinel/archive/2026-11-23-id-plan.json`): 1,132 captures (1,122 before the switch + 10 overlap minutes the T40 lacked), 173,759 strikes, 90 commentary snapshots, 133 observations, 4,387 provider health events, 2,856 morning quotes (28 instruments, same id on both), the 9 true opening baselines (the T40's own 05:51 ones saved in `2026-11-23-t40-own-baselines.sql`); every count equal on both machines. Server S3 / S4 after a quiet week. | stop collection on the server; final archive copy + check; stop the archive timers; collection on, on the T40; the T40 is now the only writer | first trading day: coverage + health report per instrument equal to the server's last week |
| **S3 · Watch** (one week) | daily coverage, gaps, provider errors; the server kept, idle, as fallback | a clean week |
| **S4 · Retire the server** (owner) | final full backup of the server copied to the T40; other sites on it (to-do P10) moved or dropped; the server deleted | owner's word |

Then `ONE_PRODUCT_PLAN` C2 = api-work 14 P1 → P2 → P3 on the T40.

## 4 · Risks, said plainly

- **Home power and internet.** The server never went down with the house; the T40 will. A cut loses live data and
  alerts for those minutes; NSE / MCX 1-minute history can be refilled afterwards (SmartAPI / Fyers), option-chain
  snapshots cannot. A UPS for the T40 + router and a backup line (mobile hotspot) cover most cuts.
- **One machine.** Everything on one disk (the HDD; to-do 6d moves MySQL to the SSD) and 16 GB. The archive's
  nightly backup to the OptiPlex stays the second copy.
- **A changing home IP** (A0 only) stops every broker until re-registered.
