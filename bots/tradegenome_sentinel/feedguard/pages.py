"""The Feed Guard watches what the market-data pages watch (owner, 23 Nov: "keep an eye on the feed and all these pages;
if any attention is required, fix it"; docs/api-work/17 §3.8).

Every 2 minutes, from Laravel's own services (`market:health-json`: Candle Capture Monitor, Scheduler Health, Feed
Status — no second set of rules here) and `schedule:release-stale-locks`:
  LOCKS    a scheduler lock held while its job is not running (a killed run's leftover; 23 Nov it stopped the CoinDCX
           copy for 45 min) and still so on the next check → released, one message. A running job's lock is never touched.
  CANDLES  a market whose bars stop while its session is open → one incident message (feedguard/incident.py): the guard
           starts a catch-up sync itself (futures:sync-bars --force, again every 5 min while stale) and edits the
           message with each step until the bars arrive again (FIXED). CoinDCX bars come from the bus (StoreWatch).
  JOBS     a scheduled job the Scheduler Health page calls stalled → one message; one when it fires again.
  FEEDS    a broker session down → `feed:ensure` once (re-login), then one message saying whether that worked.
  QUOTES   per-expiry futures quotes (OI, depth, circuit; NOT backfillable) not stored for > 3 min, or a batch short of
           contracts, while the session is open → one incident; the guard runs `futures:poll-quotes` itself every 5 min
           and shows the broker's last refusal (owner 27 Nov 2026: four days were lost silently, 24–27 Nov).
  BACKUP   quotes stored, but some contracts carried by a backup source (SmartAPI refused or left them out: Kotak has
           every field, Fyers price only — that minute's OI is lost) → one incident naming who carried what and the
           primary's refusal; FIXED when SmartAPI carries every contract again (owner 27 Nov 2026: fallback for quotes).
  ROLL     the contract roll, as the control panel defines it (owner 27 Nov 2026): the daily contract job did not run
           by 09:10 IST, or a panel futures market lacks one of its nearest contracts → one incident, the guard runs
           `market:seed-futures-identity --no-policies` itself (every 30 min until fixed); an option chain collecting
           fewer expiries than the panel says → one incident naming it (FIXED when back, dismissed at the close).
           A contract missing while the daily job is not overdue is the ROUTINE roll (one expired, the broker listed the next):
           the guard runs the job without a message and speaks only if the contract is still missing on the next check, or
           the job failed (30 Dec 2026).
  FRONT    a product's front-month contract not collected (no token: the broker reused an expired one's) → one incident;
           the guard runs `market:seed-futures-identity --no-policies` every 30 min until it is collected.
"""
from __future__ import annotations

import json
import subprocess
from datetime import datetime, timedelta

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident, page_link, telegram_board
from bots.tradegenome_sentinel.store import db

EVERY = timedelta(minutes=2)
CALENDAR_EVERY = timedelta(minutes=5)
CATCH_UP_EVERY = timedelta(minutes=5)
QUOTES_EVERY = timedelta(minutes=5)
REGISTER_EVERY = timedelta(minutes=30)
SESSION_LABEL = {"nse": "NSE / BSE", "mcx": "MCX"}


def sync_running() -> bool:
    from pathlib import Path
    for p in Path("/proc").iterdir():
        if p.name.isdigit():
            try:
                if b"futures:sync-bars" in (p / "cmdline").read_bytes():
                    return True
            except OSError:
                continue
    return False


def start_sync() -> None:
    subprocess.Popen(["php", "artisan", "futures:sync-bars", "--force"], cwd=db.REPO, stdout=subprocess.DEVNULL,
                     stderr=subprocess.DEVNULL, start_new_session=True)


