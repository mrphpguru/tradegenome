"""Alert storage per market (34_ALERTS.md), under storage/bot-sentinel/alerts/<market>/ (in git, daily backup):

  alerts.json   settings + the trader's price / zone alerts      written ONLY by the viewer server (the page)
  fired.jsonl   every alert that fired, append-only             written by the alert loop (and its `test` command)
  state.json    the loop's bookkeeping (setups seen, arming, trade events sent, the open trades it watches)
                                                                 written ONLY by the alert loop

One writer per file, so the page and the loop never overwrite each other: a one-time alert is "done" when its id is
in fired.jsonl, never by editing alerts.json. Writes go to a temporary file and are renamed into place.
"""
from __future__ import annotations

import json
import os
import secrets
import threading
import time
from dataclasses import dataclass
from datetime import UTC, datetime, timedelta
from decimal import Decimal, InvalidOperation
from pathlib import Path

from bots.tradegenome_sentinel import markets as registry
from bots.tradegenome_sentinel.alerts import asiabo, asiafvg, ema5, emabuy, newsbr, trend200
from bots.tradegenome_sentinel.data import native
from bots.tradegenome_sentinel.live.feed import LIVE_DIR

ROOT = native.STORAGE / "alerts"
SNOOZE_MINUTES = (30, 120)


@dataclass(frozen=True)
class Market:
    key: str
    label: str
    pair: str
    port: int
    dp: int
    near: str = "1"  # default "near your stop / target" distance, in price points
    level_near: str = "2"  # default "near a key level" distance, in price points
    live_dir: Path | None = None  # the live recorder's 1M folder, for the strategy engines below
    engines: tuple[str, ...] = ()  # strategy engines on the recorder's minutes: gold all three, silver and crude EMA5 (docs 78, 85)


# Strategy engines the alert loop runs on a market's recorder minutes (docs 78, 85). Strategy deployment, not market
# facts: the markets themselves come from the registry (config/markets.json).
ENGINES = {"xau": ("ema5", "emabuy", "trend200", "asiabo", "newsbr", "asiafvg"), "xag": ("ema5", "newsbr"), "cl": ("ema5",), "nifty": ("rsi5232",)}


def _live_dir(key: str) -> Path | None:
    """The CoinDCX recorder folder of a market with strategy engines. A market whose minutes the platform stores
    (NSE: instrument_bars, live/db_feed.py) has none: its engines read the store (rsi5232, doc 104)."""
    if key not in ENGINES or registry.get(key).venue != "coindcx":
        return None
    return LIVE_DIR if key == "xau" else native.STORAGE / "instruments" / key / "live" / "1m"


MARKETS = {m.key: Market(m.key, m.label, m.pair, m.port, m.dp, m.alert_near, m.alert_level_near, _live_dir(m.key),
                         ENGINES.get(m.key, ()))
           for m in registry.all()}  # every market whose trades sync: SL / close / trail / auto / decisions need it
# the markets that run a chart viewer (registry stage live): only code that calls a viewer's port reads this; BTC / ETH
# are paused (4 Dec 2026, T40 memory) but keep price alerts (CoinDCX direct), SL, close, trail and account sync
VIEWERS = {k: m for k, m in MARKETS.items() if registry.get(k).live}
_lock = threading.Lock()


def folder(m: Market, root: Path = ROOT) -> Path:
    return root / m.key


def now_iso() -> str:
    return datetime.now(UTC).isoformat(timespec="seconds")


REPLACE_WAITS = (0.05, 0.1, 0.2, 0.4)


def _write(path: Path, obj) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    with open(tmp, "w", encoding="utf-8", newline="\n") as f:
        f.write(json.dumps(obj, indent=1, default=str))
        f.flush()
        os.fsync(f.fileno())  # or a power cut can leave the renamed file full of NUL bytes
    for wait in REPLACE_WAITS:  # Windows refuses the rename while a reader (viewer, home page) has the file open
        try:
            os.replace(tmp, path)
            return
        except PermissionError:
            time.sleep(wait)
    os.replace(tmp, path)


def _read(path: Path, default):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return default


def on_market(m: Market) -> tuple[str, ...]:
    """The strategy engines this market runs: only with a live recorder folder."""
    return m.engines if m.live_dir else ()


