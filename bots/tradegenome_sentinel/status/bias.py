"""/bias on Telegram (72_MTF_BIAS_DAILY_AND_TRADER_VIEW.md §6): every market's multi-timeframe reading in one message,
for a weak network or when Tailscale is off — the viewer panel's sentence, agreement meter and range location, from
each viewer's /api/live/bias (context/trader_view.py). `/bias gold` shows one market with all eight timeframes and how
long each label has held. A 🔄 button edits the same message. Read-only; describes closed bars, never what to do.
"""
from __future__ import annotations

import json
import threading
import time
import urllib.request
from concurrent.futures import ThreadPoolExecutor
from datetime import UTC, datetime, timedelta

from bots.tradegenome_sentinel.alerts import store
from bots.tradegenome_sentinel.context.trader_view import ARROW, ZONE_WORD, record_line
from bots.tradegenome_sentinel.status.now import DP, WORDS

IST = timedelta(hours=5, minutes=30)
TIMEOUT = 8
LABEL_WORD = {"trending_up": "up", "trending_down": "down", "transition_up": "turning up", "transition_down": "turning down",
              "ranging": "sideways", "unknown": "unknown"}
METER_ICON = {"strong up": "🟢", "leaning up": "🟢", "mixed": "⚪", "leaning down": "🔴", "strong down": "🔴", "no data": "⚪"}


def fetch(port: int, timeout: float = TIMEOUT) -> dict:
    try:
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/api/live/bias", timeout=timeout) as r:
            return json.loads(r.read().decode("utf-8"))
    except Exception as e:  # noqa: BLE001 - one market down never hides the others
        return {"status": "error", "error": type(e).__name__}


def fetch_record(port: int, days: int = 90, timeout: float = TIMEOUT) -> dict:
    try:
        with urllib.request.urlopen(f"http://127.0.0.1:{port}/api/live/record?days={days}", timeout=timeout) as r:
            return json.loads(r.read().decode("utf-8"))
    except Exception as e:  # noqa: BLE001
        return {"status": "error", "error": type(e).__name__}


def record_lines(m: str, rec: dict) -> list[str]:
    name = store.MARKETS[m].label.lower()
    if rec.get("status") != "ready":
        return [f"Your {name} record vs the bias: not available ({rec.get('error') or rec.get('status')})"]
    if not rec.get("trades"):
        return [f"Your {name} trades vs the bias, last {rec.get('days')} days: none closed"]
    b = rec["by_4h"]
    out = [f"Your {name} trades, last {rec['days']} days, by the 4H label at entry:",
           f"  with 4H: {record_line(b['with'])}", f"  against 4H: {record_line(b['against'])}",
           f"  4H sideways: {record_line(b['sideways'])}"]
    if b["no label"]["n"]:
        out.append(f"  no 4H label: {record_line(b['no label'])}")
    return out


def fetch_all(markets: list[str], fetcher=fetch) -> dict[str, dict]:
    with ThreadPoolExecutor(max_workers=len(markets) or 1) as ex:
        return dict(zip(markets, ex.map(lambda m: fetcher(store.MARKETS[m].port), markets)))


class ViewsCache:
    """The market sheet's other markets (owner 10 Dec 2026 "every page is slow"): /api/markets asked every viewer live
    and waited up to 3 s for one busy with its once-a-minute build. Now each market's last reading is answered at once
    and refreshed in the background when older than FRESH_S; only a market never read (or not read for KEEP_S) is
    fetched while the page waits. A failed refresh keeps a good reading younger than KEEP_S."""
    FRESH_S, KEEP_S = 5.0, 60.0

    def __init__(self, fetcher, now=time.time, spawn=None) -> None:
        self.fetcher, self.now = fetcher, now
        self.spawn = spawn or (lambda fn: threading.Thread(target=fn, daemon=True).start())
        self.rows: dict[str, tuple[float, dict]] = {}
        self.lock, self.busy = threading.Lock(), False

    def _store(self, got: dict[str, dict], at: float) -> None:
        with self.lock:
            for k, v in got.items():
                old = self.rows.get(k)
                if v.get("status") == "error" and old and old[1].get("status") != "error" and at - old[0] < self.KEEP_S:
                    continue  # a busy viewer that missed the timeout does not blank its row
                self.rows[k] = (at, v)

    def get(self, markets: list[str]) -> dict[str, dict]:
        t = self.now()
        with self.lock:
            missing = [k for k in markets if k not in self.rows or t - self.rows[k][0] >= self.KEEP_S]
        if missing:
            self._store(fetch_all(missing, self.fetcher), t)
        with self.lock:
            stale = [k for k in markets if t - self.rows[k][0] >= self.FRESH_S]
            start = bool(stale) and not self.busy
            if start:
                self.busy = True
            out = {k: self.rows[k][1] for k in markets}
        if start:
            def refresh() -> None:
                try:
                    self._store(fetch_all(stale, self.fetcher), self.now())
                finally:
                    with self.lock:
                        self.busy = False
            self.spawn(refresh)
        return out


