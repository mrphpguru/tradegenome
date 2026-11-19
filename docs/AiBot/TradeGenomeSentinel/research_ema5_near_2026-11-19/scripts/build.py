"""results/index.html from results/live.json (Part A) and results/data.json (Part B). The tests are the ones fixed in
README.md before the results were read; this page only applies them. Descriptive words only."""
from __future__ import annotations

import html
import json
import sys
from decimal import Decimal
from pathlib import Path
from urllib.parse import parse_qsl, urlencode, urlsplit, urlunsplit

sys.path.insert(0, str(Path(__file__).resolve().parent))
import load  # noqa: E402

RES = load.STUDY / "results"
MIN_LIVE = 30          # test 1: near-miss trades in the live record, per market
RANDOM_PCT = 95        # test 4: the near set's total R above this percentile of random entries
WINDOW_NAMES = {"development": "Development", "validation": "Validation", "holdout": "Holdout", "forward": "Forward (live period, replayed)"}
e = html.escape


def num(v, unit="", sign=True) -> str:
    if v is None or v == "":
        return "—"
    d = Decimal(str(v))
    s = format(abs(d), "f")
    return ("−" if d < 0 else ("+" if sign and d > 0 else "")) + s + unit


def tone(v) -> str:
    if v is None:
        return ""
    d = Decimal(str(v))
    return "up" if d > 0 else "dn" if d < 0 else ""


def chart_link(url: str | None, row: dict) -> str | None:
    """The near-miss message's own "show" link, with the trade's entry, SL and target drawn as well."""
    if not url:
        return None
    u = urlsplit(url)
    q = dict(parse_qsl(u.query))
    lv = [x for x in (row.get("entry"), row.get("stop"), row.get("target")) if x]
    if len(lv) == 3:
        q["levels"], q["names"] = ",".join(lv), "Entry,SL,Target"
    return urlunsplit((u.scheme, u.netloc, u.path, urlencode(q), u.fragment))


def tally_row(label: str, t: dict, extra: str = "") -> str:
    if not t or not t.get("trades"):
        return f"<tr><td>{e(label)}</td><td class=n>0</td><td class=n>—</td><td class=n>—</td><td class=n>—</td><td class=n>—</td>{extra}</tr>"
    return (f"<tr><td>{e(label)}</td><td class=n>{t['trades']}</td><td class=n>{t['wins']} / {t['losses']}</td>"
            f"<td class=n>{t['win_pct']}%</td><td class='n {tone(t['net_r'])}'>{num(t['net_r'], 'R')}</td>"
            f"<td class='n {tone(t['avg_r'])}'>{num(t['avg_r'], 'R')}</td>{extra}</tr>")


HEAD = "<thead><tr><th>Set</th><th class=n>Trades</th><th class=n>Won / lost</th><th class=n>Win rate</th><th class=n>Total</th><th class=n>Per trade</th>{x}</tr></thead>"


def tests(mk: str, live: dict, data: dict) -> list[tuple[str, bool | None, str]]:
    """The four tests of README §3 for one market: (text, passed / failed / not yet, the figures)."""
    out = []
    lv = live.get(mk)
    n = lv["near"]["trades"] if lv else 0
    out.append((f"At least {MIN_LIVE} near-miss trades in the live record", True if lv and n >= MIN_LIVE else None,
                f"{n} so far" if lv else "not live on this market"))
    if lv and n:
        out.append(("Positive after fees in the live record", Decimal(lv["near"]["net_r"]) > 0, num(lv["near"]["net_r"], "R")))
        ra, rb = lv["near"]["avg_r"], lv["real_same_days"]["avg_r"]
        out.append(("Not worse per trade than the real setups of the same days",
                    Decimal(ra) >= Decimal(rb) if ra and rb else None, f"{num(ra, 'R')} against {num(rb, 'R')}"))
    else:
        out.append(("Positive after fees in the live record", None, "no live record"))
        out.append(("Not worse per trade than the real setups of the same days", None, "no live record"))
    hist = [w for k, w in (data.get("windows") or {}).items() if k != "forward"]
    if hist:
        r = sum(Decimal(w["near"]["net_r"]) for w in hist)
        pcts = [w["random"]["percentile"] for w in hist if w.get("random")]
        ok = r > 0 and bool(pcts) and min(pcts) >= RANDOM_PCT
        out.append((f"Positive in history and above {RANDOM_PCT}% of random entries in every period", ok,
                    f"{num(round(r, 2), 'R')} · random percentile {', '.join(f'{p:g}' for p in pcts) or '—'}"))
    else:
        out.append((f"Positive in history and above {RANDOM_PCT}% of random entries in every period", None, "no history"))
    return out


