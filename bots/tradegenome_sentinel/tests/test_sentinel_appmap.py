"""One app (owner 19 Nov 2026): config/app_map.json is the one source of where each page lives; appmap.py serves it,
applinks.js makes every page work at its app path (/s/gold/) and on its own port; nothing hard-codes a host or port."""
import json
import re
import shutil
import subprocess
from pathlib import Path

import pytest

from bots.tradegenome_sentinel import appmap
from bots.tradegenome_sentinel.alerts import store

ROOT = Path(__file__).resolve().parents[1]
need_node = pytest.mark.skipif(shutil.which("node") is None, reason="node not installed")


def test_the_map_covers_every_market_and_builds_app_links():
    s = {x["id"]: x for x in appmap.services()}
    assert s["journal"]["path"] == "/" and s["sentinel"]["path"] == "/s/"
    assert all(k in s and s[k]["port"] == m.port for k, m in store.VIEWERS.items())  # paused BTC / ETH: no page
    assert s["xau"]["path"] == "/s/gold/" and s["cl"]["path"] == "/s/crude/"
    gold = store.MARKETS["xau"].port
    assert appmap.app_url(gold, "?mode=live", base="https://h.example") == "https://h.example/s/gold/?mode=live"
    assert appmap.from_local(appmap.local_url(gold, "/?mode=live&tf=3M"), base="https://h.example") == "https://h.example/s/gold/?mode=live&tf=3M"
    assert appmap.from_local("https://elsewhere/x", base="https://h") is None and appmap.app_url(1, "", base="https://h") is None
    cmds = appmap.serve_commands()
    assert f"--set-path /s/gold http://{appmap.load()['local_host']}:{gold}" in "\n".join(cmds) and any("--set-path / " in c for c in cmds)


def test_the_manifest_makes_one_installable_app_starting_on_sentinel_home():
    m = appmap.manifest()
    assert m["name"] == "TradeGenome" and m["start_url"] == "/s/" and m["scope"] == "/" and m["display"] == "standalone"
    assert [i["sizes"] for i in m["icons"]] == ["192x192", "512x512"]
    for n in (192, 512):
        assert (ROOT / "home" / "static" / f"app-icon-{n}.png").read_bytes()[:8] == b"\x89PNG\r\n\x1a\n"


def run(js: str, pathname: str, port: str = ""):
    """applinks.js in a fake browser at `pathname` (on `port`); returns what `js` returns plus the fetched URLs."""
    script = ("const calls = [];\n"
              f"global.location = {{pathname: {json.dumps(pathname)}, protocol: 'https:', hostname: 'h.example', port: {json.dumps(port)},"
              " search: '', hash: '', href: 'https://h.example' + " + json.dumps(pathname) + ", replace: (u) => calls.push(['replace', u])};\n"
              "global.window = {fetch: (u) => calls.push(['fetch', u])};\n"
              "global.document = {addEventListener: () => {}, querySelector: () => null, querySelectorAll: () => [],"
              " documentElement: {classList: {contains: () => false}},"
              " head: {appendChild: (l) => l.href && calls.push(['manifest', l.href])},"
              " body: {appendChild: (n) => calls.push(['bar', n.innerHTML]), classList: {add() {}}},"
              " createElement: () => ({setAttribute() {}, addEventListener() {}})};\n"
              "const AppLinks = new Function('fetch', require('fs').readFileSync(process.argv[1], 'utf8') + '; return AppLinks;')(null);\n"
              f"const out = (() => {{ {js} }})();\nprocess.stdout.write(JSON.stringify({{out, calls}}));")
    src = appmap.js()
    tmp = ROOT / "tests" / "_applinks_tmp.js"
    tmp.write_text(src, encoding="utf-8")
    try:
        return json.loads(subprocess.run(["node", "-e", script, str(tmp)], capture_output=True, text=True, encoding="utf-8", check=True).stdout)
    finally:
        tmp.unlink()


@need_node
def test_applinks_inside_the_app_and_on_a_port():
    gold, crude, home = store.MARKETS["xau"].port, store.MARKETS["cl"].port, appmap.port_of("sentinel")
    r = run(f"window.fetch('/api/coach'); return [AppLinks.inApp, AppLinks.base, AppLinks.at({crude}, '/?mode=live'), AppLinks.home(), "
            f"AppLinks.rehost('http://127.0.0.1:{gold}/?mode=live')];", "/s/gold/")
    assert r["out"] == [True, "/s/gold", "https://h.example/s/crude/?mode=live", "https://h.example/s/", "https://h.example/s/gold/?mode=live"]
    assert ["fetch", "/s/gold/api/coach"] in r["calls"] and ["manifest", "/s/manifest.webmanifest"] in r["calls"]
    home_page = run("window.fetch('/api/home'); return AppLinks.base;", "/s/rules")
    assert home_page["out"] == "/s" and ["fetch", "/s/api/home"] in home_page["calls"]
    assert ["replace", "/s/gold/"] in run("return 1;", "/s/gold")["calls"]  # no slash: into its folder
    port = run(f"window.fetch('/api/coach'); return [AppLinks.inApp, AppLinks.at({crude}, '/'), AppLinks.home()];", "/", str(gold))
    assert port["out"] == [False, f"https://h.example:{crude}/", f"https://h.example:{home}/"] and ["fetch", "/api/coach"] in port["calls"]


