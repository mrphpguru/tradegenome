"""The app map (config/app_map.json; owner 19 Nov 2026): where each TradeGenome / Sentinel page lives, as one
installable app at one public address. Nothing else may hard-code a host, a port or an app path.

    services()            [{id, port, path, title}]: the journal, Sentinel home, then every market viewer
    path_of(port)         the app path a local port is served at ("/s/gold/"), or None
    public_url()          the public base: config, else SENTINEL_PUBLIC_URL, else this machine's Tailscale https name
    app_url(port, rest)   the public address of a local page ("https://<host>/s/gold/?mode=live")
    from_local(url)       a local link ("http://127.0.0.1:8766/?mode=live") as the app opens it (Telegram buttons)
    js()                  /applinks.js for the pages: the map plus AppLinks (home/static/applinks.js)
    manifest()            the app's web manifest (installable app)

    python -m bots.tradegenome_sentinel.appmap serve       prints the `tailscale serve` commands for every path
    python -m bots.tradegenome_sentinel.appmap serve-off   … and the ones that take the Sentinel paths off
"""
from __future__ import annotations

import json
import os
import shutil
import subprocess
import sys
import time
from functools import lru_cache
from pathlib import Path

PATH = Path(__file__).resolve().parents[2] / "config" / "app_map.json"
JS = Path(__file__).resolve().parent / "home" / "static" / "applinks.js"
_DETECT = {"url": None, "at": 0.0}


@lru_cache(maxsize=1)
def load() -> dict:
    return json.loads(PATH.read_text(encoding="utf-8"))


def services() -> list[dict]:
    from bots.tradegenome_sentinel import markets as registry
    from bots.tradegenome_sentinel.alerts import store
    cfg = load()
    out = [{"id": k, "port": v["port"], "path": v["path"], "title": v["title"], "open": v.get("open", "")} for k, v in cfg["services"].items()]
    for key, m in store.VIEWERS.items():  # a page only for a market whose viewer runs
        slug = registry.get(key).slug
        out.append({"id": key, "port": m.port, "path": cfg["markets_path"].format(slug=slug), "title": m.label, "open": "", "market": True})
    return out


def port_of(service_id: str) -> int:
    return next(s["port"] for s in services() if s["id"] == service_id)


def path_of(port) -> str | None:
    return next((s["path"] for s in services() if str(s["port"]) == str(port)), None)


def public_url() -> str | None:
    """The public base without a trailing slash, or None when there is none (the links then stay local)."""
    v = load().get("public_url") or os.environ.get("SENTINEL_PUBLIC_URL")
    if v:
        return v.rstrip("/")
    if _DETECT["url"] is None and time.time() - _DETECT["at"] > 3600:
        _DETECT["at"] = time.time()
        exe = shutil.which("tailscale")
        if exe:
            try:
                out = subprocess.run([exe, "status", "--json"], capture_output=True, text=True, timeout=5).stdout
                name = (json.loads(out).get("Self") or {}).get("DNSName", "").rstrip(".")
                _DETECT["url"] = f"https://{name}" if name else None
            except (OSError, ValueError, subprocess.SubprocessError):
                pass
    return _DETECT["url"]


def local_url(port, rest: str = "/") -> str:
    """A service's local address (for links the servers record; the page and Telegram rehost it)."""
    return f"http://{load()['local_host']}:{port}/{rest.lstrip('/')}"


def app_url(port, rest: str = "", base: str | None = None) -> str | None:
    base = base or public_url()
    p = path_of(port)
    if not base or p is None:
        return None
    return base + p + rest.lstrip("/")


def into_app(host: str | None, port: int, path_qs: str) -> str | None:
    """Where a browser that opened a page on a service's own port at the public address (e.g. https://<host>:8766/)
    belongs: the same page inside the one app (https://<host>/s/gold/…), so the installed app opens it ("Open in app")
    and old links and bookmarks keep working. None for any other request (127.0.0.1, scripts, the app path itself)."""
    base = public_url()
    if not base or not host:
        return None
    public_host = base.split("://", 1)[-1].split("/", 1)[0]
    if host.lower() != f"{public_host}:{port}".lower():
        return None
    return app_url(port, path_qs.lstrip("/"), base)


def from_local(url: str | None, base: str | None = None) -> str | None:
    """A link to a local service (http://<local_host>:<port>/<rest>) as the app opens it; None for anything else."""
    head = f"http://{load()['local_host']}:"
    if not url or not url.startswith(head):
        return None
    port, _, rest = url[len(head):].partition("/")
    return app_url(port, rest, base)


def js() -> str:
    m = {"services": [{"id": s["id"], "port": s["port"], "path": s["path"], "open": s["open"], "market": s.get("market", False), "title": s["title"]} for s in services()],
         "start": load()["app"]["start"], "local_host": load()["local_host"], "bar": load().get("bar") or []}
    return f"const APP_MAP = {json.dumps(m)};\n" + JS.read_text(encoding="utf-8")


def manifest() -> dict:
    a, start = load()["app"], next(s for s in services() if s["id"] == load()["app"]["start"])
    return {"name": a["name"], "short_name": a["short_name"], "description": a["description"], "id": start["path"],
            "start_url": start["path"], "scope": "/", "display": "standalone", "orientation": "any",
            "theme_color": a["theme_color"], "background_color": a["background_color"],
            "icons": [{"src": f"{start['path']}app-icon-{n}.png", "sizes": f"{n}x{n}", "type": "image/png", "purpose": "any maskable"}
                      for n in (192, 512)]}


def serve_commands() -> list[str]:
    """`tailscale serve` for every service under the public https address (the app), plus nothing else."""
    host = load()["local_host"]
    out = []
    for s in sorted(services(), key=lambda s: s["path"]):
        path = s["path"].rstrip("/") or "/"
        out.append(f"tailscale serve --bg --https=443 --set-path {path} http://{host}:{s['port']}")
    return out


if __name__ == "__main__":
    sys.path.insert(0, str(Path(__file__).resolve().parents[2]))
    if sys.argv[1:2] == ["serve"]:
        print("\n".join(serve_commands()))
    elif sys.argv[1:2] == ["ports"]:  # every local port the app serves except the journal (install.sh)
        print(" ".join(str(s["port"]) for s in services() if s["path"] != "/"))
    elif sys.argv[1:2] == ["serve-off"]:  # every app path except the journal at the root
        print("\n".join(f"tailscale serve --https=443 --set-path {s['path'].rstrip('/')} off" for s in services() if s["path"] != "/"))
    else:
        print(json.dumps(services(), indent=1))
