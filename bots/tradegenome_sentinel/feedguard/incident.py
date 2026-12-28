"""One Telegram message per incident, edited as it moves (owner 24 Nov 2026: "proper format; say what the worker did,
fixed or not; if not, the suggestion and how to fix; the worker is not for messages only").

An incident is opened by a check (option chains, stored bars), carries every repair step the guard took with its result,
and ends FIXED (the data flows again) or CLOSED (the session ended first: what was lost, the likely cause, what to do).
Sent through the ops bot (alerts/notify.py); if the ops bot cannot deliver, the trade bot carries it. The text is
plain (no Markdown), so a broker's error text can never break the message.
"""
from __future__ import annotations

import json
from dataclasses import asdict, dataclass, field
from datetime import datetime, timedelta, timezone
from pathlib import Path

IST = timezone(timedelta(hours=5, minutes=30))
EDIT_EVERY = timedelta(seconds=50)
LOG_EVERY = timedelta(minutes=30)
REOPEN_WITHIN = timedelta(minutes=30)   # the same problem back this soon continues its earlier message

# Likely cause and what the owner can do, by the kind of failure the guard last saw. Every guide names a page or a
# command; the guard has already tried the automatic steps before a guide is shown.
GUIDES: dict[str, tuple[str, list[str]]] = {
    "closed_by_clock": ("TradeGenome's market hours say this market is closed, but it is still trading.",
                        ["The guard captures with --force while the bars show trading, so data keeps coming.",
                         "Fix the hours for this run (MarketSession / config/sessions.json) — tell Claude."]),
    "login": ("No live broker session, and re-login did not bring it back.",
              ["Open Market data → Feed (/admin/market-data/feed) and check the broker status.",
               "On the T40: php artisan feed:ensure — it logs in again and says why if it cannot.",
               "If it says TOTP / MPIN / password: the broker credentials in .env need updating."]),
    "stale_contracts": ("The broker re-issued contracts; the instrument list still holds their old rows, which are no longer quoted.",
                        ["The guard resyncs the broker's instrument list by itself (old rows retired, never deleted) — wait one minute.",
                         "If it stays partial: php artisan instruments:sync-kotak on the T40, then check Market data → Capture status."]),
    "no_data": ("Both brokers answered without a usable chain.",
                ["Check the broker's status page (an outage or a holiday?).",
                 "Market data → Provider master: is a request limit reached (Requests sent)?",
                 "laravel.log on the T40 shows each broker's error."]),
    "stuck": ("A capture run was still busy with an earlier minute (slow or blocked on database locks), so the next "
              "minute could not start.",
              ["The guard stops a run stuck past 105 s by itself and captures again on the main broker.",
               "If it keeps coming back: laravel.log on the T40 — look for 'Deadlock' or 'Lock wait timeout'.",
               "On the T40: php artisan schedule:release-stale-locks --dry shows what is held."]),
    "disabled": ("Capture is switched off on the T40 (MARKETDATA_CAPTURE_ENABLED=false).",
                 ["Switch it on in the T40 .env, then php artisan config:cache."]),
    "bars_stale": ("No new 1-minute bars from the brokers for this market.",
                   ["The guard runs a catch-up sync every 5 min; bars missed meanwhile are filled by it later.",
                    "Market data → Provider master shows which broker refused and why.",
                    "Bars can always be fetched again later (market:backfill-history), unlike option chains."]),
    "feed_down": ("A broker session is down and re-login did not bring it back.",
                  ["Open the Feed page (link below): each broker's status and its last error.",
                   "On the T40: php artisan feed:ensure — logs in again and says why if it cannot.",
                   "TOTP / MPIN / password errors: the broker credentials in the T40 .env need updating."]),
    "job_stalled": ("A scheduled job stopped producing fresh output while its market is open.",
                    ["Open the Scheduler page (link below): last run and last error of the job.",
                     "A leftover lock is released by the guard by itself; if it keeps stalling, tell Claude."]),
    "quotes_stale": ("Per-expiry futures quotes (open interest, depth, circuit limits) are not being stored — these "
                     "cannot be fetched later: every minute missed is lost.",
                     ["The guard runs the quote poll itself every 5 min and shows the broker's answer above.",
                      "\"Tokens max limit exceeded\" = more than 50 contracts in one SmartAPI request (fixed 27 Nov by "
                      "batching): if it is back, tell Claude.",
                      "A login / session error: the Feed page (link below) and php artisan feed:ensure on the T40."]),
    "quotes_backup": ("SmartAPI refused or left out some futures quotes; the poll took them from the next source "
                      "(Kotak: every field; Fyers: price, bid/ask and volume only).",
                      ["Nothing to do while it holds: no minute is lost.",
                       "\"without open interest\" = Kotak could not carry it either; that minute's OI is gone.",
                       "If it lasts all day: the Feed page (link below) shows SmartAPI's status; tell Claude."]),
    "roll": ("A contract the control panel collects is not registered yet, or the daily contract job did not run "
             "(new expiries list every month; quotes / OI cannot be fetched later).",
             ["The guard runs the contract job (market:seed-futures-identity) itself every 30 min until fixed.",
              "Still failing: the broker's instrument list was not updated today (morning sync) — tell Claude."]),
    "roll_options": ("An option chain collects fewer expiries than the control panel asks for.",
                     ["Often the broker lists fewer expiries than asked (e.g. near a monthly expiry) — then lower the "
                      "count on the control panel.",
                      "Otherwise one broker refused that expiry: Market data → Feed shows the capture errors."]),
    "front_missing": ("A product's front-month futures contract is not being collected (no broker token, often because "
                      "the broker reused an expired contract's token).",
                      ["The guard runs the contract registration (market:seed-futures-identity) every 30 min until it is "
                       "collected; expired holders of a reused token are released by it.",
                       "Still missing after that: the broker's scrip master does not list it yet, or tell Claude."]),
    "page_failed": ("A market-data health check itself failed (the page cannot read its data).",
                    ["Open the page (link below) to see the error; laravel.log on the T40 has the details."]),
    "viewer_down": ("The chart page's process stopped answering (stuck, or the T40 is overloaded).",
                    ["The guard restarts it by itself (up to 3 times).",
                     "If it keeps failing: on the T40, systemctl status sentinel@viewer-<market> and its log in "
                     "storage/bot-sentinel/logs/.",
                     "High load on the T40 (uptime) slows every page — tell Claude what else is running."]),
    "viewer_stale": ("The chart page answers but no new prices arrive (CoinDCX feed or the viewer's stream).",
                     ["The guard restarts the CoinDCX feed (all markets stale) or this viewer (one market).",
                      "CoinDCX's own status (an exchange outage) cannot be fixed from here — the data is filled from "
                      "CoinDCX history when it is back."]),
    "coindcx_key": ("CoinDCX refuses the key. The keys are bound to one IP address and the home line's IP changes "
                    "(it did on 29 Nov: 49.37.0.59 → 49.37.3.187).",
                    ["CoinDCX → Settings → API keys: set each key's allowed IP to the IP shown above (both keys).",
                     "Or create a new key bound to it and put it in bots/tradegenome_sentinel/.env on the T40.",
                     "Until then: watch your trades in the CoinDCX app; SLs already on CoinDCX still work."]),
    "coindcx_down": ("CoinDCX's account API does not answer (their outage, or the T40's internet).",
                     ["The guard keeps checking every minute.",
                      "Check the CoinDCX app works; if it does, check the T40's internet."]),
    "coindcx_side": ("CoinDCX's own server is failing for the trade history Sentinel builds your positions from "
                     "(their outage: they answer HTTP 5xx / time out). The keys work; nothing on the T40 can fix this.",
                     ["The guard checks every minute and says FIXED the moment CoinDCX answers again. "
                      "It does not restart anything: that cannot help.",
                      "Until then: watch your trades in the CoinDCX app; SLs and TPs already on CoinDCX still work.",
                      "Markets that still read are kept up to date; a failing market shows its last good view."]),
    "account_sync_error": ("The account job is running but every pass fails on our side (see the error above).",
                           ["The guard reports it; a restart does not fix an error that repeats.",
                            "On the T40: storage/bot-sentinel/logs/account.service.log — tell Claude the error line."]),
    "account_job": ("The account job (sentinel@account) stopped writing the positions view while the keys work.",
                    ["The guard restarts it by itself.",
                     "If that fails: on the T40, journalctl -u sentinel@account; storage/bot-sentinel/logs/account.service.log."]),
    "mysql_down": ("The database is not running.",
                   ["The guard starts it by itself.",
                    "If it does not start: on the T40, sudo systemctl status mysql; journalctl -u mysql (disk full?)."]),
    "resources": ("The T40 is busy (load, memory or disk) just before the open; captures may run slow.",
                  ["The busiest processes are named above with how long they have run.",
                   "A chart page or worker 'started N min ago' is rebuilding after a restart and settles by itself.",
                   "Anything else long-running and unexpected can be stopped — tell Claude which."]),
    "not_ready": ("A feed source or service failed its pre-open check and the automatic fix did not clear it.",
                  ["Each ✖ line above says what failed; the steps under 'What the guard did' say what was tried.",
                   "Brokers: open the Feed page (link below) or run php artisan feed:ensure on the T40.",
                   "Resources: the top processes are named — a stray job can be stopped; tell Claude."]),
    "store_stale": ("The CoinDCX minutes reach the charts but are not copied into the database (the copy job is stuck "
                    "or failing).",
                    ["The guard runs the copy job itself every 3 min and releases a leftover scheduler lock.",
                     "If it keeps failing: laravel.log on the T40 names the error of marketdata:ingest-coindcx-bus.",
                     "Nothing is lost while the feed bus keeps the minutes; the copy catches up when it runs."]),
    "unknown": ("The repair attempts did not bring the data back.",
                ["laravel.log and storage/bot-sentinel/logs/supervisor.log on the T40 show the errors.",
                 "Tell Claude: the incident text above has the times and every step tried."]),
}


