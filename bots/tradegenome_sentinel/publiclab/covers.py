"""Covers and the weekly post for the public lab (doc 111 §8.8, owner 12 Dec 2026: "implement all").

Cover = one picture per strategy x market for the leaderboard, link previews (og:image) and the weekly post: the
strategy's clearest rule picture (entry, else setup) with its name, verdict badge and test numbers on a band, and the
education line. `cover/<id>__<market>.jpg` (1200x630, JPEG: link previews do not all read WebP) +
`cover/<id>__<market>-thumb.webp` (480x270, the chart only). Remade only when its printed text or picture changes.

Weekly post = `weekly/<yyyy>-W<ww>.json` (+ `.jpg` when something was tested): the strategies whose current version is
dated in the 7 days to the run, how many held up, plain words to paste, a link path. Nothing is sent anywhere: the
owner posts it by hand until a channel exists and the site is published.

Both run after `publiclab gallery` at low priority (`python -m bots.tradegenome_sentinel.publiclab covers|weekly`).
"""
from __future__ import annotations

import base64
import html
import json
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import gallery, guard, publish

OG = (1200, 630)
THUMB = (480, 270)  # the chart alone: printed words would be unreadable this small (owner 12 Dec photo)
IST = timezone(timedelta(hours=5, minutes=30))
BADGE = publish.VERDICT_SHORT
TONE = {"held_up": "#1f8a4c", "only_in": "#1f8a4c", "gained_in_test": "#1f8a4c", "did_not_hold_up": "#c0392b",
        "lost_in_test": "#c0392b", "watching": "#4a5bd4", "mixed": "#8a6d1f"}


def badge(verdict: dict | None) -> str:
    v = verdict or {}
    return BADGE.get(v.get("code"), v.get("words") or "")


def stats_line(doc: dict) -> str:
    bt = doc.get("backtest") or {}
    n, r = bt.get("trades") or 0, bt.get("net_r")
    return f"{n} trades · net {r:+.1f} R after fees" if r is not None else f"{n} trades"


def _b64(p: Path) -> str:
    return base64.b64encode(p.read_bytes()).decode()


def cover_html(picture: Path, name: str, market: str, badge_text: str, tone: str, stats: str, footer: str) -> str:
    """Sizes in vw, so the same template makes the 1200 and the 480 wide picture."""
    e = html.escape
    return f"""<!doctype html><meta charset="utf-8"><style>
*{{margin:0;box-sizing:border-box}}html,body{{width:100vw;height:100vh;overflow:hidden;background:#f6f5f1;
font-family:"Noto Sans","DejaVu Sans",sans-serif,"Noto Color Emoji"}}
.pic{{position:absolute;inset:0 0 34% 0;background:url(data:image/webp;base64,{_b64(picture)}) center 35%/cover}}
.band{{position:absolute;left:0;right:0;bottom:0;height:34%;background:#fff;border-top:.4vw solid {tone};
padding:2.2vw 3.2vw;display:flex;flex-direction:column;justify-content:space-between}}
.n{{font-size:4.6vw;font-weight:700;color:#14161a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}}
.n small{{font-size:3vw;font-weight:500;color:#5b6068}}
.row{{display:flex;gap:2vw;align-items:center;font-size:2.7vw;color:#33373d}}
.b{{background:{tone};color:#fff;border-radius:1.2vw;padding:.5vw 1.6vw;font-weight:700}}
.f{{font-size:1.9vw;color:#6b7079}}</style>
<div class="pic"></div><div class="band"><div class="n">{e(name)} <small>· {e(market)}</small></div>
<div class="row"><span class="b">{e(badge_text)}</span><span>{e(stats)}</span></div><div class="f">{e(footer)}</div></div>"""


