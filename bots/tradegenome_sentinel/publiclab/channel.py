"""The Lab's public Telegram channel (doc 111 §10.18, owner 13 Dec 2026: "weekly post is very important for marketing").

What it posts (education only, the words guard runs first, links tagged ?utm_source=telegram&utm_campaign=weekly-<week> | new-<strategy key>):
  WEEKLY     the weekly picture (weekly/<yyyy>-W<ww>.jpg) + its words, at config channel.post_weekday/post_time_ist
  NEW TEST   a strategy page that appears (or a new rule version): its "I beat the crowd"-style card, no result
             ("Did it hold up? Guess first, then see the test")
How: a separate public bot (token only in ~/.config/tradegenome/lab-telegram.env, LAB_TELEGRAM_BOT_TOKEN; never printed
or logged) posts to the channel (config channel.telegram, e.g. "@tradegenomelab"). With channel.approval on, each post
first goes to the owner's own Telegram chat (SENTINEL_TELEGRAM_CHAT_ID) from that bot, with ✅ Post / ✖ Skip; only the
owner's tap posts it. Until channel.live is true nothing is scheduled; `test` sends one marked test post.

    python -m bots.tradegenome_sentinel.publiclab channel tick       every minute (timer): approvals, schedule, new tests
    python -m bots.tradegenome_sentinel.publiclab channel test       one test post to the channel (approval skipped)
    python -m bots.tradegenome_sentinel.publiclab channel preview    this week's post to the owner for approval now
"""
from __future__ import annotations

import json
import time
import urllib.error
import urllib.parse
import urllib.request
import uuid
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import guard, publish

IST = timezone(timedelta(hours=5, minutes=30))
TOKEN_FILES = [(Path.home() / ".config" / "tradegenome" / "lab-telegram.env", "LAB_TELEGRAM_BOT_TOKEN"),
               (Path.home() / ".config" / "tradegenome" / "lab_telegram.env", "LAB_TG_TOKEN")]
STATE = publish.REPO / "storage" / "bot-sentinel" / "public-channel" / "state.json"
DEFAULTS = {"telegram": None, "post_weekday": 6, "post_time_ist": "09:00", "approval": True, "live": False}


def token() -> str | None:
    for path, name in TOKEN_FILES:
        try:
            for line in path.read_text(encoding="utf-8").splitlines():
                k, _, v = line.partition("=")
                if k.strip() == name and v.strip():
                    return v.strip()
        except OSError:
            continue
    return None


def settings(cfg: dict | None = None) -> dict:
    cfg = cfg or publish.config()
    return {**DEFAULTS, **(cfg.get("channel") or {})}


def site_base(cfg: dict) -> str:
    url = cfg.get("public_site_url") or ""
    return url[:-4] if url.endswith("/lab") else url.rstrip("/")


def tagged(url: str, campaign: str) -> str:
    """The same tags as the Laravel weekly page's copy buttons (Stats: "Where visitors came from")."""
    return url + ("&" if "?" in url else "?") + f"utm_source=telegram&utm_campaign={urllib.parse.quote(campaign)}"


# ---- posts -----------------------------------------------------------------------------------------------------------
def weekly_post(out: Path, cfg: dict, week: str | None = None) -> dict | None:
    folder = out / "weekly"
    files = sorted(folder.glob("*.json")) if folder.is_dir() else []
    if week:
        files = [f for f in files if f.stem == week]
    if not files:
        return None
    w = json.loads(files[-1].read_text(encoding="utf-8"))
    if not w.get("tested"):
        return None
    lines = [ln for ln in (w.get("words") or "").splitlines() if not ln.startswith("Full results")]
    caption = "\n".join(lines + ["", "See every test, guess first: " + tagged(site_base(cfg) + "/lab", f"weekly-{w['week']}")])
    photo = out / w["image"] if w.get("image") else None
    return {"kind": "weekly", "key": f"weekly:{w['week']}", "caption": caption[:1024],
            "photo": str(photo) if photo and photo.is_file() else None}


