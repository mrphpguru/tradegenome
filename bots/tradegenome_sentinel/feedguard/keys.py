"""CoinDCX keys and the account view, watched (owner 30 Nov 2026: "Feed Guard must take care of this. If a problem is
found it must alert me on interval till fixed").

Found 30 Nov: both CoinDCX keys were refused (HTTP 401 "Invalid credentials") for ~40 h after the home line's IP
changed (the keys are bound to one IP), and nothing said so: Place SL, Close, the trailing SL and the auto job could not
see a position. Every CHECK_EVERY this reads, with each key, the futures wallets (read-only; no order path is touched):

  KEY REFUSED   401/403 twice in a row → one incident message (the Board edits it), the likely cause (IP changed) with
                this line's public IP now, and what to do; a ringing reminder every REMIND_EVERY until both keys read.
  NOT REACHABLE any other failure for UNREACHABLE_AFTER → the same, cause "CoinDCX not reachable".
  ACCOUNT VIEW  the lots view the account job writes is older than LOTS_STALE while the keys read → the account job
                is restarted once, then every RETRY_EVERY (at most MAX_RESTARTS), with reminders as above.
Fixed = every check passes again: the message says FIXED and the reminders stop.
"""
from __future__ import annotations

import json
import os
import time
import urllib.request
from datetime import datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.feedguard.incident import Board, Incident

CHECK_EVERY = timedelta(seconds=60)
REMIND_EVERY = timedelta(minutes=30)
UNREACHABLE_AFTER = timedelta(minutes=5)
LOTS_STALE = timedelta(minutes=10)
RETRY_EVERY = timedelta(minutes=10)
MAX_RESTARTS = 3
IP_EVERY = timedelta(minutes=10)
HEALTH = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "logs" / "keys_health.json"  # the Connections page reads it
KEYS = (("read", "Read key (COINDCX_API_KEY): balances, positions, orders"),
        ("trade", "Trade key (COINDCX_TRADE_KEY): Place SL, Close, trailing SL, auto trade"))


def _read(which: str) -> None:
    from bots.tradegenome_sentinel.account import client  # noqa: PLC0415
    creds = None
    if which == "trade":
        from bots.tradegenome_sentinel.protect import orders  # noqa: PLC0415
        creds = orders.credentials()
    client.wallets(creds=creds)


def public_ip(opener=urllib.request.urlopen) -> str | None:
    """This line's public IP now (the keys must be bound to it). Nothing is sent but the request itself."""
    try:
        with opener("https://api.ipify.org", timeout=5) as r:
            return r.read().decode().strip()[:45] or None
    except Exception:  # noqa: BLE001
        return None


def lots_age_s() -> float | None:
    from bots.tradegenome_sentinel.account.lots import LOTS_VIEW  # noqa: PLC0415
    try:
        return time.time() - LOTS_VIEW.stat().st_mtime
    except OSError:
        return None


def account_status() -> dict:
    """What the account job last said about itself: its last failed pass (account_sync_state.json) and the markets
    whose fills CoinDCX did not serve (account_lots.json "failing")."""
    from bots.tradegenome_sentinel.account.lots import LOTS_VIEW  # noqa: PLC0415
    out: dict = {}
    for path, key in ((LOTS_VIEW.parent / "account_sync_state.json", "last_error"), (LOTS_VIEW, "failing")):
        try:
            out[key] = json.loads(path.read_text(encoding="utf-8")).get(key)
        except (OSError, ValueError, AttributeError):
            pass
    return out


def coindcx_side(error: str) -> bool:
    """CoinDCX's server failing or not answering (not our keys, not our code)."""
    from bots.tradegenome_sentinel.account.client import transient  # noqa: PLC0415
    return transient(Exception(error))


def refused(e: Exception) -> bool:
    s = str(e)
    return "HTTP 401" in s or "HTTP 403" in s or "Invalid credentials" in s