def verdict(ts, live_here: bool) -> tuple[str, str]:
    if not live_here and not any(ok is False for _, ok, _ in ts):
        return "", "History passes, but EMA5 is not live on this market, so there is no live record for tests 1–3."
    if any(ok is False for _, ok, _ in ts):
        return "dn", "Does not pass: near misses stay as messages only."
    if all(ok for _, ok, _ in ts):
        return "up", "All four pass: this goes to the owner as a new EMA5 version (doc 81)."
    return "", "Not decided yet: some tests need more live trades."


def main() -> int:
    live = json.loads((RES / "live.json").read_text())
    data = json.loads((RES / "data.json").read_text())
    parts = []
    summary = []
    for mk, d in data["markets"].items():
        ts = tests(mk, live, d) if d.get("windows") else []
        cls, word = verdict(ts, mk in live) if ts else ("", d.get("note", ""))
        summary.append(f"<tr><td>{e(d['name'])}</td><td class='wrap {cls}'>{e(word)}</td></tr>")
        sec = [f"<section id='{mk}'><h2>{e(d['name'])}</h2>"]
        s = d["settings"]
        sec.append(f"<p class=muted>Gap filter {e(s['min_gap'])} · near misses from {e(s['near_min'])} · stop = setup extreme + {e(s['stop_buffer'])} · "
                   f"target {e(s['target_r'])}R · {'sells' if s['sells'] and not s['buys'] else 'buys' if s['buys'] and not s['sells'] else 'sells and buys'} · fee {num(Decimal(d['fee']) * 100, '%', False)} per fill</p>")
        if d.get("note"):
            sec.append(f"<p>{e(d['note'])}</p></section>")
            parts.append("".join(sec))
            continue
        sec.append("<h3>The four tests</h3><ul class=tests>" + "".join(
            f"<li class='{'up' if ok else 'dn' if ok is False else 'wait'}'><b>{'Pass' if ok else 'Fail' if ok is False else 'Not yet'}</b> {e(t)} <span class=muted>({e(f)})</span></li>"
            for t, ok, f in ts) + "</ul>")
        lv = live.get(mk)
        if lv:
            sec.append(f"<h3>Live record, since {e(lv['since'])} IST</h3><p class=muted>The loop's own results for every near miss it messaged, "
                       "beside the real EMA5 trades from the same days.</p><div class=tw><table>" + HEAD.format(x="") + "<tbody>"
                       + tally_row("Near misses", lv["near"]) + tally_row("Real setups, same days", lv["real_same_days"]) + "</tbody></table></div>")
            if lv["sessions"]:
                sec.append("<div class=tw><table>" + HEAD.format(x="").replace("Set", "Near misses by session") + "<tbody>"
                           + "".join(tally_row(k, v) for k, v in lv["sessions"].items()) + "</tbody></table></div>")
            rows = []
            for r in reversed(lv["rows"]):
                link = chart_link(r["chart"], r)
                rows.append(f"<tr><td>{e(r['when'])}</td><td>{'Sell' if r['side'] == 'short' else 'Buy'}</td><td>{e(r['session'])}</td>"
                            f"<td>{e({'win': 'Won', 'loss': 'Lost', 'open': 'Open', 'waiting': 'Waiting', 'void': 'Void'}.get(r['status'], r['status']))}</td>"
                            f"<td class='n {tone(r['r'])}'>{num(r['r'], 'R')}</td><td class='n {tone(r['net_pts'])}'>{num(r['net_pts'])}</td>"
                            f"<td>{f'<a href={chr(34)}{e(link)}{chr(34)}>Chart</a>' if link else '—'}</td></tr>")
            sec.append("<details><summary>Every near miss (" + str(len(rows)) + ")</summary><div class=tw><table><thead><tr><th>Entry (IST)</th><th>Side</th>"
                       "<th>Session</th><th>Result</th><th class=n>R</th><th class=n>Points</th><th></th></tr></thead><tbody>" + "".join(rows) + "</tbody></table></div></details>")
        sec.append("<h3>The engine over history</h3><p class=muted>Current = the setups the rule takes now. Lowered = with the filter at the "
                   "near-miss level. Near misses = lowered minus current. One trade at a time, as the live test.</p>")
        for wn, w in d["windows"].items():
            rnd = w.get("random")
            rtxt = (f"Random entries ({rnd['runs']} runs): median {num(rnd['median_r'], 'R')}, 5–95% {num(rnd['p5_r'], 'R')} to {num(rnd['p95_r'], 'R')}; "
                    f"the near misses beat {rnd['percentile']:g}% of them.") if rnd else "Fewer than 10 near misses: no random comparison."
            sec.append(f"<h4>{e(WINDOW_NAMES.get(wn, wn))} <span class=muted>{e(load.ist(w['from_ms'])[:6])} – {e(load.ist(w['to_ms'] - 60000)[:6])}</span></h4>"
                       "<div class=tw><table>" + HEAD.format(x="") + "<tbody>" + tally_row("Current filter", w["current"])
                       + tally_row("Filter lowered", w["lowered"]) + tally_row("Near misses only", w["near"]) + "</tbody></table></div>"
                       f"<p class=muted>{e(rtxt)}</p>")
        pooled_s, pooled_b = {}, {}
        for wn, w in d["windows"].items():
            if wn == "forward":
                continue
            for k, v in w["sessions"].items():
                pooled_s.setdefault(k, []).append(v)
            for k, v in w["bands"].items():
                pooled_b.setdefault(f"{k} ({v['from']}–{v['to']})", []).append(v)

        def pool(vs):
            n = sum(v["trades"] for v in vs)
            if not n:
                return {"trades": 0}
            wins = sum(v["wins"] for v in vs)
            r = sum(Decimal(v["net_r"]) for v in vs)
            return {"trades": n, "wins": wins, "losses": n - wins, "win_pct": round(wins * 100 / n, 1), "net_r": str(round(r, 2)), "avg_r": str(round(r / n, 3))}
        if pooled_s:
            sec.append("<h4>Near misses in history, by session and by gap size <span class=muted>(every near miss on its own)</span></h4><div class=tw><table>"
                       + HEAD.format(x="").replace("Set", "Session") + "<tbody>" + "".join(tally_row(k, pool(v)) for k, v in sorted(pooled_s.items()))
                       + "</tbody></table></div><div class=tw><table>" + HEAD.format(x="").replace("Set", "Gap") + "<tbody>"
                       + "".join(tally_row(k, pool(v)) for k, v in sorted(pooled_b.items())) + "</tbody></table></div>")
        sec.append("</section>")
        parts.append("".join(sec))

    page = TEMPLATE.replace("{{BUILT}}", e(data["built_utc"].replace("T", " ")[:16])).replace("{{SUMMARY}}", "".join(summary)).replace("{{BODY}}", "".join(parts))
    (RES / "index.html").write_text(page, encoding="utf-8")
    print("wrote", RES / "index.html")
    return 0


