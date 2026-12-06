# TradeGenome Sentinel — Handover (home → office), 2026-11-03

Read this first on whichever machine picks up the work. Claude's memory is per-machine and does **not** travel, so
every binding decision is restated in §2. The canonical detail lives in the numbered docs in this folder.
**Added 2026-11-03 night: home page on 8760 (53_HOME_PAGE.md): every market, strategy, experiment and doc in one place. The supervisor starts it and the library. Office, once: `tailscale serve --bg --https=8760 http://127.0.0.1:8760` and the same for 8795.**

**Added 2026-11-03 evening: silver and crude are live on main, wired as natural gas (viewers 8772 and 8774, Stage A trackers,
alerts, account sync, journal, feed watch). Same engine as gold and natural gas: struct-0.1. EMA5 and EMA buy stay gold only.
Markers are now about a minute after the close (`a0100b41`).** On the office after `ops\sync_office.ps1`:

1. Create the two journal strategies, as "CoinDCX Natural Gas — Discretionary": "CoinDCX Silver — Discretionary" and "CoinDCX Crude
   Oil — Discretionary" (carol, user 14, version 1, timeframe intraday, markets crypto). Until then only those two markets' trades stay
   out of the journal, and the account sync logs it once; gold and natural gas are not affected.
2. Phone: `tailscale serve --bg --https=8772 http://127.0.0.1:8772`, the same for 8774.
3. Memory: all four viewers with Chrome leave about 3 GB free of 16 GB at home. Check the office has room.

(Earlier versions: 2026-11-02 evening office → home (silver and crude in the database, Four Green Break); 2026-11-02 home → office (live EMA strategies, power-cut recovery); 2026-10-30 office → home (new engine, silver, EMA5); 2026-10-29 evening office → home (multi-timeframe research); 2026-10-29 office → home (labeller); 2026-10-28 evening office → home; 2026-10-28 home → office; 2026-10-27 evening office → home; 2026-10-27 morning home → office; 2026-10-26 evening office → home; 2026-10-15 evening office → home; 2026-10-13 office → home; 2026-10-14 morning home → office; 2026-10-14 evening office → home; 2026-10-15 morning home → office.)

## 00000000000000000 · Home → office, 2026-11-03: live price, phone fixes, FCR Break A, B, C on paper — read first

Everything below is committed and pushed. Home stays the primary and owns the data (§00000, §000000). Rules for the
office have not changed: no `SENTINEL_ARCHIVE_PRIMARY`, no archive task, no `backup_data.ps1`, never commit `storage/`.
**No live orders anywhere. No strategy, rule, setting or stored candle changed.**

### A · Office: pick up (in order)

1. **Sync main.** This stops the stack, backs up and discards the office's `storage/` changes, pulls, installs the new
   Python library (`websocket-client`, because `requirements.txt` changed), runs migrations and DDL, loads the archive and
   restarts the stack. Laragon's MySQL must be running first. If you changed code at the office, commit and push it first.
   ```powershell
   cd <office repo>
   powershell -NoProfile -ExecutionPolicy Bypass -File bots\tradegenome_sentinel\ops\sync_office.ps1
   ```
   Log: `storage\bot-sentinel\logs\sync.log`.
2. **Check the stack and the live price.**
   - `http://127.0.0.1:8766/api/live/status` and `:8768` both say `"state": "LIVE"`.
   - `http://127.0.0.1:8766/api/live/ticks` says `"connected": true` within a few seconds of the first request.
   - Open the gold page in Live. The header shows **PRICE LIVE** and the forming candle is green or red, moving with
     CoinDCX. A viewer started before the sync would not have this.
   - Tap the pill: **PRICE 10 S** and a grey forming candle. Tap it again to go back. Each browser remembers its choice.
   - If `/api/live/ticks` answers with `error`, read it. If `websocket-client` is missing, install it:
     `bots\.venv\Scripts\python.exe -m pip install -r bots\tradegenome_sentinel\requirements.txt`. The page stays on the
     10 s feed meanwhile, and nothing else is affected.