def artisan_json(args: list[str], timeout: int = 180) -> dict:
    p = subprocess.run(["php", "artisan", *args], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    if p.returncode != 0:
        raise RuntimeError(f"{args[0]} failed: {(p.stderr or p.stdout).strip()[:200]}")
    return json.loads(next(x for x in reversed(p.stdout.splitlines()) if x.startswith("{")))


def artisan_text(args: list[str], timeout: int = 300) -> tuple[bool, str]:
    p = subprocess.run(["php", "artisan", *args], cwd=db.REPO, capture_output=True, text=True, timeout=timeout)
    return p.returncode == 0, " ".join((p.stdout or p.stderr).split())[-200:]


MONTHS = ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"]


def market_label(row: dict) -> str:
    """'MCX:GOLD:FUT:20261204' → 'MCX GOLD futures (4 Dec 2026 contract)'; 'COINDCX:XAUUSDT:PERP' → 'CoinDCX XAUUSDT
    (USDT perpetual)'; 'NSE:NIFTY:INDEX' → 'NSE NIFTY index'. Falls back to the name when the key is unknown."""
    key, name = row.get("key") or "", row.get("name") or "?"
    parts = key.split(":")
    if len(parts) < 3:
        return name
    venue, sym, kind = parts[0], parts[1], parts[2]
    if kind == "FUT" and len(parts) > 3 and len(parts[3]) == 8 and parts[3].isdigit():
        d = parts[3]
        return f"{venue} {sym} futures ({int(d[6:])} {MONTHS[int(d[4:6]) - 1]} {d[:4]} contract)"
    if kind == "PERP":
        return f"{'CoinDCX' if venue == 'COINDCX' else venue} {sym} (USDT perpetual)"
    if kind == "INDEX":
        return f"{venue} {sym} index"
    return f"{venue} {sym} {kind.lower()}"


PAGE_PATH = {"candles": "admin/market-data/candles", "scheduler": "admin/market-data/scheduler", "feeds": "admin/market-data/feed"}


def _provider_line(out: str, provider: str) -> str:
    """feed:ensure prints one line per broker ('kotakneo  CONNECTED attempts=1  already live'): that broker's line."""
    words = out.split()
    for i, w in enumerate(words):
        if w == provider and i + 1 < len(words):
            tail = []
            for x in words[i + 1:]:
                if x in ("kotakneo", "smartapi", "fyers", "Feed"):
                    break
                tail.append(x)
            return " ".join(tail)
    return ""


class PagesWatch:
    def __init__(self, alert, run_json=artisan_json, run_text=artisan_text, board: Board | None = None,
                 sync_running=sync_running, start_sync=start_sync, link=page_link) -> None:
        self.alert, self.run_json, self.run_text = alert, run_json, run_text
        self.board = board if board is not None else telegram_board(name="pages")
        self.sync_running, self.start_sync = sync_running, start_sync
        self.caught_up: dict[str, datetime] = {}
        self.link = link
        self.quiet_roll: Incident | None = None   # a routine roll being fixed without a message
        self.feed_blips: set[str] = set()   # a broker the page called down but re-login found live: watch once more
        self.calendar_at: datetime | None = None
        self.calendar_error: str | None = None
        self.last: datetime | None = None
        self.stale_locks: set[str] = set()

    def tick(self, now: datetime) -> None:
        if self.last is not None and now - self.last < EVERY:
            return
        self.last = now
        self._locks(now)
        self._calendar(now)
        self._health(now)

    def _calendar(self, now: datetime) -> None:
        """Weekdays 09:05–17:35 IST, every 5 min: today's calendar row from Fyers' market status (market:calendar-keep
        --today): a closed exchange on a weekday is written as a holiday (MCX: evening only), so capture, the monitors
        and this guard stop expecting data — and the owner is told once (owner 24 Nov 2026: the feed work updates the
        calendar itself)."""
        ist = now + timedelta(hours=5, minutes=30)
        hm = ist.strftime("%H:%M")
        if ist.weekday() >= 5 or not ("09:05" <= hm <= "17:35"):
            return
        if self.calendar_at and now - self.calendar_at < CALENDAR_EVERY:
            return
        self.calendar_at = now
        try:
            doc, err = self.run_json(["market:calendar-keep", "--today"]), None
            if doc.get("errors"):
                err = "; ".join(doc["errors"])
        except Exception as e:  # noqa: BLE001 - reported once, the published list still applies
            doc, err = None, f"{type(e).__name__}: {e}"[:200]
        if err and err != self.calendar_error:
            self.alert(f"⚠️ Trading calendar check failed: {err}\nThe published holiday list still applies.")
        self.calendar_error = err
        for line in (doc or {}).get("today", []):
            code, day, what, *rest = line.split(" ", 3)
            venue = {"NSE_IDX": "NSE / BSE", "MCX_FUT": "MCX"}.get(code, code)
            meaning = {"closed": "closed today — no session", "evening": "morning session closed — evening session from 17:00",
                       "trading": "trading today after all (the published list said holiday)"}.get(what, what)
            self.alert(f"📅 Trading calendar updated by the Feed Guard\n{venue}: {meaning}\nSource: {rest[0] if rest else 'Fyers'}"
                       f"\nCapture, the Candle monitor and the Feed Guard follow it from now; no false alarms for this session.")

    def _locks(self, now: datetime) -> None:
        stale = set(self.run_json(["schedule:release-stale-locks", "--dry"]).get("stale", []))
        both = sorted(stale & self.stale_locks)  # stale on two checks in a row: never a job that is just starting
        if both:
            released = self.run_json(["schedule:release-stale-locks", "--release=" + ",".join(both)]).get("released", [])
            for job in released:
                key = f"job:{job}"
                inc = self.board.get(key) or Incident(key, f"Scheduled job stuck — {job}",
                                                      "a killed run kept its scheduler lock, so the job stopped starting",
                                                      now, cause="job_stalled", kind="job", link=self.link("admin/market-data/scheduler"))
                inc.act(now, "✔ released the leftover lock → the job starts again next minute")
                if key not in self.board.open:
                    self.board.start(inc, now)
                self.board.fix(key, now)
        self.stale_locks = stale - set(both)

    def _health(self, now: datetime) -> None:
        """Every problem is one incident message (feedguard/incident.py), naming the exact market, job or broker, with
        what the guard did, FIXED or not, the likely cause, what to do and the page to open (owner 24 Nov 2026)."""
        h = self.run_json(["market:health-json"])
        stale_bars = {}
        for r in (h.get("candles") or {}).get("rows", []):
            if r.get("status") == "stale" and r.get("open"):
                stale_bars[market_label(r)] = (r, f"newest bar {r.get('age')} min old · {r.get('today')} of {r.get('expected')} minutes today")
        rows = {market_label(r): r for r in (h.get("candles") or {}).get("rows", [])}
        self._bars(stale_bars, now, rows)
        self._jobs([j["command"] for j in (h.get("scheduler") or {}).get("rows", [])], now)
        self._feeds([f for f in (h.get("feeds") or {}).get("rows", []) if f.get("status") == "down"], now)
        q = h.get("futures_quotes") or {}
        if q.get("ok", True):
            self._quotes(q.get("rows") or [], q.get("last_error"), now)
            self._backup(q.get("rows") or [], q.get("last_error"), now)
            self._front(q.get("missing") or [], now)
        c = h.get("contracts") or {}
        if c.get("ok"):
            self._roll(c, now)
        failed = {sec: v.get("error") for sec, v in h.items() if isinstance(v, dict) and not v.get("ok", True)}
        for sec, err in failed.items():
            key = f"page:{sec}"
            if key not in self.board.open:
                inc = Incident(key, f"Health check failed — {sec}", f"error: {err}", now, cause="page_failed", kind="page",
                               link=self.link(PAGE_PATH.get(sec, "admin/market-data")))
                inc.act(now, "checking again every 2 min")
                self.board.start(inc, now)
        for key in [k for k in self.board.open if k.startswith("page:") and k[5:] not in failed]:
            self.board.get(key).act(now, "✔ the check reads its data again")
            self.board.fix(key, now)

    def _jobs(self, stalled: list[str], now: datetime) -> None:
        for job in stalled:
            key = f"job:{job}"
            if key not in self.board.open:
                inc = Incident(key, f"Scheduled job stalled — {job}", "no fresh output while its market is open", now,
                               cause="job_stalled", kind="job", link=self.link("admin/market-data/scheduler"))
                inc.act(now, "watching its scheduler lock: a leftover lock is released on the next check")
                self.board.start(inc, now)
        for key in [k for k in self.board.open if k.startswith("job:") and k[4:] not in stalled]:
            self.board.get(key).act(now, "✔ the job ran again")
            self.board.fix(key, now)

    def _feeds(self, down: list[dict], now: datetime) -> None:
        """A broker the Feed page calls down: re-login at once (feed:ensure). "Already live" = the page caught a moment
        (sidecar restart): no message unless it is down again on the next check. A real re-login that worked is one
        FIXED message; one that failed stays open, re-login every check, until the broker is back."""
        names = {f["key"]: (f.get("label") or f["key"]) for f in down}
        if names:
            ok, out = self.run_text(["feed:ensure"])
            for prov, label in names.items():
                key = f"feed:{prov}"
                said = _provider_line(out, prov)
                live = "CONNECTED" in said
                inc = self.board.get(key)
                if inc is None and live and "already live" in said and prov not in self.feed_blips:
                    self.feed_blips.add(prov)   # the page caught a moment; check once more before saying anything
                    continue
                if inc is None:
                    inc = Incident(key, f"Broker session down — {label}", "the Feed page shows this broker disconnected",
                                   now, cause="feed_down", kind="feed", link=self.link("admin/market-data/feed"))
                    inc.act(now, f"re-login (feed:ensure) → {'✔ ' if live else 'FAILED: '}{said or out[-120:]}")
                    self.board.start(inc, now)
                else:
                    inc.act(now, f"re-login (feed:ensure) → {'✔ ' if live else 'FAILED: '}{said or out[-120:]}")
                    self.board.show(inc, now)
                if live:
                    self.board.fix(key, now)
        for prov in list(self.feed_blips):
            if prov not in names:
                self.feed_blips.discard(prov)
        for key in [k for k in self.board.open if k.startswith("feed:") and k[5:] not in names]:
            self.board.get(key).act(now, "✔ the Feed page shows the broker connected again")
            self.board.fix(key, now)

    def _bars(self, stale: dict, now: datetime, closed: dict | None = None) -> None:
        """Stale bars: one incident per market; the guard starts a catch-up sync and repeats it until bars arrive."""
        for label, (row, detail) in stale.items():
            key = f"bars:{label}"
            inc = self.board.get(key)
            new = inc is None
            if new:
                inc = Incident(key, f"Bars not arriving — {label}", detail, now, cause="bars_stale", kind="bars",
                               link=self.link("admin/market-data/candles"))
            else:
                inc.detail = detail
            if (row.get("key") or "").startswith("COINDCX"):
                if not inc.actions:
                    inc.act(now, "CoinDCX bars come from the CoinDCX feed: the stored-bars check restarts its copy")
            elif now - self.caught_up.get(key, now - CATCH_UP_EVERY) >= CATCH_UP_EVERY:
                self.caught_up[key] = now
                if self.sync_running():
                    inc.act(now, "a bar sync is already running — waiting for it to finish")
                else:
                    self.start_sync()
                    inc.act(now, "started a catch-up sync (futures:sync-bars --force): asks the brokers from the last stored bar")
            if new:
                self.board.start(inc, now)
            else:
                self.board.show(inc, now)
        for key in [k for k in self.board.open if k.startswith("bars:") and k[5:] not in stale]:
            row = (closed or {}).get(key[5:])
            self.caught_up.pop(key, None)
            if row is not None and not row.get("open"):
                why = (f"exchange holiday today — {row['holiday']}; no trading in this session, so no bars"
                       if row.get("holiday") else "the market's session is over — no bars expected")
                self.board.dismiss(key, now, why)
            else:
                self.board.get(key).act(now, "bars arriving again")
                self.board.fix(key, now)

    def _quotes(self, rows: list[dict], last_error: dict | None, now: datetime) -> None:
        """Futures quotes stale or short while the session is open: the guard polls itself and shows the answer."""
        bad = {r["session"]: r for r in rows if r.get("open") and r.get("status") in ("stale", "partial")}
        for sess, r in bad.items():
            key = f"quotes:{sess}"
            label = SESSION_LABEL.get(sess, sess.upper())
            age = "no quote stored yet today" if r.get("age") is None else f"newest quote {r['age']} min old"
            detail = f"{age} · {r.get('have')} of {r.get('expected')} contracts in the last batch"
            if last_error:
                detail += f" · broker said: {str(last_error.get('error'))[:140]}"
            inc = self.board.get(key)
            new = inc is None
            if new:
                inc = Incident(key, f"Futures quotes not arriving — {label}", detail, now, cause="quotes_stale", kind="quotes",
                               link=self.link("admin/market-data/feed"))
            else:
                inc.detail = detail
            if now - self.caught_up.get(key, now - QUOTES_EVERY) >= QUOTES_EVERY:
                self.caught_up[key] = now
                ok, out = self.run_text(["futures:poll-quotes"])
                inc.act(now, f"ran the quote poll itself → {'✔' if ok else 'FAILED'} {out[-140:]}")
            if new:
                self.board.start(inc, now)
            else:
                self.board.show(inc, now)
        closed = {r["session"]: r for r in rows if not r.get("open")}
        for key in [k for k in self.board.open if k.startswith("quotes:") and k[7:] not in bad]:
            self.caught_up.pop(key, None)
            if key[7:] in closed:
                self.board.dismiss(key, now, "the session is over — no quotes expected")
            else:
                self.board.get(key).act(now, "✔ quotes arriving again, every contract in the batch")
                self.board.fix(key, now)

    def _backup(self, rows: list[dict], last_error: dict | None, now: datetime) -> None:
        """Quotes kept flowing on a backup source: say so, with what each source carried and what is missing."""
        on = {r["session"]: r for r in rows if r.get("open") and r.get("status") == "ok" and (r.get("backup") or 0) > 0}
        for sess, r in on.items():
            key = f"quotes-backup:{sess}"
            label = SESSION_LABEL.get(sess, sess.upper())
            served = ", ".join(f"{p} {n}" for p, n in (r.get("served_by") or {}).items())
            detail = f"{r.get('backup')} of {r.get('expected')} contracts from a backup source · newest minute: {served}"
            if r.get("backup_no_oi"):
                detail += f" · {r['backup_no_oi']} without open interest (Fyers carries price only)"
            if last_error:
                detail += f" · SmartAPI said: {str(last_error.get('error'))[:140]}"
            inc = self.board.get(key)
            if inc is None:
                inc = Incident(key, f"Futures quotes on backup — {label}", detail, now, cause="quotes_backup",
                               kind="quotes", link=self.link("admin/market-data/feed"))
                inc.act(now, "the quote poll switched by itself; no minute lost")
                self.board.start(inc, now)
            else:
                inc.detail = detail
                self.board.show(inc, now)
        for key in [k for k in self.board.open if k.startswith("quotes-backup:") and k[14:] not in on]:
            row = next((r for r in rows if r["session"] == key[14:]), None)
            if row is not None and not row.get("open"):
                self.board.dismiss(key, now, "the session is over")
            else:
                self.board.get(key).act(now, "✔ SmartAPI carries every contract again")
                self.board.fix(key, now)

    def _roll(self, c: dict, now: datetime) -> None:
        """Contracts roll by themselves from the control panel; when they don't, the guard runs the job and says so."""
        reg = c.get("registrar") or {}
        fut = c.get("futures") or []
        problems = {}
        if reg.get("missed"):
            problems["roll:job"] = ("Contract job did not run today",
                                    f"market:seed-futures-identity last ran {reg.get('last_run') or 'never'}")
        if fut:
            names = "; ".join(f"{f['market']} {f['expiry']} ({f['why']})" for f in fut[:6]) + (f" +{len(fut) - 6} more" if len(fut) > 6 else "")
            problems["roll:futures"] = ("Futures contracts not ready for collection", names)
        problems = self._routine_roll(problems, now)
        for key, (title, detail) in problems.items():
            inc = self.board.get(key)
            new = inc is None
            if new:
                inc = Incident(key, title, detail, now, cause="roll", kind="roll", link=self.link("admin/market-data/feed"))
                if key == "roll:futures" and self.quiet_roll is not None:   # the silent run did not fix it: tell its steps too
                    inc.since, inc.actions, self.quiet_roll = self.quiet_roll.since, self.quiet_roll.actions, None
            else:
                inc.detail = detail
            if now - self.caught_up.get("roll:seed", now - REGISTER_EVERY) >= REGISTER_EVERY:
                self.caught_up["roll:seed"] = now
                ok, out = self.run_text(["market:seed-futures-identity", "--no-policies"])
                inc.act(now, f"ran the contract job → {'✔' if ok else 'FAILED'} {out[-140:]}")
            self.board.start(inc, now) if new else self.board.show(inc, now)
        for key in [k for k in self.board.open if k in ("roll:job", "roll:futures") and k not in problems]:
            self.board.get(key).act(now, "✔ every panel contract registered and collectable")
            self.board.fix(key, now)
        short = {o["underlying"]: o for o in (c.get("options") or [])}
        for name, o in short.items():
            key = f"roll:options:{name}"
            detail = f"{o['have']} of {o['expected']} expiries collected in the last 10 min (control panel: {o['expected']})"
            inc = self.board.get(key)
            if inc is None:
                inc = Incident(key, f"Option expiries short — {name}", detail, now, cause="roll_options", kind="roll",
                               link=self.link("admin/market-data/feed"))
                inc.act(now, "watching every 2 min; the capture asks the broker for the next expiries each minute")
                self.board.start(inc, now)
            else:
                inc.detail = detail
                self.board.show(inc, now)
        for key in [k for k in self.board.open if k.startswith("roll:options:") and k[13:] not in short]:
            self.board.get(key).act(now, "✔ every expiry the panel asks for is collected")
            self.board.fix(key, now)

    def _routine_roll(self, problems: dict, now: datetime) -> dict:
        """Every expiry leaves the nearest N one short until the contract job runs (30 Dec 2026: an alert after each expiry
        for a thing the guard fixed in 2 min). First sight: run the job, no message. Returns the problems still to report."""
        if "roll:futures" not in problems:
            if self.quiet_roll is not None:   # fixed: counted in the playbook, nothing sent
                self.quiet_roll.state, self.quiet_roll.ended = "fixed", now
                self.board.playbook.record(self.quiet_roll)
                self.quiet_roll = None
            return problems
        ran = self.caught_up.get("roll:seed")
        if ("roll:job" in problems or self.quiet_roll is not None or self.board.get("roll:futures")
                or (ran is not None and now - ran < REGISTER_EVERY)):
            return problems   # the daily job is overdue, or the job already ran and did not help: a real fault
        title, detail = problems["roll:futures"]
        self.quiet_roll = Incident("roll:futures", title, detail, now, cause="roll", kind="roll")
        self.caught_up["roll:seed"] = now
        ok, out = self.run_text(["market:seed-futures-identity", "--no-policies"])
        self.quiet_roll.act(now, f"ran the contract job → {'✔' if ok else 'FAILED'} {out[-140:]}")
        return {k: v for k, v in problems.items() if k != "roll:futures"} if ok else problems

    def _front(self, missing: list[dict], now: datetime) -> None:
        """A front-month contract not collected: the guard runs the contract registration until it is."""
        names = {m["contract"]: m for m in missing}
        for contract, m in names.items():
            key = f"front:{contract}"
            inc = self.board.get(key)
            new = inc is None
            if new:
                inc = Incident(key, f"Front-month contract not collected — {contract}",
                               f"expires {m.get('expiry')} · {m.get('why')}", now, cause="front_missing", kind="front",
                               link=self.link("admin/market-data/feed"))
            if now - self.caught_up.get(key, now - REGISTER_EVERY) >= REGISTER_EVERY:
                self.caught_up[key] = now
                ok, out = self.run_text(["market:seed-futures-identity", "--no-policies"])
                inc.act(now, f"ran the contract registration → {'✔' if ok else 'FAILED'} {out[-140:]}")
            if new:
                self.board.start(inc, now)
            else:
                self.board.show(inc, now)
        for key in [k for k in self.board.open if k.startswith("front:") and k[6:] not in names]:
            self.caught_up.pop(key, None)
            self.board.get(key).act(now, "✔ the contract is collected now")
            self.board.fix(key, now)

