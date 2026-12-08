"""results/index.html: the answer + every variant per market (from results/*_development.json)."""
import html, json
from pathlib import Path
R = Path(__file__).resolve().parent.parent / "results"
NAMES = {"xau": "Gold", "xag": "Silver", "cl": "Crude oil", "natgas": "Natural gas", "btc": "Bitcoin", "eth": "Ether"}
parts = []
for m, n in NAMES.items():
    f = R / f"{m}_development.json"
    if not f.exists():
        continue
    d = json.loads(f.read_text())
    V = sorted([v for v in d["variants"] if v["trades"]], key=lambda v: -v["pf"])
    rows = "".join(
        f"<tr class='{'pos' if v['total_r'] > 0 else 'neg'}'><td>{v['box']}</td><td>{v['entry']}</td><td>{v['exit']}</td><td>{v['time']}</td>"
        f"<td>{v['filter']}</td><td>{v['trades']}</td><td>{v['win_pct']}</td><td>{v['pf']:.2f}</td><td>{v['total_r']:+.1f}</td>"
        f"<td>{v['h1_r']:+.1f} / {v['h2_r']:+.1f}</td><td>{v['net_wo_best3']:+.1f}</td><td>{v['rand_p95_pf'] or '–'}</td></tr>"
        for v in V)
    parts.append(f"<details{' open' if m == 'xau' else ''}><summary>{n} · {d['days']} weekdays {d['from']} → {d['to']}"
                 f" · selection-adjusted random bar PF {d['selection_bar_pf']}</summary><div class='scroll'><table><tr><th>Box end</th><th>Entry</th>"
                 f"<th>Exit</th><th>Time exit</th><th>Filter</th><th>Trades</th><th>Win %</th><th>PF</th><th>Net R</th><th>Halves</th>"
                 f"<th>Without best 3</th><th>Random 95th PF</th></tr>{rows}</table></div></details>")
page = f"""<!doctype html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Asia sweep London</title><style>
:root{{--bg:#fff;--fg:#1a1a1a;--mut:#666;--pos:#0a7a3a;--neg:#b3261e;--line:#ddd}}
@media (prefers-color-scheme:dark){{:root{{--bg:#141414;--fg:#eee;--mut:#aaa;--pos:#5fd38d;--neg:#ff8a80;--line:#333}}}}
body{{background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif;margin:0 auto;max-width:1000px;padding:16px}}
.scroll{{overflow-x:auto}}table{{border-collapse:collapse;font-size:13px;width:100%}}td,th{{border-bottom:1px solid var(--line);padding:3px 6px;text-align:right;white-space:nowrap}}
tr.pos td:nth-child(9){{color:var(--pos)}}tr.neg td:nth-child(9){{color:var(--neg)}}summary{{cursor:pointer;font-weight:600;margin:12px 0}}.mut{{color:var(--mut)}}
</style></head><body><h1>Asia sweep → London reversal</h1>
<p><b>Answer: FAIL on gold.</b> No variant passes the pre-registered test. On 55 of 90 days London swept the Asia box; on 43
price came back inside and we traded; only 10 of those 43 reached the other side of the box. Taking the sweep direction did
no better than a coin flip. Crude made money in its development months, but a coin flip with the same stops and targets
made most of it too.</p>
<p class="mut">Box: 00:00 London → box end. E1 back inside · E2 CHoCH · E3 CHoCH + 50 % pullback. X1 other side · X2 2R ·
X3 half at middle. F0 none · F1 15M EMA200 · F2 yesterday's direction. Net R after fees and slippage. Full detail: REPORT.md,
PREREGISTRATION.md.</p>
{''.join(parts)}</body></html>"""
(R / "index.html").write_text(page)
print("wrote", R / "index.html")
