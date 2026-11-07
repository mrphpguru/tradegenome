# 62 · News Risk Engine — investigation and design (FOR APPROVAL, NO CODE)

Owner, 06/07-11-2026, after the 6 Nov 19:00 IST gold spike (US jobs report) took out a 15M buy: "I want always warn. If
trade open warn multiple time and some red warning", with Forex Factory as the calendar feed, official calendars as
the check, and "Wait for my approval of the architecture before implementation."

Status: **built and live 07-11-2026** (owner: "Ok build it. I want to review yesterday so save that too and from today live").
Decisions taken as recommended: D1 as §9, D2(b) BLS by hand (`news/bls_dates.json`), D3 personal use with Forex Factory
content kept out of git, D4 MySQL via the DDL rule, D5 separate `news` job, D6 tier 2 off, D7 reopen only with a position.
No test week: messages are live from the start. Code `bots/tradegenome_sentinel/news/`, tests `tests/test_sentinel_news.py`,
DDL `database/sentinel/ddl/0020-0029`. **The owner applies the DDL** (§7); until then records wait in `news/pending.jsonl`.

---

## 1 · Forex Factory feed: what was actually fetched (07-11-2026, about 06:20 UTC)

One request per file, from the home machine, User-Agent `TradeGenomeSentinel/0.1 (calendar check)` (honest, no
browser disguise). Copies in the scratchpad, not in the repo.

| File on `nfs.faireconomy.media` | Result | Notes |
|---|---|---|
| `ff_calendar_thisweek.json` | 200, 15.8 kB | 116 events, Sun 1 Nov to Fri 6 Nov |
| `ff_calendar_thisweek.xml` | 200, 40 kB | `windows-1252`, has the event URL |
| `ff_calendar_thisweek.csv` | 200, 14.6 kB | same fields as XML |
| `ff_calendar_thisweek.ics` | 200, 53 kB | has a per-event `UID` |
| `ff_calendar_nextweek.json`, `ff_calendar_lastweek.json` | **404** | only the current week exists |

Response headers: Cloudflare, `Cache-Control: public, max-age=60`, `ETag`, `Last-Modified` (the file was rebuilt at
05:42 UTC on a Saturday), so conditional requests (`If-None-Match`) are possible.

**Fields**

| | JSON | XML / CSV | ICS |
|---|---|---|---|
| Title, currency, impact | yes (`High/Medium/Low/Holiday`) | yes | title; impact inside the description text |
| Scheduled time | ISO with New York offset, `2026-11-06T08:30:00-05:00` | `11-06-2026` + `1:30pm` **in UTC, no zone marker** (checked: NFP 1:30pm = 08:30 EST) | `DTSTART;TZID=America/New_York` |
| Forecast, previous | yes | yes | in the description |
| **Actual** | **no** | **no** | **no** |
| Stable event id | **no** | URL holds the event *type* id (`66-us-non-farm…`), not the instance | **`UID` per instance** (e.g. 150612) |

**What the feed does not give**
- **No actual values**, so it cannot say what the number was. We don't need it: we measure the price.
- **No history and no next week.** On the weekend the file still shows the week just ended, and Monday's events
  appear only when the file rolls over. The rollover time is unknown; it must be measured.
- **No change or cancellation flags.** A change is only visible as a time that differs between two fetches. A
  cancellation is an event that disappears. If the ICS `UID` stays the same when an event moves, the ICS file can
  track moves; that is unproven and must be watched for a few weeks.
- **Its impact rating is a forex rating, not ours.** This week it rates *Crude Oil Inventories* and *Natural Gas
  Storage* as **Low**, and *Congressional Elections* as High at a placeholder time of 10:16. **We must not use FF's
  impact for our tiers.** Tiers come from our own title-to-event mapping (section 4).
- Several titles share one release: NFP, Unemployment Rate and Average Hourly Earnings are all 08:30 on 6 Nov.
  They must be merged into one release.

**Rate limits and reliability:** not documented anywhere I could find. A third-party library reports that generic
bot User-Agents get a 403; ours was accepted. `cdn-nfs.faireconomy.media` is mentioned by others as a second host,
but I have not tested it. Plan: at most one request per 30 minutes normally, one per 5 minutes only in the hour
before a Tier 1 event, conditional GET, and back off for hours on any 403/429.

**Verdict:** the JSON (times) plus the ICS (stable UID) are usable for unattended personal alerts. The feed is a
convenience, not a schedule of record, so it can never be the only source for Tier 1 events.

## 2 · Terms and permission (needs the owner)

- `forexfactory.com/notices` **refuses automated reads (HTTP 403)**, so I could not read the terms myself.
- A search summary of that page (Fair Economy, Inc., updated February 2023) says the calendar is a protected
  database, and that **copying, republication or redistribution of it, in part or in whole, is prohibited**.
  Using their content needs **their permission, unless the law allows it**.