def hm(t: datetime) -> str:
    return t.astimezone(IST).strftime("%H:%M")


@dataclass
class Incident:
    key: str                    # e.g. "chains:mcx", "bars:MCX GOLD futures (4 Dec 2026 contract)"
    title: str                  # "MCX option chains not captured"
    detail: str                 # "Natural gas · Crude oil · Gold · Silver — run mcx, broker SmartAPI"
    since: datetime
    actions: list[tuple[datetime, str]] = field(default_factory=list)
    lost: list[datetime] = field(default_factory=list)
    # minutes captured but short of an expiry: the data is kept, so they are not "lost" (owner 7 Dec 2026: "so no data
    # lost?" after "lost 56 min" for SENSEX 31 Dec, whose 21 strikes were captured every minute)
    partial: list[datetime] = field(default_factory=list)
    cause: str = "unknown"
    state: str = "open"         # open · fixed · closed
    ended: datetime | None = None
    link: str | None = None      # the page where the owner can see / fix it
    kind: str = ""               # chains · bars · feed · job · page — what the playbook learns per
    msg_id: int | None = None
    bot: str = "ops"
    sent_text: str = ""
    sent_at: datetime | None = None
    logged: tuple | None = None  # (state, steps) of the last log line; not kept across a guard restart
    logged_at: datetime | None = None
    before: str = ""             # what the playbook remembers about this kind of problem
    reason: str = ""             # why a dismissed incident was not a fault (an exchange holiday, the session ended)

    def fixed_by(self) -> str:
        """The step that brought the data back: the last step marked ✔, else 'came back by itself'."""
        for _, text in reversed(self.actions):
            if " → ✔" in text:
                return text.split(" → ")[0]
            if text.startswith("✔ ") and " → " in text:
                return text[2:].split(" → ")[0]
        return "came back by itself"

    def act(self, at: datetime, text: str) -> None:
        self.actions.append((at, text))

    def render(self, now: datetime) -> str:
        icon = {"open": "🔴", "fixed": "✅", "closed": "⚠️", "dismissed": "⚪"}[self.state]
        lines = [f"{icon} {self.title}", self.detail]
        if self.kind != "ready":
            lines.append(f"Since {hm(self.since)} IST" + (f" · {len(self.lost)} min lost so far" if self.lost and self.state == "open" else "")
                         + (f" · {len(self.partial)} min partial (captured, one expiry short)" if self.partial and self.state == "open" else ""))
        lines += ["", "What the guard did:"]
        shown = self.actions[-8:]
        if len(self.actions) > len(shown):
            lines.append(f"• … {len(self.actions) - len(shown)} earlier steps")
        lines += [f"• {hm(t)} {text}" for t, text in shown] or (["• nothing needed — every check passed"]
                                                               if self.kind == "ready" and self.state == "fixed"
                                                               else ["• nothing yet (checking)"])
        lines.append("")
        lost = _ranges(self.lost)
        if self.state == "dismissed":
            lines.append(f"Status: CLOSED at {hm(self.ended or now)} IST — not a fault: {self.reason}")
        elif self.kind == "ready":
            if self.state == "fixed":
                lines.append(f"Status: READY ({hm(self.ended or now)} IST)")
            elif self.state == "closed":
                lines.append("Status: NOT READY when the market opened — still being fixed (see the incident messages)")
            else:
                lines.append(f"Status: NOT READY yet — checking and fixing every 3 min (checked {hm(now)} IST)")
        elif self.state == "fixed":
            lines.append(f"Status: FIXED at {hm(self.ended)} IST" + (f" — lost {len(self.lost)} min ({lost})" if self.lost else " — nothing lost")
                         + (f"; {len(self.partial)} min partial ({_ranges(self.partial)}), data kept" if self.partial else ""))
        elif self.state == "closed":
            lines.append(f"Status: NOT FIXED before the market closed — lost {len(self.lost)} min ({lost})")
        else:
            lines.append(f"Status: NOT FIXED yet — trying again every minute (checked {hm(now)} IST)")
        if self.state not in ("fixed", "dismissed"):
            cause, steps = GUIDES.get(self.cause, GUIDES["unknown"])
            lines += [f"Likely cause: {cause}", "What you can do:"] + [f"{i}. {s}" for i, s in enumerate(steps, 1)]
        if self.before:
            lines.append(f"Seen before: {self.before}")
        if self.link:
            lines.append(f"Open: {self.link}")
        return "\n".join(lines)


