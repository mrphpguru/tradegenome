"""Setup cards: the universal alert rule for every strategy with steps (86_ALERT_CARDS.md, owner 19 Nov 2026).

  One card per setup. The first step sends the card; each later step edits the card (its whole timeline, then the
  newest step's full message) and sends a reply under it, so Telegram quotes the card and a tap on the quote opens it.
  Sound: the steps before the setup is ready are silent; the ready step and every step after it ring.
  Pop-ups (Web Push) follow the sound: none for a silent step; a ringing step replaces that setup's earlier pop-up
  (tag = the card id), so each setup keeps one notification on a device.
  Clean-up: a card that ended before it was ever ready is deleted from Telegram after its IST day (the Alerts page keeps
  every step). A card still before ready with no new step for STALE_MS ends by itself, silently.

A strategy describes each step with a `card` dict passed to alerts/__main__.fire():
  {"id": "<strategy>|<setup key>", "head": "GOLD · EMA5 near miss · SELL from 17:03", "step": "Step 2 · forming",
   "ready": True on the step where the setup is ready, "end": None | "done" (the setup's story is over) | "ended" (it
   ended before ready), "after": True on any step that can only come after ready}
State per market: <root>/<market>/cards.json. Facts only; never instructions.
"""
from __future__ import annotations

import json
import time
import urllib.parse
from datetime import UTC, datetime, timedelta
from pathlib import Path

from bots.tradegenome_sentinel.data import native

IST = timedelta(hours=5, minutes=30)
STALE_MS = 6 * 3_600_000
KEEP_MS = 3 * 86_400_000  # finished cards stay in the file this long (replies to them still find their setup)
RULE = "────────"
AUTO_DIR = native.STORAGE / "auto" / "cards"  # the auto job's block per card (auto/card.py writes, render() shows)
STORY_KINDS = ("trend200", "ema5", "ema5_near", "emabuy", "ngfvg", "rsi5232", "asiabo", "newsbr", "asiafvg")  # strategies whose engine tells its trade's story (89_TRADE_STORY.md)


def rule_story_url(card_id: str) -> str | None:
    """A builder rule's trade (card id irpaper|v<version>|<signal ms>): its Story page in the builder, made by
    sentinel@builder (owner 24 Dec 2026: one rule, one story everywhere; speed rule: never in a chart viewer)."""
    from bots.tradegenome_sentinel import appmap
    kind, _, rest = card_id.partition("|")
    vid, _, conf = rest.partition("|")
    if kind != "irpaper" or not vid.startswith("v") or not vid[1:].isdigit() or not conf.isdigit():
        return None
    return appmap.local_url(appmap.port_of("journal"), f"admin/system/strategy-builder/story/{vid[1:]}/{conf}")


_LEGS: dict[Path, tuple[int, bool]] = {}


def _has_legs(card_id: str) -> bool:
    """Is this builder rule one with option legs? Its paper record counts rupees then (alerts/irpaper.py record_inr)."""
    for p in (native.STORAGE / "strategy-paper").glob(f"{card_id.split('|')[1]}__*.json"):
        try:
            at = p.stat().st_mtime_ns
            if _LEGS.get(p, (0, False))[0] != at:
                _LEGS[p] = (at, json.loads(p.read_text(encoding="utf-8")).get("unit") == "inr")
            if _LEGS[p][1]:
                return True
        except (OSError, ValueError, AttributeError):
            continue
    return False


def has_story(card_id: str) -> bool:
    return card_id.split("|", 1)[0] in STORY_KINDS + ("irpaper",)