@need_node
def test_a_builder_story_link_opens_on_the_phone():
    """The journal is on port 80, which a browser drops from the address; it must still leave 127.0.0.1 (28 Dec 2026)."""
    made = appmap.local_url(appmap.port_of("journal"), "admin/system/strategy-builder/story/69/1798431000000")
    js = f"return [AppLinks.rehost({json.dumps(made)}), AppLinks.rehost('https://example.org/news')];"
    assert run(js, "/s/")["out"] == ["https://h.example/admin/system/strategy-builder/story/69/1798431000000", "https://example.org/news"]


def test_pages_load_the_map_first_and_hard_code_no_port():
    viewer = (ROOT / "viewer" / "static" / "index.html").read_text(encoding="utf-8")
    assert viewer.index('<script src="applinks.js">') < viewer.index("<title>") and '<script src="/' not in viewer
    ports = {str(m.port) for m in store.MARKETS.values()} | {str(appmap.port_of("sentinel"))}
    for f in [*(ROOT / "viewer" / "static").glob("*.js"), *(ROOT / "viewer" / "static").glob("*.html"), *(ROOT / "home" / "static").glob("*.html"),
              ROOT / "home" / "static" / "applinks.js"]:
        text = f.read_text(encoding="utf-8")
        hits = [p for p in ports if re.search(rf":{p}\b", text)]
        assert not hits, (f.name, hits)
    from bots.tradegenome_sentinel.home import server as home
    page = home.with_app(b"<html><head><title>x</title></head><body></body></html>")
    assert page.index(b"const APP_MAP") < page.index(b"<title>")


@need_node
def test_the_bottom_bar_in_the_app_only():
    r = run("return 1;", "/s/gold/")
    bar = next(c[1] for c in r["calls"] if c[0] == "bar")
    j = appmap.load()["services"]["journal"]
    assert [b["label"] for b in appmap.load()["bar"]] == ["Today", "Markets", "Journal", "Alerts", "Rules"]
    assert 'href="https://h.example/s/" data-bar="home"' in bar and f'href="https://h.example{j["path"]}{j["open"]}" data-bar="journal"' in bar
    assert 'data-bar="markets" class="on"' in bar and 'href="https://h.example/s/alerts?market=xau" data-bar="alerts"' in bar
    rules = next(c[1] for c in run("return 1;", "/s/rules")["calls"] if c[0] == "bar")
    assert 'data-bar="rules" class="on"' in rules and 'href="https://h.example/s/alerts" data-bar="alerts"' in rules
    assert not [c for c in run("return 1;", "/", "8766")["calls"] if c[0] == "bar"]  # on a port: no bar


def test_the_library_and_the_jobs_take_their_ports_from_the_map():
    from bots.tradegenome_sentinel.ops.linux import sentinel_job
    assert sentinel_job.viewer_argv("cl")[:3] == ["lq-0.5", "--port", str(store.MARKETS["cl"].port)]
    assert appmap.path_of(appmap.port_of("library")) == "/s/library/"
    for f in (ROOT / "library" / "static").glob("*.*"):
        text = f.read_text(encoding="utf-8")
        assert not re.search(r'(href|src)="/[a-z]', text) and ":8760" not in text and ":8795" not in text, f.name


def test_a_page_opened_on_the_old_port_address_goes_into_the_app(monkeypatch):
    """Owner 20 Nov 2026: links to https://<host>:8766/ must open in the installed app ("Open in app"), as web WhatsApp."""
    from bots.tradegenome_sentinel import appmap
    monkeypatch.setattr(appmap, "public_url", lambda: "https://t40.example.ts.net")
    assert appmap.into_app("t40.example.ts.net:8766", 8766, "/?mode=live&story=x") == "https://t40.example.ts.net/s/gold/?mode=live&story=x"
    assert appmap.into_app("t40.example.ts.net:8760", 8760, "/alerts") == "https://t40.example.ts.net/s/alerts"
    assert appmap.into_app("127.0.0.1:8766", 8766, "/") is None  # the server's own programs: untouched
    assert appmap.into_app("t40.example.ts.net", 8766, "/") is None  # already the app address