- The export files are offered publicly for calendar apps, but I found **no statement that automated or commercial
  use is allowed**.

**My reading (not legal advice):**
- **Personal Sentinel alerts for you only:** low risk, provided we fetch rarely and never republish their data.
- **TradeGenome as a product for other traders:** not allowed without a licence from Fair Economy, or a paid
  calendar vendor instead.

**Owner action:** open https://www.forexfactory.com/notices and their terms in a browser and confirm. Until then the
raw FF files stay **out of git** (gitignored, home machine only). Our own derived records (event type, time, our
measurements) can be kept.

## 3 · Official sources: what is reachable

| Source | URL tested | Result | Use |
|---|---|---|---|
| Federal Reserve FOMC calendar | federalreserve.gov/monetarypolicy/fomccalendars.htm | **200** | 2026 and 2027 meetings parsed (2026: Jan 27-28, Mar 17-18\*, Apr 28-29, Jun 16-17\*, Jul 28-29, Sep 15-16\*, Oct 27-28, Dec 8-9\*). Decision 14:00 NY, press conference 14:30 NY. |
| EIA Weekly Petroleum Status | eia.gov/petroleum/supply/weekly/schedule.php | **200** | "10:30 a.m. eastern on Wednesday" plus a holiday-exception table |
| BEA release schedule | bea.gov/news/schedule | **200** | GDP and PCE with dates and 8:30 AM (e.g. GDP 2nd est. 25 Nov, Personal Income 2 Dec) |
| BLS (NFP, CPI, PPI) | bls.gov/schedule/…, bls.ics | **403** | BLS blocks bots that don't follow its usage policy. Needs a User-Agent with a contact (owner decision), or a yearly list entered by hand. |
| EIA natural gas storage | ir.eia.gov/ngs/schedule.htm | **403** | Standard rule (Thursday 10:30 NY) + FF + a hand-kept list of holiday exceptions |

\* = press conference with Summary of Economic Projections.

**Check against our history:** the Fed dates match three gold shocks exactly: 17 Jun, 29 Jul and 28 Oct, all at
14:00 NY. The BLS calendar (search, not fetched) confirms 2 Oct and 6 Nov as jobs reports and 14 Oct as CPI. All of
them are in our shock list.

## 4 · Event catalogue (our tiers, not FF's)

Code-as-config, versioned (`catalog_version`), title patterns → one canonical event type:

| Event type | FF titles (examples) | Official | Gold / silver | Natural gas | Crude |
|---|---|---|---|---|---|
| `us_jobs` | Non-Farm Employment Change, Unemployment Rate, Average Hourly Earnings | BLS | **Tier 1** | – | Tier 2 |
| `us_cpi` | CPI m/m, Core CPI m/m, CPI y/y | BLS | **Tier 1** | – | Tier 2 |
| `fomc_decision` | Federal Funds Rate, FOMC Statement | Fed | **Tier 1** | – | Tier 2 |
| `fomc_presser` | FOMC Press Conference | Fed | **Tier 1** | – | – |
| `us_ppi`, `us_pce`, `us_gdp`, `us_retail`, `us_claims`, `us_ism` | PPI m/m, Core PCE Price Index m/m, Advance GDP q/q, Retail Sales m/m, Unemployment Claims, ISM … PMI | BLS / BEA / – | Tier 2 (off) | – | – |
| `eia_gas` | Natural Gas Storage | EIA | – | **Tier 1** | – |
| `eia_oil` | Crude Oil Inventories | EIA | – | – | **Tier 1** |
| `fomc_speaker` | FOMC Member … Speaks | – | not alerted | – | – |
| `unscheduled` | weather, LNG, outages, OPEC, geopolitics | none | **not detectable from a calendar** | manual only | manual only (OPEC dates by hand) |

Every other FF event is stored but never alerted. Weather, LNG, production and geopolitical events have no schedule.
The only honest route for them is a manual entry (section 6) or, later, a separate news-headline source. That is out
of scope here.

## 5 · Daily reopen: checked on our CoinDCX feed (not assumed from COMEX)

Gold 1M archive, 9 Jan to 5 Nov 2026, 433,733 minutes:
- **CoinDCX gold trades every minute of the day. There is no gap, and no minute is missing** at the CME break.
- What CoinDCX does show is a **quiet hour, 17:00-18:00 NY**: median 1M range 0.22-0.29 pts against 0.9-1.6
  either side (about 4× quieter) and volume about 15 against 70-120. Then the reopen at 18:00 NY.
- **Weekends:** Saturday is almost flat (median range 0.01). The **Sunday 18:00 NY weekly reopen** is the strongest
  minute of the week (median range 2.29).