class KeyWatch:
    def __init__(self, board: Board, read=_read, ip=public_ip, lots_age=lots_age_s, restart=None, remind=None,
                 health_path: Path | None = None, account=None) -> None:
        from bots.tradegenome_sentinel.feedguard.viewers import restart_unit  # noqa: PLC0415
        self.board, self.read, self.ip, self.lots_age = board, read, ip, lots_age
        self.account = account or (lambda: {})   # account_status(): the account job's own last error / failing markets
        self.restart = restart or restart_unit
        self.remind = remind  # remind(inc, text): a new ringing message under the incident
        self.last: datetime | None = None
        self.bad: dict[str, tuple[datetime, int, str]] = {}  # key -> (first bad, looks in a row, why)
        self.reminded: dict[str, datetime] = {}
        self.restarts: list[datetime] = []
        self.health: dict = {}
        self.health_path = health_path
        self.since: dict[str, datetime] = {}
        self.ip_now: str | None = None
        self.ip_at: datetime | None = None

    def tick(self, now: datetime) -> dict:
        if self.last and now - self.last < CHECK_EVERY:
            return self.health
        self.last = now
        problems: dict[str, tuple[str, str, str, str]] = {}  # key -> (title, detail, cause, kind)
        ok_keys = 0
        for which, label in KEYS:
            try:
                self.read(which)
                ok_keys += 1
                self.health[which] = "ok"
                continue
            except Exception as e:  # noqa: BLE001 - every failure is a finding
                why = str(e)[:160]
                self.health[which] = why
            first, n, _ = self.bad.get(f"key:{which}", (now, 0, ""))
            self.bad[f"key:{which}"] = (first, n + 1, why)
            if refused(Exception(why)) and n + 1 >= 2:
                problems["coindcx:keys"] = ("CoinDCX refuses Sentinel's keys", label, "coindcx_key", "account")
            elif not refused(Exception(why)) and now - first >= UNREACHABLE_AFTER:
                problems.setdefault("coindcx:keys", ("CoinDCX account not reachable", f"{label}: {why}", "coindcx_down", "account"))
        if "coindcx:keys" in problems and sum(1 for w, _ in KEYS if self.health.get(w) != "ok") == 2:
            title, _, cause, kind = problems["coindcx:keys"]
            problems["coindcx:keys"] = (title, "Both keys: " + "; ".join(lbl for _, lbl in KEYS), cause, kind)
        age = self.lots_age()
        self.health["lots_age_s"] = None if age is None else int(age)
        if ok_keys == len(KEYS):
            lots = self._lots_problem(now, age)
            if lots:
                problems["coindcx:lots"] = lots
        for k in [k for k in self.bad if k.startswith("key:") and self.health.get(k[4:]) == "ok"]:
            del self.bad[k]

        for k, (title, detail, cause, kind) in problems.items():
            inc = self.board.get(k)
            if inc is None:
                ip = self.ip() if cause == "coindcx_key" else None
                inc = Incident(k, title, detail + (f"\nThis line's public IP now: {ip}" if ip else ""), now, cause=cause, kind=kind)
                inc.act(now, "noticed: " + ("; ".join(f"{w} key: {self.health[w]}" for w, _ in KEYS if self.health.get(w) != "ok")
                                            or detail))
                self.board.start(inc, now)
                self.reminded[k] = now
            if inc.cause != cause:   # the diagnosis moved (e.g. our job stuck → CoinDCX failing): the message follows
                inc.act(now, f"diagnosis now: {detail}")
                inc.cause = cause
            inc.detail = detail
            if cause == "account_job":
                self._restart_account(inc, now)
            if self.remind and now - self.reminded.get(k, now) >= REMIND_EVERY:
                self.reminded[k] = now
                since = int((now - inc.since).total_seconds() // 60)
                side = (" It is CoinDCX's own server failing (their side) — nothing to restart; the guard says FIXED the "
                        "moment it answers." if inc.cause == "coindcx_side" else "")
                self.remind(inc, f"🔔 Still not fixed ({since // 60} h {since % 60} min): {inc.title}.{side} "
                                 "Sentinel cannot see or protect your CoinDCX trades until it is. Steps in the message above.")
            self.board.show(inc, now)
        for k in [k for k in list(self.board.open) if k.startswith("coindcx:") and k not in problems]:
            inc = self.board.get(k)
            inc.act(now, "✔ every check reads CoinDCX again")
            self.reminded.pop(k, None)
            self.board.fix(k, now)
        if "coindcx:lots" not in problems:
            self.restarts.clear()
        self.board.tick(now)
        self.health["problems"] = sorted(problems)
        self._write(now)
        return self.health

    def _write(self, now: datetime) -> None:
        """keys_health.json for the Connections page (docs/api-work/19): per key ok / the refusal and since when, IP."""
        if self.health_path is None:
            return
        if self.ip_at is None or now - self.ip_at >= IP_EVERY:
            self.ip_now, self.ip_at = self.ip() or self.ip_now, now
        keys = {}
        for which, _ in KEYS:
            ok = self.health.get(which) == "ok"
            if ok:
                self.since.pop(which, None)
            else:
                self.since.setdefault(which, now)
            keys[which] = {"ok": ok, "why": None if ok else self.health.get(which),
                           "since": None if ok else self.since[which].isoformat()}
        doc = {"keys": keys, "ip": self.ip_now, "checked_at": now.isoformat(), "lots_age_s": self.health.get("lots_age_s")}
        try:
            self.health_path.parent.mkdir(parents=True, exist_ok=True)
            tmp = self.health_path.with_suffix(".tmp")
            tmp.write_text(json.dumps(doc), encoding="utf-8")
            os.replace(tmp, self.health_path)
        except OSError:
            pass

    def _lots_problem(self, now: datetime, age: float | None) -> tuple[str, str, str, str] | None:
        """Why the positions view is old, from what the account job itself reports — before any restart:
        CoinDCX failing (their side: report, never restart) · our pass failing (report) · the job not writing (restart).
        3 Dec 2026: CoinDCX answered HTTP 500 on futures/trades for 36 min; the guard blamed the job and restarted it
        three times for nothing."""
        title = "Sentinel's view of your CoinDCX positions is old"
        st = self.account() or {}
        stale_s = LOTS_STALE.total_seconds()
        failing = {}
        for mk, f in (st.get("failing") or {}).items():
            since = (now.timestamp() * 1000 - int(f.get("since_ms") or 0)) / 1000
            if since >= stale_s:
                failing[mk] = (f.get("error") or "", since)
        if age is not None and age <= stale_s:
            if not failing:
                return None
            names = ", ".join(sorted(failing))
            err = next(iter(failing.values()))[0]
            mins = int(max(s for _, s in failing.values()) // 60)
            cause = "coindcx_side" if all(coindcx_side(e) for e, _ in failing.values()) else "account_sync_error"
            return (title, f"{names}: last good view {mins} min old — {err[:160]}", cause, "account")
        what = "lots view " + ("missing" if age is None else f"{int(age // 60)} min old")
        last = st.get("last_error") or {}
        try:
            recent = (now - datetime.fromisoformat(last["utc"])).total_seconds() < 120
        except (KeyError, TypeError, ValueError):
            recent = False
        if recent:   # the job is alive and says why each pass fails
            err = str(last.get("error") or "")
            return (title, f"{what} — every pass fails: {err[:160]}",
                    "coindcx_side" if coindcx_side(err) else "account_sync_error", "account")
        return (title, what, "account_job", "account")

    def _restart_account(self, inc: Incident, now: datetime) -> None:
        if self.restarts and now - self.restarts[-1] < RETRY_EVERY:
            return
        if len(self.restarts) >= MAX_RESTARTS:
            if len(self.restarts) == MAX_RESTARTS:
                inc.act(now, f"{MAX_RESTARTS} restarts did not fix it — stopping here; it needs a look")
                self.restarts.append(now)
            return
        ok, out = self.restart("sentinel@account")
        self.restarts.append(now)
        inc.act(now, f"restart the account job (sentinel@account) → {'✔ done' if ok else 'FAILED: ' + out}")
