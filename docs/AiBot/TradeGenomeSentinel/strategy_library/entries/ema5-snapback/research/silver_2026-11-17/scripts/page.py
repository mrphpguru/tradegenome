"""results/result.json -> results/index.html (a plain page for the home page; phone and desktop)."""
import json
from pathlib import Path

R = Path(__file__).resolve().parents[1] / "results"
d = json.loads((R / "result.json").read_text())


def row(name, v):
    if not v.get("trades"):
        return f"<tr><td>{name}</td><td colspan=6>no trades</td></tr>"
    cls = "neg" if v["net_r"] < 0 else "pos"
    return (f"<tr><td>{name}</td><td>{v['trades']}</td><td>{v['win_pct']} %</td><td class={cls}>{v['net_r']:+.2f}</td>"
            f"<td class={cls}>{v['avg_r']:+.3f}</td><td>{v['pf']}</td><td>${v['usd']:+.2f}</td></tr>")


def table(title, rows):
    return (f"<h2>{title}</h2><div class=scroll><table><tr><th></th><th>Trades</th><th>Won</th><th>Net R</th><th>R a trade</th>"
            f"<th>PF</th><th>Money (13 oz)</th></tr>{''.join(row(k, v) for k, v in rows)}</table></div>")


a, rnd = d["all"], d["random"]
html = f"""<!doctype html><html lang=en><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1">
<title>EMA5 silver backtest</title><style>
:root{{--bg:#fff;--fg:#1d1d1f;--mute:#666;--line:#ddd;--pos:#1a7f37;--neg:#c62828;--card:#f6f6f7}}
@media (prefers-color-scheme:dark){{:root{{--bg:#151517;--fg:#ececee;--mute:#9a9aa0;--line:#333;--pos:#5cc97a;--neg:#ff6b6b;--card:#1f1f22}}}}
body{{background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif;margin:0;padding:16px;max-width:900px}}
h1{{font-size:21px;margin:0 0 4px}}h2{{font-size:16px;margin:22px 0 6px}}.mute{{color:var(--mute)}}
.verdict{{background:var(--card);border-left:4px solid var(--neg);padding:10px 14px;margin:14px 0}}
.scroll{{overflow-x:auto}}table{{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums}}
td,th{{padding:5px 8px;border-bottom:1px solid var(--line);text-align:right;white-space:nowrap}}td:first-child,th:first-child{{text-align:left}}
.pos{{color:var(--pos)}}.neg{{color:var(--neg)}}</style></head><body>
<h1>EMA5 snap-back 0.6 on silver</h1><div class=mute>Backtest, 17 Nov 2026 · CoinDCX XAG-USDT 1M · 19 Feb – 3 Nov 2026 ·
live engine's own code · gold's values ÷ 32.4 (gap 0.03, cancel 0.01, confirm 0.01, stop buffer 0.03) · fee 0.0118 % a fill</div>
<div class=verdict><b>{d['verdict']}</b> (pre-registered: average R &gt; 0 with ≥ 30 trades, and random direction as good in ≤ 5 % of runs).<br>
{a['trades']} trades · {a['win_pct']} % won · <b>{a['net_r']:+.2f}R</b> ({a['avg_r']:+.3f}R a trade) · worst drawdown {a['worst_dd_r']}R ·
longest losing run {a['worst_run']}.<br>Random direction, same entries and stops: median {rnd['median_r']:+.2f}R; as good as the rule in
{rnd['as_good_pct']} % of {rnd['runs']} runs.</div>
{table('Two halves', d['halves'].items())}
{table('Month by month (IST)', d['by_month'].items())}
{table('Sessions (doc 75)', sorted(d['by_session'].items(), key=lambda kv: -kv[1]['trades']))}
{table('Comparison (not deciding)', [('Silver, price-scaled values (gap ' + d['price_scaled']['settings']['min_gap'] + ')', d['price_scaled']['all']), ('Gold, same code and period', d['gold_same_period'])])}
<p class=mute>Money is in points × 13 oz and goes positive while R is negative because the winners had wider stops than the
losers; R is the fair measure. Gold's money column is at 0.40. Paper (from 3 Nov, silver's recorder) and the live record (from
17 Nov) are on the strategy page.</p></body></html>"""
(R / "index.html").write_text(html, encoding="utf-8")