- **Close at 16:59 NY to open at 18:00 NY:** 302 days, median gap 2.3 pts, 90th percentile 7.2, largest 61.7.
- **Of the 32 reopen shocks, 19 were the Sunday weekly reopen.** The other 13 were weekday reopens. Most of them
  were in Jan to Jun; since September there has been none.
- Also unexplained: three Monday 01:30 IST (Sun 15:00 NY) shocks in Jan to Mar, possibly a CoinDCX weekend pricing
  step. They are recorded, not alerted.

So `SESSION_REOPEN_RISK` is defined on CoinDCX's real behaviour: **a position open across the 17:00 NY quiet hour or
the Sunday reopen.** The weekly reopen is the main case. It still alerts only when a position is open (as you
asked); the stats in the message say which case it is.

## 6 · Architecture

Sentinel is Python with MySQL tables in `database/sentinel/ddl/*.sql` (append-only, triggers refuse
UPDATE/DELETE), applied by `sentinel_db.php`, plus JSON state in `storage/bot-sentinel/`. It is **not** the Laravel
app, so this follows Sentinel's conventions, not Laravel migrations.

```
bots/tradegenome_sentinel/news/
  sources/ff.py        fetch JSON + ICS, conditional GET, back-off; raw files kept locally
  sources/official.py  Fed page, EIA WPSR page, BEA page; BLS via contact UA or yearly hand list
  catalog.py           title → event type, tier per market (versioned)
  normalize.py         everything → UTC ms; merges same-minute titles into one release
  verify.py            FF vs official: verified / ff_only / official_only / CONFLICT
  calendar.py          current schedule = latest version of each event + overrides
  risk.py              news_risk(market, now) → the read-only interface (below)
  alerts.py            the alert decision (section 9), sends through alerts/notify.py
  research.py          historical attribution (section 10), read-only on the archive
  __main__.py          the 'news' supervisor job
storage/bot-sentinel/news/
  calendar.json        snapshot of upcoming events (the alert path reads this, works without MySQL)
  sent.json            alert dedup
  overrides.jsonl      manual events / changes (owner, machine only)
  raw/                 FF files (gitignored, see §2)
```

**A separate supervisor job (`news`), not inside `alerts`.** If the news job crashes or the feed breaks, the strategy
alerts carry on untouched. The strategy engines (EMA5, EMA buy, FVG, FCR) **are not changed and do not read news
risk.** `risk.py` exposes the state for later use only after your approval.

**Read-only interface**

```python
news_risk(market: str, now_ms: int) -> NewsRisk
# NewsRisk(state: CLEAR | APPROACHING (≤60 min) | IMMINENT (≤15 min) | RELEASE (0..+5 min) | AFTERMATH (+5..+30 min),
#          event_type, title, scheduled_ms, tier, verification, minutes_to, stats(n, median_pts, max_1m_pts))
```

## 7 · Database: Sentinel's DDL rule (not Laravel migrations)

**The rule this follows** (`03_STORAGE_PROPOSAL.md` §2, `database/sentinel/sentinel_db.php`, `SentinelSchemaPlanTest`):
- **Sentinel tables are never Laravel migrations.** They are versioned SQL files in `database/sentinel/ddl/`. Their
  ledger is `sentinel_schema_migrations` (name, sha256, statement count, who, when); Laravel's `migrations` table is
  not used.
- **One file per change, numbered in order, named `NNNN_sentinel_<table>.sql`.** It is plain DDL with no comments,
  like 0001-0019. The comments below are documentation only.
- **An applied file is never edited.** Its checksum is in the ledger, and `check` fails on a mismatch. A change is a
  new file, as 0018 altered 0010. Nothing is ever dropped.
- **Every table starts with `sentinel_`.** That keeps it out of `db:pull` and inside the backup's `sentinel\_%` list.
  The backup refuses to run if a DDL table is missing.
- **Run only by the owner, with the admin connection:** `status` → `migrate --dry-run` → `migrate` → `check` →
  `grant` → `verify` → `backup` + `restore-test`. There is no migrator account. **The Python runtime never issues DDL.**
  It only INSERTs, as `sentinel_writer`.
- **Append-only tables:** a separate trigger file refuses UPDATE/DELETE for every account (as 0017). The new tables
  also go into `APPEND_ONLY` and `IMMUTABLE_CASES` in `sentinel_db.php`, so `grant` gives INSERT/SELECT only and
  `verify` proves the refusal. `SentinelSchemaPlanTest` must stay green.
- **Table shape, as 0001/0019:**
  - `id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY`, times as `*_ms BIGINT` UTC epoch ms, and
    `created_at TIMESTAMP(3) DEFAULT CURRENT_TIMESTAMP(3)`;
  - named keys (`<table>_identity`, `<table>_lookup`) and named foreign keys;
  - `ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci`.

**Files (proposed; numbers taken at build time, after the last applied file):**

