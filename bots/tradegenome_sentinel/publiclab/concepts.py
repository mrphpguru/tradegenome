"""Concept lessons for the public lab (doc 111 §3.3, owner 13 Dec 2026: "1 to 3 finish end to end").

The lesson words live in publiclab/concepts/lessons.json (plain, past facts, no advice; guard-checked). The pictures
are real moments from the lab's own public replays, captured like the rule pictures (gallery.py, the trade page in
shot mode, light + dark), so the same lag rules hold. Writes, under the public folder:
    concepts/index.json             {"concepts": [{slug, title, summary}], "strategies": {id: [slug]}}
    concepts/<slug>.json            {slug, title, summary, sections, body, pictures, quiz, strategies}
    concepts/<slug>/<n>-{light,dark}.webp
Pictures are made again only when a lesson's text or its chosen moment changes. Low priority, nightly:
    nice -n 19 python -m bots.tradegenome_sentinel.publiclab concepts
"""
from __future__ import annotations

import hashlib
import json
from pathlib import Path

from bots.tradegenome_sentinel.publiclab import gallery, guard, publish

LESSONS = Path(__file__).resolve().parent / "concepts" / "lessons.json"


def lessons(path: Path = LESSONS) -> dict:
    return json.loads(path.read_text(encoding="utf-8"))


def moment(out: Path, strategy: str, market: str, match: str) -> dict | None:
    """The first winning public replay (else the first) whose story has a step matching `match`; the picture moment."""
    found = []
    for f in sorted((out / "replay").glob(f"{strategy}__{market}__*.json")):
        try:
            rp = json.loads(f.read_text(encoding="utf-8"))
        except (OSError, ValueError):
            continue
        steps = (rp.get("story") or {}).get("steps") or []
        st = next((s for s in steps if s.get("ms") and match.lower() in f"{s.get('step', '')} {s.get('text', '')}".lower()), None)
        if st is None:
            continue
        tf = int(rp.get("tf_ms") or 60_000)
        at = int(st["ms"]) + (3 * tf if st.get("phase") == "ended" else 2 * tf if st.get("phase") == "entered" else 0)
        if rp.get("bars"):
            at = min(at, max(int(b[0]) for b in rp["bars"]))
        entry_ms = int(f.stem.rsplit("__", 1)[1])
        win = ((rp.get("summary") or {}).get("result") == "win")
        found.append((not win, entry_ms, {"replay": f"replay/{f.name}", "market": market, "id": strategy,
                                          "entry_ms": entry_ms, "at_ms": at}))
        if win:
            break
    return min(found, key=lambda x: (x[0], x[1]))[2] if found else None


def run(out: Path = publish.OUT, cfg: dict | None = None, cap=gallery.capture, base: str = gallery.BASE,
        path: Path = LESSONS, force: bool = False) -> dict:
    cfg = cfg or publish.config()
    data = lessons(path)
    idx = json.loads((out / "index.json").read_text(encoding="utf-8")) if (out / "index.json").is_file() else {"strategies": []}
    names = {s["id"]: (s["name"], s["market"]) for s in idx.get("strategies") or []}
    uses: dict[str, list[dict]] = {}
    for sid, slugs in (data.get("strategies") or {}).items():
        for slug in slugs:
            for s in idx.get("strategies") or []:
                if s["id"] == sid:
                    uses.setdefault(slug, []).append({"id": sid, "market": s["market"], "name": s["name"]})
    done, kept, failed, listing = [], [], [], []
    for le in data["lessons"]:
        slug = le["slug"]
        pics = []
        for n, p in enumerate(le.get("pictures") or [], start=1):
            m = moment(out, p["strategy"], p["market"], p["match"])
            if m is None or p["strategy"] not in names:
                continue
            pics.append({**m, "caption": p["caption"], "light": f"concepts/{slug}/{n}-light.webp",
                         "dark": f"concepts/{slug}/{n}-dark.webp", "w": gallery.W, "h": gallery.H})
        doc = {"slug": slug, "title": le["title"], "summary": le["summary"], "sections": le.get("sections") or [],
               "body": [s["text"] for s in le.get("sections") or []], "pictures": pics, "quiz": le.get("quiz") or [],
               "strategies": uses.get(slug, [])}
        bad = guard.check(doc, cfg) + [f"quiz {i}: answer out of range" for i, q in enumerate(doc["quiz"])
                                       if not 0 <= int(q.get("answer", -1)) < len(q.get("options") or [])]
        if bad:
            failed.append({"slug": slug, "why": bad[:3]})
            continue
        stamp = hashlib.sha1(json.dumps([[p["replay"], p["at_ms"]] for p in pics]).encode()).hexdigest()[:12]
        old = gallery._read(out / "concepts", f"{slug}.json") or {}
        have = all((out / p[k]).is_file() for p in pics for k in ("light", "dark"))
        if force or old.get("pictures_stamp") != stamp or not have:
            jobs = [{"url": f"{base}/lab/{p['market']}/{p['id']}/trade/{p['entry_ms']}?shot=1&at={p['at_ms']}&theme={th}",
                     "path": str(out / p[th])} for p in pics for th in ("light", "dark")]
            res = cap(jobs) if jobs else []
            if jobs and not all(r.get("ok") for r in res):
                failed.append({"slug": slug, "why": [r.get("error") for r in res if not r.get("ok")][:2] or ["no result"]})
                continue
            done.append(slug)
        else:
            kept.append(slug)
        doc["pictures_stamp"] = stamp
        publish._write(out, f"concepts/{slug}.json", doc)
        listing.append({"slug": slug, "title": le["title"], "summary": le["summary"]})
    publish._write(out, "concepts/index.json", {"concepts": listing, "strategies": data.get("strategies") or {}})
    return {"done": done, "kept": kept, "failed": failed}


def strategy_concepts(sid: str, out: Path = publish.OUT) -> list[str]:
    """strategy.concepts: the lessons a strategy uses, only those published (concepts/index.json)."""
    try:
        idx = json.loads((out / "concepts" / "index.json").read_text(encoding="utf-8"))
    except (OSError, ValueError):
        return []
    have = {c["slug"] for c in idx.get("concepts") or []}
    return [s for s in (idx.get("strategies") or {}).get(sid, []) if s in have]