def default_settings(m: Market) -> dict:
    """trades: alerts on the trader's open journal trades; near: their "near stop / target" distance (price points);
    pnl_loss / pnl_gain: open-P&L alerts in the trade's currency ("" = off); push: pop-ups on every device that switched them on (PC browser, phone); telegram: the Telegram channel;
    snooze_until: no pushes before this UTC time (alerts are still recorded and listed); levels / level_near: price
    nearing an untouched key level (PDH / PDL, EQ, 4H), within level_near price points; ema5: the EMA5 live signals
    (alerts/ema5.py), and emabuy: the EMA buy 15M live signals (alerts/emabuy.py), on markets with a live recorder
    folder only, each on the markets that run it (Market.engines)."""
    eng = {"ema5": lambda: ema5.defaults(m.key), "emabuy": lambda: dict(emabuy.DEFAULTS), "trend200": lambda: dict(trend200.DEFAULTS),
           "asiabo": lambda: dict(asiabo.DEFAULTS), "newsbr": lambda: dict(newsbr.DEFAULTS),
           "asiafvg": lambda: dict(asiafvg.DEFAULTS)}
    return {**{k: eng[k]() for k in on_market(m)},"sound": True, "session_only": True, "trades": True, "near": m.near,
            "pnl_loss": "", "pnl_gain": "", "push": True, "telegram": True, "snooze_until": None,
            "levels": True, "level_near": m.level_near}


def load(m: Market, root: Path = ROOT) -> dict:
    """{"settings": {...}, "alerts": [...]}, with defaults for anything missing."""
    d = _read(folder(m, root) / "alerts.json", {})
    s = {**default_settings(m), **(d.get("settings") or {})}
    s.pop("setup_tfs", None)  # SBR setup alerts were removed (owner, 18 Nov 2026)
    on = on_market(m)
    for k, of in (("ema5", lambda v: ema5.settings_of(v, m.key)), ("emabuy", emabuy.settings_of), ("trend200", trend200.settings_of),
                  ("asiabo", asiabo.settings_of), ("newsbr", newsbr.settings_of), ("asiafvg", asiafvg.settings_of)):
        if k in on:
            s[k] = of(s.get(k))
        else:
            s.pop(k, None)
    alerts = [{"paused": False, **a} for a in d.get("alerts") or [] if isinstance(a, dict) and a.get("id")]
    return {"settings": s, "alerts": alerts}


def snoozed(settings: dict, now: datetime) -> bool:
    try:
        return bool(settings.get("snooze_until")) and datetime.fromisoformat(settings["snooze_until"]) > now
    except (TypeError, ValueError):
        return False


# ---- the viewer's writes (page actions) ---------------------------------------------------------------------------

def _price(v) -> Decimal:
    try:
        p = Decimal(str(v).strip())
    except (InvalidOperation, ValueError):
        raise ValueError("price must be a number") from None
    if not p.is_finite() or p <= 0:
        raise ValueError("price must be positive")
    return p


def _amount(v, what: str, allow_blank: bool = False) -> str:
    if allow_blank and (v is None or str(v).strip() == ""):
        return ""
    try:
        p = Decimal(str(v).strip())
    except (InvalidOperation, ValueError):
        raise ValueError(f"{what} must be a number") from None
    if not p.is_finite() or p <= 0:
        raise ValueError(f"{what} must be positive")
    return format(p.normalize(), "f")


def _new(kind, body: dict, last_price) -> dict:
    """A price alert ({kind: price, level}) or a zone alert ({kind: zone, zone: {key, tf, kind, side, top, bottom}}).
    The direction of a price alert is set from the last price: a level above it fires on the way up, below it on the
    way down. `repeat` False (default) = once."""
    a = {"id": secrets.token_hex(6), "kind": kind, "created_utc": now_iso(), "repeat": bool(body.get("repeat")),
         "note": str(body.get("note") or "")[:120], "paused": False}
    last = _price(last_price) if last_price not in (None, "") else None
    if kind == "price":
        level = _price(body.get("level"))
        if last is None:
            raise ValueError("no live price yet; try again in a moment")
        if level == last:
            raise ValueError("the level equals the last price")
        a.update(level=str(level), direction="above" if level > last else "below", price_at_create=str(last))
    elif kind == "zone":
        z = body.get("zone") or {}
        top, bottom = _price(z.get("top")), _price(z.get("bottom"))
        if bottom > top:
            top, bottom = bottom, top
        a.update(zone={"key": str(z.get("key") or ""), "tf": str(z.get("tf") or ""), "kind": str(z.get("kind") or "zone"),
                       "side": str(z.get("side") or ""), "top": str(top), "bottom": str(bottom)},
                 price_at_create=None if last is None else str(last))
    else:
        raise ValueError("kind must be price or zone")
    return a


