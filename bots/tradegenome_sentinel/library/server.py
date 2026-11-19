"""Strategy library page (doc 48 §5) on http://127.0.0.1:8795/ — Python standard library only, 127.0.0.1 only.

    bots/.venv/Scripts/python.exe -I bots/tradegenome_sentinel/library/server.py [--port 8795]

Reads the library files on every request (no cache, so a `git pull` shows at once). The only write is a trade review
(✓ / ✗ / ? + note) into versions/<v>/reviews/<who>.json; nothing else is changed, and nothing touches a live process.
"""
from __future__ import annotations

import argparse
import json
import re
import sys
import threading
from datetime import datetime, timezone
from http import HTTPStatus
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

sys.path.insert(0, str(Path(__file__).resolve().parents[3]))

from bots.tradegenome_sentinel.library import store  # noqa: E402

STATIC = Path(__file__).resolve().parent / "static"
WHO = re.compile(r"^[a-z0-9_-]{1,32}$")
VERDICTS = {"match", "mismatch", "unsure"}
TYPES = {".html": "text/html; charset=utf-8", ".js": "text/javascript; charset=utf-8", ".css": "text/css; charset=utf-8"}
LOCK = threading.Lock()


def inside(rel, root=None):
    """A library path from the page, resolved strictly inside the library folder."""
    root = Path(root or store.ROOT).resolve()
    p = (root / rel).resolve()
    if p != root and root not in p.parents:
        raise ValueError("outside the library")
    return p


def run_bundle(rel, who):
    rd = inside(rel)
    run = store.read(rd / "run.json")
    vd = rd.parents[1]
    tp = rd / "trades.json"
    chart = (rd / run["chart"]).resolve() if run.get("chart") else None
    if chart is not None:
        inside(chart.relative_to(Path(store.ROOT).resolve()))
    rv = vd / "reviews" / f"{who}.json"
    siblings = [{"id": r.name, "title": store.read(r / "run.json").get("title"), "path": r.relative_to(store.ROOT).as_posix()}
                for r in store.runs(vd)]
    return {"run": run, "trades": store.read(tp)["trades"] if tp.exists() else [],
            "chart": store.read(chart) if chart and chart.exists() else None,
            "entry": store.read(vd.parents[1] / "entry.json"), "version": store.read(vd / "version.json"),
            "reviews": store.read(rv)["signals"] if rv.exists() else {}, "siblings": siblings}


def save_review(body):
    who, signal = body.get("who", ""), body.get("signal", "")
    if not WHO.match(who) or not re.match(r"^[a-z]+-\d{8}T\d{4}$|^[A-Za-z0-9_.:-]{1,64}$", signal):
        raise ValueError("bad who or signal")
    verdict = body.get("verdict")
    if verdict is not None and verdict not in VERDICTS:
        raise ValueError("verdict must be match, mismatch, unsure or empty")
    note = str(body.get("note", ""))[:2000]
    rd = inside(body.get("run", ""))
    vd = rd.parents[1]
    if not (vd / "version.json").exists():
        raise ValueError("not a run path")
    p = vd / "reviews" / f"{who}.json"
    with LOCK:
        doc = store.read(p) if p.exists() else {"format": "tg-library-reviews/1", "who": who, "signals": {}}
        now = datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
        if verdict is None and not note:
            doc["signals"].pop(signal, None)
        else:
            doc["signals"][signal] = {"verdict": verdict, "note": note, "saved": now, "run": rd.name}
        p.parent.mkdir(exist_ok=True)
        store.write(p, doc)
    return {"saved": now}


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *a):
        pass

    def send(self, code, body, ctype="application/json; charset=utf-8"):
        data = body if isinstance(body, bytes) else json.dumps(body, ensure_ascii=False).encode("utf-8")
        self.send_response(code)
        self.send_header("Content-Type", ctype)
        self.send_header("Cache-Control", "no-store")
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def do_GET(self):
        u = urlparse(self.path)
        q = {k: v[0] for k, v in parse_qs(u.query).items()}
        try:
            if u.path == "/applinks.js":  # the app map (config/app_map.json): the library at /s/library/ in the one app
                from bots.tradegenome_sentinel import appmap
                return self.send(200, appmap.js().encode("utf-8"), "text/javascript; charset=utf-8")
            if u.path == "/api/library":
                errs, warns = store.check()
                return self.send(200, {"entries": store.summary(), "errors": errs, "warnings": warns})
            if u.path == "/api/run":
                return self.send(200, run_bundle(q.get("path", ""), q.get("who", "owner") if WHO.match(q.get("who", "owner")) else "owner"))
            if u.path == "/api/compare":
                p = inside(q.get("path", ""))
                if p.name != "review.json":
                    raise ValueError("not a chart review")
                return self.send(200, store.read(p))
            if u.path == "/libfile":
                p = inside(q.get("path", ""))
                if p.suffix.lower() != ".png" or not p.exists():
                    raise ValueError("only .png files of the library")
                return self.send(200, p.read_bytes(), "image/png")
            name = {"/": "index.html", "/run": "run.html", "/compare": "compare.html"}.get(u.path, u.path.lstrip("/"))
            f = (STATIC / name).resolve()
            if STATIC.resolve() in f.parents and f.exists():
                return self.send(200, f.read_bytes(), TYPES.get(f.suffix, "application/octet-stream"))
            return self.send(404, {"error": "not found"})
        except (ValueError, FileNotFoundError, KeyError) as e:
            return self.send(400, {"error": str(e)})

    def do_POST(self):
        origin = self.headers.get("Origin")
        if origin is not None and urlparse(origin).netloc != self.headers.get("Host"):  # same page only: this PC or Tailscale
            return self.send(HTTPStatus.FORBIDDEN, {"error": "other origin"})
        try:
            body = json.loads(self.rfile.read(int(self.headers.get("Content-Length", 0)) or 0) or b"{}")
            if urlparse(self.path).path == "/api/review":
                return self.send(200, save_review(body))
            return self.send(404, {"error": "not found"})
        except (ValueError, FileNotFoundError) as e:
            return self.send(400, {"error": str(e)})


def main(argv=None):
    ap = argparse.ArgumentParser()
    ap.add_argument("--port", type=int, default=None)  # None: the library's port in config/app_map.json
    a = ap.parse_args(argv)
    from bots.tradegenome_sentinel import appmap
    port = a.port or appmap.port_of("library")
    srv = ThreadingHTTPServer((appmap.load()["local_host"], port), Handler)
    print(f"Strategy library: {appmap.local_url(port)}  ({store.ROOT})", flush=True)
    srv.serve_forever()


if __name__ == "__main__":
    main()