def new_test_posts(out: Path, cfg: dict, seen: set[str]) -> list[dict]:
    try:
        idx = json.loads((out / "index.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return []
    posts = []
    for s in idx.get("strategies") or []:
        key = f"{s['id']}__{s['market']}"
        try:
            doc = json.loads((out / "strategy" / f"{key}.json").read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        k = f"test:{key}:{doc.get('version')}"
        if k in seen or doc.get("status") == "testing":  # in the queue: posted once it is tested
            continue
        cover = (doc.get("cover") or {}).get("crowd")
        url = tagged(f"{site_base(cfg)}/lab/{s['market']}/{s['id']}", f"new-{key}")
        caption = (f"New test in the TradeGenome Lab: {doc['name']} ({doc['market']['name']}).\n"
                   f"Did it hold up after fees? Guess first, then see the test and replay every trade:\n{url}\n\n"
                   "Past test of the rules as written. Education only, not advice.")
        posts.append({"kind": "new_test", "key": k, "caption": caption[:1024],
                      "photo": str(out / cover) if cover and (out / cover).is_file() else None})
    return posts


# ---- Telegram ----------------------------------------------------------------------------------------------------------
def api(tok: str, method: str, params: dict, photo: str | None = None, timeout: float = 30) -> dict:
    url = f"https://api.telegram.org/bot{tok}/{method}"
    try:
        if photo:
            boundary = uuid.uuid4().hex
            body = b""
            for k, v in params.items():
                body += f"--{boundary}\r\nContent-Disposition: form-data; name=\"{k}\"\r\n\r\n{v}\r\n".encode()
            body += (f"--{boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"{Path(photo).name}\"\r\n"
                     "Content-Type: image/jpeg\r\n\r\n").encode() + Path(photo).read_bytes() + f"\r\n--{boundary}--\r\n".encode()
            req = urllib.request.Request(url, data=body, headers={"Content-Type": f"multipart/form-data; boundary={boundary}"})
        else:
            req = urllib.request.Request(url, data=urllib.parse.urlencode(params).encode())
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return json.loads(r.read().decode())
    except urllib.error.HTTPError as e:
        try:
            return json.loads(e.read().decode())
        except ValueError:
            return {"ok": False, "description": f"HTTP {e.code}"}
    except (urllib.error.URLError, TimeoutError, OSError, ValueError) as e:  # never echo the URL: it holds the token
        return {"ok": False, "description": type(e).__name__}


def send(tok: str, chat: str, post: dict, buttons: dict | None = None, call=api) -> dict:
    params = {"chat_id": chat}
    if buttons:
        params["reply_markup"] = json.dumps(buttons)
    if post.get("photo"):
        return call(tok, "sendPhoto", {**params, "caption": post["caption"]}, photo=post["photo"])
    return call(tok, "sendMessage", {**params, "text": post["caption"]})


def owner_chat() -> str | None:
    from bots.tradegenome_sentinel.store.db import SENTINEL_ENV, _read_env
    return _read_env(SENTINEL_ENV).get("SENTINEL_TELEGRAM_CHAT_ID") or None


# ---- state + the loop ----------------------------------------------------------------------------------------------------
def load(path: Path = STATE) -> dict:
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {"offset": 0, "pending": {}, "done": [], "log": []}


def save(st: dict, path: Path = STATE) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    st["log"] = st.get("log", [])[-200:]
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(st, ensure_ascii=False, indent=1), encoding="utf-8")
    tmp.replace(path)


def offer(st: dict, post: dict, tok: str, owner: str, sets: dict, call=api) -> str:
    """Approval on: the post goes to the owner with ✅ / ✖. Approval off: straight to the channel."""
    if not sets["approval"]:
        r = send(tok, sets["telegram"], post, call=call)
        st["done"].append(post["key"])
        return "posted" if r.get("ok") else f"error: {r.get('description')}"
    pid = uuid.uuid4().hex[:10]
    buttons = {"inline_keyboard": [[{"text": "✅ Post to the channel", "callback_data": f"post:{pid}"},
                                    {"text": "✖ Skip", "callback_data": f"skip:{pid}"}]]}
    preview = {**post, "caption": ("For the public channel " + str(sets["telegram"]) + " — tap ✅ to post:\n\n" + post["caption"])[:1024]}
    r = send(tok, owner, preview, buttons, call=call)
    if not r.get("ok"):
        return f"error: {r.get('description')} (has the owner pressed Start on the Lab bot?)"
    st["pending"][pid] = {**post, "asked_ms": int(time.time() * 1000)}
    st["done"].append(post["key"])
    return "asked"


decide_runner = None  # tests replace the artisan call (draft.artisan by default)


def approvals(st: dict, tok: str, owner: str, sets: dict, call=api) -> list[str]:
    """The owner's taps (only callbacks from the owner's own chat count)."""
    r = call(tok, "getUpdates", {"offset": st.get("offset", 0), "timeout": 0, "allowed_updates": json.dumps(["callback_query"])})
    out = []
    for u in r.get("result") or []:
        st["offset"] = u["update_id"] + 1
        cq = u.get("callback_query") or {}
        if str((cq.get("from") or {}).get("id")) != str(owner):
            continue
        action, _, pid = str(cq.get("data") or "").partition(":")
        if action == "dr":  # a rule draft (backtest queue, SB-3): Approve / Not testable -> lab:draft-decide
            from bots.tradegenome_sentinel.publiclab import draft
            kind, _, did = pid.partition(":")
            msg = draft.decide(int(did), kind == "ok", runner=decide_runner) if did.isdigit() and kind in ("ok", "np") else "Unknown button."
            call(tok, "answerCallbackQuery", {"callback_query_id": cq.get("id"), "text": msg[:190]})
            call(tok, "sendMessage", {"chat_id": owner, "text": f"Draft {did}: {msg}"})
            out.append(f"draft {did}: {msg}")
            continue
        post = st["pending"].pop(pid, None)
        if post is None:
            call(tok, "answerCallbackQuery", {"callback_query_id": cq.get("id"), "text": "Already done."})
            continue
        if action == "post":
            res = send(tok, sets["telegram"], post, call=call)
            msg = "Posted to the channel." if res.get("ok") else f"Not posted: {res.get('description')}"
        else:
            msg = "Skipped."
        call(tok, "answerCallbackQuery", {"callback_query_id": cq.get("id"), "text": msg})
        out.append(f"{post['key']}: {msg}")
    return out


def due(now: datetime, sets: dict) -> bool:
    t = now.astimezone(IST)
    hh, mm = (int(x) for x in str(sets["post_time_ist"]).split(":"))
    return t.weekday() == int(sets["post_weekday"]) and (t.hour, t.minute) >= (hh, mm)


def tick(now: datetime | None = None, out: Path = publish.OUT, cfg: dict | None = None, call=api,
         state_path: Path = STATE, tok: str | None = None, owner: str | None = None) -> dict:
    cfg = cfg or publish.config()
    sets = settings(cfg)
    tok, owner = tok or token(), owner or owner_chat()
    if not tok or not sets["telegram"] or not owner:
        return {"skipped": "no token, channel name or owner chat yet"}
    st = load(state_path)
    st.setdefault("done", [])
    res = {"approvals": approvals(st, tok, owner, sets, call=call), "offered": []}
    if sets["live"]:
        now = now or datetime.now(timezone.utc)
        posts = []
        if due(now, sets):
            w = weekly_post(out, cfg)
            if w and w["key"] not in st["done"]:
                posts.append(w)
        if not st.get("tests_seeded"):  # the pages already public when the channel went live are not "new"
            st["done"] += [p["key"] for p in new_test_posts(out, cfg, set())]
            st["tests_seeded"] = True
        posts += new_test_posts(out, cfg, set(st["done"]))
        for p in posts:
            if guard.check({"caption": p["caption"]}, cfg):
                st["done"].append(p["key"])
                res["offered"].append(f"{p['key']}: refused by the words guard")
                continue
            res["offered"].append(f"{p['key']}: {offer(st, p, tok, owner, sets, call=call)}")
    st["log"] = st.get("log", []) + [{"at": int(time.time()), **res}] if (res["approvals"] or res["offered"]) else st.get("log", [])
    save(st, state_path)
    return res


def test_post(out: Path = publish.OUT, cfg: dict | None = None, call=api) -> str:
    """One marked test post straight to the channel (the owner asked for a test)."""
    cfg = cfg or publish.config()
    sets, tok = settings(cfg), token()
    if not tok or not sets["telegram"]:
        return "no token or channel name yet"
    w = weekly_post(out, cfg) or {"caption": "TradeGenome Lab", "photo": None}
    post = {**w, "caption": ("🧪 Test post from the TradeGenome Lab (setting up the weekly post).\n\n" + w["caption"])[:1024]}
    bad = guard.check({"caption": post["caption"]}, cfg)
    if bad:
        return "refused by the words guard: " + "; ".join(bad[:2])
    r = send(tok, sets["telegram"], post, call=call)
    return "posted" if r.get("ok") else f"error: {r.get('description')}"


def preview(out: Path = publish.OUT, cfg: dict | None = None, call=api) -> str:
    cfg = cfg or publish.config()
    sets, tok, owner = settings(cfg), token(), owner_chat()
    w = weekly_post(out, cfg)
    if not (tok and sets["telegram"] and owner and w):
        return "missing token, channel name, owner chat or a weekly post"
    st = load()
    st.setdefault("done", [])
    r = offer(st, {**w, "key": w["key"] + ":preview"}, tok, owner, {**sets, "approval": True}, call=call)
    save(st)
    return r
