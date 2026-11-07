"""Calendar sources (62_NEWS_RISK.md §1, §3, §8). Every function returns plain rows; nothing here decides anything.

Row: {"source", "type", "event_key", "title", "utc_ms", "tz_name", "local_time", "uid", "ff_impact", "forecast", "previous"}
"""
from __future__ import annotations

import hashlib
import html
import json
import re
import urllib.error
import urllib.request
from dataclasses import dataclass
from datetime import date, datetime, time, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.news import catalog

UA = "TradeGenomeSentinel/1.0 (personal economic-calendar alerts)"
FF_JSON = "https://nfs.faireconomy.media/ff_calendar_thisweek.json"
FF_ICS = "https://nfs.faireconomy.media/ff_calendar_thisweek.ics"
FED = "https://www.federalreserve.gov/monetarypolicy/fomccalendars.htm"
EIA_WPSR = "https://www.eia.gov/petroleum/supply/weekly/schedule.php"
BLS_FILE = Path(__file__).with_name("bls_dates.json")
CLIENT_VERSION = "news-1.0"


@dataclass
class Fetched:
    url: str
    status: int | None
    body: bytes
    etag: str
    not_modified: bool
    error: str
    at_ms: int

    @property
    def sha256(self) -> str:
        return hashlib.sha256(self.body).hexdigest() if self.body else ""


def fetch(url: str, now_ms: int, etag: str = "", opener=urllib.request.urlopen, timeout: int = 25) -> Fetched:
    """One GET with an honest User-Agent and If-None-Match. Never raises: the error is in the result."""
    headers = {"User-Agent": UA, "Accept": "*/*"}
    if etag:
        headers["If-None-Match"] = etag
    try:
        with opener(urllib.request.Request(url, headers=headers), timeout=timeout) as r:
            return Fetched(url, r.status, r.read(), r.headers.get("ETag", "") or "", False, "", now_ms)
    except urllib.error.HTTPError as e:
        if e.code == 304:
            return Fetched(url, 304, b"", etag, True, "", now_ms)
        return Fetched(url, e.code, b"", "", False, f"HTTP {e.code}", now_ms)
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:
        return Fetched(url, None, b"", "", False, f"{type(e).__name__}: {str(e)[:200]}", now_ms)


def _ms(dt: datetime) -> int:
    return int(dt.timestamp() * 1000)


def _row(source, t, title, utc_ms, local, uid="", impact="", forecast="", previous="") -> dict:
    return {"source": source, "type": t.key, "event_key": catalog.event_key(t, utc_ms), "title": title, "utc_ms": utc_ms,
            "tz_name": "America/New_York", "local_time": local, "uid": uid, "ff_impact": impact,
            "forecast": forecast, "previous": previous}


def parse_ff_json(body: bytes) -> tuple[list[dict], tuple[int, int] | None]:
    """(our rows, the file's week span in UTC ms). Times carry the New York offset, e.g. 2026-11-06T08:30:00-05:00.
    Events outside the catalogue are dropped here; the raw file keeps them."""
    data = json.loads(body.decode("utf-8"))
    out, times = [], []
    for e in data:
        try:
            dt = datetime.fromisoformat(str(e["date"]))
        except (KeyError, ValueError):
            continue
        times.append(_ms(dt))
        t = catalog.classify(str(e.get("title") or ""), str(e.get("country") or ""))
        if t is None or str(e.get("impact")) == "Holiday":
            continue
        out.append(_row("ff_json", t, str(e["title"]).strip(), _ms(dt), str(e["date"]), "",
                        str(e.get("impact") or ""), str(e.get("forecast") or ""), str(e.get("previous") or "")))
    span = (min(times), max(times)) if times else None
    return out, span


_ICS_TITLE = re.compile(r"^[^A-Za-z]*(?:[A-Z]{2} )?(.*)$")


def parse_ff_ics(body: bytes) -> dict[tuple[int, str], str]:
    """(utc_ms, title) → the ICS UID, the only per-event id Forex Factory publishes."""
    text = body.decode("utf-8", "replace").replace("\r\n", "\n").replace("\n ", "")
    out = {}
    for block in text.split("BEGIN:VEVENT")[1:]:
        uid = re.search(r"^UID:(.+)$", block, re.M)
        summ = re.search(r"^SUMMARY:(.*)$", block, re.M)
        start = re.search(r"^DTSTART;TZID=([^:]+):(\d{8}T\d{6})$", block, re.M)
        if not (uid and summ and start):
            continue
        tz = catalog.ZoneInfo(start.group(1))
        dt = datetime.strptime(start.group(2), "%Y%m%dT%H%M%S").replace(tzinfo=tz)
        title = _ICS_TITLE.match(summ.group(1).strip()).group(1).strip()
        out[(_ms(dt), title)] = uid.group(1).strip()
    return out