def _num(m: str, v) -> str:
    return "—" if v is None else f"{float(v):,.{DP.get(m, 2)}f}"


def _strip(rows: list[dict], tfs: tuple[str, ...]) -> str:
    by = {r["tf"]: r for r in rows}
    return " ".join(f"{tf} {ARROW.get(by[tf]['dir'], '·') if tf in by else '·'}" for tf in tfs)


def _meter(v: dict) -> str:
    mt = v["meter"]
    if mt["score"] is None:
        return "⚪ no labels yet"
    return f"{METER_ICON[mt['word']]} {mt['word']} ({'+' if mt['score'] > 0 else ''}{mt['score']}) · {mt['down']} down · {mt['up']} up of {len(mt['used'])}"


def _loc(m: str, v: dict, detail: bool) -> list[str]:
    loc = v.get("location")
    if not loc:
        return ["Range: no closed 1D bar yet"]
    y, w = loc["yesterday"], loc["week"]
    pct = lambda p: "" if p["zone"] in ("above", "below") else f" {round(p['pos'] * 100)}%"  # noqa: E731
    out = [f"Yesterday: {ZONE_WORD[y['zone']]}{pct(y)}" + (f" ({_num(m, y['lo'])}–{_num(m, y['hi'])})" if detail else "")]
    if loc.get("todayOpen") is not None:
        out[0] += f" · {'above' if loc['price'] >= loc['todayOpen'] else 'below'} today's open"
    if detail:
        out.append(f"Last {w['days']} days: {ZONE_WORD[w['zone']]}{pct(w)} ({_num(m, w['lo'])}–{_num(m, w['hi'])})")
    return out


def market_block(m: str, v: dict, detail: bool = False) -> list[str]:
    name = store.MARKETS[m].label
    if v.get("status") != "ready":
        why = v.get("error") or ("building, try again shortly" if v.get("status") == "pending" else v.get("status"))
        return [f"{name}: not available ({why})"]
    feed = "" if v.get("feed") in (None, "LIVE") else f" · feed {str(v['feed']).lower()}"
    closed = "" if v.get("session_open", True) else " · market closed"
    lines = [f"{name} {_num(m, v.get('price'))} · {_meter(v)}{feed}{closed}", v["summary"]["text"]]
    if detail:
        for r in v["rows"]:
            if r["status"] != "closed":
                lines.append(f"  {r['tf']:>3} · no closed bar yet")
                continue
            was = f", was {LABEL_WORD.get(r['prev'], r['prev'])}" if r.get("prev") else ""
            lines.append(f"  {r['tf']:>3} {ARROW.get(r['dir'], '·')} {LABEL_WORD.get(r['label'], r['label'])} · {r['age']}{was}")
    else:
        rows = v["rows"]
        lines.append(f"{_strip(rows, ('1D', '4H', '1H'))} · {_strip(rows, ('30M', '15M'))} · {_strip(rows, ('5M',))}")
    return lines + _loc(m, v, detail)


def parse(text: str) -> list[str]:
    words = [w.lower() for w in text.split()[1:]]
    picked = [WORDS[w] for w in words if w in WORDS]
    return list(dict.fromkeys(picked)) or list(store.VIEWERS)


def text(query: str, now_ms: int, fetcher=fetch, record_fetcher=fetch_record) -> str:
    markets = parse(query)
    detail = len(markets) == 1
    views = fetch_all(markets, fetcher)
    at = (datetime.fromtimestamp(now_ms / 1000, UTC) + IST).strftime("%H:%M")
    head = f"🧭 Bias · {at} IST · closed candles only"
    blocks = ["\n".join(market_block(m, views[m], detail)) for m in markets]
    if detail:
        blocks.append("\n".join(record_lines(markets[0], record_fetcher(store.MARKETS[markets[0]].port))))
    foot = ("1M / 3M are entry timing (not in the meter). Meter: 1D×3 4H×3 1H×2 30M 15M." if detail
            else "▲ up ↗ turning up ↔ sideways ↘ turning down ▼ down · /bias gold for every timeframe")
    return "\n\n".join([head, *blocks, foot])


def keyboard(query: str) -> dict:
    return {"inline_keyboard": [[{"text": "🔄 Refresh", "callback_data": f"bias|{query.strip()[:40]}"}]]}