def story_url(card_id: str, url: str | None, at_ms: int | None = None) -> str | None:
    """The chart link of a strategy step: its trade's Story view (89_TRADE_STORY.md), on the same chart as the step.
    `at_ms` (owner 1 Dec 2026): the step this message is about — the story opens on that step's candle. A builder rule
    with legs opens on its market's chart too (doc 116 item 116-2); one without a chart (MCX) or on candles only keeps
    the Story page (rule_story_url)."""
    if url and card_id.startswith("irpaper|"):
        page = rule_story_url(card_id)
        if not page or "/admin/" in url or not _has_legs(card_id):
            return page or url
    elif not url or card_id.split("|", 1)[0] not in STORY_KINDS:
        return url
    return url.split("?", 1)[0] + "?mode=live&story=" + urllib.parse.quote(card_id, safe="") + (f"&step_at={int(at_ms)}" if at_ms else "")


def _path(market: str, root: Path) -> Path:
    return root / market / "cards.json"


def load(market: str, root: Path) -> dict:
    try:
        return json.loads(_path(market, root).read_text(encoding="utf-8")).get("cards") or {}
    except (OSError, ValueError):
        return {}


def save(market: str, root: Path, cards: dict) -> None:
    p = _path(market, root)
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps({"cards": cards}, indent=1), encoding="utf-8")
    tmp.replace(p)


def hm(ms: int | None) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%H:%M") if ms else "--:--"


def ist_day(ms: int) -> str:
    return (datetime.fromtimestamp(ms / 1000, UTC) + IST).strftime("%Y-%m-%d")


def _auto_file(card_id: str) -> Path:
    return AUTO_DIR / (urllib.parse.quote(card_id, safe="") + ".txt")


def _auto(card_id: str) -> dict:
    try:
        raw = _auto_file(card_id).read_text(encoding="utf-8")
    except OSError:
        return {}
    try:
        d = json.loads(raw)
        return d if isinstance(d, dict) else {"text": raw}
    except ValueError:
        return {"text": raw}


def auto_block(card_id: str) -> str:
    """What the auto job decided for this setup (owner 30 Nov: on "this card only"), or ""."""
    return _auto(card_id).get("text") or ""


def auto_buttons(card_id: str) -> list:
    """The auto job's ▶ Place rows for this card while an offer is open (they stay through the alert loop's edits)."""
    return _auto(card_id).get("buttons") or []


def set_auto_block(card_id: str, text: str, buttons: list | None = None) -> None:
    p = _auto_file(card_id)
    p.parent.mkdir(parents=True, exist_ok=True)
    tmp = p.with_suffix(".tmp")
    tmp.write_text(json.dumps({"text": text, "buttons": buttons or []}, ensure_ascii=False), encoding="utf-8")
    tmp.replace(p)


def keyboard(c: dict, url: str | None, notify) -> dict | None:
    """The card's buttons: Left / Took for its setup (with the ✓ of a decision already saved, so an edit never loses
    it) and Show on chart at the newest step. One builder for the alert loop and the auto job."""
    from bots.tradegenome_sentinel.decisions import core as decisions  # noqa: PLC0415
    rows = list(auto_buttons(c["id"])) if c.get("id") else []
    if c.get("ask_row"):
        chosen = decisions.chosen(c["ask_row"])
        rows += decisions.keyboard(c["ask_row"], chosen)["inline_keyboard"]
    kb = {"inline_keyboard": rows} if rows else None
    return notify.with_show(kb, notify.phone_url(url)) if url else kb


TAKE_MINUTES = 5  # = auto/offers.MARKET_EXPIRE_MS: the ▶ Place offer's time on a market entry


def _p(v, dp: int) -> str:
    return f"{float(v):.{dp}f}"


SEP = "━━━━━━━━━━━━"
GRADE_DOT = {"A": "🟢", "B": "🟡", "C": "⚪"}  # owner 9 Dec 2026: "use colour if required to highlight"