def _ranges(ms: list[datetime]) -> str:
    out, ms = [], sorted(set(ms))
    for m in ms:
        if out and (m - out[-1][1]) == timedelta(minutes=1):
            out[-1][1] = m
        else:
            out.append([m, m])
    return ", ".join(hm(a) if a == b else f"{hm(a)}–{hm(b)}" for a, b in out)


class Playbook:
    """What the guard learned (owner 24 Nov: "learn for next same type of problem"): per kind of problem + cause,
    how often it happened, how often each step fixed it, how long it took. The next incident of the same kind shows
    it ("Seen before: …") and the repair ladders try the step that fixed it most often first."""

    def __init__(self, path: Path | None) -> None:
        self.path = path
        self.data: dict = {}
        if path and path.exists():
            try:
                self.data = json.loads(path.read_text(encoding="utf-8"))
            except (OSError, ValueError):
                self.data = {}

    def _key(self, inc: Incident) -> str:
        return f"{inc.kind}:{inc.cause}"

    def record(self, inc: Incident) -> None:
        e = self.data.setdefault(self._key(inc), {"seen": 0, "fixed": 0, "closed": 0, "fixed_by": {}, "last": None})
        e["seen"] += 1
        if inc.state == "fixed":
            e["fixed"] += 1
            by = inc.fixed_by()
            e["fixed_by"][by] = e["fixed_by"].get(by, 0) + 1
            mins = int(((inc.ended or inc.since) - inc.since).total_seconds() // 60)
            e["last"] = {"at": (inc.ended or inc.since).isoformat(), "fixed_by": by, "minutes": mins}
        else:
            e["closed"] += 1
            e["last"] = {"at": (inc.ended or inc.since).isoformat(), "fixed_by": None, "minutes": None}
        if self.path:
            try:
                self.path.write_text(json.dumps(self.data, indent=1), encoding="utf-8")
            except OSError:
                pass

    def best(self, kind: str, cause: str) -> str | None:
        fixed_by = (self.data.get(f"{kind}:{cause}") or {}).get("fixed_by") or {}
        steps = {k: v for k, v in fixed_by.items() if k != "came back by itself"}
        return max(steps, key=steps.get) if steps else None

    def summary(self, inc: Incident) -> str:
        e = self.data.get(self._key(inc))
        if not e or not e.get("seen"):
            return ""
        last = e.get("last") or {}
        when = datetime.fromisoformat(last["at"]).astimezone(IST).strftime("%d %b %H:%M") if last.get("at") else "?"
        how = (f"fixed by \"{last['fixed_by']}\" in {last['minutes']} min" if last.get("fixed_by") else "not fixed before close")
        best = self.best(inc.kind, inc.cause)
        return (f"{e['seen']} time(s), fixed {e['fixed']}; last {when} IST, {how}"
                + (f"; best fix so far: {best}" if best else ""))


class Board:
    """Posts each incident once and edits it as it changes (at most every ~50 s, always at FIXED / CLOSED)."""

    def __init__(self, post, edit, log=lambda m: None, playbook: Playbook | None = None, path: Path | None = None) -> None:
        self.post, self.edit, self.log = post, edit, log
        self.playbook = playbook or Playbook(None)
        self.path = path        # open incidents kept across a guard restart (a deploy), so each message is followed to its end
        self.open: dict[str, Incident] = self._load()
        self.recent: dict[str, Incident] = {}   # fixed / closed incidents, by key, for REOPEN_WITHIN

    def _load(self) -> dict[str, Incident]:
        if not self.path or not self.path.exists():
            return {}
        try:
            raw = json.loads(self.path.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            return {}
        out = {}
        for d in raw:
            dt = lambda v: None if v is None else datetime.fromisoformat(v)  # noqa: E731
            d["since"], d["ended"], d["sent_at"] = dt(d["since"]), dt(d.get("ended")), dt(d.get("sent_at"))
            d["actions"] = [(dt(t), x) for t, x in d.get("actions", [])]
            d["lost"] = [dt(t) for t in d.get("lost", [])]
            d["partial"] = [dt(t) for t in d.get("partial", [])]
            inc = Incident(**{k: v for k, v in d.items() if k in Incident.__dataclass_fields__})
            out[inc.key] = inc
        return out

    def _save(self) -> None:
        if not self.path:
            return
        def enc(v):
            return v.isoformat() if isinstance(v, datetime) else v
        rows = []
        for inc in self.open.values():
            d = asdict(inc)
            d["since"], d["ended"], d["sent_at"] = enc(inc.since), enc(inc.ended), enc(inc.sent_at)
            d.pop("logged"), d.pop("logged_at")
            d["actions"] = [(enc(t), x) for t, x in inc.actions]
            d["lost"] = [enc(t) for t in inc.lost]
            d["partial"] = [enc(t) for t in inc.partial]
            rows.append(d)
        try:
            self.path.write_text(json.dumps(rows), encoding="utf-8")
        except OSError:
            pass

    def get(self, key: str) -> Incident | None:
        return self.open.get(key)

    def start(self, inc: Incident, now: datetime) -> Incident:
        old = self.recent.pop(inc.key, None)
        if old and old.ended and now - old.ended <= REOPEN_WITHIN:
            old.state, old.ended, old.cause = "open", None, inc.cause
            old.detail = inc.detail
            old.act(now, "the same problem is back")
            old.actions += inc.actions
            self.open[inc.key] = old
            self.show(old, now, force=True)
            return old
        inc.before = self.playbook.summary(inc)
        self.open[inc.key] = inc
        self.show(inc, now, force=True)
        return inc

    def fix(self, key: str, now: datetime) -> None:
        inc = self.open.pop(key, None)
        if inc:
            inc.state, inc.ended = "fixed", now
            self.playbook.record(inc)
            self.recent[key] = inc
            self.show(inc, now, force=True)

    def dismiss(self, key: str, now: datetime, reason: str) -> None:
        """Not a fault after all (the market is closed: a holiday, or the session ended): CLOSED with the reason.
        The playbook does not count it as a fix."""
        inc = self.open.pop(key, None)
        if inc:
            inc.state, inc.ended, inc.reason = "dismissed", now, reason
            self.show(inc, now, force=True)

    def close(self, key: str, now: datetime) -> None:
        inc = self.open.pop(key, None)
        if inc:
            inc.state, inc.ended = "closed", now
            self.playbook.record(inc)
            self.recent[key] = inc
            self.show(inc, now, force=True)

    def show(self, inc: Incident, now: datetime, force: bool = False) -> None:
        text = inc.render(now)
        if text == inc.sent_text or (not force and inc.sent_at and now - inc.sent_at < EDIT_EVERY):
            return
        if inc.msg_id is None:
            status, mid = self.post(text, "ops")
            if status != "sent":
                status, mid = self.post(text, "trade")
                inc.bot = "trade"
            inc.msg_id = mid
        else:
            self.edit(inc.msg_id, text, inc.bot)
        # the message is edited every minute (its clock and figures move); the log gets a line only when something happened
        # or was tried, or half an hour passed (28 Dec 2026: 1,435 lines a day for one incident)
        news = (inc.state, len(inc.actions))
        if force or news != inc.logged or inc.logged_at is None or now - inc.logged_at >= LOG_EVERY:
            self.log(text.replace("\n", " | "))
            inc.logged, inc.logged_at = news, now
        inc.sent_text, inc.sent_at = text, now
        self._save()

    def tick(self, now: datetime) -> None:
        self.recent = {k: v for k, v in self.recent.items() if v.ended and now - v.ended <= REOPEN_WITHIN}
        for inc in list(self.open.values()):
            self.show(inc, now)


def page_link(path: str) -> str | None:
    """The app address of a TradeGenome page (config/app_map.json; never a hard-coded host): phone link when the
    public address is known, else this machine's."""
    from bots.tradegenome_sentinel import appmap
    try:
        port = appmap.port_of("journal")
        return appmap.app_url(port, path) or appmap.local_url(port, path)
    except Exception:  # noqa: BLE001 - a missing link never stops a message
        return None


LOGS = Path(__file__).resolve().parents[3] / "storage" / "bot-sentinel" / "logs"
PLAYBOOK = LOGS / "feedguard_playbook.json"


def telegram_board(log=lambda m: None, name: str | None = None) -> Board:
    from bots.tradegenome_sentinel.alerts import notify

    def post(text, bot):
        return notify.telegram_post(text, bot=bot)

    def edit(mid, text, bot):
        return notify.telegram_edit(mid, text, bot=bot)

    return Board(post, edit, log, Playbook(PLAYBOOK), LOGS / f"incidents_{name}.json" if name else None)
