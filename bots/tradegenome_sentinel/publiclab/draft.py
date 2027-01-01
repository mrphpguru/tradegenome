"""Draft rules from a requested video (doc 113 §1b, SB-3 step 3; owner 13 Dec 2026: "Build as planned").

For a queued request whose link is a public YouTube video, the Gemini API (video understanding: the YouTube URL as a
file input) is asked to write the strategy as IR v1 blocks (contracts/strategy_ir.schema.json, the blocks of
contracts/strategy_vocabulary.json, both owned by Laravel), with its reading of every vague point listed as a choice,
video times as marks, and the rules no block can say as not_fitting. The answer is a rule draft v1
(contracts/rule_draft.schema.json), saved as storage/bot-sentinel/public-drafts/request-<id>.json and handed to Laravel
with `php artisan lab:draft-import <file>`, which validates it and stores it for the owner (pending | needs_person).
Never published, never benched: only an approved draft (lab:draft-decide, from the Telegram buttons or the admin page)
becomes a rule version, which the bench runs through strategies/ir_eval.py. One request at a time, at most DAILY_CAP a
day, nightly at low priority from the queue job.

The key: ~/.config/tradegenome/gemini.env (GEMINI_API_KEY, 600; typed by the owner, never printed or logged).
"""
from __future__ import annotations

import json
import re
import subprocess
import time
import urllib.error
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import publish

KEY_FILE = Path.home() / ".config" / "tradegenome" / "gemini.env"
OUT = publish.REPO / "storage" / "bot-sentinel" / "public-drafts"
VOCAB = publish.REPO / "contracts" / "strategy_vocabulary.json"
SAMPLE = publish.REPO / "contracts" / "samples" / "strategy_ir_v1_london_pullback.json"
MODEL = "gemini-flash-latest"
FALLBACK = ("gemini-3.5-flash", "gemini-3.5-flash-lite", "gemini-pro-latest")  # tried in turn when a model is busy or gone (HTTP 503 / 429 / 404)
DAILY_CAP = 5
IST = timezone(timedelta(hours=5, minutes=30))
YT = re.compile(r"^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|live/)|youtu\.be/)([A-Za-z0-9_-]{11})")
ADMIN_PATH = "/admin/system/lab-requests"

