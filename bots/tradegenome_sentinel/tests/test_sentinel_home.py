"""Home page (53_HOME_PAGE.md): experiments are found by themselves, nothing outside a folder can be read, a doc cannot
inject a script, and every market reaches the page without a list to edit."""
from __future__ import annotations

import time
from pathlib import Path

from bots.tradegenome_sentinel.alerts import store as alerts_store
from bots.tradegenome_sentinel.home import catalog, mdview, server


def _tree(root: Path, branch: str = "exp/x") -> catalog.Tree:
    return catalog.Tree(root, branch)


def _research(root: Path, name: str = "research_demo_2026-01-01") -> Path:
    d = root / catalog.SENTINEL_DOCS / name
    (d / "results").mkdir(parents=True)
    (d / "scripts").mkdir()
    (d / "README.md").write_text("# Demo idea\n\nFirst paragraph here.\n\n## More\n", encoding="utf-8")
    (d / "results" / "chart.html").write_text("<html><title>Demo &amp; chart</title><body></body></html>", encoding="utf-8")
    (d / "results" / "chart_template.html").write_text("<title>no</title>", encoding="utf-8")
    (d / "scripts" / "page.html").write_text("<title>no</title>", encoding="utf-8")
    return d


def test_a_new_research_folder_is_listed_without_editing_anything(tmp_path):
    _research(tmp_path)
    e = catalog.experiments([_tree(tmp_path)])["research_demo_2026-01-01"]
    assert e["name"] == "Demo idea" and e["blurb"] == "First paragraph here." and e["branch"] == "exp/x"
    assert [p["path"] for p in e["pages"]] == ["results/chart.html"]  # never templates or scripts
    assert e["pages"][0]["title"] == "Demo & chart"
    assert e["docs"] == [{"title": "Read me", "path": "README.md"}]


def test_an_experiment_in_two_worktrees_is_listed_once_from_the_newest(tmp_path):
    import os
    old, new = _research(tmp_path / "a"), _research(tmp_path / "b")
    for f in old.rglob("*"):
        if f.is_file():
            os.utime(f, (1_000_000, 1_000_000))
    rows = catalog.experiments([_tree(tmp_path / "a", "old"), _tree(tmp_path / "b", "new")])
    assert len(rows) == 1 and rows["research_demo_2026-01-01"]["folder"] == new and rows["research_demo_2026-01-01"]["branch"] == "new"


def test_nothing_outside_the_folder_can_be_read(tmp_path):
    d = tmp_path / "exp"
    d.mkdir()
    (d / "page.html").write_text("ok", encoding="utf-8")
    (tmp_path / ".env").write_text("SECRET=1", encoding="utf-8")
    assert server.inside(d, "page.html") == (d / "page.html").resolve()
    for bad in ("../.env", "..%2f.env", "%2e%2e/.env", str(tmp_path / ".env"), "", "."):
        assert server.inside(d, bad) is None


def test_only_listed_file_types_have_a_content_type():
    for secret in (".env", ".py", ".key", ".log", ".jsonl", ".txt"):
        assert secret not in server.TYPES


def test_a_doc_cannot_inject_a_script():
    out = mdview.render('# T <script>x</script>\n\n<img src=x onerror=y>\n\n[a](javascript:alert(1)) `<b>` ![i](data:text/html,x)\n\n| h |\n|---|\n| <i>c</i> |\n')
    assert "<script" not in out and "<img src=x" not in out and "javascript:" not in out and "data:text" not in out
    assert "&lt;script&gt;" in out and "<code>&lt;b&gt;</code>" in out and "&lt;i&gt;c" in out


def test_markdown_shapes_the_docs_use():
    out = mdview.render("## H\n\ntext **bold** `code`\nsame para\n\n- a\n  more\n- b\n\n1. x\n\n| a | b |\n|---|:--|\n| 1 | 2 |\n\n```\n# not a heading\n```\n\n> q\n\n---\n")
    for piece in ("<h2>H</h2>", "<p>text <b>bold</b> <code>code</code> same para</p>", "<li>a more</li>", "<ol><li>x</li></ol>", "<th>a</th>", "<td>2</td>",
                  "<pre><code># not a heading</code></pre>", "<blockquote>q</blockquote>", "<hr>"):
        assert piece in out


def test_home_button_lands_on_every_served_page():
    assert server.HOME_BUTTON in server.with_home_button(b"<html><body>x</body></html>")
    out = server.with_home_button(b"<p>no body tag</p>")  # no <body>: button and Indian-date script go at the end
    assert out.startswith(b"<p>no body tag</p>" + server.HOME_BUTTON) and out.endswith(b"</script>")


def test_every_market_has_a_live_folder_and_a_name():
    for m in alerts_store.MARKETS.values():
        assert m.key in server.NAMES
        assert server.live_folder(m).parts[-2:] == ("live", "1m") or m.live_dir is not None


def test_candles_reads_price_change_and_ignores_a_torn_line(tmp_path, monkeypatch):
    d = tmp_path / "live" / "1m"
    d.mkdir(parents=True)
    rows = [f'{{"t": {i * 60000}, "o": "{100 + i}", "h": "1", "l": "1", "c": "{100 + i + 1}"}}' for i in range(5)]
    (d / "2026-01-01.jsonl").write_text("\n".join(rows) + '\n{"t": 9, "o', encoding="utf-8")
    m = alerts_store.Market("t", "T", "B-T", 1, 2, live_dir=d)
    out = server.candles(m)
    assert out["price"] == "105" and out["open"] == "100" and out["change"] == 5 and out["change_pct"] == 5
    assert [p[1] for p in out["spark"]] == [101, 102, 103, 104, 105]


