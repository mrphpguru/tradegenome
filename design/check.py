"""DS2 · visual checks for every page (docs/DESIGN_SYSTEM.md S7, S8). Opens each page at six widths in both themes,
saves a screenshot of each and reports: sideways scroll, a chart screen that scrolls, clipped / off-screen / overlapping
text, contrast, page errors, and the budget (ready time, JS + CSS size).

    python3 design/check.py                 run, compare with design/check-baseline.json, exit 1 on anything new
    python3 design/check.py --page today    one page only
    python3 design/check.py --accept        record today's issues as the baseline (they may only leave it)

Results: storage/design-check/latest/ (report.json + screenshots), shown on the gallery's Checks tab."""
import argparse
import json
import os
import shutil
import subprocess
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT))
from bots.tradegenome_sentinel import appmap, markets  # noqa: E402

OUT = ROOT / "storage" / "design-check" / "latest"
BASELINE = ROOT / "design" / "check-baseline.json"
SIZES = [  # S7: phone, tablet upright and sideways (owner 31 Dec 2026), laptop, big monitor, 4K TV at 200% (the same CSS space as 1920 × 1080)
    {"id": "400", "w": 400, "h": 860}, {"id": "768", "w": 768, "h": 1024}, {"id": "1024", "w": 1024, "h": 768}, {"id": "1366", "w": 1366, "h": 768},
    {"id": "2560", "w": 2560, "h": 1440}, {"id": "3840@200", "w": 1920, "h": 1080}]
THEMES = ["dark", "light"]
BUDGET = {"ready_ms": 1500, "js_css_kb": 300}  # S8 (ready time is measured on this machine)


def pages():
    m = appmap.load()["markets_path"]
    gold = m.replace("{slug}", markets.get("xau").slug)  # config/markets.json
    return [
        {"id": "today", "path": "/s/"}, {"id": "markets", "path": "/s/markets"}, {"id": "alerts", "path": "/s/alerts"},
        {"id": "rules", "path": "/s/rules"}, {"id": "decisions", "path": "/s/decisions"}, {"id": "design", "path": "/s/design"},
        {"id": "chart-gold", "path": gold, "no_scroll": True}, {"id": "strategies-gold", "path": gold + "strategies"},
        {"id": "journal-login", "path": "/login"},
    ] + [{"id": f"journal-{n}", "path": f"/admin/{p}", "login": True} for n, p in (
        ("dashboard", "dashboard"), ("today", "today"), ("calendar", "calendar"), ("account", "account"), ("executions", "executions"),
        ("strategies", "strategies"), ("markets", "markets"), ("market-data", "market-data"), ("terminal", "terminal"))]


# the chart page's pop-ups open through their own functions (filled as the trader sees them)
CHART_OPENERS = {"sizesheet": "openSize", "mktsheet": "openMarkets", "menusheet": "openMenu", "clocksheet": "openClock", "alertsheet": "openAlertSheet"}


def login():
    """The check user for the pages behind the login: DESIGN_CHECK_EMAIL / DESIGN_CHECK_PASSWORD, else the seed user the
    repo documents for local testing (CLAUDE.md: carol@tradegenome.test / password)."""
    return {"path": "/login", "email_field": "#email", "password_field": "input[type=password]", "submit": "button[type=submit]",
            "email": os.environ.get("DESIGN_CHECK_EMAIL", "carol@tradegenome.test"), "password": os.environ.get("DESIGN_CHECK_PASSWORD", "password")}


def chrome():
    for p in [os.environ.get("DESIGN_CHROME"), "/opt/pw-browsers/chromium", shutil.which("google-chrome"), shutil.which("chromium")]:
        if p and Path(p).exists():
            return p
    raise SystemExit("no Chrome found: set DESIGN_CHROME")


def keys(report):
    out = set()
    for r in report["results"]:
        for i in r["issues"]:
            out.add(f'{r["page"]}|{r["size"]}|{r["theme"]}|{i["kind"]}|{i["what"]}')
        for k, limit in BUDGET.items():
            if (r.get("timing") or {}).get(k, 0) > limit:
                out.add(f'{r["page"]}|{r["size"]}|{r["theme"]}|budget|{k} over {limit}')
        if r.get("errors"):
            out.add(f'{r["page"]}|{r["size"]}|{r["theme"]}|page-error|{r["errors"][0][:80]}')
    return out


def run(only=None):
    base = appmap.public_url()
    if not base:
        raise SystemExit("no public address (config/app_map.json public_url or SENTINEL_PUBLIC_URL)")
    chosen = [p for p in pages() if not only or p["id"] in only]
    for p in chosen:
        if p["id"].startswith("chart-"):
            p["openers"] = CHART_OPENERS
    plan = {"base": base, "out": str(OUT), "chrome": chrome(), "settle_ms": 2500, "themes": THEMES, "sizes": SIZES, "pages": chosen, "login": login()}
    if OUT.exists() and not only:
        shutil.rmtree(OUT)
    before = json.loads((OUT / "report.json").read_text()) if only and (OUT / "report.json").exists() else None
    subprocess.run(["node", str(ROOT / "design" / "check.mjs")], input=json.dumps(plan), text=True, check=True, cwd=ROOT)
    report = json.loads((OUT / "report.json").read_text())
    if before:  # one page checked: the other pages keep their last results
        report["results"] = [r for r in before.get("results", []) if r["page"] not in only] + report["results"]
    return report


def main(argv):
    a = argparse.ArgumentParser()
    a.add_argument("--page", action="append")
    a.add_argument("--accept", action="store_true")
    o = a.parse_args(argv)
    report = run(o.page)
    now = keys(report)
    known = set(json.loads(BASELINE.read_text())) if BASELINE.exists() else set()
    if o.accept:
        keep = {k for k in known if o.page and k.split("|")[0] not in o.page}  # one page accepted: the others stay
        BASELINE.write_text(json.dumps(sorted(keep | now), indent=0) + "\n")
        known = now
    new, gone = sorted(now - known), sorted(known - now)
    by_kind = {}
    for k in now:
        by_kind[k.split("|")[3]] = by_kind.get(k.split("|")[3], 0) + 1
    print("issues now:", ", ".join(f"{k} {v}" for k, v in sorted(by_kind.items())) or "none")
    print(f"fixed since the baseline: {len(gone)}")
    for k in new:
        print("NEW", k)
    report["summary"] = {"by_kind": by_kind, "new": new, "fixed": len(gone)}
    (OUT / "report.json").write_text(json.dumps(report, indent=1))
    if o.accept:
        print(f"baseline: {len(now)} known issues recorded")
    return 1 if new else 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