| File | Table | Holds |
|---|---|---|
| `0020_sentinel_news_fetches.sql` | `sentinel_news_fetches` | every calendar request, success or not |
| `0021_sentinel_news_events.sql` | `sentinel_news_events` | one identity per real-world release |
| `0022_sentinel_news_event_versions.sql` | `sentinel_news_event_versions` | every observed state; the latest is current |
| `0023_sentinel_news_verifications.sql` | `sentinel_news_verifications` | FF vs official verdicts |
| `0024_sentinel_news_overrides.sql` | `sentinel_news_overrides` | manual add / move / cancel / mute |
| `0025_sentinel_news_alerts.sql` | `sentinel_news_alerts` | every warning sent (dedup) |
| `0026_sentinel_news_shocks.sql` | `sentinel_news_shocks` | research: shocks and their nearest event |
| `0027_sentinel_news_reactions.sql` | `sentinel_news_reactions` | what each market did at each release |
| `0028_sentinel_news_actuals.sql` | `sentinel_news_actuals` | released figures, when known |
| `0029_sentinel_news_append_only_triggers.sql` | triggers on all nine | UPDATE/DELETE refused |

```sql
-- 0020
CREATE TABLE sentinel_news_fetches (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  source VARCHAR(32) NOT NULL,                       -- ff_json, ff_ics, fed, eia_wpsr, bea, bls, manual
  url VARCHAR(255) NOT NULL,
  fetched_at_ms BIGINT NOT NULL,
  http_status SMALLINT NULL,
  etag VARCHAR(128) NOT NULL DEFAULT '',
  not_modified TINYINT(1) NOT NULL DEFAULT 0,
  rows_returned INT UNSIGNED NOT NULL DEFAULT 0,
  response_sha256 CHAR(64) NOT NULL DEFAULT '',
  client_version VARCHAR(64) NOT NULL,
  error VARCHAR(500) NOT NULL DEFAULT '',
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_fetches_lookup (source, fetched_at_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0021
CREATE TABLE sentinel_news_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_key VARCHAR(96) NOT NULL,                    -- type + reference period, e.g. us_jobs:2026-10; never the time
  event_type VARCHAR(32) NOT NULL,
  country CHAR(3) NOT NULL,
  catalog_version VARCHAR(16) NOT NULL,
  first_seen_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_events_identity (event_key),
  KEY sentinel_news_events_lookup (event_type, first_seen_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0022
CREATE TABLE sentinel_news_event_versions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  fetch_id BIGINT UNSIGNED NULL,                     -- NULL for an override-derived version
  source VARCHAR(32) NOT NULL,
  source_uid VARCHAR(64) NOT NULL DEFAULT '',        -- FF ICS UID, official row id
  title VARCHAR(160) NOT NULL,
  status VARCHAR(16) NOT NULL,                       -- scheduled, moved, missing, cancelled, tentative
  scheduled_utc_ms BIGINT NULL,
  tz_name VARCHAR(40) NOT NULL,                      -- America/New_York
  local_time VARCHAR(25) NOT NULL,                   -- as published, 2026-11-06T08:30-05:00
  ff_impact VARCHAR(10) NOT NULL DEFAULT '',
  forecast VARCHAR(24) NOT NULL DEFAULT '',
  previous VARCHAR(24) NOT NULL DEFAULT '',
  observed_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_event_versions_lookup (event_id, observed_ms),
  KEY sentinel_news_event_versions_time (scheduled_utc_ms),
  CONSTRAINT sentinel_news_event_versions_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id),
  CONSTRAINT sentinel_news_event_versions_fetch_fk FOREIGN KEY (fetch_id) REFERENCES sentinel_news_fetches (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0023
CREATE TABLE sentinel_news_verifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  verdict VARCHAR(16) NOT NULL,                      -- verified, ff_only, official_only, conflict
  ff_utc_ms BIGINT NULL,
  official_utc_ms BIGINT NULL,
  official_source VARCHAR(32) NOT NULL DEFAULT '',
  detail VARCHAR(255) NOT NULL DEFAULT '',
  checked_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_verifications_lookup (event_id, checked_ms),
  CONSTRAINT sentinel_news_verifications_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0024: a later row supersedes an earlier one; nothing is edited
CREATE TABLE sentinel_news_overrides (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_key VARCHAR(96) NOT NULL,
  action VARCHAR(16) NOT NULL,                       -- add, move, cancel, mute, unmute
  event_type VARCHAR(32) NOT NULL DEFAULT '',
  scheduled_utc_ms BIGINT NULL,
  markets VARCHAR(64) NOT NULL DEFAULT '',           -- xau,xag,natgas,cl
  tier TINYINT UNSIGNED NULL,
  reason VARCHAR(255) NOT NULL,
  entered_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_overrides_lookup (event_key, entered_ms)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0025
CREATE TABLE sentinel_news_alerts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  dedup_key VARCHAR(160) NOT NULL,                   -- event_key|version_id|market|stage|position_key
  event_id BIGINT UNSIGNED NOT NULL,
  version_id BIGINT UNSIGNED NOT NULL,
  market VARCHAR(8) NOT NULL,
  stage VARCHAR(16) NOT NULL,                        -- digest, t60, t15, t5, t3_after, reopen, changed, conflict
  reason VARCHAR(16) NOT NULL,                       -- always, position, setup
  position_key VARCHAR(96) NOT NULL DEFAULT '',
  stop_distance_pts DECIMAL(18,6) NULL,
  sent_ms BIGINT NOT NULL,
  telegram VARCHAR(16) NOT NULL,                     -- sent, failed, off, test
  text_sha256 CHAR(64) NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_alerts_identity (dedup_key),
  KEY sentinel_news_alerts_lookup (market, sent_ms),
  CONSTRAINT sentinel_news_alerts_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id),
  CONSTRAINT sentinel_news_alerts_version_fk FOREIGN KEY (version_id) REFERENCES sentinel_news_event_versions (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0026
CREATE TABLE sentinel_news_shocks (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  market VARCHAR(8) NOT NULL,
  shock_ms BIGINT NOT NULL,
  range_pts DECIMAL(18,6) NOT NULL,
  range_x DECIMAL(10,2) NOT NULL,                    -- against the prior 60-minute median range
  volume_x DECIMAL(10,2) NULL,
  net_pts DECIMAL(18,6) NOT NULL,
  nearest_event_id BIGINT UNSIGNED NULL,
  offset_s INT NULL,                                 -- shock time minus scheduled time
  attribution VARCHAR(16) NOT NULL,                  -- at_release (0..+3 min), near (within 30 min), none
  method_version VARCHAR(16) NOT NULL,
  run_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_shocks_identity (market, shock_ms, method_version),
  CONSTRAINT sentinel_news_shocks_event_fk FOREIGN KEY (nearest_event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0027: measured about 30 minutes after each release (section 14)
CREATE TABLE sentinel_news_reactions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  market VARCHAR(8) NOT NULL,
  release_ms BIGINT NOT NULL,
  pre5_pts DECIMAL(18,6) NOT NULL,                   -- close at T-1 minus close at T-6
  first_open DECIMAL(18,6) NOT NULL,
  first_high DECIMAL(18,6) NOT NULL,
  first_low DECIMAL(18,6) NOT NULL,
  first_close DECIMAL(18,6) NOT NULL,
  max_1m_range_pts DECIMAL(18,6) NOT NULL,           -- largest 1M range in T..T+5
  max_1m_at_ms BIGINT NOT NULL,
  direction TINYINT NOT NULL,                        -- +1 up, -1 down, 0 flat
  range_x DECIMAL(10,2) NOT NULL,
  volume_x DECIMAL(10,2) NULL,
  move_30m_pts DECIMAL(18,6) NOT NULL,               -- close at T+30 minus open at T
  back_inside_ms BIGINT NULL,                        -- first minute back inside the T-1 candle's range
  candles_sha256 CHAR(64) NOT NULL,                  -- the exact minutes measured
  method_version VARCHAR(16) NOT NULL,
  measured_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  UNIQUE KEY sentinel_news_reactions_identity (event_id, market, method_version),
  KEY sentinel_news_reactions_lookup (market, release_ms),
  CONSTRAINT sentinel_news_reactions_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0028: a later row supersedes an earlier one
CREATE TABLE sentinel_news_actuals (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id BIGINT UNSIGNED NOT NULL,
  title VARCHAR(160) NOT NULL,                       -- one figure per title: NFP, Unemployment Rate, ...
  actual VARCHAR(24) NOT NULL,
  source VARCHAR(32) NOT NULL,                       -- manual, or the source's name
  note VARCHAR(255) NOT NULL DEFAULT '',
  entered_ms BIGINT NOT NULL,
  created_at TIMESTAMP(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  KEY sentinel_news_actuals_lookup (event_id, entered_ms),
  CONSTRAINT sentinel_news_actuals_event_fk FOREIGN KEY (event_id) REFERENCES sentinel_news_events (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci

-- 0029: two triggers per table, the 0017 pattern, for all nine (18 in total)
CREATE TRIGGER sentinel_news_fetches_no_update BEFORE UPDATE ON sentinel_news_fetches FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sentinel_news_fetches is append-only: UPDATE refused';
CREATE TRIGGER sentinel_news_fetches_no_delete BEFORE DELETE ON sentinel_news_fetches FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'sentinel_news_fetches is append-only: DELETE refused';
-- ... the same pair for the other eight tables
```