def test_home_starts_with_sentinel_and_stops_with_it():
    from bots.tradegenome_sentinel import appmap
    ops = Path(server.__file__).resolve().parents[1] / "ops" / "linux"
    record = (ops / "install.sh").read_text(encoding="utf-8")
    assert "home library" in record.split("RECORD=(", 1)[1].split(")", 1)[0]  # started + stopped with the rest
    assert appmap.port_of("sentinel") == 8760 and appmap.port_of("library") == 8795  # served (tailscale from the map)


def test_home_page_never_hard_codes_an_address():
    for name in ("markets.html", "research.html"):  # links keep the address the page was opened on, so home and office both work
        page = (server.STATIC / name).read_text(encoding="utf-8")
        assert "ts.net" not in page and "127.0.0.1:" not in page


def test_ticks_keep_the_newest_trade_even_out_of_order():
    book = server.TickBook()
    book.absorb("xau", {"seq": 3, "connected": True, "trades": [[100, "1.0"], [300, "3.0"], [200, "2.0"]]}, 999)
    assert book.view()["xau"] == {"price": "3.0", "t": 300, "connected": True, "heard": 999}
    assert book.seqs["xau"] == 3


def test_a_quiet_answer_keeps_the_last_price_and_a_lost_stream_says_so():
    book = server.TickBook()
    book.absorb("xau", {"seq": 1, "connected": True, "trades": [[100, "1.0"]]}, 1)
    book.absorb("xau", {"seq": 1, "connected": True, "trades": []}, 2)
    assert book.view()["xau"]["price"] == "1.0" and book.view()["xau"]["heard"] == 2
    book.absorb("xau", {"seq": 1, "connected": False, "trades": []}, 3)
    assert book.view()["xau"]["connected"] is False


def test_viewers_are_only_asked_while_the_page_is_open():
    book = server.TickBook()
    assert time.time() - book.asked > book.ACTIVE_SECONDS  # nobody has looked yet
    book.view()
    assert time.time() - book.asked < book.ACTIVE_SECONDS


def test_the_login_app_is_kept_warm_from_the_app_map():
    """F34: a light request every two minutes keeps the login app's code and data in memory (the first page after a
    quiet spell took ~3 s); the address comes from config/app_map.json, never written in."""
    import threading
    stop, seen = threading.Event(), []
    def get(url):
        seen.append(url)
        if len(seen) >= 2:
            stop.set()
    server.warm_journal(stop=stop, every=0, get=get)
    port = server.appmap.port_of("journal")
    assert seen == [server.appmap.local_url(port, "/up"), server.appmap.local_url(port, "/login")]


def test_every_page_takes_the_one_light_dark_rule_from_tgtheme_js():
    """Owner 14 Dec 2026: one dark / light choice across TradeGenome, Sentinel and the Lab: the cookie tg_theme first,
    then localStorage, put inline by the servers from one file (no copy per page)."""
    from pathlib import Path
    from bots.tradegenome_sentinel.home import server as home
    from bots.tradegenome_sentinel.viewer import server as viewer
    js = (home.STATIC / "tgtheme.js").read_text(encoding="utf-8")
    assert "tg_theme=" in js and 'localStorage.getItem("tg.theme")' in js and "window.tgTheme" in js
    page = home.with_app(b"<html><head><title>x</title></head><body></body></html>")
    assert page.index(b"window.tgTheme") < page.index(b"<title>")
    assert b"window.tgTheme" in home.with_theme(b"<html><head></head></html>")
    v = viewer._with_theme((viewer.STATIC / "index.html").read_bytes())
    assert v.index(b"window.tgTheme") < v.index(b"</head>")
    root = Path(home.STATIC).parents[1]
    for f in list(root.glob("*/static/*.html")):
        assert 'localStorage.getItem("tg.theme")' not in f.read_text(encoding="utf-8"), f"{f.name} keeps its own theme copy"


def test_the_one_loader_is_on_every_page_and_draws_the_logo_of_the_launch_screen():
    """Owner 31 Dec 2026: one animated loader for every tap that waits (home/static/tgloader.js). The logo's shapes are also in
    tgshell.js (launch) and test-wait.js (backtests): a changed logo must change in all three."""
    import re
    from bots.tradegenome_sentinel import appmap
    from bots.tradegenome_sentinel.home import server as home
    root = home.STATIC.parents[3]
    loader = (home.STATIC / "tgloader.js").read_text(encoding="utf-8")
    assert '"/tgloader.js"' in (home.STATIC.parent / "server.py").read_text(encoding="utf-8")
    assert 'home("/tgloader.js")' in appmap.js()
    for page in ("app.js", "lab.js"):
        assert "home/static/tgloader.js" in (root / "resources" / "js" / page).read_text(encoding="utf-8")
    assert not re.findall(r"#[0-9a-fA-F]{6}\b|rgba?\(", loader)  # the page's own tokens only
    lids = re.findall(r"M(?:193|318) 192Q[^\"'Z]+Z", loader)[:2]
    candles = re.search(r"\[\[205, .*?\]\]", loader).group()
    for other in (home.STATIC / "tgshell.js", root / "resources" / "js" / "test-wait.js"):
        text = other.read_text(encoding="utf-8")
        assert all(d in text for d in lids) and candles in text, other.name
    eye = re.search(r'"(M4 46 [^"]+Z)"', loader).group(1)  # the travelling eye is Sentinel's own mark (the rail's logo)
    assert eye in (home.STATIC / "tgshell.js").read_text(encoding="utf-8")