def add(m: Market, body: dict, last_price, root: Path = ROOT) -> dict:
    a = _new(body.get("kind"), body, last_price)
    with _lock:
        d = load(m, root)
        d["alerts"].append(a)
        _write(folder(m, root) / "alerts.json", d)
    return a


def edit(m: Market, body: dict, last_price, root: Path = ROOT) -> dict:
    """Change an alert: note, every time / once, paused. A new price level is a new alert (new id, direction from the
    last price, counted from now) in the same place in the list, so the loop never carries the old level's arming
    over and the history keeps what the old one did."""
    with _lock:
        d = load(m, root)
        i = next((i for i, a in enumerate(d["alerts"]) if a["id"] == str(body.get("id") or "")), None)
        if i is None:
            raise LookupError("no such alert")
        a = dict(d["alerts"][i])
        if body.get("level") not in (None, "") and a["kind"] == "price" and _price(body["level"]) != Decimal(a["level"]):
            a = {**_new("price", {"level": body["level"], "repeat": a["repeat"], "note": a.get("note")}, last_price),
                 "paused": a["paused"]}
        if "repeat" in body:
            a["repeat"] = bool(body["repeat"])
        if "note" in body:
            a["note"] = str(body["note"] or "")[:120]
        if "paused" in body:
            a["paused"] = bool(body["paused"])
        d["alerts"][i] = a
        _write(folder(m, root) / "alerts.json", d)
        return a


def delete(m: Market, alert_id: str, root: Path = ROOT) -> bool:
    with _lock:
        d = load(m, root)
        keep = [a for a in d["alerts"] if a["id"] != alert_id]
        if len(keep) == len(d["alerts"]):
            return False
        d["alerts"] = keep
        _write(folder(m, root) / "alerts.json", d)
        return True


def set_settings(m: Market, patch: dict, root: Path = ROOT, now: datetime | None = None) -> dict:
    with _lock:
        d = load(m, root)
        s = d["settings"]
        for k in ("sound", "session_only", "trades", "telegram", "push", "levels"):
            if k in patch:
                s[k] = bool(patch[k])
        if "near" in patch:
            s["near"] = _amount(patch["near"], "the near distance")
        if "level_near" in patch:
            s["level_near"] = _amount(patch["level_near"], "the key-level distance")
        on = on_market(m)
        if "ema5" in patch and "ema5" in on:
            s["ema5"] = ema5.clean(patch["ema5"] or {}, s.get("ema5"), m.key)
        if "emabuy" in patch and "emabuy" in on:
            s["emabuy"] = emabuy.clean(patch["emabuy"] or {}, s.get("emabuy"))
        if "trend200" in patch and "trend200" in on:
            s["trend200"] = trend200.clean(patch["trend200"] or {}, s.get("trend200"))
        if "asiabo" in patch and "asiabo" in on:
            s["asiabo"] = asiabo.clean(patch["asiabo"] or {}, s.get("asiabo"))
        if "asiafvg" in patch and "asiafvg" in on:
            s["asiafvg"] = asiafvg.clean(patch["asiafvg"] or {}, s.get("asiafvg"))
        if "newsbr" in patch and "newsbr" in on:
            s["newsbr"] = newsbr.clean(patch["newsbr"] or {}, s.get("newsbr"))
        for k, what in (("pnl_loss", "the loss alert"), ("pnl_gain", "the gain alert")):
            if k in patch:
                s[k] = _amount(patch[k], what, allow_blank=True)
        if "snooze_minutes" in patch:
            try:
                mins = int(patch["snooze_minutes"] or 0)
            except (TypeError, ValueError):
                mins = -1
            if mins and mins not in SNOOZE_MINUTES:
                raise ValueError(f"pause for {' or '.join(map(str, SNOOZE_MINUTES))} minutes")
            until = (now or datetime.now(UTC)) + timedelta(minutes=mins)
            s["snooze_until"] = until.isoformat(timespec="seconds") if mins else None
        _write(folder(m, root) / "alerts.json", d)
        return s


# ---- the loop's writes --------------------------------------------------------------------------------------------

def rule_markets() -> dict[str, "Market"]:
    """Markets only builder rules trade, with no Sentinel chart (MCX, owner 22 Dec 2026): the option underlyings whose
    chart is their own front-month future. The loop runs their paper rules only (no price alerts, trades or engines)."""
    from bots.tradegenome_sentinel.options import catalog
    return {u["market"]: Market(u["market"], f"MCX {u['name']}", u["future_prefix"], 0, 2)
            for u in catalog.underlyings()["underlyings"] if u.get("future_prefix") and u["status"] == "built" and u.get("market")}