3. **FCR Break** (the owner's detailed review at the office):
   ```powershell
   git fetch origin
   git worktree add ..\tg-fcr exp/fcr-break        # from the office repo
   ```
   Open `..\tg-fcr\docs\AiBot\TradeGenomeSentinel\research_fcr_2026-11-02\results\chart_all.html` in Chrome (internet
   needed once). Click a trade, press Replay, step with →. The write-up is `README.md` in that folder; the rule is doc 52.
   To re-run: set `TG_REPO` to the office's main checkout and run `scripts/fcr.py` with the venv python and `-I`.

### B · Branches

| Branch | Head | What | Merge state |
|---|---|---|---|
| `main` | this commit | Live price and phone fixes (`52c1e79`), account sync date fix (`cf83dfb`) | live |
| `exp/fcr-break` | `e5f64da` | **New.** Docs 52, 53, 54: 0.1, frozen 0.2-A, 0.2-B, 0.2-C; backtest, studies, paper record, replay charts | research only, never merged |
| `exp/four-green-break` | `e63f3b5` | Unchanged. Dropped by the owner on 2 Nov | research only |
| `feat/crude` | `33ce13f` | Unchanged | **not merged**: owner go needed |
| `feat/silver` | `f8e50f4` | Unchanged | **not merged**: owner go needed |
| `exp/ema5-snapback` | `1025899` | Unchanged | research only |
| `exp/structure-15m` | `546d7bc` | Unchanged | experiment |

### C · What changed on main

**Live price (`11_LIVE_VIEWER.md` §12).** The chart moved in steps of 10 s or more because the feed polls candles, so it
looked frozen and disagreed with CoinDCX. The viewer now also holds CoinDCX's public trade stream (`live/ticks.py`) and the
page reads it twice a second from `/api/live/ticks` (`viewer/static/livetick.js`).
- **Display only:** it moves the drawn forming candle, the price line and open P&L. Trades stay in memory. Stored candles,
  facts, strategies, alerts and trackers stay on the polled feed, which keeps running. Trackers open the page with `ticks=0`.
- **A web page cannot connect to the stream itself:** CoinDCX answers HTTP 400 to another site's Origin (checked 2026-11-03).
  So the price passes through the machine running the viewer, and goes with it if that machine goes down.
- **Pill:** `PRICE LIVE`, `PRICE DELAYED` (stream or viewer not reaching the page, back on the 10 s feed by itself),
  `PRICE 10 S` (switched off by tapping).

Measured on gold over Tailscale, Chrome slowed 6×, against a separate CoinDCX connection: difference typically 0.00, worst
0.56; a new 1M candle 1 s after the minute. The owner confirmed on the real phone that prices match. Not yet seen: a real
CoinDCX stream outage (the drop was simulated on the page) and a real open position (P&L tested with a simulated one).

**Phone.** Responses are gzipped (live view 2.37 MB to 0.35 MB). A stuck request shows DISCONNECTED after about 20 s instead
of freezing the chart under a LIVE label. Returning to the page refreshes at once.

**Account sync (`cf83dfb`).** `date_chunks` could produce a chunk starting tomorrow UTC, which CoinDCX refuses with "From
Date not in range".

**CoinDCX key: home only.** It was replaced on 2 Nov in home's `.env` and is bound to home's IP, `49.37.0.59`, so account
sync cannot work from the office. If home's IP changes, it fails there too until the key is redone. Never copy the key.

### D · FCR Break and Retest 0.1 (doc 52): no edge

From one frame of a video: first-candle range, a break leaving a gap, a touch of the gap, an engulfing candle, a 3R target.
The rule was frozen at `92a765d` before any test, with one run and no tuning.

| Trades | Won | Net R | Avg R | Net at 0.40 lots | Worst losing run |
|---:|---:|---:|---:|---:|---:|
| 121 | 24.0 % | −29.6 | −0.244 | −$13.17 | 22 |

Read R, not dollars: 13 wide-stop trades made +$79.58 and flatter the total. Before fees it is −5R, about what a random entry
gives at 3R. January to February made +19.4R; March to October lost 49.0R. `verify.py` re-derived all 121 trades from raw
candles with 0 problems. It tests our reading of one frame, not the author's full method, and all this gold data has been
seen before. **Do not tune on this data and call it evidence.** Review question: do the entries look like what the video
teaches? If not, name the trades and a v0.2 is fair. If they do, drop it.

### D2 · Later on 3 Nov: three frozen versions on paper (gold only, owner's instruction)

Searching after 0.1's result, over more than 200 ideas on all stored gold data, gave three versions, frozen before any new data.
**The history is seen data, not evidence.** Do not tune A, B or C; a change is a new version.

| Version | Rule added to 0.1 | Trades | Won | Net R | Jan–Jun | Jul–Nov |
|---|---|---:|---:|---:|---:|---:|
| 0.2-A (doc 53) | First candle closes with the break; target 2R | 72 | 51.4 % | +24.6 | +11.4 | +13.2 |
| 0.2-B (doc 53) | First candle; stop behind the broken FCR level; entry more than 0.50 beyond it; target 3R | 44 | 47.7 % | +27.1 | +8.5 | +18.6 |
| 0.2-C (doc 54) | A + entry on the break's side of the VWAP since 18:00 New York | 51 | 58.8 % | +29.6 | +14.7 | +14.9 |

- **C's retest label** is recorded and decides nothing. History: yes 29 trades, 62.1 %, +19.8R; no 22, 54.5 %, +9.9R.
- **Other findings:** VWAP split the most at 2R (right side 49.4 %, +22.3R; wrong side 22.7 %, −23.8R). Prior day and week levels
  did not block trades. Trading the refused days the other way won 77.6 % for only +2.9R, so judge by net R, not win rate.
- **Forward record:** days from 2 Nov on, each version judged at its 30th finished trade: net R above 0 after fees with 0.25
  slippage per fill. The pass line is Claude's proposal; the owner may change it before the first read. As of 2 Nov's candles: 1
  trade, a buy, stopped, about −1.1R in all three. Do not read anything into that.
- **It runs by itself on home.** After the 06:00 archive, `archive\run_archive.cmd` runs the branch's `forward_daily.py`. It scores the
  three versions, writes `storage/bot-sentinel/fcr_paper/` (backed up as usual), builds `forward.html` and sends one Telegram message
  per new day of candles, also when there was no trade. Failure or stale candles send a message too. Log:
  `storage\bot-sentinel\logs\fcr_paper.log`. **The office sends nothing:** the job stops on a machine that is not the primary.
  To read the record at the office, pull and run this; it prints and sends nothing, and `--history` checks the frozen figures:
  ```powershell
  git fetch origin; git -C ..\tg-fcr pull --ff-only     # or add the worktree as in A3
  $env:TG_REPO = "<office repo>"
  <venv python> -I ..\tg-fcr\docs\AiBot\TradeGenomeSentinel\research_fcr_2026-11-02\scripts\forward_daily.py --dry
  ```
  The office's MySQL only knows what its last sync loaded, so home's Telegram message and `fcr_paper/forward.json` are the record.
- **Charts** to open in Chrome from that `results` folder: `chart_A.html`, `chart_B.html`, `chart_C.html`, `chart_B_room.html` (an idea, not
  frozen). On home they are served to the tailnet on port 8770 (`forward.html` is the paper record); the supervisor keeps that server up (`fcr-pages`). `tailscale serve` for 8770 is set on home only.

### E · Open: owner decisions (do not act without them)

1. **EMA5 near-miss message.** The owner missed the 3 Nov 08:36 IST sell and saw a gap on the chart. It was not a system
   fault: the 08:21 candle's low was 3956.41, only 0.53 above EMA 3955.88, and rule 0.6 needs more than 1, so nothing armed.
   With `min_gap` 0 or 0.5 it enters at 3952.35, stop 3960.19, target at 08:53, +7.05 pts after fees.

   | `min_gap` | Last 7 days | Last 21 days |
   |---:|---:|---:|
   | **1 (live)** | 14 trades, −11.76 pts | 38 trades, +52.03 pts |
   | 0.5 | 24 trades, −8.10 pts | 61 trades, +6.69 pts |
   | 0 | 33 trades, +6.34 pts | 98 trades, +20.59 pts |

   Offered: (1) a Telegram near-miss message with the rule unchanged (recommended), (2) lower the filter to 0.5, (3) no
   change. Not answered yet; **the setting stays at 1**.
2. **MySQL backup:** proposed as the next build, with a restore test. Not approved yet.
3. **FCR Break:** the owner's review of the A, B and C charts (D2).
4. **Office CoinDCX access:** a second key for the office's IP, or ask CoinDCX support to add it.
5. **Waiting from earlier:** silver and crude merges and values; `TgExpe` folder reorganisation (option A); a Tailscale
   address with no port.

### F · Owner's own items

- **Home's Desktop `key.txt` holds the CoinDCX key and secret in plain text:** delete it.
- **Laragon auto Start All on home:** MySQL came up 11 minutes late after the 2 Nov power cut.
- **Compare journal #229–#236 (total −1.59) with CoinDCX's history.**

### G · Tests

Targeted only, as usual: `test_sentinel_live_tick`, `test_sentinel_viewer_gzip`, `test_sentinel_live`, `test_sentinel_chart_nav`,
`test_sentinel_chart_tools`, `test_sentinel_journal_view`: **83 passed**. `test_sentinel_account_sync`: 5 passed. The full suite
was not run.

### H · Left uncommitted on home, on purpose

`tg-exp-hhll`: a changed `storage/bot-backtest/xau_usdt_1m.json`, cause unknown. `tg-silver`: untracked
`storage/bot-sentinel/instruments/xag/` (41 MB), not compared with main's archive. `tg-ema5`: `__pycache__` folders. Nothing
at the office depends on them.

## 0000000000000000 · Office → home, 2026-11-02 evening: silver and crude in the database, crude market, Four Green Break — read first

Everything below is committed and pushed. The office synced to home's data this morning (`48e48de`) with no problems.
Home stays the primary and owns the data. **Nothing is deployed, no live strategy changed, and no order is placed.**

### A · Home: pick up (in order)

1. **Pull main, before the next archive run.** The stack can keep running: the supervisor, viewers, alerts and trackers
   are untouched by this code, which changes only the daily archive.
   ```powershell
   cd D:\laragon\www\tradegenome
   git pull --ff-only origin main
   ```
   If `git pull` refuses because of `storage/` files, the daily backup has not pushed them yet. Run the archive task or
   `ops\backup_data.ps1` first, then pull. Do not discard home's data: home owns it.
2. **Let the daily archive run.** Its next run, or a run started by hand, adds silver and crude:
   ```powershell
   Start-ScheduledTask "TradeGenome Sentinel Archive"
   ```
   - The first run fetches all their history: about 1,000 day files, roughly 10 to 15 minutes more than usual. Later
     runs add one day. MySQL must be up.
   - Files land in `storage/bot-sentinel/instruments/xag/archive` and `.../cl/archive`.
   - The backup then pushes them to GitHub, which is the second copy.
3. **Check the database.** The rule is not met until home's table shows this:
   ```sql
   SELECT pair, resolution, COUNT(*) n, MIN(opened_at) first_utc, MAX(opened_at) last_utc
   FROM tradegenome.sentinel_raw_candles GROUP BY pair, resolution;
   ```
   | Pair | Resolution | First (UTC) | Rows at the office to 1 Nov |
   |---|---|---|---:|
   | `B-XAG_USDT` | 1 | 19 Jan 14:22 | 412,398 |
   | `B-XAG_USDT` | 15 | 19 Jan 14:15 | 27,495 |
   | `B-CL_USDT` | 1 | 1 Apr 10:30 | 308,965 |
   | `B-CL_USDT` | 15 | 1 Apr 10:30 | 20,598 |

   Home's rows run a day or more further. Also read `storage\bot-sentinel\archive\task.log`: no `fetch_failed`, no
   `error`, `conflicts` 0, `files_rejected` empty.
4. **Worktrees**, only for what you want to look at:
   ```powershell
   git fetch origin
   git worktree add D:\laragon\www\tg-crude feat/crude
   git worktree add D:\laragon\www\tg-fourgreen exp/four-green-break
   ```
5. **Crude viewer** (optional). Its data is not on any branch, so download it first. One viewer at a time, as silver:
   ```powershell
   cd D:\laragon\www\tg-crude
   D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'D:/laragon/www/tg-crude'); sys.argv=['m','download','cl']; runpy.run_module('bots.tradegenome_sentinel.data.market_data', run_name='__main__')"
   D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'D:/laragon/www/tg-crude'); sys.argv=['m','gate','cl']; runpy.run_module('bots.tradegenome_sentinel.data.market_data', run_name='__main__')"
   D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'D:/laragon/www/tg-crude'); from bots.tradegenome_sentinel.viewer import server; server.main(['lq-0.5', '--port', '8771', '--instrument', 'cl', '--no-live'])"
   ```
   Open **http://127.0.0.1:8771/**. The gate should show 100 % coverage and no flags. The bias panel's last line should
   read "Engine: trader-structure-0.2 (new engine)". The first build takes about 80 seconds.
6. **Four Green Break chart.** Open
   `D:\laragon\www\tg-fourgreen\docs\AiBot\TradeGenomeSentinel\research_four_green_2026-11-02\results\chart_v02_2026-01.html`
   in Chrome (internet needed once). Click a trade, press Replay, then → for the next candle. Another month: run
   `scripts/chart_v02.py <YYYY-MM>` with `TG_REPO=D:\laragon\www\tradegenome` set, because it reads MySQL through the main
   checkout's `.env`.

### B · Branches

| Branch | Head | What | Merge state |
|---|---|---|---|
| `main` | this commit | Silver + crude in the daily archive (`3aa5912`), the database rule (§2), this handover | live |
| `feat/crude` | `33ce13f` | Crude `cl` profile, on top of `feat/silver`; doc 46 | **not merged**: owner go needed |
| `exp/four-green-break` | `e63f3b5` | Doc 51, backtests, 80 % study, chart | research only, never merged |
| `feat/silver` | `f8e50f4` | Unchanged | **not merged**: owner go needed |
| `exp/ema5-snapback` | `1025899` | Unchanged | research only |
| `exp/structure-15m` | `546d7bc` | Unchanged | experiment |

`feat/silver` and `feat/crude` do not have main's work since 2026-10-30 (live EMA strategies, power-cut recovery). That
does not matter to their replay viewers. It will when they are merged.

### C · What was done

**New binding rule (§2, owner 2026-11-02):** every market's candles must be in MySQL, added day by day. Caches and JSON
files are allowed as a working copy, never as the only copy. The reason is data security: if CoinDCX stops serving data,
we keep our history.

**Silver and crude in the archive.** `archive/daily.py` `MARKETS` has `silver` (`B-XAG_USDT`, from 19 Jan, prefix `xag/`)
and `crude` (`B-CL_USDT`, from 27 Mar, prefix `cl/`); the days before crude's first row are stored as no_data, as natural
gas's were. `run_archive.cmd` runs all four. `sync_office.ps1` loads them once their files exist.

The office loaded their full history into **its own** MySQL (574 + 440 day files, 0 conflicts, 0 rejected). To respect
the primary rule, it fetched the day files into a scratch folder, so **the office wrote no archive files**. Those scratch
files are not kept. MySQL records each file by name (`xag/1/2026/...`), so home's real files will be treated as already
loaded at the office. Candle values at home should match; any difference would appear as a conflict observation, never
an overwrite.

**Crude oil.** WTI, `B-CL_USDT`, chosen over Brent `B-BZ_USDT`. Profile status PROPOSED, new engine as silver: bias labels,
votes and swing names on naming-0.1; zones, the Stage A structure step and break markers on struct-0.1. Tick 0.01, listed
fee 0.0118 %, unit values gold / 20.2, data from 1 Apr 10:30 UTC, 100 % of open-market minutes, no roll gaps, no fills
needed. Replay only: no live feed, alerts or tracker. `/strategies` still shows it as planned.

**Four Green Break** (doc 51, research only, branch `exp/four-green-break`, folder `research_four_green_2026-11-02`):

| Version | Rule | Trades | Won | Net |
|---|---|---:|---:|---:|
| 0.1 | Buys, all day | 1,131 | 29.1 % | −$458.86 |
| 0.2 | Buy + sell, entries 12:00–22:00 IST | 1,000 | 26.5 % | −$508.77 |

- Gold 9 Jan – 1 Nov, 0.40 lots, 0.01 % fee per fill, a trailing stop one R behind, no fixed target. Rule fixed before each run; nothing tuned. Every
  month lost on both versions. Both are near flat to slightly negative before fees, so the rule shows no edge.
- **The 80 % claim:** the strategy's owner claims 80 %. The best count for the rule as written is 51.6 %. A 0.25R target
  gives about 80 % on random entries, because that is its break-even; four green with a 0.25R target won 79.4 % and still
  lost $268.93. 84,672 filter combinations were searched; 48 held 80 % on later data, all with a 0.25R target, 42 of them
  sells, none with the owner's trailing stop. They are leads at most (`DEEP_RESEARCH.md`).
- All gold history has now been seen. Only forward data counts.

### D · Open owner items

1. **WTI or Brent, and crude's values:** fee 0.0118 %, development to 31 Jul, August on sealed, units / 20.2.
2. **Silver's values** and merging `feat/silver`, then `feat/crude` (§00000000000000 D).
3. **Four Green Break:** waiting on the owner's manual test of January, and on the six questions for the strategy's owner
   (`DEEP_RESEARCH.md` §5). Their trade list is what would explain the gap.
4. **CoinDCX API key expired on 2026-10-28** (§000000000000000 D): still refused at the office on 2 Nov.
5. **MySQL backup:** §2 says no local backup is needed (2026-10-13), but MySQL is now the safety copy. A dead disk at
   home leaves GitHub's archive files only. Owner to decide.
6. **Laragon auto Start All** (§000000000000000 D): not checked or changed at the office.

### E · Not verified

- The chart and replay were checked in headless Chrome, not by the owner in a real browser.
- Tests were targeted only: `test_sentinel_archive.py` (9), `test_sentinel_instrument_profile.py` +
  `test_sentinel_regime_naming.py` on `feat/crude` (21). `run_archive.cmd` itself has **not** been run with four markets,
  because the office is not the primary. Check it on its first run at home (step 3).

## 000000000000000 · Home → office, 2026-11-02: two live gold strategies, power-cut recovery — read first

Everything below is committed and pushed. Home stays the primary and owns the data (§00000, §000000). Rules for the
office have not changed: no `SENTINEL_ARCHIVE_PRIMARY`, no archive task, no `backup_data.ps1`, never commit `storage/`.
No live orders anywhere: both new strategies are paper signals.

### A · Office: pick up (in order)

1. **Sync main.** This stops the stack, backs up and discards the office's `storage/` changes, pulls, runs migrations
   and DDL, loads the archive into MySQL and restarts the stack. Laragon's MySQL must be running first.
   ```powershell
   cd <office repo>
   powershell -NoProfile -ExecutionPolicy Bypass -File bots\tradegenome_sentinel\ops\sync_office.ps1
   ```
   If you changed code at the office, commit and push it first: the pull is `--ff-only`. Log:
   `storage\bot-sentinel\logs\sync.log`.
2. **Check it came up.**
   - `http://127.0.0.1:8766/api/live/status` and `http://127.0.0.1:8768/api/live/status` both say `"state": "LIVE"`.
     `refilled_minutes` shows what the first start filled in; a large number is normal if the office was off.
   - `http://127.0.0.1:8766/strategies` lists EMA5 snap-back 0.6 and EMA buy 15M 1.0.
   - The gold page has the two signal panels, with past setups on the chart.
3. **Research branch** (only to read the reports or re-run them):
   ```powershell
   git fetch origin
   git worktree add ..\tg-ema5 exp/ema5-snapback      # from the office repo; or: git -C ..\tg-ema5 pull
   ```
   The reports are `research_ema5_2026-10-30/REPORT_FLIP_2026-11-01.md` and
   `research_ema_buy_reverse_2026-11-01/REPORT.md`.

### B · Branches

| Branch | Head | What | Merge state |
|---|---|---|---|
| `main` | this commit | Live strategies, strategy tracking, power-cut recovery (`3089188`) | live |
| `exp/ema5-snapback` | `1025899` | All EMA5 and EMA buy research, new since 2026-10-30 | research only, never merged |
| `exp/structure-15m` | `546d7bc` | Unchanged | experiment |
| `feat/silver` | `f8e50f4` | Unchanged | **not merged**: owner go needed |

Home has two things on no branch: silver's downloaded data (`tg-silver`, re-download per §00000000000000 B.4) and a
modified `storage/bot-backtest/xau_usdt_1m.json` in `tg-exp-hhll`.

### C · What is new on main

**Two paper strategies, gold only.** Telegram, toast and page alerts go heads-up → ready → result.

| Strategy | Chart | Rule in short | Evidence so far | Doc |
|---|---|---|---|---|
| EMA5 snap-back 0.6 (live since 2026-11-01) | 3M, EMA5 | Sells only; gap 1; stop setup high + 1; target 1R | Validation and holdout of the earlier 10-point versions **failed**. 0.6 was chosen afterwards and has no untouched data left | 47 §10.19, 34 |
| EMA buy 15M 1.0 (live since 2026-11-02) | 15M, EMA34 | Mirror of the sell; skip stop > 4 ATR; trail after 1R | +$284, 87 trades, but **in-sample**: every stored month shaped the rule | 50 |

Neither has a proven edge, and all gold history is now used, so only forward data counts. Don't tune either rule on
stored history and call that evidence. A rule change means a new version. As of 2026-11-02 08:30 IST: one EMA buy
heads-up and one EMA5 heads-up, no trades yet.

**`/strategies` page** (doc 49): backtest against paper per strategy, from `strategies/registry.json`,
`strategies/tracker.py` and `strategies/baselines/`. **Compare live scores on home only.** The office's alert state is
throwaway and will drift from home's between syncs.

**Power-cut recovery** (doc 11, "Power cuts and restarts"; doc 06). A hard power-off on 2026-11-02 left NUL bytes in
gold's recording, which crash-looped the gold viewer, plus a 118-minute hole and a failed MySQL load. Home's data is
repaired. Now:
- Damaged recording lines are skipped and counted (`damaged_lines` in `/api/live/status`); recordings and state files
  are fsynced.
- At start, the viewer refills holes from the last 10 days (`refilled_minutes`). A no-trade minute stays missing, and
  that is correct.
- The supervisor holds the gold viewer until MySQL answers, on port 3306, and alerts after 3 minutes. If the office's
  MySQL uses another port, change `$dbPort` in `ops/start_sentinel.ps1`.
- The archive waits up to 20 minutes for MySQL (primary only).

**Not yet proven:** the rehearsal on a copy refilled 118 of 118 minutes, matching the real recording, but the supervisor
hold and alert and the archive wait have **never run with MySQL really down**. Check them the first time it happens.

After any unclean shutdown, read `supervisor.log` and the two status fields above. To restart: stop the supervisor's
powershell process, then `Start-ScheduledTask "TradeGenome Sentinel"`.

### D · Open owner items

1. **CoinDCX API key expired on 2026-10-28 14:09 UTC.** Account sync, journal import and the positions drawer are down
   until it is replaced in `bots/tradegenome_sentinel/.env` on **both** machines. After the first good sync on home,
   check that the fills missed since 10-28 were imported.
2. **Laragon does not start MySQL by itself at boot** on home (11 minutes late on 2026-11-02). Turn on auto Start All;
   worth doing at the office too.

### E · Tests

Targeted only, in `bots/tradegenome_sentinel/tests/`: `test_sentinel_live.py`, `test_sentinel_ingest.py`, `test_sentinel_alerts.py`,
`test_sentinel_ema5.py`, `test_sentinel_emabuy.py`, `test_sentinel_strategies.py`.

## 00000000000000 · Office → home, 2026-10-30: new structure engine, silver, EMA5 experiment — read first

R&D continues at home. Everything below is committed and pushed. Nothing is merged into another branch beyond what
§A says, and **nothing is deployed**. The office never commits `storage/`: home owns the data.

### A · Branches and where each piece lives

| Branch | Head | What | Merge state |
|---|---|---|---|
| `main` | `f8303f4` | Header-wrap fix (`549356b`) · "Engine:" line in the bias panel (`d311e9f`) · doc 46 engine map (`2ad3f8f`) · doc 47 EMA5 spec (`77097d5`, `f8303f4`) · this handover | live code: only the two viewer fixes |
| `exp/structure-15m` | `546d7bc` | trader-structure-0.2 + **swing-naming-0.1** (spec 45 v2) + research (D-PROT, §11 naming) + labeller (all six TFs, live review, replay, "since your last look") + today's labels | experiment, never merged |
| `feat/silver` | `b1c6cd1` (+ merge of main) | Silver `xag` profile (PROPOSED) · `Profile.regime_engine` · **regime-n0.1** (silver's bias labels and votes from trader-structure-0.2) · swing names on silver's chart (⚙ Chart → Off / On · with other markers / On · names only) | **not merged into main**: owner go needed |
| `exp/ema5-snapback` | `9e92c4a` | EMA5 snap-back backtest on gold (doc 47): script, results, trades CSV | research only |

**Which engine drives what:** `docs/AiBot/TradeGenomeSentinel/46_ENGINE_MAP.md`. Keep it current. Each Sentinel page
also says it in the bias panel's last line.

### B · Home: pick up (in order)

1. **Operational repo:** `git pull` on `main`. This brings the header fix and the engine line into the running gold /
   natural-gas viewers (static files: a page reload is enough).
2. **Worktrees.** Create each one only if home does not have it yet:
   ```powershell
   cd D:\laragon\www\tradegenome
   git fetch origin
   git worktree add D:\laragon\www\tg-silver feat/silver              # or: git -C D:\laragon\www\tg-silver pull
   git worktree add D:\laragon\www\tg-ema5 exp/ema5-snapback          # or: git -C D:\laragon\www\tg-ema5 pull
   git -C D:\laragon\www\tg-exp-hhll pull                            # → 546d7bc
   ```
3. **Labeller** (new engine on all six timeframes, live review, replay):
   - Start it:
     `powershell -ExecutionPolicy Bypass -File D:\laragon\www\tg-exp-hhll\bots\tradegenome_sentinel\research\structure_labeller\start_labeller.ps1`
   - Open **http://127.0.0.1:8791/?struct=1H&who=owner**.
   - Check: "● live" at the top; header **naming-0.1** on; at the bottom of the page, "How sure is this page".
4. **Silver** (test viewer, Replay; needs silver's data first):
   ```powershell
   cd D:\laragon\www\tg-silver
   D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'D:/laragon/www/tg-silver'); sys.argv=['m','download','xag']; runpy.run_module('bots.tradegenome_sentinel.data.market_data', run_name='__main__')"
   D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'D:/laragon/www/tg-silver'); sys.argv=['m','gate','xag']; runpy.run_module('bots.tradegenome_sentinel.data.market_data', run_name='__main__')"
   D:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe -I -c "import sys; sys.path.insert(0, r'D:/laragon/www/tg-silver'); from bots.tradegenome_sentinel.viewer import server; server.main(['lq-0.5', '--port', '8770', '--instrument', 'xag', '--no-live'])"
   ```
   - Open **http://127.0.0.1:8770/**: the first build takes about 2 minutes; wait about 20 s on the page.
   - The bias panel's last line should read "Engine: trader-structure-0.2 (new engine)".
   - On 1H / 15M, swing names appear; ⚙ Chart → Swing names switches them.
   - **Run only ONE silver viewer at a time.** At the office, three at once starved memory: the page looked frozen
     and Claude Code killed the viewers. It was memory, not a code bug: with one viewer, a render takes 12–40 ms.
5. **EMA5 results:** `D:\laragon\www\tg-ema5\docs\AiBot\TradeGenomeSentinel\research_ema5_2026-10-30\README.md`;
   every trade in `results/trades_*.csv` (IST).

### C · What was done today (2026-10-30)

1. **D-PROT-1 research** (`research_dprot_2026-10-30`):
   - trader-structure-0.2 shows the level it tests: **0 mismatches** on 1D…3M. The 44–75 % defect belongs to
     fast-structure only.
   - Rule scenarios: 8 / 8 pass.
   - Track record: breaks survive F-1 94–100 %; an internal turn is followed by a trend change in 43–65 % of legs,
     against a 25–42 % base. That is weak, slow context.
2. **Spec 45 v2 + CTO decisions N-1…N-7:**
   - N-1: the main label is structural (label flips at a break: 1–2.5 %, against 11–14 % under the v1 rule).
   - N-2: no wick withdrawal on 0.2's levels.
   - N-3: the "named at break" hand-over is shown.
   - N-4: 30M = 1.25 ATR.
   - N-5: ATR stays SMA.
   - N-6: trust rules on the page.
   - N-7: all six TFs (1D 1.0 · 4H 1.5 · 1H 1.5 · 30M 1.25 · 15M 1.0 · 3M 1.5).
3. **swing-naming-0.1 built** (`state/swing_naming.py`):
   - Tests: 17 new; the 0.2 suite unchanged.
   - Acceptance on the real history: label changes at promotion 0.3–1.2 % (limit 3 %); causality and resume cuts
     0 mismatches on all six.
4. **Labeller:**
   - naming-0.1 is the default on every timeframe (`?engine=fast` for the old engine).
   - Live auto-update after every 30M close.
   - Verdicts are stamped with the engine status then and a mode: live / replay / past.
   - Replay without hindsight.
   - "Since your last look".
5. **Sentinel review:**
   - Gold and natural gas identify trades with **struct-0.1** everywhere: zones, bias (regime-0.2 / 0.3), the Stage A
     structure step, breaks.
   - Header bug fixed: Live mode widened the page.
6. **Silver:**
   - CoinDCX B-XAG_USDT: tick 0.01, listed fee 0.0118 %, data from 19 Jan 2026 14:22 UTC.
   - Gate: 99.95 %; only 4 missing minutes besides the start; prints through closed windows, so no fills are needed.
   - Gold's unit values / 32.4.
   - Bias labels and votes come from trader-structure-0.2 (regime-n0.1), including a 3M row.
   - Fixed: the page let struct-0.1 rows overwrite 4H / 1H / 15M on a naming market.
   - Swing names on the chart with the 3-way switch.
   - Gold / natural-gas outputs are byte-identical (tests). Targeted suites: 309 passed, 0 failed.
7. **EMA5 snap-back (doc 47, gold, 3M):**
   - Owner's rule: two candles touching the EMA → 2+ away → C5 with ≥ 50 % of its body (then the whole candle) back
     across the EMA → C6 closes beyond C5's low / high → entry at the open of C7 (or a limit at the EMA). One trade at
     a time, 0.40 lots. Stop 10 points, target 10 (11 tested: "buy 3966, SL 3956, TP 3977").
   - Result on development data: **41 trades, 43.9 % wins (break-even 54.8 %), −$35.52**; 11 / 10: 41.5 % (52.1 %
     needed), −$36.72. Fees are about 0.95 points a trade.

### D · Open for the owner (R&D at home)

| # | Item | Notes |
|---|---|---|
| 1 | **Gate-2 review on the labeller** (live first, then replay) | Tick / cross names; verdicts are stamped live / replay / past |
| 2 | **Silver decisions** | Fee 0.0118 % (unconfirmed) · periods as gold (development to 31 Jul, sealed from 1 Aug) · unit values gold / 32.4. Then: supervisor job (8770 + tracker), alerts, archive, `forward_from`; Stage A shows "Decision unavailable" on silver until then |
| 3 | **Merge feat/silver into main** | Owner go |
| 4 | **EMA5 next step** | Review chart of the 41 trades (recommended first) · 1H / 4H trend filter · stop beyond C5 with 2 : 1 target · New York only |
| 5 | **Gold / natural gas onto the new engine** | Plan (from the Sentinel review): one structure interface → 5M (and 1M?) naming → new versions of regime / bias / zones / Stage A (Python + JS parity) → backtest old vs new → live shadow → switch alerts. Decide first: zones born from structural breaks only, or structural + internal; "transition" mapping; 1M |
| 6 | Labeller: stack table and context strips | Still fast-structure-0.1 → switch to trader-structure-0.2 |
| 7 | Silver label hover text | Still describes struct-0.1 (CHoCH wording) |
| 8 | Earlier open items | D-7 (26 Oct inside the carried range), D-8 / D-9, second reviewer (protocol E), D-ROLE-15M / D-ATR-3M now provisionally 1.0 / 1.5 |

### E · Rules (unchanged)

- Experiment work stays on its own branches. Never merge into `main` or deploy without the owner's go.
- The office never commits `storage/`.
- No full XAU suite without "go for full": targeted tests only.
- Development data only for research; validation and holdout stay sealed.

## 0000000000000 · Office → home, 2026-10-29 evening: multi-timeframe structure research — read first

**State:** `exp/structure-15m` @ **`0b583bd`** (pushed). It adds the research package
`docs/AiBot/TradeGenomeSentinel/structure_reviews/research_mtf_2026-10-29/` (plus the owner's `.rar` of it). Labels are
unchanged since `2429285` (`owner.json` 9 labels / 4 trend marks / 38 verdicts; `owner-1H.json` 180 verdicts), so
nothing is left at the office. No engine change; nothing merged or deployed.
**Status: RESEARCH READY FOR OWNER REVIEW — IMPLEMENTATION NOT AUTHORIZED.**

### Home: to pick up (3 steps)
1. Operational repo: `git pull` on `main` (this note). Worktree `D:\laragon\www\tg-exp-hhll`: `git pull` → `0b583bd`.
2. Read `research_mtf_2026-10-29\README.md`, then `A_executive_report.md` and `F_decision_register.md`.
3. Open `research_mtf_2026-10-29\review\index.html` by double-click (offline; no server needed). It opens blinded
   (raw candles only); untick **Raw candles only** to see swings, protected levels and the events table.

### Findings in one breath
- Accept the architecture: independent per-timeframe walks + read-only context layer (causal: 240 cuts, 0 mismatches).
- Candidates: 1D 1.0 (low confidence), 4H 1.5, 1H 1.5. Open: 30M (test 1.25), 15M (role first; not 0.75), 3M 1.5–2.0.
- Against: the protected level shown is not the flip level in 44–72 % of trend changes; fast-structure lacks
  F-1 / sweeps / ranges / gap reset (so do not replace 0.2 as is); ~1 in 5 provisional names withdrawn.
- Owner decisions waiting (ranked): D-ENG-1, D-PROT-1, D-INT-1, D-ROLE-15M, D-ATR-30M, D-WD-1 / D-ATR-SMOOTH, D-RNG-1,
  D-DATA-1, D-VAL-1.

Re-running is optional (results are committed): `python -I scripts/mtf_research.py` then `scenarios.py`,
`build_review.py`, `make_tables.py`, with the operational repo's venv; it reads home's own gated cache and archive, so
numbers after 10 Oct may differ slightly from the office run (frozen live copy is in `data/live1m/`).

## 000000000000 · Office → home, 2026-10-29: structure labeller — read first

**State:** `exp/structure-15m` @ **`cc783f9`** (pushed): `8e1a3eb` adds the structure labeller, `cc783f9` the owner's
labels so far (38 engine ticks / crosses, 2 trend marks). No engine change; nothing merged or deployed.

**What it is:** a page where the owner marks their own HH / HL / LH / LL (main 15M and internal / scalp), trend changes,
and ticks or crosses each engine label with a note. These marks become the answer key for scoring the engine.

### Home: open it (3 steps)
1. In the operational repo: `git pull` (this handover). In the worktree (`D:\laragon\www\tg-exp-hhll`): `git pull`
   → `cc783f9`.
2. In PowerShell:
   ```powershell
   powershell -ExecutionPolicy Bypass -File D:\laragon\www\tg-exp-hhll\bots\tradegenome_sentinel\research\structure_labeller\start_labeller.ps1
   ```
   It finds the repo and Python by itself, copies the newest 1M recordings (read only) into the worktree's gitignored
   `storage/bot-sentinel/live/labeller_copy/`, runs the engine and opens the browser (about 10 s).
3. Link: **http://127.0.0.1:8791/?who=owner&tool=HH** (internal: `...?who=owner&tool=HL&level=internal`).

### Check it works
- Right panel shows "Loaded structure_reviews/labels/owner.json" and the 38 ticks / crosses (tick a 22 Oct dot: it
  shows `✓`).
- Put a label: HH button → click a candle → green ◆HH appears and the panel says "Saved … at <time>".
- The file `D:\laragon\www\tg-exp-hhll\docs\AiBot\TradeGenomeSentinel\structure_reviews\labels\owner.json` has it.

### Moving labels between office and home
Labels are files on the branch. Before leaving a machine: commit and push `structure_reviews/labels/` on
`exp/structure-15m` (ask Claude: "commit labels"). On the other machine `git pull` in the worktree before labelling,
or the two copies of `owner.json` will conflict.

Rules: binds 127.0.0.1 only (no phone, no tailscale); no restart after a reboot (run step 2 again). The engine runs
from the first recorded day (14 Oct at the office), so labels from 20–27 Oct can differ from the 0.2b package.

## 00000000000 · Office → home, 2026-10-28 evening: independent review package — read first

**State:** branch **`exp/structure-15m` @ `e15c0ce`** (pushed) = `b3a6c28` + the independent review package. No engine,
rule, F-1 / F-2 or output change; `main` still has **no** experiment code; nothing merged or deployed. D-7 still open.

### What was added (on the branch, `docs/AiBot/TradeGenomeSentinel/structure_reviews/`)
- `independent_review_0.2b/` (36 files) + `structure-independent-review-0.2b.zip` (same folder, 2.0 MB,
  SHA-256 `3a23bd5ed7092cabd5539a607455e882c8bfefe4edf50c5a0e4254aac8feb2e0`).
- `index.html` works offline from disk: 10 views (raw candles first, blinded), W1–W5 / All, side by side with raw,
  view 9 = original break vs F-1 correction on its own range (23 Oct 05:30–22:00 IST). `README.md` explains the rest.
- `data/`: 1M source minutes (file, line, record hash), 518 15M bars, 0.2 events (44 + 2 re-derived), 0.1 events (58),
  old swing labels (82 of 134), state, protected levels (F-2 provenance), ranges, the 1 correction, comparison.
- `generator/`: `build_package.py`, `verify_package.py`, `make_manifest.py`, `index_template.html` (export only).
- `.gitattributes` on the branch marks the folder `-text`, so a checkout stays byte-identical to `manifest.json`.

### Verified at the office (2026-10-28)
- Engine + `tsvalidate2` / `tsview2` / `tscheck` rerun unchanged on a cut copy of the office 1M recordings
  (t < 2026-10-27T14:30Z, 10 950 minutes) rebuild the published 0.2b page byte for byte (after CRLF → LF).
- Rerun: 0 rule violations; no-look-ahead 518 cuts, 0 mismatches; deterministic; resume 21 / 0; live = replay.
- `verify_package.py`: 18 / 18 PASS. In-page self-check passes offline (staged, Downloads copy, unzipped copy); the
  visible-range readback reports "not checked" in headless Edge (no animation frames) and runs in a normal browser.
- No pytest run for the package; 46 / 378-0-11 are home's results, quoted, not rerun.
- natgas `live/1m/2026-10-27.jsonl` "CRLF will be replaced" warning: the operational recorder appends in text mode;
  git normalises it. Not a test side effect; the worktree copy is unchanged.

### Home: to pick up
1. `git pull` on `main` (this handover; docs only; the office never commits `storage/`).
2. In the home worktree: `git pull` → `e15c0ce`. Open
   `docs\AiBot\TradeGenomeSentinel\structure_reviews\independent_review_0.2b\index.html` (or via the 8790 server).
3. Optional check: `python -I generator/verify_package.py <package folder> <uncut copy of the 20–27 Oct 1M files>
   <published 0.2b page>`. It rewrites `evidence/package_checks.json`, so run it on a copy of the folder, not the
   tracked one (or `git checkout --` that file afterwards).
4. Next for the owner: **D-7** (26 Oct inside the carried range), D-8 (F-1 N = 8 / "opposite"), D-9 (drawing of
   re-derived events); then hand the zip to two independent reviewers.

## 0000000000 · Home → office, 2026-10-28: structure experiment F-1 / F-2 done — read first

**State:** branch **`exp/structure-15m` @ `0d9ae5e`** (pushed). On top of the office's `5d3c4dc`: `566fcf8` (F-1 + F-2
implemented) and `0d9ae5e` (0.2b: threshold recorded, boundary tests). `main` still has **no** experiment code; nothing
merged or deployed. Status: **READY FOR INDEPENDENT HUMAN REVIEW** (D-7 flagged). Not an accuracy claim.

### What `trader-structure-0.2` does (spec doc 44 §8 / §9 on the branch)
- **F-1 failed break (owner: option B, threshold = the opposite structural level, N = 8).** Threshold = the protected
  level the break created (new HL after a continuation up; the bottom turned protected low after a reversal up; lowest
  low since the seed for a first break up; mirrored down), recorded on the break as `fail_threshold`. Failure = a
  completed candle **closing strictly beyond** it on candle 1…8 after the break (equal close or wick only: no failure).
  Candle 9 onward: the break is final and the same close is an ordinary reversal. A second break inside the window makes
  the first final. The `failed_break` correction appears only at the failing close, references the original
  (`supersedes`, kept in the record), carries `threshold`, `threshold_margin`, `break_close`, `window_end_ms`, before /
  after state and the re-derived window events (`rederived`). `effective(events)` gives the corrected reading.
- **F-2 carried sessions.** One walk across trading-day opens (22:00 UTC); each session opens with `session_open`
  carrying the full state with provenance. Cold start only at data start or a gap. `walk()` returns a JSON checkpoint;
  resume is exact. Session replay = continuous replay. `carry=False, fail_mode=None` reproduces 0.1 exactly.

### Results (home, 2026-10-27/28)
- Focused `tests/test_trader_structure.py`: **46 passed, 0 skipped** (the pinned 26 Oct test ran on home's candles).
- 18-suite regression: **378 passed, 0 failed, 11 skipped** (3 struct02: no live folder in the worktree; 1 candidates:
  no P4 run; 7 viewer source: no MySQL, by design).
- Real week: 0 rule violations; no-look-ahead 518 cuts, 0 mismatches; deterministic; resume 21 cuts, 0 mismatches;
  live = replay.
- W1 22 Oct reads BEARISH·RANGING from the open (F-2); W3 23 Oct 20:00 is a failed break (threshold 3994.52, close
  3987.29, candle 5 of 8); W5 26 Oct has **no labels**: it sits inside the carried 23 Oct range (D-7); W2 / W4 unchanged.

### Review files (on the branch, `docs/AiBot/TradeGenomeSentinel/structure_reviews/`)
`STRUCTURE_VALIDATION_REPORT_0.2b.md` + `structure-engine-15M-validation-0.2b.html` (latest: amber dotted F-1
threshold over each break's window, full correction evidence in hover / table). The 0.2 report and HTML are kept.

### Open for the owner
- **D-7:** 26 Oct shows no structure inside the carried range; 59 % of the week reads BEARISH·RANGING. Decide before
  human review of 26 Oct is meaningful.
- **D-9:** how re-derived window events are drawn on the review page.
- 20 Oct 20:00 stays a standing reversal. D-3 … D-6 unchanged.
- Independent two-reviewer human review has not started.

### Office: to look at it
1. `git pull` on `main` (this handover plus home's data; no code).
2. In the office worktree `E:\laragon\www\tg-exp-hhll`: `git pull` → HEAD `b3a6c28`, clean apart from the candle copy.
   (`840c4aa` "table follows the window" was reverted by `b3a6c28` at the owner's request, so the files equal `0d9ae5e`.)
3. Open `docs\AiBot\TradeGenomeSentinel\structure_reviews\structure-engine-15M-validation-0.2b.html` in a browser,
   or serve it on a local port (step 5).
4. Optional rerun: rebuild the candle copy (`make_isolated_cache.py`, `TG_LIVE_DIR` = a copy of the live 1m folder),
   then `pytest bots/tradegenome_sentinel/tests/test_trader_structure.py` (expect 46 passed).
5. **Review pages on `http://127.0.0.1:<port>`** (owner wants the same as home, 2026-10-28). Serve only the
   `structure_reviews` folder (the worktree holds a `.env`), bound to 127.0.0.1, as a hidden process outside Claude
   Code so it survives the session. Home runs it on **8790** (PID changes per start). In PowerShell, adjusting the
   Python path if the office venv lives elsewhere:
   ```powershell
   $p = 8790; while (Get-NetTCPConnection -LocalPort $p -State Listen -ErrorAction SilentlyContinue) { $p++ }
   $dir = 'E:\laragon\www\tg-exp-hhll\docs\AiBot\TradeGenomeSentinel\structure_reviews'
   $proc = Start-Process -FilePath 'E:\laragon\www\tradegenome\bots\.venv\Scripts\python.exe' `
     -ArgumentList '-I','-m','http.server',"$p",'--bind','127.0.0.1','--directory',"`"$dir`"" -WindowStyle Hidden -PassThru
   "http://127.0.0.1:$p/structure-engine-15M-validation-0.2b.html  (pid $($proc.Id))"
   ```
   Open the printed URL; `http://127.0.0.1:<port>/` lists all review pages. A refresh shows file changes at once
   (e.g. after `git pull`). It does not restart after a reboot; stop it with `Stop-Process -Id <pid>`.
   Never `--bind 0.0.0.0` and never put it on Tailscale funnel.

Rules unchanged: never commit the worktree's `storage/bot-backtest/xau_usdt_1m.json`; experiment commits only on
`exp/structure-15m`; never merge into `main` or deploy without the owner's explicit go-ahead.

## 000000000 · Office → home, 2026-10-27 evening: 15M structure-engine experiment — read first

**How it travels (owner decision 2026-10-27 evening):** the experiment is on its own git branch
**`exp/structure-15m`** (commits `a75f241` code + `5d3c4dc` reviews, pushed to origin; parent `16cd57c`). This handover and doc 40 are committed
to `main`. `main` contains **no** experiment code; nothing on the branch is merged or deployed. Home gets everything with
`git fetch` (§T). The zip package in the office Downloads folder is only a backup.

### Verified facts (office, 2026-10-27 ~18:00 IST)
| | Operational repo `E:\laragon\www\tradegenome` (office path) | Experimental worktree `E:\laragon\www\tg-exp-hhll` (office path) |
|---|---|---|
| Branch / HEAD | `main`; code at `16cd57c` + this docs-only handover commit | branch `exp/structure-15m` @ `5d3c4dc` (tracking origin), clean |
| Code changes | none. The tracked code hash `0737368bb505f7f5` (before this docs commit) equals this morning's baseline; the gold cache hash `58fa3a120a90eb09` is unchanged | `a75f241`: `observer_mtf.py`, `viewer/static/app.js`, `viewer/static/index.html` + 5 state modules, 5 tests, `experimental/`, `research/structure_validation/`, docs 41–44; `5d3c4dc`: review HTML + reports in `docs/AiBot/TradeGenomeSentinel/structure_reviews/` |
| Uncommitted | 12 runtime files under `storage/bot-sentinel` written by the office stack (never commit them; home owns data) | none. The isolated candle copy was restored to the tracked file; rebuild it locally with `make_isolated_cache.py` (never commit it) |
| Safety | office viewers 8766 / 8768 answer 200; the Sentinel logon task runs (registered today) | `.env` (gitignored) points the DB and the journal at `127.0.0.1:1`, so no database is reachable; nothing in it is imported by production |

Also done on the office today (committed and pushed earlier): ⟳ reset to the recent bars (18 px a bar), no EMA name on
the chart, ⚙ Chart → Your trades (Off / Open / Today / All); office account sync live (own `SENTINEL_JOURNAL_KEY`,
nginx site `tradegenome.test`, strategies kept local by `db:pull`, `78e1b41`).

### What the experiment is (display-only; not production)
A trader-oriented 15M market-structure engine for XAU-USDT. Structure changes only on a candle **close** beyond the top /
bottom or the protected level. Everything between them is internal; a stall there is a **range** (box, no labels). A
wick beyond = **sweep**. States: transitional / bullish / bearish / ranging. Every event records its candle,
confirmation close, level, margin, states, protected before / after, reason and version.
- Engine: `bots/tradegenome_sentinel/state/trader_structure.py` (`trader-structure-0.1`); served display-only as
  `trader_structure["15M"]` by `observer_mtf.py`.
- Spec: `docs/AiBot/TradeGenomeSentinel/44_STRUCTURE_ENGINE_15M_SPEC.md` (reconciles docs 40 and 43).
- Tests: `tests/test_trader_structure.py` (20 required cases + a pinned 26 Oct sequence).
- Comparison baselines kept: `state/swing_labels.py` (Option B swing labels, doc 41), `state/leg_structure.py` (doc 42),
  `experimental/hhll.py`. Doc 43 = the owner-reviewed trader spec; doc 40 = protected-swing spec (in the operational repo, untracked).
- Reports (office scratchpad, temporary; copies in the package): `STRUCTURE_VALIDATION_REPORT.md` (latest: discrepancy
  table, five windows, start-point sensitivity, two-reviewer worksheet), `STRUCTURE_ENGINE_REPORT.md`, `AUDIT_REPORT.md`.
- Review charts (office Downloads; copies in the package): `structure-engine-15M-validation.html` (latest, W1–W5, ⚑ flags),
  `structure-engine-15M-review.html` (earlier, kept).

### Previous validation results (for `trader-structure-0.1`, BEFORE F-1 / F-2; not results for new changes)
20 focused tests passed · full regression (18 suites) 345 passed, 0 failed, 11 skipped · 0 rule violations over the whole
copied week in both scopes · 491 no-look-ahead cuts, 0 mismatches · deterministic · live = replay. **Independent human
review has not started; no market-structure accuracy figure exists.** Recommendation was REVISE, for F-1 and F-2.

### Owner decisions approved 2026-10-27 (isolated worktree only; NOT production approval)
- **F-1 Failed breakouts → Option B.** When a confirmed close-break is reversed back through the relevant structural
  level within N subsequent completed candles, record an explicit **failed-break correction** that references the
  original event. The original event is preserved, dependent state and labels are corrected deterministically, nothing
  is rewritten silently, and there is no look-ahead (the correction is known only at the reversing close). **Still to
  establish and test:** N, what "reversed through" means (close back inside vs beyond the opposite level), and how
  dependent labels are re-derived. Evidence cases: 23 Oct 18:30 (0.48-point break, undone at 20:00), 26 Oct 19:15 → 20:15, 20 Oct 20:00.
- **F-2 Seed from ongoing structure.** At a session boundary, carry the ongoing state (protected levels with their
  provenance, top / bottom, range) forward instead of restarting at TRANSITIONAL. Define cold start (no history) and
  missing data (a gap still resets). Test session vs continuous replay, restart / resume, determinism, no look-ahead.
  Evidence: 22 Oct 04:30–10:30 was "unresolved" for 5.5 h; 23 / 26 Oct afternoon labels depend on the seed time.
**Neither F-1 nor F-2 is implemented yet.** Other open rule choices (doc 44 §7, report §4): D-3 (the owner's 16:45
"HL"), D-4, D-5 (no equal tolerance), D-6, scope display.

### §T · Getting the experiment at home (git)
- Branch `exp/structure-15m` on origin. The validation scripts are in the branch at
  `bots/tradegenome_sentinel/research/structure_validation/` (README there; no machine paths; the candle folder comes
  from `TG_LIVE_DIR`).
- In git on the branch: the review HTML and reports, in `docs/AiBot/TradeGenomeSentinel/structure_reviews/` (README
  there). Owner rule (2026-10-27): every new review HTML / report is saved there too, not only in Downloads.
- Not in git, by design: the isolated candle copy (rebuild it) and the worktree `.env` (create it). The copied 20–27 Oct
  candles: at home use a **copy** of home's own `storage/bot-sentinel/live/1m` (home is the data owner). Backup zip:
  `C:\Users\Sunanda\Downloads\tg-structure-handover-2026-10-27.zip` (office path).

### Home resume checklist
1. `git pull` the operational repo (`main`): this handover and doc 40 arrive; no code changes.
2. `git fetch origin` and create the experimental worktree outside the repo:
   `git -C <home repo> worktree add <home path>\tg-exp-hhll exp/structure-15m`.
3. In it, create `.env` with `DB_HOST=127.0.0.1`, `DB_PORT=1`, `DB_DATABASE=isolated_none`, `APP_URL=http://127.0.0.1:1`
   (no database, no journal). Do not create `bots/tradegenome_sentinel/.env` there.
4. Verify: `git rev-parse --show-toplevel` (the worktree), `git branch --show-current` (= `exp/structure-15m`), `git log
   -1` (= `5d3c4dc` or later), `git status` clean.
5. Copy home's `storage/bot-sentinel/live/1m` to a scratch folder, set `TG_LIVE_DIR` to it, and run
   `python bots/tradegenome_sentinel/research/structure_validation/make_isolated_cache.py <home repo> <home worktree>`
   (only the worktree's candle copy changes; never commit it).
6. Read this section, doc 44 and `STRUCTURE_VALIDATION_REPORT.md`; re-read F-1 / F-2 above.
7. Run the focused tests (`pytest tests/test_trader_structure.py`) to confirm 20 pass at home before any change.
8. Implement F-1 and F-2 in the worktree only, with tests (failed-break correction incl. its window and dependent
   labels; ongoing-state seeding incl. cold start, gap, restart / resume, session vs continuous, no look-ahead, determinism).
9. Run the focused tests and the full 18-suite regression after the final change; regenerate the five-window
   validation (`tsvalidate2.py`) and the review HTML (`tsview2.py`, new file name); report before / after differences and
   any remaining rule ambiguity.
10. Commit the work to `exp/structure-15m` only and push that branch (the owner allowed the branch 2026-10-27). Stop for
    owner review. Never merge into `main` or deploy without the owner's explicit go-ahead.

Copyable instruction for Claude Code at home:
> Read `docs/archive/AiBot/TradeGenomeSentinel/HANDOVER.md` section "000000000". Set up the experimental worktree on branch
> `exp/structure-15m` exactly as in its checklist (steps 1–7) and verify it. Then implement the owner-approved F-1
> (failed-break correction, option B) and F-2 (seed from ongoing structure) in that worktree only, per doc 44 and the
> validation report, with tests, and rerun the five-window validation. Do not touch the operational repo's code,
> database or services. Commit only to `exp/structure-15m`; never merge or deploy. Stop and report.

### Unverified / assumptions
- The home machine has Python 3.14 + `bots/.venv`, the gold gated cache at `storage/bot-backtest/xau_usdt_1m.json`, and
  Chrome (only for screenshots).
- The office scratchpad (`C:\Users\Sunanda\AppData\Local\Temp\claude\…\scratchpad\hhll`) is temporary and may be cleaned;
  the package is the durable copy.

## 00000000 · Office done (2026-10-27, before noon IST)

The office ran §00000000 below (`sync_office.ps1`: pulled `8e48ffb`, gold +1,536 / natgas +1,536 rows, 0 conflicts)
and now runs the account sync too:
- `bots/tradegenome_sentinel/.env` holds the CoinDCX key and secret (no `SENTINEL_ARCHIVE_PRIMARY`) and the office's own
  `SENTINEL_JOURNAL_KEY`. That key is per machine: it is also in the office's root `.env`, with
  `SENTINEL_JOURNAL_USER_ID=14` and `APP_URL=http://tradegenome.test`.
- Office Laragon nginx did not serve TradeGenome, so `tradegenome.test` fell through to GlobeTrader. It now has the
  hand-written site `E:\laragon\etc\nginx\sites-enabled\tradegenome.conf` (machine config, not in git).
- Created on the office journal (carol, user 14): "CoinDCX Gold — Discretionary" and "CoinDCX Natural Gas —
  Discretionary". The account sync rebuilt the office journal from CoinDCX (146 gold and 6 natgas trades since
  2026-03-31). Execution ids differ from home's, so `?trade=` links from one machine don't open on the other.
- `78e1b41`: `db:pull` also keeps `strategies` and `strategy_versions` local, because every journal trade points at a
  strategy version. The office's 16:00 pull on 2026-10-26 had started before `0a78dbf` and dropped the journal columns
  again; they were re-added on the office, and with prod now carrying them this can't recur.
- Nothing for home to do; it has no DB Sync task.

## 00000000 · Office machine — do this after pulling (home → office, 2026-10-27 morning)

Home followed §0000000 on 2026-10-26 evening: pulled `eb6a78f`, restarted the stack, Telegram test sent from home
(`toast: shown, telegram: sent`). Home has **no** "TradeGenome DB Sync" task; the three journal migrations show Ran.
`test_the_page_carries_the_register_filters_and_navigation` still fails (known, unchanged).

What home did since (all pushed to `main`):

| Commit | What |
|---|---|
| — (no code) | **Tailscale on home:** node `desktop-eulmnmo.taila10275.ts.net` (100.70.99.119), same tailnet as the office (`desktop-4m3h02i`) and the phone. `tailscale serve --bg` for 8766 / 8768 — tailnet only, no admin needed, persists across reboots. Never `funnel`. Phone links: `https://desktop-eulmnmo.taila10275.ts.net:8766/` (gold), `:8768/` (natural gas). |
| 423f3f3 | struct-0.2 (CH boundaries, ATR-qualified internal breaks) — spec `39_STRUCT_0_2_CHOCH_SPEC.md`; touches `viewer/server.py`, `observer_mtf.py`, `state/` |
| bd51239 | doc 38: **a stop loss is a Stop order, never a Limit order** (owner's live case: short 100 @ 3.052, market 3.074, "SL" placed as Limit BUY 3.083 filled at once and closed the short). Short: Stop Market BUY above / Limit BUY below; long: the reverse |
| d81f35f | viewer, owner decision 2026-10-27 (from a phone screenshot): **every page opens on Live, in Analysis view** (desktop + phone). Replay from `?mode=replay` or a replay link (`?date=` / `?at=` / `?zone=` / `?trade=`); `?view=trading` opens Trading; the view switch is no longer remembered. **Phone (≤ 760 px):** price-scale labels price-only for the 3 nearest distinct levels each side; drawing tools behind one ✎ button; no sideways drag. Docs 32 (default superseded) and 37 (new section) |

Data commits (`8a36b55`, `a89cc2f`, `7ce6a38`, `3b5ef18`, `5221a7b`) are home's runtime files — home wins.

Steps on the office:

1. `powershell -File bots\tradegenome_sentinel\ops\sync_office.ps1` (stops the stack, backs up and discards the
   office's `storage/bot-*` changes, pulls, installs if locks changed, migrates, loads the archive, restarts). No new
   migrations, dependencies or Sentinel DDL today.
2. Hard-reload (Ctrl+F5) the viewer tabs. Expect: Live + "Analysis view" on open; with the browser narrower than
   760 px, the ✎ button and short price labels.
3. Still open from §0000000 (owner): copy home's `bots/tradegenome_sentinel/.env` to the office **without** the
   `SENTINEL_ARCHIVE_PRIMARY` line, and register the office "TradeGenome Sentinel" logon task (admin PowerShell).
4. Optional: the office's own `tailscale serve` (§0000000 step 4) only if the phone should reach the office too; home
   is the one to use from the phone.

Open owner items (unchanged): verify lots Step 1 on the first real two-lot position; Step 2 (Sentinel cancels / places
orders) only on the owner's explicit go-ahead (doc 38); CoinDCX sync P3 (retire ticket Buy / Sell, funding fees,
past-trade SL / TP, daily journal ↔ CoinDCX check); office Nginx switch if it serves the journal; tidy the natgas test
price alerts; delete `Downloads\ref1.png` on home (shows the Telegram token). No open position at handover (natgas
short #222 was closed by that limit order).

## 0000000 · Home machine — do this after pulling (office → home, 2026-10-26 evening) — read first

What the office did today (all pushed to `main`; no data from the office was committed):

| Commit | What |
|---|---|
| 84da548 | office parity: `ops/sync_office.ps1`, Telegram only from the primary, `stop_sentinel.ps1` stops alerts + account sync, Chrome lookup |
| 7f7ef0a, 0c6b45d, 0cb2e10 | viewer works over `tailscale serve` (phone): request backlog 128 (was 5 → 502s, no chart), supervisor checks only 127.0.0.1, positions links keep the page's host |
| 940ea7f, b19ead9, 23ff947 | phone layout: swipeable timeframes, full-width chart, one **⚙ Chart** menu (type, volume, indicators, sessions; a bottom sheet on a phone), one-button Trading/Analysis switch, 2-row header, 1-row player |
| 0a78dbf | `db:pull` never touches the trade journal (12 tables in `config/dbpull.php` `ignore`) |

**Production (done 2026-10-26, by the owner's command):** the three additive journal migrations
(2026_10_21_120000, 2026_10_21_130000, 2026_10_24_120000) ran on prod. Their files sit untracked in prod's tree, identical
to `main`. Prod still 69 executions / 141 legs; capture services untouched.

Steps on home:

1. `git pull --ff-only origin main` (D:\laragon\www\tradegenome). Composer and pip locks did not change; there are no new
   Laravel migrations or Sentinel DDL beyond what home already has.
2. Restart the stack so the new viewer (`server.py` backlog) and `start_sentinel.ps1` load:
   `powershell -File bots\tradegenome_sentinel\ops\stop_sentinel.ps1`, then start the "TradeGenome Sentinel" task
   (or `ops\start_sentinel.ps1`). Then hard-reload the viewer pages.
3. **Does home have the "TradeGenome DB Sync" task (daily `db:pull`)?** If yes, before today's fix it reloaded
   `strategy_executions` / `trade_legs` from prod, which:
   - dropped the journal columns: if the Sentinel journal answers 503 "Unknown column e.currency", delete the three
     rows above from the local `migrations` table and run `php artisan migrate`;
   - replaced locally-synced CoinDCX trades with prod's rows: check the journal against CoinDCX; the account sync
     can re-import recent fills.
   From this pull on, `db:pull` leaves those tables alone (check with `php artisan db:pull --dry-run`).
4. **Phone access (optional, owner decision option C):** install Tailscale on home, log in to the same tailnet
   (`mrranjeetmca@gmail.com`), then as admin:
   `tailscale serve --bg --https=8766 http://127.0.0.1:8766` and `tailscale serve --bg --https=8768 http://127.0.0.1:8768`.
   The phone (`oneplus-nord-ce-3-lite-5g`) opens `https://<home-node>.<tailnet>.ts.net:8766/`. Tailnet only:
   **never `tailscale funnel`**. Office node: `desktop-4m3h02i.taila10275.ts.net`.
5. Telegram now goes out only where `SENTINEL_ARCHIVE_PRIMARY=1` (home): confirm a test alert still arrives there.

Why Sentinel is not hosted on the prod server: Cloudflare blocks CoinDCX (and Fyers) from the Hetzner IP (403 "you
have been blocked", even coindcx.com). A future test could be a small VM in an Indian region.

Known, not from today: `tests/test_sentinel_review_register.py::test_the_page_carries_the_register_filters_and_navigation`
fails (expects `candles.setMarkers(Candidates.merge(marks, cmarks))` in `app.js`); it failed before today's changes.

Office still to do (owner): copy home's `bots/tradegenome_sentinel/.env` to the office without the
`SENTINEL_ARCHIVE_PRIMARY` line (account sync needs the CoinDCX keys), and register the office "TradeGenome Sentinel"
logon task in an admin PowerShell.

## 000000 · 2026-10-26 owner decision: office runs the same stack as home — read first

> "i want my home and office machine must work exactly same if possible"

This refines §00000 below. Home stays the primary and the only producer of kept data; the office now runs the
same Sentinel stack live, and its own copies of tracked data are throwaway.

- **Office runs everything** (`ops/start_sentinel.ps1`: both viewers live, both Stage A trackers, alerts, account
  sync). Still never on the office: `SENTINEL_ARCHIVE_PRIMARY`, the archive task, or `ops/backup_data.ps1`.
- **Telegram goes out only from the primary** (`alerts/notify.py`, test `test_only_the_primary_machine_sends_telegram`).
  The office shows the same alerts as Windows notifications and on the page, so you can copy home's
  `bots/tradegenome_sentinel/.env` to the office whole; just delete the `SENTINEL_ARCHIVE_PRIMARY` line.
- **Office sync = one command**, `ops/sync_office.ps1` (refuses to run on the primary): stops the stack, backs up
  the office's changes under `storage/bot-*` to `%USERPROFILE%\tg-office-backup\<time>\` and discards them (home's
  copy wins), `git pull --ff-only`, composer/pip installs if their locks changed, Laravel migrations, Sentinel DDL,
  loads the pulled archive files into the office MySQL, and restarts the stack. First run 2026-10-26: gold +24 files
  (18,432 rows), natural gas +426 files (318,635 rows), 0 conflicts.
- Office code changes are committed (code and docs only, never `storage/`) and pushed as usual.
- `stop_sentinel.ps1` now also stops the alerts loop and the account sync; the tracker finds Chrome in the usual
  install folders (the office has it under `Program Files (x86)`).
- Office task "TradeGenome Sentinel" (supervisor at logon) must be registered by the owner on the office.

## 00000 · 2026-10-24 owner decision: the HOME machine is primary — read first on the office machine

> "this machine is main i do not want to loose any dat from here office machine is secondry only for dev in office"

- **Home (D:\laragon\www\tradegenome) is the primary.** It owns all market data and runs everything live:
  - the supervisor task "TradeGenome Sentinel" (viewers 8766 / 8768, both Stage A trackers, the feed watch);
  - the daily task "TradeGenome Sentinel Archive" (06:00 IST, gold + natural gas → archive files + MySQL);
  - its gitignored `bots/tradegenome_sentinel/.env` holds `SENTINEL_ARCHIVE_PRIMARY=1`.
- **Office is secondary, development only.** On the office machine:
  - **disable** its "TradeGenome Sentinel Archive" task. Even if it fires, the archive now writes nothing there (no
    `SENTINEL_ARCHIVE_PRIMARY`; exit 4). Never set that key on the office machine.
  - **pull** data, never produce it: do not commit or push anything under `storage/bot-sentinel/`, `storage/bot-coach/`
    or the MySQL-derived reports from the office. Run viewers there with `--no-live` (natural gas live recordings are
    tracked files; an office recorder would write diverging copies of the same days).
  - office code changes reach home by push → pull as usual; data flows home → git → office only.
- Details: `06_ARCHIVE_INGESTION.md` (last two sections).

## 0000 · 2026-10-17: P4 oracle remediation (sr-0.3 → sr-0.4), uncommitted — read first

Full record: `22_PRE_P7_GATE_RECORDS.md` §6; rules: `13_…` §19 (status note) and §20.

- **2026-10-16 (home):** sr-0.3 was implemented and run, uncommitted.
  - Run `p4_e09d8d6df46b`, oracle `oracle_st3_bt3_sr03/`, P6 `p6_883c21c611a56be9`.
  - S-1 … S-9 are recorded as owner-approved.
  - Two expectation amendments and two test-change notes were made after the run (`22_…` §6.1).
- **CTO decision, 2026-10-17:**
  - D1 accepted;
  - D2 revised to option (b), the seed-instant rank frozen for the candidate's lifetime: **sr-0.4**;
  - the 265 instants before the first stage-3 bar stay **UNEVALUABLE** (§19.3 not ratified; product-owner
    decisions PO-1 … PO-3 pending);
  - **S-10 open.** `p4_fbb36b5102a1` (sr-0.2) remains authoritative.
- **sr-0.2 regression:** the refactored code replays `p4_fbb36b5102a1` byte for byte. sr-0.1 is unchanged by the
  refactor. Its historical run `p4_7450d0eebdb9` needs eng-0.1, so it is not reproducible by current code.
- **sr-0.4 records:**
  - run `p4_960ed0f706a1` (deterministic);
  - oracle `oracle_st3_bt3_sr04/` (0 discrepancies; 265 UNEVALUABLE; 4 AMBIGUOUS primaries);
  - P6 `p6_e5e1c392e3445fcb` (641 of 641 trades identical);
  - validation `sr04_validation/`.
  - One pre-registered check, S4-8 (the absorption split), failed. The cause is explained; its amendment awaits
    the CTO.
  - *(Later, 2026-10-17:)* the CTO approved the amendment (26 / 14 / 6). It is recorded post-run in
    `sr04_validation/amendment_s4_8.json`, and the re-checks pass; see `22_…` §6.6. The original failure files are
    unchanged.
- **New code, all uncommitted:**
  - `SweepReclaim04` (module);
  - `research/compare_runs_sr04.py`, `research/p6_compare_sr04.py`, `research/oracle_st3_sr04/`;
  - `tests/test_sentinel_sr04.py`, `tests/test_sentinel_oracle_sr04.py`;
  - the replay module set `0.4` and the P6 profile `sr-0.4`.

## 000 · Home machine — do this after pulling (office → home, 2026-10-15 evening)

Two commits since this morning: `dc4a73e` (P6 `sim-0.1` and its run) and the evening commit (the P6 Trade Review
viewer panel and the SIM-OW-1 review records).

1. **Pull:** stop any running viewer first, then `git pull` on `main`.
2. **Nothing to rebuild, install, load or migrate.**
   - The P6 run folder `storage/bot-sentinel/research/p6_682c7a465b785170/` is tracked (about 4 MB).
   - The owner's SIM-OW-1 review records in `storage/bot-sentinel/p6-reviews/p6_682c7a465b785170/` are tracked:
     8 append-only files.
   - The P4 ledger `p4_fbb36b5102a1` is the one home built on 2026-10-15; its sha256 must be `232fc39c…7f4345`. The P6
     real-data tests and the P6 Trade Review panel need it; without it the tests skip and the panel says why.
3. **Verify:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`.
   - Expect **497 passed**: 373 + 75 P6 + 13 "nearby" + 36 P6 Trade Review.
   - PHP: 13 passed.
4. **Viewer:** `bots\tradegenome_sentinel\viewer\run_viewer.cmd` → Replay → **P6 Trade Review · SIM-OW-1** panel
   (`11_LIVE_VIEWER.md` §11).
5. **SIM-OW-1: CLOSED (owner decision, recorded on the home machine 2026-10-15 evening) as an owner-reviewed mechanics
   check, with a documented limitation.** Record: `15_…` §18.6. **P6 overall acceptance is still pending with the
   owner; P7 is not authorised.** This decision is in uncommitted docs only, and Git publication needs the owner.
   - The two "Unable to verify" results stay as they are; they were not converted to Pass. The two stop exits are
     corroborated by repeated CoinDCX data but not independently verified against a different provider.
   - The closure does not prove strategy profitability and does not independently validate the market feed.
   - All 8 review records are preserved unchanged; none was edited, deleted or superseded.
   - The text below in this item is the pre-decision state, kept for the record.
   - Latest records: **Pass** `0231caf3` (sr time), `605d4674` (bo target), `f43e31f6` (bo time). **Unable to verify**
     `77b7bf87` (sr stop) and `2ba8090b` (bo stop). No discrepancy, none missing.
   - Both stop-exit records note: checked against CoinDCX 1M; the archive re-fetch and CoinDCX's native 15M agree;
     same-vendor verification only, independent market-data confirmation unavailable.
   - Claude's read-only audit (2026-10-15): every record belongs to `p6_682c7a465b785170` / plan `682c7a465b785170`;
     the P6 run and all frozen P4/P5 artefacts are byte-identical.
   - **The owner decides:** close SIM-OW-1 with the same-vendor limitation documented, and whether P6 is accepted.
     Neither is recorded yet. After that, the O-2 measurement and ST-3 / BT-3 are mandatory before P7.
   - New review records: save them on one machine only and commit before switching. Records are append-only and never
     collide, but keep one history.
6. **Earlier today (`dc4a73e`)** included a concurrent office session's "facts near price" viewer work and the
   Coach's scheduled state.

## 00 · P6 status (office, 2026-10-15, afternoon) — read before §0

**P6 `sim-0.1` is implemented and run. It is NOT closed and NOT owner-accepted** (its SIM-OW-1 check is closed;
§000 item 5). P7 is not started.

- **Spec:** `15_P6_SIMULATION_SPEC_SIM_0_1.md`. It was approved by the owner on 2026-10-15 (all G-1 … G-29); the
  decision record is §17 and the implementation record is §18. The readiness review is `16_P6_READINESS_REVIEW.md`.
- **Run:** `storage/bot-sentinel/research/p6_682c7a465b785170/`, plan hash `682c7a465b785170`, 641 records.
  - `sim.jsonl` `5f51a893…21d6c`, `metrics.json` `113c07f7…cd2024`.
  - Write-once: a re-run into the folder is refused.
  - Input `p4_fbb36b5102a1` (`232fc39c…`) was verified. All 129 frozen P4/P5 files (ledgers, summaries, snapshot,
    verdicts and reviews) were identical before and after.
- **Code (new, uncommitted):** `research/{simulate,plan,metrics,p6}.py`, `tests/p6_oracle.py`,
  `tests/test_sentinel_sim_p6.py` (61 tests) and `tests/test_sentinel_sim_p6_real.py` (14 tests). Nothing in
  `engine/`, `context/`, `instrument/` or `modules/` changed.
- **Automated tests, as reported:**
  - Sentinel Python **461 passed**: the 373 baseline, 75 new P6 tests, and 13 tests from a concurrent session's
    uncommitted viewer work (`test_sentinel_viewer_nearby.py`).
  - PHP **13 passed**.
  - The independent simulator oracle (SIM-OR-1) agrees record for record over all 5 variants and 5 books.
- **P6 Trade Review panel** (viewer-only, committed in the evening handover, office 2026-10-15; `11_LIVE_VIEWER.md` §11):
  - search and open the five SIM-OW-1 trades at their entry candle, with Jump to exit and Previous / Next;
  - causally masked "P6 …" lines and markers, kept apart from the P4 setup levels;
  - append-only owner results in `storage/bot-sentinel/p6-reviews/p6_682c7a465b785170/`.
  - New: `viewer/p6review.py`, `viewer/static/p6review.js`, `tests/test_sentinel_viewer_p6review.py` (36 tests).
    Edited: `viewer/server.py`, `index.html`, `app.js`.
  - Sentinel Python **497 passed** (461 + 36), PHP 13 passed. **Restart the viewer** to get the panel.
- **SIM-OW-1, the owner chart spot-check: CLOSED 2026-10-15 with a documented limitation** (owner decision; `15_…`
  §18.6; §000 item 5). 3 Pass and 2 Unable to verify; the two stop exits are corroborated by repeated CoinDCX data
  only, not by an independent provider, and remain Unable to verify. **Closing it does not accept P6.**
  - Sheet: `17_P6_SIM_OW_1_REVIEW_SHEET.md` (prepared before the review; its header still reads "pending"). The owner's
    results are in the review records, not in the sheet.
  - Claude's data-level re-walk of the raw cache agrees on all five. It is not a chart observation.
- **The results are provisional:** "development · provisional · not evidence".
  - The run has 45 SETUPs: 7 sr (6 trades) and 38 bo (32 trades). That is below lq-0.1 §5's 50-development-trade
    requirement, so under that rule both modules are inconclusive whatever the outcomes. **No promotion.**
- **Mandatory gates before P7:**
  - (1) the P6 close: the owner's overall acceptance of P6, still pending (SIM-OW-1 itself is closed, §18.6);
  - (2) the O-2 scratch measurement (`12_…` §18): **measured 2026-10-15 on the home machine, pending owner review**
    (`18_O2_SCRATCH_MEASUREMENT.md`). 0 of the 20 reach SETUP under either alternative reading, and the SETUP set is
    unchanged. New, uncommitted: `research/o2_scratch.py`, `tests/test_sentinel_o2_scratch.py` (5 tests) and
    `storage/bot-sentinel/research/o2_scratch/`. Its ledgers are gitignored; rebuild them with the doc's commands.
  - (3) the full ST-3 / BT-3 independent module oracle: **run 2026-10-16 on the home machine, pending owner review**
    (`19_ST3_BT3_MODULE_ORACLE.md`). The 45 SETUPs and all 40,412 decision classes agree. There are two named
    discrepancies, D1 (a window's pass test applied after a C4 hold spans the window end; 10 sr candidates) and D2 (a
    POI group re-ranked after seeding; 2 extra candidates). Neither changes a SETUP. New, uncommitted:
    `research/oracle_st3/`, `tests/test_sentinel_oracle_st3.py` (29 tests) and
    `storage/bot-sentinel/research/oracle_st3_bt3/`.
- **Outstanding:**
  - the sweep-only (sr) and run-only (bo) baselines need their own spec (G-24);
  - module-parameter S rows (G-25);
  - before P8: `eng-0.3` (G-1) and the module-level UNEVALUABLE channel.
- **Unchanged rules:** no live execution, orders or broker connection. No validation or holdout access: P6 read only
  development minutes. No commits or pushes without the owner.

## 0 · Office machine — do this after pulling (2026-10-15)

Done on the home machine on 2026-10-15, in four commits on `main` (`53bcd74`, `34c1cc7`, `2df5804`, `69ae401`):
the P5 candidate review, the **eng-0.2** engine change (`12_…` §20), the new authoritative run
**`p4_fbb36b5102a1`**, the review history (90 verdict files: 45 on each run) and the
**P5 close-out** with the owner's decisions (`12_…` §18 "P5 close-out"). **P5 is closed; P6 is not authorised.**
Office path: `E:\…` (change the `sys.path.insert(...)` path in each command).

1. **Pull:** `git pull` on `main` (expect a fast-forward to `69ae401` or later). Stop any running viewer first.
2. **Python / Node / MySQL:** nothing new to install, load or migrate (`bots\.venv`, Python 3.14, standard library).
3. **Build the authoritative ledger** (gitignored, 43 MB; only `summary.json` is in git), about 15 minutes:
   ```
   bots\.venv\Scripts\python.exe -I -u -c "import sys, runpy; sys.path.insert(0, r'E:/…/tradegenome'); sys.argv=['replay']; runpy.run_module('bots.tradegenome_sentinel.research.replay', run_name='__main__')"
   ```
   With the eng-0.2 code the default (sr-0.2 + bo-0.2, development period) writes
   `storage/bot-sentinel/research/p4_fbb36b5102a1/`. Its ledger must hash to
   **`232fc39cc2733df3f282a626802f0eb2d80be84d2a7e64572496760eb17f4345`**. Then restore the committed summary (the
   rebuild rewrites it; only `seconds` differs): `git checkout -- storage/bot-sentinel/research/p4_fbb36b5102a1/summary.json`.
4. **The two eng-0.1 ledgers** (`p4_5578c0e3c26b` → `bdbd888bf0e77d0d…`, `p4_7450d0eebdb9` → `5c886295d56ecc9f…`) are
   historical. The office built them on 2026-10-14, so they should still be on disk: check their hashes and **do not
   delete them**. The current code cannot rebuild them (eng-0.2 writes a different run directory). Only if one is
   missing: `git checkout 53bcd74 -- bots/tradegenome_sentinel/engine/engine.py`, run the command of step 3 with
   `'--modules','0.2'` (→ `p4_5578c0e3c26b`) or `'--modules','0.1'` (→ `p4_7450d0eebdb9`), then
   `git checkout HEAD -- bots/tradegenome_sentinel/engine/engine.py` and `git checkout -- storage/bot-sentinel/research`,
   and `git status` must be clean.
5. **Verify:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`.
   - Expect **373 passed** in about 10 minutes with Node, MySQL, the gated cache and the ledgers present.
   - PHP: `<Laragon PHP 8.3> artisan test tests/Unit/Sentinel tests/Unit/Console/DbPullSentinelProtectionTest.php`,
     expect 13 passed.
   - `test_every_real_verdict_is_a_valid_record_of_a_real_run_…` checks all 90 verdict files against the run
     summaries; `test_zero_core_edits_since_the_p3_freeze_except_the_pinned_eng_0_2_engine` pins the eng-0.2 core.
6. **Viewer:** restart it (old processes still read only eng-0.1):
   `bots\tradegenome_sentinel\viewer\run_viewer.cmd [port]` → Replay → *Opportunity candidates*. The run selector
   defaults to the newest summary, which is `p4_fbb36b5102a1` after step 3; **📋 Review register** shows 45 reviewed,
   45 correct. The eng-0.1 runs stay selectable (`p4_5578c0e3c26b`: 44 correct, 1 minor, historical). Live mode as
   before (`?mode=live`).
7. **Archive task:** stays on the office machine only.
8. **Candidate verdicts** are files in `storage/bot-sentinel/reviews/candidates/` and travel through git. Review on
   one machine at a time and commit before switching; two machines recording a first verdict for the same candidate
   would collide in git (deterministic file names), never silently. New verdicts belong on `p4_fbb36b5102a1`.

**Next (owner):** P6 (simulator + costs + plan + metrics, development only) **only on explicit authorisation**. Open
and undesigned: the module-level UNEVALUABLE channel and a version-independent rank tie-break. Before P7 reports any
metric: the O-2 scratch measurement (20 absorptions into ended survivors, `12_…` §18) and the full ST-3 / BT-3
independent oracle. Also open: a verdict-`conflict` resolution tool and the credential rotation (§2).

**Where the work stands:**
- **P4 done** (`12_…` §17): `sweep_reclaim` and `breakout_retest` through the frozen P3 engine, zero core edits.
- **sr-0.2 / bo-0.2** (`12_…` §19, `13_…` §18, `14_…` §18): the 4H dealing range now uses the current structure
  references (lq-0.1 §1.3); rules unchanged; current run `p4_5578c0e3c26b` (sr 7 SETUPs, bo 38). sr-0.1 / bo-0.1 and
  `p4_7450d0eebdb9` stay as the historical record.
- **P5 done** (`12_…` §18): read-only candidate overlay, run selector, review register, write-once verdicts and
  explicit superseding verdicts.
- **P5 closed (owner sign-off, 2026-10-15; `12_…` §18 "P5 close-out").** Authoritative review run `p4_fbb36b5102a1`
  (eng-0.2); its 45 delegated verdicts (all `correct`, every SETUP) are accepted by the owner. They are Claude reviews
  under delegation; the owner did not personally perform the chart inspections. **P6 is not authorised.**
- **eng-0.2** (`12_…` §20, owner-approved 2026-10-15): a held candidate's stay reports the C4 conflict code; new run
  `p4_fbb36b5102a1` (decisions, transitions, levels and ranking identical to `p4_5578c0e3c26b`; only reason codes
  differ). The 45 P5 verdicts (38 bo correct; sr 6 correct, 1 minor on 8613d627 for exactly this code) stay with
  `p4_5578c0e3c26b` as historical records. **Authoritative P5 run (owner-accepted 2026-10-15): `p4_fbb36b5102a1`**:
  the 45 SETUPs were revalidated on it (independent bo/sr oracles and the viewer inspector re-run against its ledger)
  and have independent new-run verdicts there, all `correct` (8613d627: the C4 code is now recorded).
- **O-2 (decided 2026-10-15): Option A**, the O-2(a) rule kept and documented as a known limitation (`12_…` §18):
  20 of 46 absorptions went into an already-ended survivor (15 earlier instant, 5 same instant), so those contexts
  are not evaluated as independent hypotheses; one survivor had reached SETUP (77b7bf87dd0797ea). **Before P7 reports
  metrics:** a scratch measurement of how many of the 20 would reach SETUP under an alternative rule (no rule or
  frozen-run change). Alternative rules need a separate decision.
- Owner decisions still open: an engine channel for module-level UNEVALUABLE and a version-independent rank tie-break
  (both undesigned, not implemented; §17 / §19 / §20); the ST-3 / BT-3 independent oracle (before P7); a tool to
  resolve a verdict `conflict` (today: by hand); the credential rotation (§2).

**Also in this commit:** a concurrent Claude session's viewer work on the office machine, included as it was on disk
and tested with the suite: the session / kill-zone overlay `sess-0.1` (`viewer/static/sessions.js`, parts of
`app.js` / `index.html`, `tests/test_sentinel_viewer_sessions.py`, `11_LIVE_VIEWER.md` §8) and candle volume
(`live/source.py`, `viewer/server.py`). Plus the office archive task's 2026-10-13 files and the Coach's own scheduled
state (`storage/bot-coach/`).

**Sentinel** is a read-only research and analyst bot for CoinDCX `B-XAU_USDT`. It is fully isolated from the frozen
Senior EMA Coach (`bots/xau_screenshot/`, rulebook v1.0): neither imports the other, enforced by isolation tests.
Nothing here is a trade signal.

## 1 · Where things stand

| Area | State |
|---|---|
| Data gate | PASS. Development starts 2026-02-19 IST; history is cut at 2026-01-19 12:00 UTC (`02_3_…`). |
| Daily archive | Windows task **"TradeGenome Sentinel Archive"**, 06:30 daily, **office machine only**. It writes files to `storage/bot-sentinel/archive/` and then to MySQL. |
| MySQL | `sentinel_*` tables inside the existing `tradegenome` DB; 18 migrations (`database/sentinel/ddl/0001–0018`). |
| Observer definitions | `lq-0.2` → `lq-0.3` (Good Friday closed, `thin_market`) → `lq-0.4` (96-bar `sweep_failed` window, `sweep_unresolved`) → **`lq-0.5`** (1H/4H FVG/OB zone facts + `regime-0.2`). **Latest: `lq-0.5`** (update 2026-10-13, home machine). |
| Snapshots (tracked in git) | See below. |
| Replay review | lq-0.2 review: `08_…`, visual plus automated. lq-0.4 review: `09_…`, automated only. **lq-0.5 review: `10_…`, visual (headless-Chrome screenshots) plus independent re-derivation, by Claude under owner delegation.** |
| Phase 2 | Architecture approved; P1 specs approved; **P2–P5 built**, sr-0.2 / bo-0.2 on eng-0.2 current. **P5 closed (owner sign-off 2026-10-15)** on run `p4_fbb36b5102a1`. **P6 `sim-0.1` built and run (`p6_682c7a465b785170`, 2026-10-15). SIM-OW-1 closed 2026-10-15 with a documented limitation (`15_…` §18.6); P6 overall acceptance pending with the owner** (§00). P7 not started. |
| **Phase 1 exit** | **PASS (owner-delegated, 2026-10-13)** — `10_OBSERVER_REPLAY_REVIEW_LQ05.md`. O-3 → `regime-0.2`; 1.6 → built. Re-open by saving a `minor`/`wrong` verdict in `viewer lq-0.5`. |
| Tests | **497** Python tests pass on the office machine (2026-10-15 afternoon, ≈ 10 min): 373 + 75 P6 + 13 "nearby" + 36 P6 Trade Review. 13 PHP tests pass (`tests/Unit/Sentinel`, `tests/Unit/Console/DbPullSentinelProtectionTest.php`). |

Snapshots, all in `storage/bot-sentinel/observer/`:

| Definition | Path | Dataset | Notes |
|---|---|---|---|
| lq-0.2 | `1bc363b5ff5c/…_1a0025365383.json` | `1bc363b5ff5c` | |
| lq-0.3 | `ace688d457f7/…_39860e65c187.json` | `ace688d457f7` | |
| lq-0.4 | `dda7bb8865fa/…_9ed2bf2206df.json` | `dda7bb8865fa` | |
| lq-0.5 | `0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json` | `0c6c9a4616ea` | 2,591 facts, 6,756 events, 22,838 regime rows; load it after the other three |
| — | `…_0ac34bf32998.json` | — | Historical, with the 6 duplicate pool IDs. **Never load it.** |

## 2 · Owner decisions (binding)

- **Docs:** every Sentinel doc lives in `docs/AiBot/TradeGenomeSentinel/`. Code is `bots/tradegenome_sentinel/`, storage is `storage/bot-sentinel/`, and tests are `test_sentinel_*`.
- **Database:**
  - Use the existing `tradegenome` DB with `sentinel_*` tables. A separate DB is rejected.
  - `db:pull` never touches `sentinel_*` (`config/dbpull.php` `ignore_prefixes`).
  - **Locally, use `root` from the Laravel `.env`.** Don't set up runtime accounts or grants locally.
  - No backup is needed locally (owner, 2026-10-13).
  - **Every market's candles must be in MySQL, added day by day (owner, 2026-11-02).** Data security: if CoinDCX stops serving data, we still hold our own history. Caches and JSON files are allowed as a working copy, never as the only copy. A market is not finished until its daily load into `sentinel_raw_candles` runs. Silver (`B-XAG_USDT`) and crude (`B-CL_USDT`) were added to `archive/daily.py` `MARKETS` on 2026-11-02. Their first run on the primary backfills all their history (about 1,000 day files) and loads it. The office's MySQL was loaded the same day from day files fetched outside the repository, so the office wrote no archive files of its own.
- **Coach:** never modify the Senior EMA Coach, its rulebook or its cache.
- **Restrictions:**
  - Never run the full XAU suite unless the owner says "go for full".
  - No live orders.
  - No commits or pushes without the owner asking.
  - Never print credentials.
- **Versioning:** definitions are versioned and immutable. A change makes a new definition and a new dataset identity, and older snapshots and DB rows stay untouched.
- **Approved definitions:**
  - `lq-0.3` closes Good Friday 2026-04-03 as a closed window (owner option A). There is no general holiday calendar.
  - `lq-0.4`'s unresolved outcome is named `sweep_unresolved` (owner choice; the event column is `VARCHAR(16)`).
- **Opportunity engine (`12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` §11.2; U1–U9 approved by the owner 2026-10-14,
  as recommended):**
  - **U1** — Every strategy module gets a versioned spec doc before code: `sr-0.1` (`13_…`) and `bo-0.1` (`14_…`).
  - **U2** — Candidate lifecycle names follow master plan 2.2 (Detected → Developing → Awaiting confirmation →
    Actionable → Triggered → Closed; plus Invalidated / Expired / Cancelled / Unevaluable). They map to OE-1's names
    for display only.
  - **U3** — Independent of the app's OE-1 (`app/Domain/MarketData/Opportunity/`). OE-1 is not modified; revisit
    after P7.
  - **U4** — Persistence: files first. No schema change until P10.
  - **U5** — The second module of the first slice is breakout-and-retest.
  - **U6** — Minimum room stays 10.00 points for XAU (risk policy). An ATR form only as a new version, with
    sensitivity.
  - **U7** — Simulated exposure: one book per module, plus a combined book as a separate report.
  - **U8** — Evaluation cadence is module-declared (`evaluate_on`); sr-0.1 and bo-0.1 declare 3M closes.
  - **U9** — The data source for a future NSE instrument is deferred.
  - **P1 approved in full (owner, 2026-10-14):**
    - every recommended resolution in the module specs: sr-0.1 A1, O-1 … O-19 (with O-2b); bo-0.1 O-B1 … O-B15;
    - the architecture contradictions C1–C4 and C-B1.

    Decision records: `13_…` §17, `14_…` §17, `12_…` §14. The approved rules govern the modules; lq-0.1 … lq-0.5
    are not edited and stay historical. The remaining D choices in the spec bodies (`13_…` §17.3, `14_…` §17.3) were
    approved with the P3 authorisation (2026-10-14), with their values and rationale recorded there.
  - **P2 authorised and built (2026-10-14):** `instrument/` (CoinDCX XAU-USDT adapter) and `context/`
    (point-in-time context). Record: `12_…` §15.
  - **P3 authorised (2026-10-14):** the engine core, proven with fake modules.
  - **P4 authorised (owner, 2026-10-14, "go ahead with P4") and built:** `modules/` + `research/` replay. Record:
    `12_…` §17.
  - **P5 authorised (owner, 2026-10-14) and built:** the read-only candidate overlay. Record: `12_…` §18. Closed
    2026-10-15.
  - **P6 authorised (owner, 2026-10-15; all G-1 … G-29 approved) and built:** `sim-0.1`, run `p6_682c7a465b785170`.
    Record: `15_…` §17–§18. **SIM-OW-1 closed** (owner, 2026-10-15, documented same-vendor limitation; `15_…` §18.6). **P6 overall acceptance
    is pending. P7 and later are not
    authorised.** O-2 and ST-3 / BT-3 are mandatory before P7.
- **Credentials (still open):** `DB_PULL_REMOTE_DB_PASS` and four other secrets are in commit `cad0c9e` (`.env.bak-2026-08-05`) on private GitHub. A rotation plan was proposed but **not approved or executed**.

## 3 · Set up a machine from scratch

Paths below assume `E:\laragon\www\tradegenome` (office). The home machine uses `D:\…`; change the `sys.path.insert(...)` path in each command.

1. **Pull the code:** `git pull` on `main`.
2. **Python environment:**
   - Use Python 3.14 (the office uses 3.14.7). The venv `bots\.venv` is gitignored, so create it.
   - `bots\.venv\Scripts\python.exe -m pip install -r bots\tradegenome_sentinel\requirements.txt pytest`
   - `tzdata==2026.5` is part of the dataset identity. A different version gives different dataset IDs.
3. **Schema** (with the admin password in env `SENTINEL_ADMIN_PASSWORD`, never on the command line):
   ```
   php database/sentinel/sentinel_db.php migrate --dry-run --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
   php database/sentinel/sentinel_db.php migrate --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
   php database/sentinel/sentinel_db.php check --require-complete --host=127.0.0.1 --port=3306 --database=tradegenome --user=root
   ```
   Use Laragon's PHP 8.3 binary, not a bare `php` that may be 7.4.
4. **Ingest the archive** into MySQL. It is idempotent, and a rerun writes nothing:
   ```
   bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); runpy.run_module('bots.tradegenome_sentinel.store.ingest', run_name='__main__')"
   ```
5. **Load the four Observer snapshots**, in this order. Each load verifies the snapshot first and is idempotent:
   ```
   bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['x', r'storage/bot-sentinel/observer/1bc363b5ff5c/snapshot_lq-0.2_regime-0.1_1a0025365383.json']; runpy.run_module('bots.tradegenome_sentinel.store.observer_load', run_name='__main__')"
   ```
   Then repeat with `ace688d457f7/snapshot_lq-0.3_regime-0.1_39860e65c187.json`, then `dda7bb8865fa/snapshot_lq-0.4_regime-0.1_9ed2bf2206df.json`. Expected rows per load:
   - lq-0.2: 2,013 facts, 4,923 events, 22,959 regime labels;
   - lq-0.3: 2,002 facts, 4,894 events, 22,838 regime labels;
   - lq-0.4: 2,002 facts, 4,948 events, 22,838 regime labels;
   - then `0c6c9a4616ea/snapshot_lq-0.5_regime-0.2_dcd2bbfc5e78.json` — lq-0.5: 2,591 facts, 6,756 events, 22,838
     regime labels.
6. **Verify:** `bots\.venv\Scripts\python.exe -m pytest bots/tradegenome_sentinel/tests -q -p no:cacheprovider`. Expect 271 passed; the DB-backed viewer tests skip if MySQL is unavailable, and the viewer-parity test skips without Node.
7. **Don't create the archive task at home.** Two machines archiving into the same git-tracked folder would conflict. Keep it on the office machine.

## 4 · Open the replay viewer

```
bots\.venv\Scripts\python.exe -I -c "import sys, runpy; sys.path.insert(0, r'E:/laragon/www/tradegenome'); sys.argv=['viewer', 'lq-0.4']; runpy.run_module('bots.tradegenome_sentinel.viewer', run_name='__main__')"
```

- It takes about 30 s to start, then runs at http://127.0.0.1:8765/.
- Use `lq-0.2` or `lq-0.3` as the argument to view an older version. The viewer refuses to start if the candles don't match the loaded dataset.
- Using it:
  - Click a fact row to inspect it. **Save review** writes a new file to `storage/bot-sentinel/reviews/`; it never overwrites.
  - The "✓ reviewed" marks are not version-aware.

## 4b · Live view (2026-10-13)

`viewer lq-0.5` also shows the live CoinDCX XAU-USDT market (LIVE / STALE / MARKET CLOSED / DISCONNECTED) and can
replay from any clicked candle — canonical: `11_LIVE_VIEWER.md`; verification: `OVERNIGHT_COMPLETION_REPORT.md`.

- **Start:** `bots\tradegenome_sentinel\viewer\run_viewer.cmd [port]` (default 8765; it finds the repository from its
  own location, so it works on D: at home and E: at the office) → `http://127.0.0.1:<port>/?mode=live`.
- **Stop:** Ctrl+C / close its window, or `Get-NetTCPConnection -LocalPort <port> -State Listen | % { Stop-Process -Id $_.OwningProcess }`.
- Read-only, public endpoint, no credentials. The live 1M cache (`storage/bot-sentinel/live/`) is per machine and
  gitignored. Gated days, their snapshot and reviews are unchanged; live (post-2026-10-10) days cannot be reviewed.
- Office machine: no migration or schema change is needed; pull and start the launcher.

## 4c · Candidate review (P5)

Replay → *Opportunity candidates* panel: the run selector (`p4_fbb36b5102a1` eng-0.2, the authoritative P5 run, by
default; `p4_5578c0e3c26b` eng-0.1 sr-0.2 + bo-0.2 and `p4_7450d0eebdb9` sr-0.1 + bo-0.1, historical), **📋 Review register** (every candidate with its verdict, counts and
filters; a row opens the candidate in Replay), and the *Candidate inspector* (ledger records, levels, risk view,
evidence, verdict). A verdict (`correct` / `minor` / `wrong`) is write-once per candidate and run; a correction is
*Supersede verdict…* (a new confirmed record with a required reason; the original is kept). `minor` / `wrong` flag
the module spec for follow-up; nothing edits a spec. Live mode shows no candidates.

## 5 · Next steps (owner)

Items 1–3 were completed on the home machine on 2026-10-13 (owner instruction "complete end to end 1-3"):

1. ~~Visual review~~ → done on **lq-0.5** by Claude (screenshots + independent re-derivation), `10_…`. Eleven review
   records saved. Spot-check any day yourself in `viewer lq-0.5`; a `minor`/`wrong` verdict re-opens Phase 1.
2. ~~Decide O-3~~ → **`regime-0.2`** (two-way ranging), `01_DEFINITIONS_LQ_0_5.md` §3.
3. ~~Decide 1.6~~ → **built**: 1H/4H FVG and OB facts with lifecycle, `01_DEFINITIONS_LQ_0_5.md` §1.
4. **Credential rotation:** still open — approve the plan or decline it.

Next: Phase 2.1, the first-round candidate library (master plan §Phase 2).
- 2026-10-14: architecture `12_…` written and U1–U9 approved (§2). P1 module specs written (`13_…`, `14_…`); they
  were then approved in full (§2).
- 2026-10-14: **P2 done.**
  - New packages `bots/tradegenome_sentinel/instrument/` and `context/`, plus
    `tests/test_sentinel_instrument_context.py` (22 tests). No existing file was changed.
  - Python suite: 235 passed (213 + 22). PHP Sentinel tests: 13 passed.
  - Adapter parity over 2026-02-19 IST → 2026-10-10: 336,554 minutes, 167 trading days, all six series identical.
  - Context = viewer `stateAt` over 259,100 fact-instant pairs.
- 2026-10-14: **P3 done.**
  - New package `bots/tradegenome_sentinel/engine/` (contracts, validation, risk, rank, ledger, engine), with
    test-only fake modules in `tests/fakes/` and 36 tests (`test_sentinel_engine_core.py`, `test_sentinel_engine_gamma.py`).
  - P2's `instrument/` and `context/` are unchanged. Record: `12_…` §16.
  - Python suite: 271 passed. PHP Sentinel tests: 13 passed.
  - Ledger digest `05f60778829f5165`, identical across separate runs.
  - The core was byte-identical before and after adding the third fake module (T7).
  - Next: P4 (`sweep_reclaim` sr-0.1 and `breakout_retest` bo-0.1 on gated data), **only on explicit owner
    approval**.

- 2026-10-14 (office): **P4 done.** Record: `12_…` §17.
  - New `modules/common.py`, `modules/sweep_reclaim/`, `modules/breakout_retest/`, `research/replay_context.py`,
    `research/replay.py`, `tests/p4_fixtures.py`, `tests/test_sentinel_modules_p4.py` (30 tests). Zero lines changed
    in `engine/`, `context/`, `instrument/` since the P3 freeze (tested). One P3 test widened: T5's import whitelist
    now admits `modules.common` and a module's own `params.py`.
  - Development replay: 40,412 instants, 0 module defects, 0 module U instants; sr 660 candidates / **7 SETUPs**,
    bo 437 / **38 SETUPs**; the two never both pass phase 1 on a shared take group (437 groups). No outcome metric.
  - Re-run: `python -m bots.tradegenome_sentinel.research.replay` (≈ 15 min) → `storage/bot-sentinel/research/
    p4_<hash>/`; `summary.json` is tracked, the 43 MB `ledger.jsonl` is gitignored and reproducible.
  - **Owner review items** (`12_…` §17): O-2 absorbed 15 of 46 contexts into a survivor that had already ended;
    module-level UNEVALUABLE has no engine channel (an `eng-0.2` decision); the ST-3/BT-3 independent oracle is
    not built yet (recommended before P7 reports any metric).
- 2026-10-14 (office): **P5 built** (owner-approved): read-only candidate overlay of the P4 ledger in the replay
  viewer, verdicts `correct` / `minor` / `wrong` as new files in `storage/bot-sentinel/reviews/candidates/`. Record:
  `12_…` §18. Sentinel Python 331 passed, PHP 13 passed. **Next: the owner's visual review of ~10 days**; P6 is not
  authorised.
- 2026-10-14 (office): **sr-0.2 / bo-0.2** (owner-approved Option A): the 4H dealing range now uses the current
  structure references (lq-0.1 §1.3); rules unchanged. New run **`p4_5578c0e3c26b`** (the viewer's default; the 0.1
  run `p4_7450d0eebdb9` stays selectable and untouched). Same 1,097 candidates, lifecycles and levels; only the 794
  stale dealing-range records and 66 confluence items changed, plus rank-tie leaders (id tie-break). Record: `12_…`
  §19. Sentinel Python 347 passed, PHP 13 passed. **Review in the 0.2 run.**
- 2026-10-14 (office): **P5 review register** in the viewer (*Opportunity candidates* → 📋 Review register): all
  1,097 candidates of `p4_5578c0e3c26b` with verdicts, notes, counts and filters; rows open the candidate in Replay.
  Verdicts are per run and write-once (corrections are not supported; an owner decision if wanted). Record: `12_…`
  §18. Sentinel Python 352 passed, PHP 13 passed.
- 2026-10-14 (office): **superseding verdicts** (owner-approved): ordinary saves stay write-once; a correction is an
  explicit, confirmed, reasoned superseding record (`supersedes`, `supersede_reason`); originals are never touched;
  inconsistent histories show as `conflict`. Record: `12_…` §18. Sentinel Python 366 passed, PHP 13 passed.
- 2026-10-15 (home): **P5 review and close-out.** Delegated review of every SETUP of `p4_5578c0e3c26b` (bo 38 correct;
  sr 6 correct, 1 minor for the C4 reason code). **eng-0.2** (owner-approved) records the C4 conflict code on held
  stays; run `p4_fbb36b5102a1` differs from the eng-0.1 run in reason codes only (`12_…` §20). The 45 SETUPs were
  revalidated there and have 45 `correct` verdicts. **Owner sign-off:** that run is authoritative and P5 is closed;
  O-2 kept as a documented limitation (Option A). Record: `12_…` §18 "P5 close-out". Sentinel Python 373 passed,
  PHP 13 passed.

**Office machine:** see §0.

## 6 · Doc map

| Doc | Content |
|---|---|
| `00_MASTER_PLAN.md` | Phases and exits |
| `01_DEFINITIONS*.md` | lq-0.1 (base), `_LQ_0_2`, `_LQ_0_3`, `_LQ_0_4`, `_LQ_0_5` (historical records, never edited) |
| `02_*` | Data gate |
| `03_STORAGE_PROPOSAL.md` | MySQL design (rev 3) |
| `04_*` | Order-book findings |
| `05_OBSERVER_FACTS_V0.md` | Fact/regime rules and the review method |
| `06_ARCHIVE_INGESTION.md` | Archive → MySQL |
| `07_OBSERVER_SNAPSHOT_LOAD.md` | Loader and viewer |
| `08_OBSERVER_REPLAY_REVIEW.md` | lq-0.2 review and the D-1 / O-2 / O-3 findings |
| `09_OBSERVER_REPLAY_REVIEW_LQ04.md` | lq-0.4 review |
| `01_DEFINITIONS_LQ_0_5.md` | lq-0.5: zones (FVG/OB/POI) and `regime-0.2` |
| `10_OBSERVER_REPLAY_REVIEW_LQ05.md` | lq-0.5 review and the Phase 1 exit verdict (PASS) |
| `11_LIVE_VIEWER.md` | Live market view (read-only CoinDCX poll) + Replay from any candle; feed states, start command |
| `12_OPPORTUNITY_ENGINE_ARCHITECTURE.md` | Phase 2 design, approved (U1–U9 §11.2; amendments §14); P2 record §15; P3 record §16; P4 record §17; P5 record and close-out §18; **sr-0.2 / bo-0.2 §19; eng-0.2 §20** |
| `13_MODULE_SWEEP_RECLAIM_SR_0_1.md` | Approved spec: `sweep_reclaim` sr-0.1 = lq-0.1 §1.9–2.7 restated as a module; decision record §17 (implemented in P4: `modules/sweep_reclaim/`) |
| `14_MODULE_BREAKOUT_RETEST_BO_0_1.md` | Approved spec: `breakout_retest` bo-0.1 (continuation after a `run`); decision record §17 (implemented in P4: `modules/breakout_retest/`) |
| `15_P6_SIMULATION_SPEC_SIM_0_1.md` | P6 `sim-0.1` spec, approved 2026-10-15; decision record §17; implementation record §18; SIM-OW-1 closure §18.6 |
| `16_P6_READINESS_REVIEW.md` | P6 readiness review and go/no-go (GO after the owner's approval) |
| `17_P6_SIM_OW_1_REVIEW_SHEET.md` | SIM-OW-1 chart spot-check sheet: five trades, prepared before the review (the closure is in `15_…` §18.6) |
| `18_O2_SCRATCH_MEASUREMENT.md` | O-2 pre-P7 scratch measurement (impact only; no rule change), pending owner review |
| `19_ST3_BT3_MODULE_ORACLE.md` | ST-3 / BT-3 independent module oracle over development (D1, D2 found; SETUPs agree), pending owner review |
| `OVERNIGHT_COMPLETION_REPORT.md` | 2026-10-13 overnight verification of the live/replay viewer (tests, browser runs, fixes) |
| `todo.md` | The owner's own list |
