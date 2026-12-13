"""Draft rules from a requested video (doc 113 §4; owner 13 Dec 2026 gave a Gemini key for this).

For a queued request whose link is a public YouTube video, the Gemini API (video understanding: the YouTube URL as a
file input) is asked for the rule sheet in our parts, with the video's timestamps and a list of the points the video
leaves vague. The answer is a DRAFT: saved under storage/bot-sentinel/public-drafts/request-<id>.json, never
published, never benched. A session turns an approved draft into exact rules (strategies/lab/<engine>.py, the rule sheet,
a registry entry with status "testing"); only then does the bench run. One request at a time, at most DAILY_CAP a day,
nightly at low priority from the queue job.

The key: ~/.config/tradegenome/gemini.env (GEMINI_API_KEY, 600; typed by the owner, never printed or logged).
"""
from __future__ import annotations

import json
import re
import time
import urllib.error
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import publish

KEY_FILE = Path.home() / ".config" / "tradegenome" / "gemini.env"
OUT = publish.REPO / "storage" / "bot-sentinel" / "public-drafts"
MODEL = "gemini-flash-latest"
FALLBACK = ("gemini-2.5-flash", "gemini-pro-latest")  # tried in turn when a model is busy (HTTP 503 / 429)
DAILY_CAP = 5
IST = timezone(timedelta(hours=5, minutes=30))
YT = re.compile(r"^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})")
PARTS = ("idea", "market_time", "setup", "entry", "stop", "target", "management", "exit", "risk", "filters")

PROMPT = """You read a public trading video so its rules can be tested on past data. Write down ONLY what the video says or
shows; never add rules of your own, never improve the strategy, never give advice. Answer in JSON with these keys:
  "title": the video title; "creator": the channel name;
  "markets": the markets the video uses or says it works on (e.g. ["Gold"]);
  "timeframes": candle sizes used (e.g. ["15M", "30M"]);
  "clock": every time window the video uses, each {"what", "from", "to", "time_zone"} exactly as stated or shown on
           screen (say "not stated" when it is not given);
  "rules": a list of {"part", "text", "at"}: part is one of idea, market_time, setup, entry, stop, target, management,
           exit, risk, filters; text is a plain, complete sentence with every number the video gives; at is the video
           time "m:ss" where it is said or shown (null if nowhere);
  "vague": a list of points a tester must decide because the video leaves them open (e.g. "how a 'clear trend' is
           measured", "how long the order stays open"), each with what the video says;
  "testable": true if entry, stop and exit can be made exact from the video, else false; "why_not": a short reason
           when false.
Plain English, no hype words."""


def key() -> str | None:
    try:
        for line in KEY_FILE.read_text(encoding="utf-8").splitlines():
            k, _, v = line.partition("=")
            if k.strip() == "GEMINI_API_KEY" and v.strip():
                return v.strip()
    except OSError:
        return None
    return None


def youtube_id(url: str) -> str | None:
    m = YT.match((url or "").strip())
    return m.group(1) if m else None


def ask(api_key: str, video_url: str, model: str = MODEL, timeout: float = 600) -> dict:
    """One generateContent call with the video; the parsed JSON answer. Errors never carry the key."""
    body = {"contents": [{"parts": [{"file_data": {"file_uri": video_url}}, {"text": PROMPT}]}],
            "generationConfig": {"responseMimeType": "application/json", "temperature": 0.1}}
    req = urllib.request.Request(f"https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent",
                                 data=json.dumps(body).encode(), method="POST",
                                 headers={"Content-Type": "application/json", "x-goog-api-key": api_key})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            d = json.loads(r.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"Gemini HTTP {e.code}: {e.read().decode('utf-8', 'replace')[:200]}") from None
    except (urllib.error.URLError, TimeoutError) as e:
        raise RuntimeError(f"Gemini unreachable: {type(e).__name__}") from None
    text = "".join(p.get("text", "") for c in d.get("candidates") or [] for p in (c.get("content") or {}).get("parts") or [])
    try:
        return json.loads(text)
    except ValueError:
        raise RuntimeError("Gemini answer was not JSON") from None