def fired(m: Market, root: Path = ROOT, limit: int | None = None) -> list[dict]:
    p = folder(m, root) / "fired.jsonl"
    try:
        lines = p.read_text(encoding="utf-8", errors="replace").replace("\0", "").splitlines()
    except OSError:
        return []
    rows = []
    for x in lines:
        try:
            if x.strip():
                rows.append(json.loads(x))
        except ValueError:  # one line torn by a power cut must not hide the whole history
            continue
    return rows[-limit:] if limit else rows


def record(m: Market, row: dict, root: Path = ROOT) -> None:
    p = folder(m, root) / "fired.jsonl"
    p.parent.mkdir(parents=True, exist_ok=True)
    with open(p, "a", encoding="utf-8", newline="\n") as f:
        f.write(json.dumps(row, default=str) + "\n")


def load_state(m: Market, root: Path = ROOT) -> dict | None:
    return _read(folder(m, root) / "state.json", None)


def save_state(m: Market, state: dict, root: Path = ROOT) -> None:
    _write(folder(m, root) / "state.json", state)


def view(m: Market, root: Path = ROOT, limit: int = 30) -> dict:
    """What the page shows: settings, alerts still active (one-time alerts that fired are listed as done), history,
    and the open trades the loop watched on its last pass."""
    d = load(m, root)
    hist = fired(m, root)
    done = {r.get("alert_id") for r in hist if r.get("alert_id")}
    for a in d["alerts"]:
        a["active"] = a["repeat"] or a["id"] not in done
    if not snoozed(d["settings"], datetime.now(UTC)):
        d["settings"]["snooze_until"] = None
    st = load_state(m, root) or {}
    return {"market": m.key, "label": m.label, **d, "fired": hist[-limit:][::-1], "trades": st.get("trades_watch") or [],
            "trades_checked_utc": st.get("trades_checked_utc"), "trades_error": st.get("trades_error"),
            "levels_error": st.get("levels_error"),
            **{k: view() for k, view in (("ema5", lambda: ema5_view(st.get("ema5") or {}, m.key)), ("emabuy", lambda: emabuy_view(st.get("emabuy") or {})),
                                         ("trend200", lambda: trend200_view(st.get("trend200") or {})),
                                         ("asiabo", lambda: asiabo_view(st.get("asiabo") or {})),
                                         ("newsbr", lambda: newsbr_view(st.get("newsbr") or {})),
                                         ("asiafvg", lambda: asiafvg_view(st.get("asiafvg") or {}))) if k in on_market(m)}}


def ema5_view(st: dict, market: str | None = None) -> dict:
    trades = st.get("trades") or []
    near = st.get("near") or []
    return {"status": st.get("status") or {"state": "starting"}, "score": ema5.score(trades, market), "trades": trades[-15:][::-1],
            "near_score": ema5.score(near, market), "near": near[-8:][::-1],
            "error": st.get("error"), "rule06": ema5.rule_06(market), "market": market or "xau",
            "label": MARKETS[market or "xau"].label, "lots": str(ema5.units(market)["lots"])}


def trend200_view(st: dict) -> dict:
    trades = [t for t in st.get("trades") or [] if t.get("status") in ("waiting", "open", "win", "loss")]
    return {"score": st.get("score") or trend200.score([]), "trades": trades[-15:][::-1], "error": st.get("error")}


def newsbr_view(st: dict) -> dict:
    trades = [t for t in st.get("trades") or [] if t.get("status") in ("waiting", "open", "win", "loss")]
    return {"score": st.get("score") or newsbr.score([]), "trades": trades[-15:][::-1], "next": st.get("next"), "error": st.get("error")}


def asiabo_view(st: dict) -> dict:
    trades = [t for t in st.get("trades") or [] if t.get("status") in ("waiting", "open", "win", "loss")]
    return {"score": st.get("score") or asiabo.score([]), "trades": trades[-15:][::-1], "today": st.get("today"), "error": st.get("error")}


def asiafvg_view(st: dict) -> dict:
    trades = [t for t in st.get("trades") or [] if t.get("status") in ("waiting", "open", "win", "loss")]
    return {"score": st.get("score") or asiafvg.score([]), "trades": trades[-15:][::-1], "today": st.get("today"), "error": st.get("error")}


def emabuy_view(st: dict) -> dict:
    trades = st.get("trades") or []
    return {"status": st.get("status") or {"state": "starting"}, "score": emabuy.score(trades),
            "trades": [{k: v for k, v in t.items() if k != "steps"} for t in trades[-15:][::-1]], "error": st.get("error")}
