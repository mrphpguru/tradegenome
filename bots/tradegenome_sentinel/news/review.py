"""News during a trade (62_NEWS_RISK.md §14). Derive-on-read: the trade's window is matched against the stored events,
reactions and warnings at review time, so the link can never go stale. Descriptive only: what was released, when and
what price did. Cause is never claimed (tests/test_sentinel_news.py guards the wording)."""
from __future__ import annotations

from dataclasses import dataclass

from bots.tradegenome_sentinel.news import alerts, catalog, impact, reactions

MIN = 60_000


@dataclass
class Trade:
    market: str
    open_ms: int
    close_ms: int
    side: str = ""
    entry: float | None = None
    stop: float | None = None
    exit: float | None = None
    note: str = ""


def events_in(state: dict, market: str, start_ms: int, end_ms: int) -> list[tuple[str, dict]]:
    """Every catalogued release for this market (tier 1 or 2) scheduled inside the window, cancelled ones excluded."""
    out = []
    for k, e in state["events"].items():
        t = e.get("scheduled_ms")
        if t is None or e.get("status") == "cancelled" or not (start_ms <= t <= end_ms):
            continue
        if catalog.BY_KEY[e["type"]].tiers.get(market):
            out.append((k, e))
    return sorted(out, key=lambda x: x[1]["scheduled_ms"])


def text(tr: Trade, state: dict, measured: dict | None = None, warned: list[dict] | None = None,
         stats: dict | None = None, actuals: dict | None = None, exc: dict | None = None) -> str:
    """measured: (event_key, market) → reaction row (else measured now from the candles);
    warned: sentinel_news_alerts rows for this market; actuals: event_key → [(title, actual)]."""
    m, dp = tr.market, alerts.DP.get(tr.market, 2)
    f = lambda v: "—" if v is None else f"{v:.{dp}f}"  # noqa: E731
    head = f"{alerts.LABEL[m]} {tr.side.upper()} @ {f(tr.entry)} · opened {catalog.ist(tr.open_ms, '%d %b %H:%M')} IST · " \
           f"closed {catalog.ist(tr.close_ms, '%d %b %H:%M')} IST" + (f" @ {f(tr.exit)}" if tr.exit is not None else "")
    lines = [head] + ([tr.note] if tr.note else [])
    evs = events_in(state, m, tr.open_ms - 5 * MIN, tr.close_ms + 5 * MIN)
    if not evs:
        lines.append("No scheduled release in the catalogue fell inside this trade.")
    else:
        lines.append("News while the trade was open:")
    for key, e in evs:
        t = e["scheduled_ms"]
        tier = catalog.BY_KEY[e["type"]].tiers.get(m)
        fc = "; ".join(f"{ti}: forecast {fo or '—'}, previous {pr or '—'}" for ti, fo, pr in
                       ([(x, v.get('forecast', ''), v.get('previous', '')) for x, v in e.get("ff", {}).items()]))
        act = "; ".join(f"{ti} {a}" for ti, a in (actuals or {}).get(key, [])) or "not entered"
        lines.append(f"  {catalog.ist(t, '%d %b %H:%M')} IST · {e['name']} (tier {tier}) · {alerts._verdict(e)}")
        if fc:
            lines.append(f"    {fc}")
        lines.append(f"    actual: {act}")
        r = (measured or {}).get((key, m)) or reactions.measure(m, t)
        if r is None:
            lines.append("    price: the minutes around it are not all recorded")
        else:
            back = f" · back inside the {catalog.ist(t - MIN)} candle at {catalog.ist(r['back_inside_ms'])}" if r.get("back_inside_ms") else \
                   " · not back inside the minute before within 30 min"
            lines.append(f"    {alerts.LABEL[m]} that minute: {f(r['first_open'])} → high {f(r['first_high'])} / low {f(r['first_low'])} "
                         f"→ closed {f(r['first_close'])} · biggest 1-min range {f(float(r['max_1m_range_pts']))} "
                         f"({float(r['range_x']):.0f}× the hour before"
                         + (f", volume {float(r['volume_x']):.0f}×" if r.get("volume_x") is not None else "") + ")")
            lines.append(f"    5 min before: {float(r['pre5_pts']):+.{dp}f} · 30 min after: {float(r['move_30m_pts']):+.{dp}f}{back}")
            if tr.stop is not None and tr.side:
                at = float(r["first_open"])
                dist = (at - tr.stop) if tr.side == "long" else (tr.stop - at)
                lines.append(f"    Your SL was {f(dist)} away when it came out")
                x = reactions.excursion(m, t)
                if x is not None:
                    hit, back = reactions.level_hit(x, tr.side, tr.stop)
                    if hit is None:
                        lines.append(f"    Price did not reach your SL {f(tr.stop)} within 30 min of the release")
                    else:
                        moved = x["down_1m"] if tr.side == "long" else x["up_1m"]
                        lines.append(f"    Price moved {f(moved)} against the {tr.side} in the release minute; "
                                     f"it reached your SL {f(tr.stop)} at {catalog.ist(t + hit * MIN)}"
                                     + (f" and closed back past it at {catalog.ist(t + back * MIN)}" if back is not None
                                        else " and did not close back past it within 30 min"))
                if exc is not None and dist > 0:
                    past = impact.excursions(e["type"], m, exc, before_ms=t)  # only releases before this one
                    lines.append("    Before it: " + impact.stop_line(impact.stop_risk(past, dist), m, "your SL", tr.side))
        st = (stats or {}).get((e["type"], m))
        if st and st.get("n"):
            lines.append("    " + alerts._stat_line(e["name"], m, st))
        w = [x for x in (warned or []) if x.get("event_key") == key]
        lines.append("    Warnings sent: " + (", ".join(f"{x['stage']} at {catalog.ist(int(x['sent_ms']))}" for x in w) if w else "none"))
    return "\n".join(lines)