PROMPT = """You read a public trading video so its rules can be tested on past data. Write down ONLY what the video says or
shows; never add rules of your own, never improve the strategy, never give advice. Express the strategy with these
building blocks and nothing else (JSON, "blocks" = name -> role, kind, params with types and ranges, outputs, words):
{vocab}

Answer one JSON object:
  "title": the video title; "creator": the channel name;
  "summary": one or two plain sentences: what the video says the strategy is;
  "family": one of level_reaction, breakout, trend_pullback, mean_reversion, smart_money, indicator, pattern, event,
     volume, options (what the strategy is built on: levels and a reaction, a range breaking, a trend and its pullback,
     a stretch back to a mean, sweep / structure shift / FVG / order block, an indicator signal, a candle or chart
     pattern, a clock or news time, volume, options legs);
  "ir": the strategy as IR v1, in exactly this shape (an example of the FORMAT, a different strategy):
{sample}
     ir_version 1, vocabulary_version 1, key = a short lowercase id with dashes, market one of {markets},
     tf one of {tfs}, tz an IANA zone, days, max_trades_per_day, side, direction_from, setup (steps with id, block,
     window {{from, to}} in tz or within_bars, params), entry, stop, target, manage, exit;
  "choices": for EVERY number or setting the video does not state exactly (clock hours, time zone, percentages, how long
     an order stays, swing size...): {{"at": the path in ir (e.g. "setup[1].window.to", "target.params.r"),
     "question": what the video leaves open, "options": 2-4 values (the one you put in ir first), "mark": "m:ss"}};
  "marks": {{ir part path (e.g. "setup[0]", "entry", "stop", "target", "ways[0].all[1]", "max_trades_per_day",
     "day_limits.max_losses", "day_limits.max_wins", "day_limits.max_loss_r") -> video time "m:ss" where it is said or shown}};
  "not_fitting": rules from the video that no block can say, in plain words (empty when everything fits).
  "alternatives": up to 4 OTHER honest readings of the video where it is unclear (another level it might mean, both
     sides instead of one, a confirmation it mentions in passing), each {{"label": a few plain words, "changes":
     {{ir path: new value}}}} applied to ir (same paths as choices); empty when the video is clear. Never a change the
     video does not support.
  "transcript": EVERY rule sentence the video says or shows, in order, each {{"at": "m:ss", "text": "..."}}, in plain
     words close to the video's own (this is what a person checks the blocks against; include the rules that fit no
     block too).
  "instrument": what the video trades, as shown or said (the builder's first screen, owner 28 Dec 2026): {{"symbol": as on
     the chart or said (e.g. "XAUUSD", "GC", "GOLD", "NIFTY", "BANKNIFTY", "BTCUSDT"), "kind": "spot" (spot / CFD / forex),
     "futures", "options", "perpetual", "stock" or "index", "exchange": the exchange or broker named ("MCX", "NSE",
     "CME", "Binance" …) or null, "tf": the chart timeframe used for entries ("5m"), "at": "m:ss" where it is shown or
     said}};
  "money": ONLY what the video says about size (the builder's "How much" screen, owner 29 Dec 2026): {{"risk_pct": % of the
     account risked per trade or null, "risk_amount": a fixed amount risked per trade or null, "currency": "USD" / "INR" or
     null, "leverage": a number or null, "at": "m:ss"}}; null when the video says nothing about size.
  "examples": EVERY example trade the video shows on a chart (SB-4 P4: we replay our reading on the same day), in order,
     each {{"at": "m:ss", "symbol": the instrument as shown (e.g. "XAUUSD", "GC", "NQ", "NIFTY"), "tf": the chart's
     timeframe, "date": "YYYY-MM-DD" ONLY when a date is readable on the chart, the screen or said aloud (else null),
     "time": "HH:MM" of the entry candle when readable (else null), "tz": the zone of that time when known (else null),
     "side": "long" or "short", "levels": the lines she marks for this trade, each {{"name": as she calls it (e.g.
     "Globex high", "Tokyo IB low"), "price": the number read from the chart axis or label}}, "entry", "stop",
     "target": prices read from the chart (null when not readable), "result": "win", "loss" or null, "note": one short
     line}}. Read numbers only from what is visible or said; null rather than a guess. Empty when no example is shown.
A step has EITHER "window" OR "within_bars": n beside "block" (never inside window). When the video names a session or a
range of one (Asia / Tokyo, London, New York, Globex or pre-Tokyo range, initial balance, kill zone, NSE / MCX day...),
the window MUST be that named session: {{"session": id}} (an initial balance may add "minutes"), from this list (id:
name, market set): {sessions}. Only when the video gives clock times that are no session, use {{"from": "HH:MM", "to": "HH:MM"}}.
A level built from a session of the SAME day (its high / low) is a box step with that session as its window. A level
from a PREVIOUS day, week or session (previous day high/low, previous week, previous New York session, yesterday's
Asian range ...) is NOT a step: any level setting (break / sweep "level", stop / target / entry "level") may name it
directly as "lvl:prev_day", "lvl:prev_week" or "lvl:prev:<session id>", with ".high" / ".low" / ".mid" for one side
(the global level registry; e.g. "lvl:prev:ny_cash.high").
When the video marks SEVERAL levels and trades a sweep or break of any of them (e.g. the Globex / pre-Tokyo range AND
the Tokyo initial balance, or the previous day's high / low AND the Asian range), use ONE "marks" step, no window:
{{"id": "m", "block": "marks", "params": {{"items": ["session:pre_tokyo", "session:tokyo_ib", "lvl:prev_day"]}}}} (today's
sessions as "session:<id>", earlier levels as "lvl:..." without an output, the day / week / month open as "open:day" /
"open:week" / "open:month", the day's / week's opening gap (NDOG / NWOG, the overnight gap) as "gap:day" / "gap:week",
round numbers as "round:<step>" e.g. "round:50"; marks the list cannot say go in
not_fitting), then the sweep / break "level": "m"; its
stop / target / entry may use "m.far", "m.near", "m.high", "m.low" (the marked level that sweep or break used).
When the video draws a trend line (over falling or level highs, under rising or level lows) and trades it, the start is ONE
"trend_line" step: "what" = "break" (a close through the line), "retest" (breaks, comes back, holds) or "bounce" (touches
and turns away). The line itself is found on the data, so its touches need no steps of their own; direction_from is
that step's id; a stop at the line is stop "at": "line", beyond the last swing "at": "swing".
When the video trades what a candle does at a fixed level (previous day / week or an ended session's high and low, the day's
open, round numbers), the start is ONE "level" step: "items" = those levels, named as in "marks" above; "what" = "break" (closes
past it), "retest" (closes past, comes back, holds), "sweep" (a false break: goes past, closes back inside) or "bounce"
(touches and turns away); a stop at the level is "at": "line". Use "marks" + "sweep" / "break" only when the rule needs the
level's range, its far side or its middle. When the video trades market structure (higher highs and higher lows, break of structure /
BOS, change of character / CHoCH), the start is ONE "structure" step: "what" = "continue" (BOS), "turn" (CHoCH),
"continue_back" or "turn_back" (price then comes back to the broken high or low); a stop at that high or low is "at": "line".
Use "structure_shift" only inside a named window after another step. When the video starts from a candle shape (engulfing; pin bar,
hammer or long tail = "rejection"; a strong / momentum candle = "strong"; inside bar or mother candle, then a close past it =
"inside_break"; a bald / marubozu candle that closes at its very high or low, no wick past the close = "bald"; a FIRST candle that must be
bald, then a break of it = a "candle" step in that candle's window with "pattern": "bald", then the break step), the start is ONE "candle_shape" step: "what" = the shape, "where" = "anywhere", "level" (with "items", as for a
level start) or "swing" (at the last high or low); a stop beyond the shape is "at": "swing". "If the breakout candle is big, the stop goes
to the range edge instead" = the stop's "nearer": "<range step id>.low" for a buy (".high" for a sell; "far" for either side), with "nearer_atr" when the video says how big. A shape that only confirms another
start (for example "at the level wait for a rejection candle or an engulfing candle") is the check "candle_side" in "ways" on
the start's timeframe, "side": "with_direction", "what" = the shape, or "turn" when the video takes a rejection OR an engulfing
candle; such a confirming candle is part of the rule, never left out. A confirming candle "with volume" (a volume spike, high volume) adds the check
"volume_level" on the same timeframe: "side": "above", "mult": 1.5 unless the video gives a number, "period": 20; "low volume"
= "side": "below", "mult": 1. Price above / below VWAP is "price_vs_vwap". RSI inside a band ("RSI 30 to 35
for buys, about 70 for sells") is "rsi_band" with "low" / "high" for buys and "mirror": true; one level is "rsi_level".
A signal on one timeframe with the entry on a smaller one ("then drop to the 1-minute / 3-minute for the entry", "refine on the
lower timeframe") is the entry's "wait_tf" (the smaller timeframe), "confirm" (close_with, engulfing, rejection, turn = either,
strong, choch = a structure turn, bos) and "within_min" (how long it may wait, 15 unless the video says); the start stays on the
signal timeframe. An exit read on another timeframe: "close when a 15-minute candle closes below the 20 EMA" = exit block
"candle_exit" {{"tf", "line": "ema" | "swing", "period"}}; "trail by the 1-hour ATR" = manage trail_atr with "tf"; an ATR stop of
another timeframe = stop "atr_tf". "Skip it if the target (2R, 3R) can't be reached before a higher-timeframe level / the next liquidity" is "room_to_level":
"of": "target" (or "fixed" with "min_r" when the video names its own number), "items" = the levels it names: Sentinel's
liquidity levels "liq:all" (or "liq:1h" / "liq:4h" for 1H / 4H highs and lows, "liq:pd" for the previous day's), earlier
levels "lvl:prev_day", "lvl:prev_week", round numbers. When the video trades a support or resistance ZONE from several touches, equal highs / equal lows
(double top, liquidity above highs), a channel, an order block, a supply / demand zone or a Fibonacci pullback, the start is ONE "zone" step: "zone" =
"sr_zone", "equal_hl", "channel", "order_block", "supply_demand", "fvg" (a fair value gap) or "fib" (a Fibonacci pullback; "part" = "38_50", "50_62" or "62_79" of the last move, and the
target "kind" may then be "move_end", "move_127" or "move_162"); "what" =
"bounce", "retest", "sweep" (a false break) or "break"; a stop beyond the zone is "at": "line". When the video takes "any untouched (not mitigated)
POI or a level" (an order block or FVG made before the session, or a high / low), the start is ONE "level" step whose "items" add "poi:order_block"
and / or "poi:fvg" to the levels, with "window": {{"session": "<id>"}} for the session it trades in. Being at one only confirms: "zone_side". A trend line or a trend by highs and lows that
only says which side to trade is the check "trend_line_side" or "structure_side". Every check (role only_if: averages, RSI, ATR, a trend line's
side ...) goes in "ways": [{{"side": "long" | "short" | "any", "all": [{{"block": name, "params": {{...}}}}]}}], never in
setup. Write EVERY param marked required, with its default when the video does not state it, and list those (touches, wicks or
bodies, swing size, timeframe) in choices. A wedge, a
triangle or a line picked by eye on one chart only is not a trend line rule: not_fitting.
The rule has ONE start in setup (the builder's step 2, owner 28 Dec 2026: "every strategy must fall under one"): a time or
session, an indicator, or one price action piece (a sweep or break of a range is the "level" start with that range as an
item: a session "session:<id>", or "range:HH:MM-HH:MM" when the video's times are no session). EVERY "do not trade when /
skip / avoid / only trade if" sentence goes where the builder holds it, never in not_fitting when a piece exists: a day
brake (at most N trades, stop after N losses, N losses in a row = "max_consecutive_losses", "after N losses use the
5-minute chart" = "after_losses" {{"count": N, "tf": "5m"}}, stop after N wins = "max_wins": "once the target is hit, no more trades
today" is max_wins 1, "if stopped out, re-enter the same way" is max_trades_per_day 2 + max_wins 1 + "same_side": true, "trade with the New York (or any session's) move" is the check "session_move" {{"session": ["session:<id>"], "side": "with_direction"}}, "only a strong / big candle" is "candle_size" {{"tf": ..., "min_atr": 0.8}}, a daily loss limit in R or in "times the risk" = "max_loss_r", which weekdays) in "max_trades_per_day", "day_limits" or "days"; a market
condition in "ways" as a check: the higher-timeframe bias / "trade with the overall trend" = "bias_side" (Sentinel's own
bias, side "with_direction"; "mode": "with" for "only in the trend's direction", "not_against" for "don't trade against the
trend / don't fight the higher timeframe" and when unclear; "frames" = the timeframe the video names: "1d" Daily, "4h",
"4h_1d", "1h_4h", "1h", "above" when it only says "higher timeframe", "usual" when it names none; "agree" "all" only when
it says every timeframe must agree), a range too wide or too small = "range_size" (min_atr / max_atr), a sideways or a
strongly trending market = "adx_level" (below / above), the trend's side = "structure_side", a quiet or busy market =
"atr_level", only some hours = the start's window (a session's first hours: {{"session": id, "minutes": n}}). Give each its
video time in "marks" (e.g. "ways[0].all[1]": "4:53").
Never force a rule into a block that only looks similar: if a block would change what the video says (for example a box
over the whole day for a two-candle pattern, or a stop the video does not use), keep the closest honest ir AND write the
video's own rule in not_fitting. Every exit the video names (time, target, stop) belongs in ir.
If the video gives no rules a person could follow (no entry, stop or exit), still fill ir with your best reading, and
list what is missing in not_fitting. Plain English, no hype words."""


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