**Why there is no UPDATE anywhere:** a moved time, a cancellation, a corrected actual or a lifted mute is always a
new row. The current state is the latest row. So the record of what was known at any moment, such as the forecast
traders saw at 18:59 on 6 Nov, survives forever.

**The alert path does not depend on MySQL.** It runs on `storage/bot-sentinel/news/calendar.json`. DB writes that
fail (MySQL down, as on 2 Nov) are queued in `news/pending.jsonl` and replayed in order. The `UNIQUE` identities make
a replay safe to repeat.

## 8 · Ingestion workflow

1. **Every 30 min** (every 5 min from T-60 of a Tier 1 event): FF JSON + ICS, conditional GET.
2. Parse → UTC → catalogue → merge same-minute titles into one release → compare with the current version.
   - Same: nothing written except the fetch row.
   - Time differs: new version `moved`, and a "TIME CHANGED" alert if one was already sent.
   - Missing from a fresh file while still in this week: `missing`. After 2 fetches in a row: `cancelled` (alerted
     if it was Tier 1).
3. **Daily at 06:30 IST** (after the 06:00 archive): Fed, EIA WPSR and BEA pages, plus the BLS list. Each official
   date is a version from `source=fed/eia/bea/bls`.
4. **Verify** each Tier 1 event in the coming 8 days. Any disagreement is a **CONFLICT**: flagged on Telegram and on
   the page, and both times are kept. Sentinel warns at the *earlier* of the two times and says that the sources
   disagree. It never silently picks one.