def crowd_html(picture: Path, name: str, market: str, badge_text: str, tone: str, footer: str) -> str:
    """The share card a visitor sends after guessing right (owner 13 Dec 2026: share cards). No verdict and no numbers:
    whoever opens the link guesses first too."""
    e = html.escape
    return f"""<!doctype html><meta charset="utf-8"><style>
*{{margin:0;box-sizing:border-box}}html,body{{width:100vw;height:100vh;overflow:hidden;background:#f6f5f1;
font-family:"Noto Sans","DejaVu Sans",sans-serif,"Noto Color Emoji"}}
.pic{{position:absolute;inset:0 0 40% 0;background:url(data:image/webp;base64,{_b64(picture)}) center 35%/cover}}
.band{{position:absolute;left:0;right:0;bottom:0;height:40%;background:#fff;border-top:.4vw solid #4a5bd4;
padding:2vw 3.2vw;display:flex;flex-direction:column;justify-content:space-between}}
.h{{font-size:4.8vw;font-weight:800;color:#14161a}}
.n{{font-size:3.2vw;font-weight:600;color:#33373d;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}}
.c{{font-size:2.6vw;color:#4a5bd4;font-weight:600}}.f{{font-size:1.9vw;color:#6b7079}}</style>
<div class="pic"></div><div class="band"><div class="h">🎯 I beat the crowd</div>
<div class="n">{e(name)} · {e(market)}</div><div class="c">Can you? Guess first, then see the test</div>
<div class="f">{e(footer)}</div></div>"""


def thumb_html(picture: Path) -> str:
    return f"""<!doctype html><meta charset="utf-8"><style>*{{margin:0}}html,body{{width:100vw;height:100vh;overflow:hidden;
background:#fff url(data:image/webp;base64,{_b64(picture)}) center/cover}}</style>"""


def _cover_picture(out: Path, items: list[dict]) -> Path | None:
    it = next((i for i in items if i.get("part") == "entry"), None) or next((i for i in items if i.get("part") == "setup"), None)
    return out / it["light"] if it and (out / it["light"]).is_file() else None


def covers(out: Path = publish.OUT, cfg: dict | None = None, cap=gallery.capture, force: bool = False) -> dict:
    cfg = cfg or publish.config()
    footer = cfg.get("cover_footer") or "TradeGenome Lab · education only, not advice"
    idx = gallery._read(out, "index.json") or {}
    done, kept, failed = [], [], []
    for s in idx.get("strategies") or []:
        key = f"{s['id']}__{s['market']}"
        doc = gallery._read(out, f"strategy/{key}.json")
        if not doc:
            continue
        pic = _cover_picture(out, publish.gallery_items(out, key, doc["version"]))
        if pic is None:
            failed.append({"key": key, "why": ["no entry / setup picture yet (run gallery first)"]})
            continue
        text = {"thumb": "chart only", "crowd": "v2", "name": doc["name"], "market": doc["market"]["name"], "badge": badge(doc.get("verdict")),
                "stats": stats_line(doc), "footer": footer, "picture": pic.name, "version": doc["version"]}
        bad = guard.check(text, cfg)
        if bad:
            failed.append({"key": key, "why": bad[:3]})
            continue
        man = gallery._read(out / "cover", f"{key}.json") or {}
        og, th, cr = f"cover/{key}.jpg", f"cover/{key}-thumb.webp", f"cover/{key}-crowd.jpg"
        if not force and man.get("text") == text and all((out / f).is_file() for f in (og, th, cr)):
            kept.append(key)
            continue
        page = cover_html(pic, text["name"], text["market"], text["badge"],
                          TONE.get((doc.get("verdict") or {}).get("code"), "#5b6068"), text["stats"], footer)
        tone = TONE.get((doc.get("verdict") or {}).get("code"), "#5b6068")
        crowd = crowd_html(pic, text["name"], text["market"], text["badge"], tone, footer)
        res = cap([{"html": page, "path": str(out / og), "w": OG[0], "h": OG[1]},
                   {"html": thumb_html(pic), "path": str(out / th), "w": THUMB[0], "h": THUMB[1], "q": 0.72},
                   {"html": crowd, "path": str(out / cr), "w": OG[0], "h": OG[1]}])
        if not res or not all(r.get("ok") for r in res):
            failed.append({"key": key, "why": [r.get("error") for r in res or [] if not r.get("ok")][:2] or ["no result"]})
            continue
        publish._write(out, f"cover/{key}.json", {"text": text, "og": og, "thumb": th, "crowd": cr})
        done.append(key)
    return {"done": done, "kept": kept, "failed": failed}