def brief_text(label: str, b: dict, grade: dict | None, bias_line: str, now=None) -> str:
    """The ready card (owner 9 Dec 2026: "entry, SL how many points, TP, all in separate lines, give separation, then
    other info … what happens if executed"), one layout for every strategy and market:
      head (what + grade) · ━ · Entry / SL / TP one per line · ━ · If you take it (what happens) · ━ · Why · Take by.
    The money for each wallet is added under it by the auto job (auto/card.py) when a cell decides on the setup.
    `b`: side, name, entry, stop, target (None = no fixed target), dp, entry_note (how the entry fills), tp_note (what
    replaces a target), exit (what Sentinel does once taken), take_by_ms (default now + TAKE_MINUTES)."""
    dp = int(b.get("dp", 2))
    word = "🔴 SELL" if b.get("side") == "short" else "🟢 BUY"
    head = f"{word} {label} · {b['name']} · " + (f"{GRADE_DOT[grade['grade']]} Grade {grade['grade']}" if grade else "Grade: not set yet")
    lines = [head, SEP]
    e, sl, tp = b.get("entry"), b.get("stop"), b.get("target")
    risk = abs(float(e) - float(sl)) if e is not None and sl is not None else None
    if e is not None:
        lines.append(f"▶️ Entry  {'≈ ' if b.get('approx') else ''}{_p(e, dp)}" + (f"  · {b['entry_note']}" if b.get("entry_note") else ""))
    if sl is not None:
        lines.append(f"🛑 SL       {_p(sl, dp)}" + (f"  · {risk:.{dp}f} pts away" if risk is not None else ""))
    if tp is not None:
        rr = f" ({abs(float(tp) - float(e)) / risk:.1f}R)" if risk else ""
        lines.append(f"🎯 TP       {_p(tp, dp)}  · {abs(float(tp) - float(e)):.{dp}f} pts away{rr}" if e is not None else f"🎯 TP       {_p(tp, dp)}")
    else:
        lines.append(f"🎯 TP       none · {b.get('tp_note') or 'no fixed target'}")
    lines.append(SEP)  # owner 9 Dec 2026: no "If you take it" paragraph; a no-target exit is on the TP line
    if grade:
        lines += [f"Why {grade['grade']}: {grade['why']}", SEP]
    ctx = [bias_line] + list(b.get("context") or [])  # the market around the setup (owner 9 Dec: "this is required, a section")
    n_with, n_against = sum(x.startswith("✅") for x in ctx), sum(x.startswith("❌") for x in ctx)
    lines += [f"📊 Market · {n_with} ✅ with · {n_against} ❌ against", *ctx, SEP]
    by = b.get("take_by_ms") or (int(((now or datetime.now(UTC)).timestamp()) * 1000) + TAKE_MINUTES * 60_000)
    lines.append(f"⏳ Take by {hm(by)}")
    return "\n".join(lines)


def render(c: dict) -> str:
    """The card: its head, one line per step (✓ done, ● newest, ✕ ended), then the newest step's full message, then
    the auto job's block when it decided on this setup (it stays at every later step)."""
    lines = [c["head"]]
    n = len(c["steps"])
    for i, st in enumerate(c["steps"]):
        last = i == n - 1
        mark = "✕" if last and c["state"] == "ended" else ("●" if last else "✓")
        lines.append(f"{mark} {hm(st.get('ms'))}  {st['step']}")
    block = auto_block(c["id"]) if c.get("id") else ""
    return "\n".join(lines + [RULE, c.get("text") or ""] + ([block] if block else []))[:4000]


def ring(c: dict, spec: dict) -> bool:
    """The step rings when the setup is ready now or was ready before; never for an ending before ready."""
    if spec.get("end") == "ended" and not c.get("ready"):
        return False
    return bool(spec.get("ready") or spec.get("after") or c.get("ready"))


def step_reply(spec: dict, text: str, loud: bool) -> str:
    """What the reply under the card says: the full message when it rings (the phone shows it as is), one line when
    silent (the card above has the rest)."""
    first = next((ln for ln in text.splitlines() if ln.strip()), "")
    return f"↪ {spec['step']}\n{text}" if loud else f"↪ {spec['step']} · {first}"