5. Write `calendar.json` atomically (the Windows retry from `store._write`).

**Week rollover:** FF has no next week, so from Friday evening to the rollover, Monday's events come only from the
official lists. Those always hold the Tier 1 dates for the year: Fed and BLS yearly, EIA by its rule plus
exceptions.

## 9 · Alert logic

Your wish ("always warn, warn more and in red when a trade is open") and the brief ("only with a position or a
setup") differ. The proposal below does both. It is decision D1.

| When | Tier 1 for that market, no trade | Setup forming | **Position open** |
|---|---|---|---|
| 07:00 IST digest | ✅ "Today: 19:00 US jobs report (gold, silver)" | | |
| T-60 min | ✅ one short line | ✅ | 🟠 warning with your trade numbers |
| T-15 min | | ✅ | 🔴 **RED** warning |
| T-5 min | | | 🔴🔴 **RED, last warning** |
| T+3 min | | | ⚪ what happened: range, where price is against your SL |
| Reopen (only if open across it) | | | 🟠 at 16:45 NY before the quiet hour; 🔴 at 17:50 NY; Sunday weekly reopen 🔴 Friday 16:45 NY and Sunday 17:45 NY |

Example red message (position open; the numbers are placeholders until the section 10 replay produces them):

```
🔴 NEWS IN 15 MIN · GOLD
US jobs report · 19:00 IST (08:30 New York) · verified FF + BLS
Your trade: LONG 0.4 @ 4079.77 · now 4067.10 · SL 4043.00 (24.1 pts away)
Past jobs reports on CoinDCX gold: n 7, median 1-min move 38 pts, biggest 110 pts (4 Sep)
Sentinel only warns. It does not close or change your trade.
```

- **Positions** come from `account_lots.json`, the same read-only view as Place SL. **Setups forming** come from the
  alerts state (EMA5/EMA buy `heads_up`, FVG `setup` pending). Read only.
- **Dedup:** `event_key|version|market|stage|position_key`, unique in MySQL and in `sent.json`. A moved event is a
  new version, so it can warn again, once.
- **Silver** shares gold's events. Natural gas and crude get only their own events plus Fed and jobs at Tier 2.
- **Never closes or modifies anything.** The news module imports no order code. A test asserts that it doesn't
  import `protect/orders.py`.

## 10 · History and attribution (9 Jan to 6 Nov 2026)

- Our research so far used the gold 1M archive from 9 Jan to **6 Nov** (433,733 minutes). The brief says 1 Nov and
  211 weekdays, so the final replay will state its exact period.
- FF has **no history**. The historical calendar is rebuilt from the official schedules: Fed page, BEA, EIA rule plus
  exceptions, and BLS from its yearly schedule (via the BLS decision). Each historical event is tagged with its
  source.
- **Attribution is measured, never assumed.** For each event and market: the largest 1M range in the window from
  0 to +5 minutes, its ratio to the prior 60-minute median, its volume ratio, and the offset from the scheduled
  minute. That is compared with the **same clock minute on days with no release** (the control). A shock counts as
  `at_release` only within 0 to +3 minutes of a scheduled release. Within ±30 minutes it is `near`; otherwise
  `none`. Shocks with no event stay in the table as `none`.
- **Events with no shock are counted too.** Example: the 16 Sep FOMC produced no flagged gold shock. Otherwise the
  stats would only ever show the big days.
- The stats in each message (n, median, max) come only from this table, labelled with `method_version`.
- **The archive and the paper records are read-only to this module.** It opens no file for writing outside
  `storage/bot-sentinel/news/` and its own tables.

## 11 · Failure and fallback

| Failure | Behaviour |
|---|---|
| FF down, 403/429, malformed | Keep the last snapshot; back off (30 min → 2 h → 6 h); official/manual Tier 1 still alert; ops message once if FF is stale over 12 h |
| FF and official disagree | CONFLICT flag, warn at the earlier time, show both |
| Official page layout changes | Parser returns nothing → "official check failed" on the page, FF-only marked `ff_only`; no silent pass |
| MySQL down | Alerts run from `calendar.json`; DB writes queued and replayed |
| Telegram down | Same retry as alerts/notify; an alert that is past its stage time is not sent late (except T+3) |
| News job dead | Supervisor restarts it; feed health shows "news calendar last updated …" on the home page |
| Clock / DST | All times via `zoneinfo`; no fixed +05:30 anywhere in the module (a test greps for it) |
| Unscheduled news | Not covered. Said plainly on the page. |

## 12 · Owner decisions (needed before building)

1. **D1 Always warn:** the 07:00 digest + T-60 line for every Tier 1, even with no trade; T-15 and T-5 red only
   with a position. Yes / change?
2. **D2 BLS:** (a) a User-Agent with a contact address you choose, so BLS allows it, or (b) I enter the BLS yearly
   dates by hand (24 Tier 1 dates a year) and FF confirms them. I recommend (b).
3. **D3 Forex Factory terms:** please read the notices page in a browser. Personal use only? Raw FF files kept out
   of git?
4. **D4 Storage: DECIDED 07-11-2026.** Owner: "keep it in mysql", "Follow the proper migration rule". So it is
   MySQL through Sentinel's DDL rule (section 7), append-only, plus the JSON snapshot for the alert path.
5. **D5 Separate `news` job** in the supervisor (recommended) rather than inside `alerts`.
6. **D6 Tier 2** off by default; per-market switch later.
7. **D7 Reopen:** alert on the Sunday weekly reopen and the weekday quiet hour, both only with a position.

## 13 · Testing plan

- **Parsers** on the saved 6 Nov files (JSON, ICS, XML): UTC times, same-minute merge, the 10:16 placeholder,
  Holiday rows, `windows-1252`.
- **DST:** 8 Mar 2026 and 1 Nov 2026 US changes; 29 Mar and 25 Oct 2026 UK changes; the weeks where US and UK
  differ; 14 Mar 2027. Expected IST for 08:30 NY: 18:00 in summer, 19:00 in winter.
- **Change tracking:** fake fetch sequences: moved, missing once (not cancelled), missing twice (cancelled),
  reappeared; FF vs official conflict.
- **Alert decisions** with a fake clock: each stage once, dedup across restarts, moved event warns again once,
  no warning without a position for red stages, digest always.
- **Historical replay** 9 Jan to 6 Nov: rebuild the calendar, run the decider over every minute with the past EMA5 /
  EMA buy / FVG paper trades as "positions". Report how many alerts would have fired, and **how many of the shocks
  that hit a stop were warned at T-15.** The 6 Nov 19:00 one must be.
- **Zero interference:** strategy outputs (fired records, paper results) are identical with the news job on and
  off over the same replay; and the module is grepped for writes outside its folder and for order imports.
- **Shadow week:** after approval, one week live with every message tagged `TEST`, then switched to normal.

## 14 · Review: understanding a past trade

Owner, 07-11-2026: "suppose I am analysis the yesterday trade i took, I must able to understood why this happens.
So I think keeping data in database is good", and "do we keep it in mysql": **yes**.

**Stored permanently in MySQL** (append-only, sections 7 and 10):
1. The event and every change to it (versions, verification, overrides).
2. What was expected: forecast and previous at the last pre-release observation.
3. What the market did: `sentinel_news_reactions` for every release and every market, including releases with no
   reaction.
4. The released figure when known (`sentinel_news_actuals`). FF has none, so it starts blank: typed by the owner or
   added from another source later.
5. Every warning Sentinel sent (`sentinel_news_alerts`).

**Not stored: the trade ↔ news link.** Trades already live in their own records (account sync lots, decisions,
paper records). At review time Sentinel matches the trade's open-to-close window against the events and reactions
(derive-on-read, the TradeGenome rule), so the link can never go stale.

**Where it shows:**
- On the trade's review (decisions page and the trade view), as a "News during this trade" block.
- On the viewer chart, as a line at each release. One click lands on that candle, zoomed and highlighted.

**Example (6 Nov gold long):**

```
GOLD LONG 0.4 @ 4079.77 · opened 14:18 IST · closed at SL 4043.00 · 19:00 IST
Sentinel had skipped this setup (stop 4.1 × ATR, over 4)
News while the trade was open:
  19:00 IST · US jobs report (BLS, verified) · forecast 65K, previous 29K · actual: not entered
  Gold that minute: 4073 → 4026 → closed 4046 · 47 pts · 15× normal volume
  Your SL was 24 pts away when the report came out · price back at 4057 by 19:03
  Warnings sent: none
```

**Language:** descriptive only: what was released, when, and what price did. Never "the report caused the loss".
The same forbidden-word test as the analytics layer applies to this block.

**Backup and the office machine:**
- MySQL lives on the home machine only. The news tables join the `sentinel_db.php backup` list.
- The derived records (events, reactions, alerts, actuals; no raw FF files) are also exported daily after the 06:00
  archive as JSONL to `storage/bot-sentinel/news/records/`. They then reach the office by git pull, as the rest of
  the bot data does.
- The office never writes; it only reads that copy.

## 15 · Stop comparison: risk assessment only (BUILT 07-11-2026)

Owner, 07-11-2026: "we have our stop rules. we will follow as in all strategy. news engine will suggest only provide
risk assessment", then "yes go ahead" on the plan.

**The rule:**
- **Every stop comes from its strategy's own rule.** The news engine never proposes, changes or prefers a stop, a
  size or an action. It reports only how often past releases of the same kind moved price past that stop distance,
  on each side, and how often price came back past it. n is always shown.
- **Which stop:**

| Where | Stop compared |
|---|---|
| Warning with a trade open | that trade's real SL distance now (CoinDCX lot SL, page level or position SL) |
| Warning with a setup ready | that setup's rule stop, read from its own message (Entry / SL) |
| Warning with a setup forming (no SL yet) | that rule's typical stop |
| `/news` | each rule's typical stop on that market |
| Review | the trade's actual SL price |

- **Typical rule stop** (`news/rule_stops.py`, `news/rule_stops.json`): the median stop of the rule's own past trades
  since 9 Jan, from the rule's own replay with its live settings. It is refreshed daily after 06:45 IST in a separate
  process. First values, 07-11-2026:

| Rule | Market | Median stop | Rule trades |
|---|---|---|---|
| EMA5 | gold | 11.41 | 640 |
| EMA buy 15M | gold | 27.89 | 108 |
| FVG after CHoCH | natural gas | 0.035 | 79 |
| FVG after CHoCH | crude | 1.05 | 86 |

- **Measurement** (`reactions.excursion`, method `exc-1.0`): from the close of the minute before the release, the
  largest move down and up within 1 and 5 minutes, plus the 31-minute path (low, high, close). A stop counts as
  reached when the path touches it within 5 minutes. "Came back" means a later close back past it within 30
  minutes. The review uses the trade's absolute SL over all 31 minutes.
- **Storage:** DDL `0030_sentinel_news_excursions.sql` + `0031_…_append_only_triggers.sql`, applied 07-11-2026
  (check intact), plus `news/excursions.json` locally. 427 releases backfilled since 9 Jan.

**Example (`/news`, 07-11-2026):**

```
🔴 19:00 · US CPI (inflation) · GOLD, SILVER · in 3d 04h
   gold: past 10 · median 1-min move 34.23 (12× normal) · max 68.00 (11 Sep)
      vs EMA5 rule stop (median of 640) 11.40: against a long 4 of 10, against a short 7 of 10 within 5 min ·
         came back within 30 min 3 of 4 / 6 of 7
      vs EMA buy 15M rule stop (median of 108) 27.89: against a long 3 of 10, against a short 3 of 10 within 5 min ·
         came back within 30 min 3 of 3 / 2 of 3
```

**Example (review of the 6 Nov gold long):** "Price moved 41.19 against the long in the release minute; it reached
your SL 4042.05 at 19:00 and closed back past it at 19:01 · Before it: vs your SL 25.16 (LONG): moved past it against
a long in 2 of 10 within 5 min."

Tests: `test_sentinel_news.py` (excursion, stop reached and came back, per-side counts, setup rule stop parsing, the
lines in warnings / `/news` / review, and a guard against action words such as hold, tighten, skip).

## 16 · Unsupported assumptions and limits

- FF's rate limit, rollover time and UID stability are **unknown**; measured during the shadow week.
- FF's terms were read only through a search summary (the page refuses automated reads).
- BLS and the EIA gas schedule are not machine-readable for us without D2 / a hand list.
- "Shock caused by the release" is never claimed; only timing and size are recorded.
- Historical stats are thin: about 7 jobs reports, 6 CPIs and 3 FOMCs with a shock in 10 months. Medians on n 7 are
  rough; messages always show n.
- Unscheduled events (OPEC surprises, weather, war) are not covered by any calendar.
