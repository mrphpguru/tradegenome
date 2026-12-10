"""results/index.html from the study's JSON (gold grid, finalist trades, replication)."""
from __future__ import annotations

import html
import json
from datetime import UTC, datetime, timedelta, timezone
from pathlib import Path

R = Path(__file__).resolve().parent.parent / "results"
IST = timezone(timedelta(hours=5, minutes=30))
CHART = "https://t40.taila10275.ts.net/s/{m}/?mode=live&view=trading&show={t}&tf=1M"


def ist(ms):
    return datetime.fromtimestamp(ms / 1000, IST).strftime("%d %b %H:%M")


def chart(m, ms):
    return CHART.format(m=m, t=datetime.fromtimestamp(ms / 1000, UTC).strftime("%Y-%m-%dT%H:%M:00Z"))


g = json.loads((R / "gold_grid.json").read_text())
fin = json.loads((R / "gold_finalist_trades.json").read_text())
rep = json.loads((R / "replication_sealed.json").read_text())
CSS = """:root{--bg:#fff;--fg:#1a1a1a;--mut:#666;--line:#ddd;--ok:#e6f4ea;--bad:#fde7e7}
@media (prefers-color-scheme:dark){:root{--bg:#141414;--fg:#eee;--mut:#aaa;--line:#333;--ok:#16301f;--bad:#3a1a1a}}
body{background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif;margin:0 auto;max-width:1000px;padding:16px}
.scroll{overflow-x:auto}table{border-collapse:collapse;font-size:13px;width:100%}td,th{border-bottom:1px solid var(--line);
padding:3px 6px;white-space:nowrap;text-align:right}td:first-child,th:first-child{text-align:left}tr.ok{background:var(--ok)}
tr.bad{background:var(--bad)}a{color:inherit}.mut{color:var(--mut)}"""
h = [f"<!doctype html><html><head><meta charset='utf-8'><meta name='viewport' content='width=device-width,initial-scale=1'>"
     f"<title>News-event bracket</title><style>{CSS}</style></head><body>",
     "<h1>Gold around big US news: the release bracket</h1>",
     "<p>Owner 10 Dec 2026 after the FOMC night. Pre-registered (PREREGISTRATION.md) before the scripts ran. "
     f"Gold CoinDCX 1M, {g['events']} Fed / CPI / jobs releases, Jan–Dec 2026; no-news control = same rule, same clock, "
     f"{g['control_events']} quiet weekdays. Costs: $3 slippage a fill + 0.01 % fee; one-minute bars, the losing side "
     "assumed whenever a minute touched both sides (conservative).</p>",
     f"<h2>Finalist: {html.escape(g['finalist'] or 'none')}</h2>",
     "<p>One minute before the release, put a buy stop 0.25 × ATR(15M) above and a sell stop 0.25 × ATR below the "
     "price; the first one filled cancels the other. Stop 1.5 × ATR from the fill. Out 15 minutes after the release "
     "(Fed: always before the press conference).</p>"]
f = next(s for s in g["rows"] if s["name"] == g["finalist"])
h.append(f"<p><b>Gold</b>: {f['n']} trades, {f['won']} won, <b>{f['total_r']:+.1f}R</b> (mean {f['mean_r']:+.2f}R); "
         f"no-news control {f['control_mean_r']:+.2f}R a trade; Jan–Jun {f['h1']:+.1f}R, Jul–Dec {f['h2']:+.1f}R; "
         f"without the best 3 {f['wo_best3']:+.1f}R; at $6 slippage {f['slip6_mean_r']:+.2f}R a trade.<br>"
         f"<b>Silver</b> development {rep['silver_dev']['total_r']:+.1f}R / {rep['silver_dev']['n']} · "
         f"<b>silver sealed (one look)</b> {rep['silver_sealed']['total_r']:+.1f}R / {rep['silver_sealed']['n']} · "
         f"<b>MCX gold</b> (CPI + jobs) {rep['mcx_gold']['total_r']:+.1f}R / {rep['mcx_gold']['n']}.</p>")
h.append("<h2>All 34 pre-registered variants (gold)</h2><div class='scroll'><table><tr><th>Variant</th><th>n</th>"
         "<th>won</th><th>total R</th><th>mean R</th><th>control</th><th>Jan–Jun</th><th>Jul–Dec</th><th>−best 3</th>"
         "<th>$1</th><th>$6</th><th>neutral fills</th><th>pass</th></tr>")
for s in g["rows"]:
    if not s["n"]:
        continue
    cls = "ok" if s["pass"] else ("bad" if s["mean_r"] < 0 else "")
    h.append(f"<tr class='{cls}'><td>{html.escape(s['name'])}</td><td>{s['n']}</td><td>{s['won']}</td>"
             f"<td>{s['total_r']:+.1f}</td><td>{s['mean_r']:+.2f}</td><td>{s['control_mean_r']:+.2f}</td>"
             f"<td>{s['h1']:+.1f}</td><td>{s['h2']:+.1f}</td><td>{s['wo_best3']:+.1f}</td><td>{s['slip1_mean_r']:+.2f}</td>"
             f"<td>{s['slip6_mean_r']:+.2f}</td><td>{s['neutral_mean_r']:+.2f}</td><td>{'PASS' if s['pass'] else ''}</td></tr>")
h.append("</table></div><h2>Finalist trades (gold) with the bias known at entry</h2><div class='scroll'><table><tr>"
         "<th>Release (IST)</th><th>Event</th><th>Side</th><th>Fill</th><th>Risk $</th><th>R</th><th>Exit</th>"
         "<th>4H</th><th>1H</th><th>15M</th><th></th></tr>")
for t in fin:
    b = t.get("bias", {})
    h.append(f"<tr class='{'ok' if t['r'] > 0 else 'bad'}'><td>{ist(t['event_ms'])}</td><td>{t['type']}</td>"
             f"<td>{'buy' if t['side'] > 0 else 'sell'}</td><td>{t['fill']:.2f}</td><td>{t['risk']:.1f}</td>"
             f"<td>{t['r']:+.2f}</td><td>{t['why']}</td><td>{b.get('4H', '-')}</td><td>{b.get('1H', '-')}</td>"
             f"<td>{b.get('15M', '-')}</td><td><a href='{chart('gold', t['entry_ms'])}'>chart</a></td></tr>")
h.append("</table></div><p class='mut'>Bias is recorded, never used as a filter here (doc 106). Chart links open the "
         "gold chart at the entry minute (mobile address).</p></body></html>")
(R / "index.html").write_text("\n".join(h), encoding="utf-8")
print("wrote", R / "index.html")