def attach_uids(rows: list[dict], uids: dict) -> list[dict]:
    return [r | {"uid": uids.get((r["utc_ms"], r["title"]), r["uid"])} for r in rows]


# ---- official ------------------------------------------------------------------------------------------------------

def _ny(d: date, hh: int, mm: int) -> tuple[int, str]:
    dt = datetime.combine(d, time(hh, mm), catalog.NY)
    return _ms(dt), dt.isoformat(timespec="minutes")


def parse_fed(body: bytes) -> list[dict]:
    """FOMC meetings from the Fed's calendar page: the decision 14:00 New York on the meeting's last day, the press
    conference 14:30 (held after every meeting since 2019; * marks the projections)."""
    text = body.decode("utf-8", "replace")
    out = []
    for m in re.finditer(r"(\d{4}) FOMC Meetings", text):
        year = int(m.group(1))
        seg = text[m.end():m.end() + 40000]
        nxt = re.search(r"\d{4} FOMC Meetings", seg)
        seg = seg[:nxt.start()] if nxt else seg
        for mon, days in re.findall(r"fomc-meeting__month[^>]*><strong>([^<]+)</strong>.*?fomc-meeting__date[^>]*>([^<]+)<", seg, re.S):
            mon_name = mon.strip().split("/")[-1]
            dm = re.match(r"\s*\d+\s*-\s*(\d+)", days)
            if not dm:
                continue
            try:
                d = datetime.strptime(f"{mon_name} {dm.group(1)} {year}", "%B %d %Y").date()
            except ValueError:
                continue
            for tkey, title, hh, mm in (("fomc_decision", "Federal Funds Rate", 14, 0), ("fomc_presser", "FOMC Press Conference", 14, 30)):
                ms, local = _ny(d, hh, mm)
                out.append(_row("fed", catalog.BY_KEY[tkey], title, ms, local))
    return out


def parse_eia_wpsr(body: bytes, weeks: list[date]) -> list[dict]:
    """The Weekly Petroleum Status Report: Wednesday 10:30 New York, unless the page's exception table moves it.
    `weeks` are the Mondays to produce rows for."""
    text = re.sub(r"\s+", " ", html.unescape(re.sub(r"<[^>]+>", " ", body.decode("utf-8", "replace"))))
    if "10:30 a.m. eastern time on Wednesday" not in text:
        return []  # the standard rule is no longer stated as we parse it: say nothing rather than guess
    moved = {}
    for alt, hh, mm, ap in re.findall(r"[A-Z][a-z]+ \d{1,2}, \d{4} ([A-Z][a-z]+ \d{1,2}, \d{4}) [A-Z][a-z]+ (\d{1,2}):(\d{2}) ([ap])\.m\.", text):
        d = datetime.strptime(alt, "%B %d, %Y").date()
        h = int(hh) % 12 + (12 if ap == "p" else 0)
        moved[d - timedelta(days=d.weekday())] = (d, h, int(mm))
    out = []
    for monday in weeks:
        d, h, mm = moved.get(monday, (monday + timedelta(days=2), 10, 30))
        ms, local = _ny(d, h, mm)
        out.append(_row("eia_wpsr", catalog.BY_KEY["eia_oil"], "Crude Oil Inventories", ms, local))
    return out


def bls_rows(path: Path = BLS_FILE) -> list[dict]:
    """The hand-kept BLS dates (owner decision D2(b)): BLS refuses automated reads."""
    try:
        items = json.loads(path.read_text(encoding="utf-8"))["releases"]
    except (OSError, ValueError, KeyError):
        return []
    out = []
    for it in items:
        t = catalog.BY_KEY.get(it.get("type"))
        if t is None:
            continue
        dt = datetime.fromisoformat(it["local"]).replace(tzinfo=catalog.NY)
        out.append(_row("bls", t, it.get("title") or t.name, _ms(dt), dt.isoformat(timespec="minutes")))
    return out