def prompt() -> str:
    v = json.loads(VOCAB.read_text(encoding="utf-8"))
    blocks = {k: {x: b.get(x) for x in ("role", "kind", "params", "outputs", "words")} for k, b in v["blocks"].items()}
    notes = {k: v[k] for k in v if k.endswith("_note")}
    from bots.tradegenome_sentinel import session_catalog  # THUMB RULE (owner 17 Dec 2026): sessions only from the catalog
    sessions = "; ".join(f"{w['id']}: {w['name']} ({'/'.join(w['sets'])})" for w in session_catalog.named_windows())
    return PROMPT.format(vocab=json.dumps({"blocks": blocks, **notes}, separators=(",", ":")), sessions=sessions,
                         sample=SAMPLE.read_text(encoding="utf-8"), markets=v["markets"], tfs=v["timeframes"])


def ask(api_key: str, video_url: str, model: str = MODEL, timeout: float = 600) -> dict:
    """One generateContent call with the video; the parsed JSON answer. Errors never carry the key."""
    body = {"contents": [{"parts": [{"file_data": {"file_uri": video_url}}, {"text": prompt()}]}],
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
        ans = json.loads(text)
    except ValueError:
        raise RuntimeError("Gemini answer was not JSON") from None
    if isinstance(ans, dict):
        ans["_raw"] = text  # Gemini's answer exactly as it came back (the owner opens it from the draft page)
    return ans


def _strings(v) -> list[str]:
    """A list of sentences, also when the model answers with one string."""
    if not v:
        return []
    if isinstance(v, str):
        return [v.strip()] if v.strip() else []
    return [str(x).strip() for x in v if str(x).strip()]


def _price(v) -> float | None:
    try:
        x = float(str(v).replace(",", ""))
    except (TypeError, ValueError):
        return None
    return x if x > 0 else None


def money(v) -> dict | None:
    """What the video says about size (builder screen 4): numbers or null; None when it says nothing."""
    if not isinstance(v, dict):
        return None
    num = lambda x: (float(x) if isinstance(x, (int, float)) or str(x).replace(".", "", 1).isdigit() else None)  # noqa: E731
    out = {"risk_pct": num(v.get("risk_pct")), "risk_amount": num(v.get("risk_amount")), "leverage": num(v.get("leverage")),
           "currency": (str(v.get("currency") or "").upper()[:4] or None), "at": str(v.get("at") or "")[:8] or None}
    return out if any(out[k] for k in ("risk_pct", "risk_amount", "leverage")) else None


def instrument(v) -> dict | None:
    """The video's instrument as the AI read it (builder screen 1): symbol, kind, exchange, tf, at; strings or null."""
    if not isinstance(v, dict) or not str(v.get("symbol") or "").strip():
        return None
    kind = str(v.get("kind") or "").lower()
    return {"symbol": str(v["symbol"]).strip()[:20], "kind": kind if kind in ("spot", "futures", "options", "perpetual", "stock", "index") else None,
            "exchange": str(v.get("exchange") or "").strip()[:20] or None, "tf": str(v.get("tf") or "").strip().lower()[:4] or None,
            "at": str(v.get("at") or "")[:8] or None}


def examples(v) -> list[dict]:
    """The video's example trades as the AI read them (SB-4 P4), cleaned: numbers or null, at most 12."""
    out = []
    for e in v if isinstance(v, list) else []:
        if not isinstance(e, dict) or e.get("side") not in ("long", "short"):
            continue
        d = str(e.get("date") or "")
        out.append({"at": str(e.get("at") or ""), "symbol": str(e.get("symbol") or "")[:20], "tf": str(e.get("tf") or "")[:8],
                    "date": d if re.fullmatch(r"\d{4}-\d{2}-\d{2}", d) else None,
                    "time": str(e["time"]) if re.fullmatch(r"\d{1,2}:\d{2}", str(e.get("time") or "")) else None,
                    "tz": str(e.get("tz") or "")[:40] or None, "side": e["side"],
                    "levels": [{"name": str(x.get("name") or "")[:60], "price": p} for x in e.get("levels") or []
                               if isinstance(x, dict) and (p := _price(x.get("price"))) is not None][:8],
                    **{k: _price(e.get(k)) for k in ("entry", "stop", "target")},
                    "result": e.get("result") if e.get("result") in ("win", "loss") else None, "note": str(e.get("note") or "")[:160]})
    return out[:12]


def to_draft(ans: dict, rid: int, url: str, model: str, now_ms: int) -> dict:
    """The rule draft v1 (contracts/rule_draft.schema.json). Laravel validates the ir; nothing here judges it."""
    ir = ans.get("ir") if isinstance(ans.get("ir"), dict) else {}
    ir.setdefault("ir_version", 1)
    ir.setdefault("vocabulary_version", 1)
    src = ir.get("source") if isinstance(ir.get("source"), dict) else {}
    ir["source"] = {**src, "url": url,  # the link we sent, never one the model writes back
                    **({"creator": ans["creator"]} if ans.get("creator") else {}), **({"title": ans["title"]} if ans.get("title") else {})}
    choices = [c for c in ans.get("choices") or [] if isinstance(c, dict) and c.get("at") and c.get("question")
               and isinstance(c.get("options"), list) and len(c["options"]) >= 2]
    marks = {str(k): _clock(v) for k, v in (ans.get("marks") or {}).items()} if isinstance(ans.get("marks"), dict) else {}
    return {"draft_version": 1, "request_id": rid, "url": url, "model": model,
            "made_ist": datetime.fromtimestamp(now_ms / 1000, IST).isoformat(), "summary": str(ans.get("summary") or "")[:600],
            "ir": ir, "choices": choices[:20], "marks": marks, "not_fitting": _strings(ans.get("not_fitting"))[:20],
            **({"family": str(ans["family"])[:40]} if ans.get("family") else {}),
            "alternatives": [a for a in ans.get("alternatives") or [] if isinstance(a, dict) and isinstance(a.get("changes"), dict)][:4],
            "examples": examples(ans.get("examples")),
            **({"instrument": inst} if (inst := instrument(ans.get("instrument"))) else {}),
            **({"money": mon} if (mon := money(ans.get("money"))) else {}),
            "transcript": [{"at": str(t.get("at") or ""), "text": str(t.get("text") or "").strip()}
                           for t in ans.get("transcript") or [] if isinstance(t, dict) and str(t.get("text") or "").strip()][:80]}


def artisan(*args: str, cwd: Path | None = None, timeout: int = 120) -> list[dict]:
    """A Laravel command in this checkout; its JSON lines (Sentinel never writes Laravel tables itself)."""
    p = subprocess.run(["php", "artisan", *args], cwd=str(cwd or publish.REPO), capture_output=True, text=True,
                       timeout=timeout, check=False)
    out = []
    for line in (p.stdout or "").splitlines():
        try:
            out.append(json.loads(line))
        except ValueError:
            continue
    if not out:
        out.append({"error": (p.stderr or p.stdout or f"exit {p.returncode}").strip()[-300:]})
    return out


def imported_path(out: Path | None = None) -> Path:
    return (out or OUT) / "imported.json"


def imported(out: Path | None = None) -> dict:
    try:
        return json.loads(imported_path(out).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return {}


def path_of(rid: int | str, out: Path | None = None) -> Path:
    """request-<id>.json for a public request; own-<video id>.json for the owner's own link (`draft <url>`)."""
    return (out or OUT) / (f"request-{rid}.json" if isinstance(rid, int) else f"{rid}.json")


def made_today(out: Path, now_ms: int) -> int:
    today = datetime.fromtimestamp(now_ms / 1000, IST).date().isoformat()
    n = 0
    for p in [*out.glob("request-*.json"), *out.glob("own-*.json")] if out.is_dir() else []:
        try:
            if json.loads(p.read_text(encoding="utf-8")).get("made_ist", "")[:10] == today:
                n += 1
        except (OSError, ValueError):
            continue
    return n


def run(rows: list[dict], out: Path | None = None, now_ms: int | None = None, call=ask, api_key: str | None = None,
        cap: int = DAILY_CAP, importer=None) -> dict:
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
        res = make(r["id"], url, r["id"], out, now_ms, call, k, importer)
        (made if res.get("ok") else failed).append(r["id"] if res.get("ok") else {"id": r["id"], "why": res.get("why")})
    return {"made": made, "failed": failed}


REPAIR = """Our rule checker found errors in this rule (IR v1, the same building blocks and session list as before):
{errors}
The rule:
{ir}
Return ONLY the corrected rule as one JSON object (the whole ir), changing as little as possible. Fix only what the
errors name; never add a rule the video did not give; a level or session must come from the lists you were given."""


def ask_text_any(api_key: str, text: str, model: str = MODEL, timeout: float = 300) -> dict:
    """ask_text on `model`, then the fallback models when one is busy or gone (HTTP 503 / 429 / 404), as the video read does."""
    err = None
    for m in dict.fromkeys((model, MODEL, *FALLBACK)):
        try:
            return ask_text(api_key, text, m, timeout)
        except RuntimeError as e:
            err = e
            if not any(f"HTTP {c}" in str(e) for c in (503, 429, 404)):
                raise
    raise err


def ask_text(api_key: str, text: str, model: str = MODEL, timeout: float = 120) -> dict:
    """A short text-only call (no video): the repair of a rule the checker refused (SB-4 P3)."""
    body = {"contents": [{"parts": [{"text": prompt()}, {"text": text}]}],
            "generationConfig": {"responseMimeType": "application/json", "temperature": 0}}
    req = urllib.request.Request(f"https://generativelanguage.googleapis.com/v1beta/models/{model}:generateContent",
                                 data=json.dumps(body).encode(), method="POST",
                                 headers={"Content-Type": "application/json", "x-goog-api-key": api_key})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            d = json.loads(r.read().decode("utf-8"))
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"Gemini HTTP {e.code}") from None
    except (urllib.error.URLError, TimeoutError) as e:
        raise RuntimeError(f"Gemini unreachable: {type(e).__name__}") from None
    text = "".join(p.get("text", "") for c in d.get("candidates") or [] for p in (c.get("content") or {}).get("parts") or [])
    try:
        ans = json.loads(text)
    except ValueError:
        raise RuntimeError("Gemini answer was not JSON") from None
    return ans.get("ir", ans) if isinstance(ans, dict) else {}


def repair(ir: dict, out: Path, api_key: str, model: str, checker=None, fixer=None, rounds: int = 2) -> tuple[dict, int]:
    """The self-repair loop (SB-4 P3): Laravel mends what a program can (lab:factory check), then at most `rounds` short
    text calls ask the AI to fix what is left. (ir, rounds used). An ir that is still wrong is kept: the owner sees why."""
    def check(x):
        f = out / ".check.json"
        f.write_text(json.dumps(x, ensure_ascii=False), encoding="utf-8")
        return (checker or (lambda p: artisan("lab:factory", "check", "0", str(p))))(f)[0]
    got = check(ir)
    ir = got.get("ir") or ir
    used = 0
    while got.get("errors") and used < rounds:
        used += 1
        try:
            fixed = (fixer or (lambda t: ask_text_any(api_key, t, model)))(REPAIR.format(errors="\n".join(got["errors"]), ir=json.dumps(ir, ensure_ascii=False)))
        except RuntimeError:
            break
        if not isinstance(fixed, dict) or not fixed.get("setup"):
            break
        got = check(fixed)
        ir = got.get("ir") or fixed
    return ir, used


FITS = """Our rule checker read your rule again. {why}
The rule:
{ir}
Rules you listed as not fitting any block:
{not_fitting}
What the video says about when NOT to trade (or only when to trade); each must now be in the rule (a check in "ways", a
day brake in "max_trades_per_day" / "day_limits" / "days", or the start's window) or, when no block can say it, in
not_fitting — never left out:
{dont}
What the video says about the candle that confirms the entry; when the rule has no candle check yet, each must now be in it
(the check "candle_side" on the start's timeframe, or the start itself when the candle IS the start) or in not_fitting:
{confirm}
Look again at the building blocks you were given: "only_if" checks (filters such as RSI, SMA, EMA, ADX, ATR, range size,
price vs a level, candle colour, the start candle's shape: rejection / engulfing / either = "turn", volume against its average, price vs VWAP, between two times), "days" (which weekdays), Mark Library items (sessions, earlier
levels, opens, opening gaps, round numbers) and zone settings. Return ONE JSON object {{"ir": the whole corrected rule,
"not_fitting": the sentences that still fit no block, "marks": {{the path of each part you added or changed, such as
"ways[0].all[1]" or "days": the video time "m:ss" that says it}}}}. Use a block only where it says what the video says; never add
a rule the video did not give; change as little as possible."""


COVERED = """This rule (IR v1):
{ir}
These video rules were listed as not fitting the blocks:
{nf}
Return ONE JSON object {{"not_fitting": the sentences of that list the rule above still does NOT express, "marks": {{the path
of each check in "ways" that says one of them, such as "ways[0].all[0]": that sentence's video time "m:ss"}}}}. A sentence the
rule now expresses (for example as a check in "ways", even in other words: "sideways, not trending" = ADX below a level)
is left out of the list. The video times of the sentences:
{times}"""


def _clock(v) -> str:
    """A video time as YouTube writes it: "01:04" -> "1:04", "00:05" -> "0:05"."""
    v = str(v)
    return re.sub(r"^0(\d:)", r"\1", v) if re.fullmatch(r"\d{2}:\d{2}", v) else v


def self_check(body: dict, out: Path, api_key: str, model: str, checker=None, fixer=None, tester=None) -> list[str]:
    """The self-check before testing (owner 28 Dec 2026, automation step 1; SB-4 §7g). After the repair loop:
    (1) a rule that took NO trade on our last 60 days of its market, with the step every day stopped at;
    (2) video rules the AI listed as "not fitting" while a block may say them (days, only-if filters, Mark Library items).
    At most one short text call asks the AI to fix both; the answer is kept only when our checker finds no error and it
    still trades (a skip check rightly takes fewer trades). Returns the plain notes of what changed (shown in the owner's note)."""
    why = []
    tester = tester or _trades_60d
    n0, stuck = tester(body["ir"])
    if n0 == 0:
        why.append(f"It took no trade on the last 60 days of our {body['ir'].get('market')} data; every day stopped at step {stuck + 1}"
                   f" ({(body['ir'].get('setup') or [{}])[min(stuck, max(0, len(body['ir'].get('setup') or []) - 1))].get('block', '?')}). "
                   "Fix what makes it impossible (a window that ends before the step starts, a level that is only known after it is "
                   "needed, a setting that can never be met).")
    if body.get("not_fitting"):
        why.append("Some video rules were listed as not fitting; several may fit the blocks below.")
    dont = [f"{t.get('at', '')} {t['text']}" for t in body.get("transcript") or []
            if re.search(r"\b(do not|don't|dont|avoid|skip|never|only trade|stay out|no trade)\b", str(t.get("text") or ""), re.I)]
    if dont:
        why.append("The video gives rules on when not to trade (below); check each is in the rule.")
    has_candle = re.search(r'"block": "(candle_side|candle_colour|candle_shape|candle)"', json.dumps(body["ir"])) is not None
    confirm = [] if has_candle else [f"{t.get('at', '')} {t['text']}" for t in body.get("transcript") or []
                                     if re.search(r"\b(rejection|engulfing|pin ?bar|hammer|shooting star|confirmation candle|reversal candle)\b", str(t.get("text") or ""), re.I)]
    if confirm:
        why.append("The video names a candle that confirms the entry (below) and the rule has no candle check.")
    if not why:
        return []
    try:
        ans = (fixer or (lambda t: ask_text_any(api_key, t, model)))(FITS.format(why=" ".join(why), ir=json.dumps(body["ir"], ensure_ascii=False),
                                                                               not_fitting=json.dumps(body.get("not_fitting") or [], ensure_ascii=False),
                                                                               dont="\n".join(dont) or "(none)",
                                                                               confirm="\n".join(confirm) or "(none)"))
    except RuntimeError:
        return []
    ir = (ans.get("ir") if isinstance(ans.get("ir"), dict) else ans if ans.get("setup") else None) if isinstance(ans, dict) else None  # the AI may send the rule alone
    if ir is ans and isinstance(ans, dict):  # the rule alone: its "not fitting" list is asked for below
        ans = {"ir": ir, "not_fitting": body.get("not_fitting") or []}
    if not ir or not ir.get("setup"):
        return []
    added = len(json.dumps(ir.get("ways") or [])) > len(json.dumps(body["ir"].get("ways") or []))
    still = _strings(ans.get("not_fitting"))
    if still and added and len(still) >= len(body.get("not_fitting") or []):
        # checks were added but the list did not shrink: ask which sentences the new rule still leaves out (29 Dec 2026)
        try:
            got2 = (fixer or (lambda t: ask_text_any(api_key, t, model)))(COVERED.format(ir=json.dumps(ir, ensure_ascii=False),
                                                                                         nf=json.dumps(still, ensure_ascii=False),
                                                                                         times="\n".join(dont) or "(none)"))
            if isinstance(got2, dict) and "not_fitting" in got2:
                ans["not_fitting"] = _strings(got2.get("not_fitting"))
                if isinstance(got2.get("marks"), dict):
                    ans["marks"] = {**(ans.get("marks") if isinstance(ans.get("marks"), dict) else {}), **got2["marks"]}
        except RuntimeError:
            pass
    f = out / ".check.json"
    f.write_text(json.dumps(ir, ensure_ascii=False), encoding="utf-8")
    got = (checker or (lambda p: artisan("lab:factory", "check", "0", str(p))))(f)[0]
    if got.get("errors"):
        return []
    n1, _ = tester(got.get("ir") or ir)
    more_checks = added
    # a "don't trade when" check rightly takes fewer trades; never one that stops the rule trading at all
    if (n0 > 0 and n1 == 0) or (n0 == 0 and n1 == 0 and len(_strings(ans.get("not_fitting"))) >= len(body.get("not_fitting") or []) and not more_checks):
        return []
    notes = []
    if n0 == 0 and n1:
        notes.append(f"The self-check made the rule able to trade ({n1} setups in 60 days instead of none).")
    nf = _strings(ans.get("not_fitting"))
    took = [x for x in body.get("not_fitting") or [] if x not in nf]
    if took:
        notes.append("The self-check put into the rule what the AI had left out: " + "; ".join(took)[:300])
    if more_checks:
        notes.append("The self-check added the video's \"don't trade when\" rules as checks.")
    body["ir"], body["not_fitting"] = got.get("ir") or ir, nf
    said = ans.get("marks") if isinstance(ans.get("marks"), dict) else {}
    body["marks"] = {**(body.get("marks") or {}), **{str(k): _clock(v) for k, v in said.items() if re.fullmatch(r"\d{1,2}:\d{2}(:\d{2})?", str(v))}}
    return notes


def _trades_60d(ir: dict) -> tuple[int, int]:
    """(setups on the last 60 days of the rule's market, the step index most days stopped at when there were none)."""
    try:
        from bots.tradegenome_sentinel.publiclab import builder
        from bots.tradegenome_sentinel.strategies import bench, ir_eval
        now = int(time.time() * 1000)
        since = now - 60 * builder.DAY_MS
        mins = bench.load_minutes(ir_eval.market_of(ir), since - (ir_eval.warm_days(ir) + 1) * builder.DAY_MS, now)
        n = len(ir_eval.past_ir(ir, mins, since_ms=since)["setups"]) if mins else -1
        return n, (builder.furthest(ir, mins, since)["stuck_at"] if n == 0 else 0)
    except Exception:  # noqa: BLE001 - a market without data or a rule the engine refuses: no self-check, never a crash
        return -1, 0


def make(name: int | str, url: str, request_id: int | None, out: Path, now_ms: int, call=ask, api_key: str | None = None,
         importer=None, checker=None, fixer=None) -> dict:
    """One video: Gemini (falling back when busy) -> rule draft v1 file -> lab:draft-import. {ok, draft_id, status} or {ok: False, why}."""
    k = api_key or key()
    if not k:
        return {"ok": False, "why": "no Gemini key file"}
    d, err, used = None, None, None
    for model in (MODEL, *FALLBACK):
        try:
            d, used = (call(k, url, model) if call is not ask else ask(k, url, model)), model
            break
        except RuntimeError as e:
            err = str(e)[:200]
            if not any(f"HTTP {c}" in err for c in (503, 429, 404)):
                break
    if d is None:
        return {"ok": False, "why": err}
    raw = d.pop("_raw", None) if isinstance(d, dict) else None
    body = to_draft(d, request_id, url, used, now_ms)
    body["raw"] = raw if raw is not None else json.dumps(d, ensure_ascii=False, indent=1)  # rule_draft v1 "raw": Gemini's reply as returned
    out.mkdir(parents=True, exist_ok=True)
    if importer is None or checker is not None:  # the real road (tests that only import skip it): mend, then repair
        body["ir"], body["repairs"] = repair(body["ir"], out, k, used, checker, fixer)
        body["self_check"] = self_check(body, out, k, used, checker, fixer, None if importer is None else (lambda ir: (-1, 0)))
    path = path_of(name, out)
    path.write_text(json.dumps(body, indent=1, ensure_ascii=False), encoding="utf-8")
    res = (importer or (lambda f: artisan("lab:draft-import", str(f))))(path)[0]
    book = imported(out)
    book[str(name)] = {x: res.get(x) for x in ("draft_id", "status", "errors", "not_fitting", "error")}
    imported_path(out).write_text(json.dumps(book, indent=1, ensure_ascii=False), encoding="utf-8")
    if res.get("draft_id") and importer is None:  # SB-4 P3: every new draft is tested by the factory at once, in its own process
        from bots.tradegenome_sentinel.publiclab import factory
        factory.start(int(res["draft_id"]))
    return {"ok": True, "file": str(path), **book[str(name)]}


def own(url: str, out: Path | None = None, now_ms: int | None = None, call=ask, api_key: str | None = None, importer=None,
        send=None) -> dict:
    """The owner's own video, now (owner 14 Dec 2026: "no need to wait for the scheduler"): draft, import, and the
    Telegram card. Counts against the daily cap. Never approved or tested here: the owner decides."""
    out = out or OUT
    now_ms = now_ms or int(time.time() * 1000)
    vid = youtube_id(url)
    if not vid:
        return {"ok": False, "why": "not a YouTube video link"}
    if made_today(out, now_ms) >= DAILY_CAP:
        return {"ok": False, "why": f"today's cap of {DAILY_CAP} drafts is used"}
    key = f"own-{vid}"
    res = make(key, f"https://www.youtube.com/watch?v={vid}", None, out, now_ms, call, api_key, importer)
    if not res.get("ok"):
        return res
    text = summary(key, out)
    if send is None:
        from bots.tradegenome_sentinel.publiclab import channel
        tok, owner = channel.token(), channel.owner_chat()
        send = (lambda t, kb: channel.send(tok, owner, {"caption": t[:4000]}, kb)) if tok and owner else None
    sent = send(text, buttons(key, out)) if send else {"ok": False, "description": "no Lab bot token or owner chat"}
    return {**res, "summary": text, "telegram": bool(sent.get("ok")), "telegram_error": None if sent.get("ok") else sent.get("description")}


def summary(rid: int | str, out: Path | None = None) -> str | None:
    """The owner's Telegram note for one draft."""
    try:
        b = json.loads(path_of(rid, out).read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return None
    if b.get("draft_version") != 1:
        return None
    imp = imported(out).get(str(rid)) or {}
    ir = b.get("ir") or {}
    src = ir.get("source") or {}
    steps = " → ".join(str(x.get("block")) for x in ir.get("setup") or [])
    who = f"request #{rid}" if isinstance(rid, int) else "your video"
    lines = [f"🧩 Draft rules for {who}: \"{(src.get('title') or '')[:80]}\" by {src.get('creator') or 'unknown'}",
             b.get("summary") or "",
             f"{ir.get('market', '?')} {ir.get('tf', '?')} · {ir.get('tz', '?')} · setup: {steps or 'none'}",
             f"{len(b.get('choices') or [])} choice(s) made where the video is unclear."]
    lines += b.get("self_check") or []
    if b.get("not_fitting"):
        lines.append("Doesn't fit the blocks: " + "; ".join(b["not_fitting"])[:300])
    if imp.get("error"):
        lines.append(f"Not stored: {str(imp['error'])[:200]}")
    elif imp.get("status") == "needs_person":
        lines.append("Needs a person: " + "; ".join(str(e) for e in (imp.get("errors") or []) + (imp.get("not_fitting") or []))[:300])
    else:
        lines.append("Approve to test it the next night (nothing is tested or public before you approve).")
    return "\n".join(x for x in lines if x)


def buttons(rid: int | str, out: Path | None = None, base: str | None = None) -> dict | None:
    """Approve / Not testable (lab:draft-decide via the Lab bot) and Open the draft (the admin page)."""
    imp = imported(out).get(str(rid)) or {}
    did = imp.get("draft_id")
    if not did:
        return None
    from bots.tradegenome_sentinel import appmap
    base = base or appmap.public_url()
    row = [{"text": "✅ Approve", "callback_data": f"dr:ok:{did}"}] if imp.get("status") == "pending" else []
    row.append({"text": "✖ Not testable", "callback_data": f"dr:np:{did}"})
    rows = [row]
    if base:
        rows.append([{"text": "Open the draft", "url": f"{base}{ADMIN_PATH}?draft={did}"}])
    return {"inline_keyboard": rows}


def decide(draft_id: int, ok: bool, runner=None) -> str:
    """The owner's tap: lab:draft-decide <id> approve|needs-person; a short answer for Telegram."""
    res = (runner or artisan)("lab:draft-decide", str(int(draft_id)), "approve" if ok else "needs-person",
                              "--note=from Telegram")[0]
    if res.get("error"):
        return f"Not done: {str(res['error'])[:150]}"
    if ok:
        return f"Approved: rule version {res.get('version_id', '?')}; the bench tests it tonight."
    return "Marked: needs a person (not testable as drafted)."