def clean(ans: dict) -> dict:
    """Only the expected keys and parts; the words stay Gemini's (a draft, never public)."""
    rules = [{"part": r.get("part"), "text": str(r.get("text") or "").strip(), "at": r.get("at")}
             for r in ans.get("rules") or [] if isinstance(r, dict) and r.get("part") in PARTS and r.get("text")]
    return {"title": ans.get("title"), "creator": ans.get("creator"), "markets": list(ans.get("markets") or []),
            "timeframes": list(ans.get("timeframes") or []), "clock": list(ans.get("clock") or []), "rules": rules,
            "vague": [str(v) if not isinstance(v, dict) else json.dumps(v, ensure_ascii=False) for v in ans.get("vague") or []],
            "testable": bool(ans.get("testable")), "why_not": ans.get("why_not")}


def path_of(rid: int, out: Path | None = None) -> Path:
    return (out or OUT) / f"request-{rid}.json"


def made_today(out: Path, now_ms: int) -> int:
    today = datetime.fromtimestamp(now_ms / 1000, IST).date().isoformat()
    n = 0
    for p in out.glob("request-*.json") if out.is_dir() else []:
        try:
            if json.loads(p.read_text(encoding="utf-8")).get("made_ist", "")[:10] == today:
                n += 1
        except (OSError, ValueError):
            continue
    return n


def run(rows: list[dict], out: Path | None = None, now_ms: int | None = None, call=ask, api_key: str | None = None,
        cap: int = DAILY_CAP) -> dict:
    """Draft the queued YouTube requests that have none yet, oldest first, within the daily cap."""
    out = out or OUT
    now_ms = now_ms or int(time.time() * 1000)
    k = api_key or key()
    if not k:
        return {"made": [], "failed": [], "why": "no Gemini key file"}
    left = cap - made_today(out, now_ms)
    made, failed = [], []
    for r in sorted(rows, key=lambda x: x["id"]):
        if left <= 0:
            break
        vid = youtube_id(r.get("url", ""))
        if r.get("status") != "queued" or not vid or path_of(r["id"], out).is_file():
            continue
        left -= 1
        url = f"https://www.youtube.com/watch?v={vid}"
        d, err, used = None, None, None
        for model in (MODEL, *FALLBACK):
            try:
                d, used = clean(call(k, url, model) if call is not ask else ask(k, url, model)), model
                break
            except RuntimeError as e:
                err = str(e)[:200]
                if "HTTP 503" not in err and "HTTP 429" not in err:
                    break
        if d is None:
            failed.append({"id": r["id"], "why": err})
            continue
        body = {"request_id": r["id"], "url": url, "model": used, "made_ist": datetime.fromtimestamp(now_ms / 1000, IST).isoformat(),
                "status": "draft", "draft": d,
                "note": "Gemini's reading of the video. Not public, not tested: a session writes exact rules after approval."}
        out.mkdir(parents=True, exist_ok=True)
        path_of(r["id"], out).write_text(json.dumps(body, indent=1, ensure_ascii=False), encoding="utf-8")
        made.append(r["id"])
    return {"made": made, "failed": failed}


def summary(rid: int, out: Path | None = None) -> str | None:
    """One short paragraph for the owner's queue note."""
    try:
        b = json.loads(path_of(rid, out).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None
    d = b["draft"]
    mk = ", ".join(d["markets"][:3]) or "market not stated"
    tf = ", ".join(d["timeframes"][:3]) or "timeframe not stated"
    head = f"Draft rules for request #{rid}: \"{(d.get('title') or '')[:80]}\" by {d.get('creator') or 'unknown'} ({mk}; {tf})."
    n, v = len(d["rules"]), len(d["vague"])
    tail = (f" {n} rule line{'s' * (n != 1)}, {v} point{'s' * (v != 1)} left open." +
            ("" if d["testable"] else f" Gemini says not testable: {(d.get('why_not') or '')[:120]}.") +
            " Approve it, then I write the exact rules and the bench tests it.")
    return head + tail