TEMPLATE = """<!doctype html><html lang=en><head><meta charset=utf-8><meta name=viewport content="width=device-width,initial-scale=1">
<title>EMA5 near misses</title>
<script>try{document.documentElement.dataset.theme=localStorage.getItem("tg.theme")||"dark"}catch(e){document.documentElement.dataset.theme="dark"}</script>
<link rel=preconnect href=https://fonts.googleapis.com><link rel=preconnect href=https://fonts.gstatic.com crossorigin>
<link rel=stylesheet href="https://fonts.googleapis.com/css2?family=Geist:wght@400;500;600&family=Geist+Mono:wght@400;500&display=swap">
<style>
:root{--bg:#0b0e14;--s1:#11151d;--rule:#1d2330;--ink:#e7eaf0;--ink2:#a3abba;--ink3:#6b7486;--accent:#8b9cff;--go:#3ecf8e;--stop:#f2667a;--hold:#e0a040;color-scheme:dark}
:root[data-theme=light]{--bg:#f7f8fa;--s1:#fff;--rule:#e3e6ec;--ink:#121620;--ink2:#4a5263;--ink3:#7a8294;--accent:#4f5fe8;--go:#0f9d63;--stop:#d23a52;--hold:#b8740f;color-scheme:light}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:14px/1.55 Geist,system-ui,sans-serif}
.wrap{max-width:980px;margin:0 auto;padding:24px max(16px,env(safe-area-inset-left)) 64px max(16px,env(safe-area-inset-right))}
h1{font-size:26px;margin:0 0 4px;font-weight:600;letter-spacing:-.01em}h2{font-size:20px;margin:40px 0 4px;padding-top:16px;border-top:1px solid var(--rule)}
h3{font-size:15px;margin:22px 0 4px}h4{font-size:13px;margin:18px 0 4px;color:var(--ink2)}p{margin:6px 0;max-width:70ch}.muted{color:var(--ink3);font-size:12.5px}
.tw{overflow-x:auto;margin:6px 0}table{border-collapse:collapse;width:100%;font-size:13px}th,td{padding:7px 10px;border-bottom:1px solid var(--rule);text-align:left;white-space:nowrap}
th{color:var(--ink3);font-weight:500;font-size:11.5px;text-transform:uppercase;letter-spacing:.04em}.n{text-align:right;font-family:"Geist Mono",ui-monospace,monospace}
.wrap{white-space:normal}.up{color:var(--go)}.dn{color:var(--stop)}.wait{color:var(--hold)}a{color:var(--accent)}
ul.tests{list-style:none;padding:0;margin:6px 0}ul.tests li{padding:6px 0;border-bottom:1px solid var(--rule)}ul.tests li b{display:inline-block;min-width:62px}
details{margin:8px 0}summary{cursor:pointer;color:var(--accent)}
.top{display:flex;justify-content:space-between;gap:12px;align-items:flex-start}button{background:none;border:1px solid var(--rule);color:var(--ink2);border-radius:8px;padding:5px 10px;cursor:pointer;font:inherit}
</style></head><body><div class=wrap>
<div class=top><div><h1>EMA5 near misses</h1><p class=muted>If every near-miss message had been taken, what would have happened? Built {{BUILT}} UTC · research only, nothing in Sentinel changes.</p></div>
<button type=button onclick="const t=document.documentElement.dataset.theme==='light'?'dark':'light';document.documentElement.dataset.theme=t;try{localStorage.setItem('tg.theme',t)}catch(e){}">Theme</button></div>
<h3>Answer per market</h3><div class=tw><table><tbody>{{SUMMARY}}</tbody></table></div>
<p class=muted>The four tests (README §3) were fixed before any result was read. A change to the gap filter is a new EMA5 version and the owner's decision (doc 81). Gold's history was already used to build EMA5, so its history can rule a change out but cannot prove one; other markets read only their open development period, never the sealed one. R = result in units of the trade's own risk, after fees.</p>
{{BODY}}
</div></body></html>"""

if __name__ == "__main__":
    raise SystemExit(main())