def post(market: str, root: Path, spec: dict, row: dict, title: str, text: str, buttons: dict | None, send: bool,
         channels: tuple[str, ...], notify, now_ms: int | None = None, card_buttons=None, push_url: str | None = None) -> dict:
    """Record one step on its card and deliver it under the card rule. `send` False (late, paused, channels off) =
    the step is added to the card only. Returns the notified dict for the fired record ({"telegram": ..., "push": ...,
    "card": id, "ring": bool})."""
    now_ms = now_ms or int(time.time() * 1000)
    cards = load(market, root)
    c = cards.get(spec["id"]) or {"id": spec["id"], "head": spec["head"], "msg": None, "replies": [], "steps": [],
                                  "ready": False, "state": "open", "created_ms": now_ms}
    loud = ring(c, spec)
    c["head"] = spec.get("head") or c["head"]
    c["steps"].append({"ms": row.get("at_ms"), "step": spec["step"], "row": row.get("id"), "ring": loud})
    c["text"] = text
    c["updated_ms"] = now_ms
    if spec.get("ready"):
        c["ready"] = True
    if spec.get("ask_row"):
        c["ask_row"] = spec["ask_row"]
    if spec.get("end"):
        c["state"], c["ended_ms"] = ("ended" if spec["end"] == "ended" and not c["ready"] else "done"), now_ms
    out = {"card": c["id"], "ring": loud}
    if send:
        if "push" in channels and loud:
            out["push"] = notify.push(title, text, push_url or row.get("url"), tag=c["id"])  # one pop-up per setup: a new step replaces it
        if "telegram" in channels:
            body = render(c)
            kb = card_buttons(c) if card_buttons else buttons
            if c["msg"] is None:
                status, mid = notify.telegram_post(body, kb, silent=not loud)
                c["msg"] = mid
                out["telegram"] = status
            else:
                out["telegram_card"] = notify.telegram_edit(c["msg"], body, kb)
                status, mid = notify.telegram_post(step_reply(spec, text, loud), buttons if loud else None, reply_to=c["msg"], silent=not loud)
                if mid:
                    c["replies"].append(mid)
                out["telegram"] = status
            out["message_id"] = mid
    cards[c["id"]] = c
    save(market, root, cards)
    return out


def sweep(market: str, root: Path, notify, now_ms: int | None = None) -> list[str]:
    """Once a pass: a card still before ready with no new step for STALE_MS ends (silently, the card says so); a card
    that ended before ready is deleted from Telegram once its IST day is over; finished cards leave the file after
    KEEP_MS. Returns what it did, for the log."""
    now_ms = now_ms or int(time.time() * 1000)
    cards = load(market, root)
    if not cards:
        return []
    done, today = [], ist_day(now_ms)
    for cid, c in list(cards.items()):
        if c["state"] == "open" and not c.get("ready") and now_ms - c.get("updated_ms", now_ms) > STALE_MS:
            c["state"], c["ended_ms"] = "ended", now_ms
            c["steps"].append({"ms": None, "step": "no further step", "row": None, "ring": False})
            if c.get("msg"):
                notify.telegram_edit(c["msg"], render(c), None)
            done.append(f"expired {cid}")
        if c["state"] == "ended" and not c.get("ready") and ist_day(c.get("ended_ms", now_ms)) < today and not c.get("deleted"):
            for mid in [c.get("msg"), *c.get("replies", [])]:
                if mid:
                    notify.telegram_delete(mid)
            c["deleted"] = True
            done.append(f"deleted {cid}")
        if c["state"] != "open" and now_ms - c.get("ended_ms", now_ms) > KEEP_MS:
            del cards[cid]
    save(market, root, cards)
    return done


def find_by_message(market: str, root: Path, message_id: int) -> dict | None:
    """The card a Telegram message belongs to (the card itself or a step under it)."""
    for c in load(market, root).values():
        if c.get("msg") == message_id or message_id in (c.get("replies") or []):
            return c
    return None