def week_of(now_ms: int) -> tuple[str, int, int]:
    d = datetime.fromtimestamp(now_ms / 1000, IST)
    y, w, _ = d.isocalendar()
    return f"{y}-W{w:02d}", now_ms - 7 * publish.DAY_MS, now_ms


def weekly(now_ms: int | None = None, out: Path = publish.OUT, cfg: dict | None = None, cap=gallery.capture) -> dict:
    """This week's post: strategies whose current version is dated in the 7 days to now, and how many held up."""
    import time
    cfg = cfg or publish.config()
    now_ms = now_ms or int(time.time() * 1000)
    name, lo, hi = week_of(now_ms)
    tested = []
    for s in (gallery._read(out, "index.json") or {}).get("strategies") or []:
        doc = gallery._read(out, f"strategy/{s['id']}__{s['market']}.json") or {}
        cur = next((v for v in doc.get("versions") or [] if v.get("current")), None)
        try:
            day = int(datetime.fromisoformat(str(cur["date"])).replace(tzinfo=IST).timestamp() * 1000) if cur and cur.get("date") else None
        except ValueError:
            day = None
        if day is None or not lo <= day <= hi or doc.get("status") == "testing":
            continue
        v = doc.get("verdict") or {}
        tested.append({"id": s["id"], "market": s["market"], "name": doc["name"], "market_name": doc["market"]["name"],
                       "verdict": v.get("code"), "badge": badge(v), "stats": stats_line(doc),
                       "cover": f"cover/{s['id']}__{s['market']}.jpg", "path": f"/lab/{s['market']}/{s['id']}"})
    held = [t for t in tested if t["verdict"] in ("held_up", "only_in")]
    if tested:
        head = f"This week in the TradeGenome Lab: {len(tested)} tested, {len(held)} held up after fees."
        lines = [f"{t['badge']} · {t['name']} ({t['market_name']}) · {t['stats']}" for t in tested]
    else:
        head, lines = "This week in the TradeGenome Lab: no new tests. Past results stay on the leaderboard.", []
    words = "\n".join([head, *lines, "Past tests of the rules as written. Education only, not advice.", "Full results: /lab"])
    post = {"week": name, "from_ms": lo, "to_ms": hi, "tested": tested, "held_up": len(held), "words": words,
            "link_path": "/lab", "image": None}
    bad = guard.check({"words": words}, cfg)
    if bad:
        return {"week": name, "refused": bad[:3]}
    first = sorted(tested, key=lambda t: t["verdict"] not in ("held_up", "only_in"))  # what held up leads the picture
    pics = [out / t["cover"] for t in first if (out / t["cover"]).is_file()][:3]
    if pics:
        img = f"weekly/{name}.jpg"
        res = cap([{"html": weekly_html(head, pics, cfg.get("cover_footer") or "TradeGenome Lab · education only, not advice"),
                    "path": str(out / img), "w": OG[0], "h": OG[1]}])
        if res and all(r.get("ok") for r in res):
            post["image"] = img
    publish._write(out, f"weekly/{name}.json", post)
    return {"week": name, "tested": len(tested), "held_up": len(held), "image": post["image"]}


def weekly_html(head: str, pics: list[Path], footer: str) -> str:
    cells = "".join(f'<img src="data:image/jpeg;base64,{_b64(p)}">' for p in pics)
    return f"""<!doctype html><meta charset="utf-8"><style>*{{margin:0;box-sizing:border-box}}
html,body{{width:100vw;height:100vh;overflow:hidden;background:#14161a;color:#fff;
font-family:"Noto Sans","DejaVu Sans",sans-serif,"Noto Color Emoji";padding:3vw;display:flex;flex-direction:column;gap:2vw}}
h1{{font-size:3.6vw;line-height:1.2}}.g{{flex:1;display:grid;grid-template-columns:repeat({len(pics)},1fr);gap:1.6vw;align-items:center}}
img{{width:100%;border-radius:1vw}}.f{{font-size:1.9vw;color:#aab0b8}}</style>
<h1>{html.escape(head)}</h1><div class="g">{cells}</div><div class="f">{html.escape(footer)}</div>"""
