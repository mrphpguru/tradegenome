"""Mark Library: zones that price itself makes from its swings (owner 24 Dec 2026, the fifth price action piece), one calculator.

  sr_zone    a support or resistance zone: `touches` or more swing highs or lows inside a narrow band;
  equal_hl   equal highs or equal lows: two or more swings of one kind at almost one price, no close past them since;
  channel    two parallel lines, one over swing highs and one under swing lows, two or more touches each, no close outside;
  order_block    the last opposite candle before a strong move that closes past the last swing high or low (the charts' lq-0.5
             rule, facts/zones.py): at most OB_SEARCH_BARS before the leg's far end, the leg holding a qualified gap;
  supply_demand  a pause of 2 to 6 small candles, then a close move_atr x ATR away from it within 3 candles;
  fib        the pullback of the last move (Fibonacci): the part of it between two percentages given back, 0 % = its end.

rows = closed candles (t, open, high, low, close), oldest first. As the trend lines (marks/structure.py): a swing counts once the
candles after it have closed, a zone keeps the edges it was made with, and the answers for rows[:k] are the first answers for
rows. A broken zone waits for one comeback and is then used up."""
from __future__ import annotations

from bots.tradegenome_sentinel.marks.structure import RESISTANCE, SUPPORT, structure_events, swing_points

MOVE_KINDS = ("order_block", "supply_demand", "fib", "fvg")  # zones left behind by a strong move, not by swings: only the first comeback counts
KINDS = ("sr_zone", "equal_hl", "channel", *MOVE_KINDS)
PULLBACKS = {"38_50": (0.382, 0.5), "50_62": (0.5, 0.618), "62_79": (0.618, 0.786)}  # the percentages of the charts' drawing tool
MOVE_TARGETS = {"move_end": 0.0, "move_127": 0.272, "move_162": 0.618}  # how far past the move's end, as a part of the move
EVENTS = ("bounce", "retest", "sweep", "break")


def edge_at(edge: dict, i: int) -> tuple[float, float]:
    """(low, high) of a zone's band, or of one channel line (both the same), on candle i."""
    move = edge["slope"] * (i - edge["p"])
    return edge["low"] + move, edge["high"] + move


def zone_events(rows: list[tuple], kind: str, swing: int = 5, touches: int = 2, height_atr: float = 0.5, near_atr: float = 0.1,
                max_age: int = 192, retest_bars: int = 48, min_span: int = 0, min_width_atr: float = 2.0, move_atr: float = 2.0, part: str = "50_62", atr: list | None = None) -> dict:
    """{'zones': [...], 'events': [...], 'at': [one per candle]}.

    A zone: kind, edges [{side: SUPPORT (price is above it) | RESISTANCE, low, high, slope, p}], touches [(candle, price, 1 a high |
    -1 a low)], near, known (the candle whose close made it usable; it acts from the next one), end, ended ('broken' | 'old' | None).
    Events, each at the close of candle i, with the side to trade, the index of the zone and of its edge:
      break    a candle closes past the far side of the zone;
      retest   within retest_bars of that break price has left the zone, comes back to it and closes the trade's way; a close
               back through the zone first ends the wait;
      bounce   price had left the zone, comes back to it and closes away from it, without having gone past it;
      sweep    a false break: as a bounce, but a candle of that visit went past the zone's far side and no candle closed there.
    `price` = the zone's far edge seen from the trade (a buy: its low), for a stop; `since` = the first candle of the touch, or the
    break; `swing` = the far end of the move since then; `touches` = how many the zone had by then.
    at: 1 = the candle is at a zone or line under the market, -1 = at one over it, 0 = neither or both.
    An order block or supply / demand zone has no touches; it carries `from` and `to`, the candles that made it, and an order
    block `ref` and `ref_price`, the swing its move closed past, a pullback `move` (its start and end price). Only the last move
    has a pullback: a newer one, or a price past the move's end, ends it. It gives a bounce or a sweep, and counts for `at`, on price's
    first comeback only; a close past it and the comeback to that still count."""
    from bots.tradegenome_sentinel.marks import indicators
    if kind not in KINDS:
        raise ValueError(f"zone kind {kind!r}")
    op, hi, lo, cl = ([float(r[k]) for r in rows] for k in (1, 2, 3, 4))
    atr = indicators.atr(hi, lo, cl, 14) if atr is None else atr
    sh, sl = swing_points(hi, lo, swing, last=True)
    found, value = {1: set(sh), -1: set(sl)}, {1: hi, -1: lo}
    born = _order_blocks(rows, op, hi, lo, cl, atr, swing) if kind == "order_block" else _pauses(op, hi, lo, cl, atr, height_atr, move_atr) if kind == "supply_demand" \
        else _moves(rows, op, hi, lo, cl, atr, swing, move_atr, part, near_atr) if kind == "fib" else _gaps(hi, lo, atr, min_width_atr) if kind == "fvg" else {}
    points: list[tuple] = []  # the confirmed swings of the last max_age candles
    zones, on, events, at = [], [], [], []

    def close(z: dict, i: int, why: str) -> None:
        z["end"], z["ended"] = i, why
        on.remove(z)

    def event(what: str, side: int, i: int, z: dict, k: int, since: int) -> None:
        low, high = edge_at(z["edges"][k], i)
        events.append({"kind": what, "side": side, "i": i, "zone": z["id"], "edge": k, "price": low if side == 1 else high, "touches": len(z["touches"]),
                       "since": since, "swing": min(lo[since:i + 1]) if side == 1 else max(hi[since:i + 1])})

    def visit(z: dict, k: int, i: int, what: str | None, side: int) -> bool:
        """One candle at the edge that `side` trades away from; True when it closed the trade's way after a touch."""
        w, (low, high) = z["visits"][k], edge_at(z["edges"][k], i)
        near_edge, far = (high, low) if side == 1 else (low, high)
        end = lo[i] if side == 1 else hi[i]
        if (end - near_edge) * side <= z["near"]:
            if w["left"]:
                w["since"] = i if w["since"] is None else w["since"]
                w["last"], w["past"] = i, w["past"] or (end - far) * side < 0
        elif w["since"] is None or i - w["last"] >= 1 and (cl[i] - op[i]) * side <= 0:
            z["used"] |= w["since"] is not None and what is None and kind in MOVE_KINDS
            w.update(left=True, since=None, past=False)
        if z["used"] and what is None:
            return False
        if w["since"] is None or i - w["last"] > 1 or (cl[i] - near_edge) * side <= 0 or (cl[i] - op[i]) * side <= 0:
            return False
        event(what or ("sweep" if w["past"] else "bounce"), side, i, z, k, w["since"] if what is None else z["broken"])
        z["used"] |= what is None and kind in MOVE_KINDS
        w.update(left=(end - near_edge) * side > z["near"], since=None, past=False)
        return True

    for i in range(len(rows)):
        here = set()
        for z in list(on):
            if z["broken"] is not None:  # waits for the comeback to the broken edge, from its new side
                k, side = z["broken_edge"], z["broken_side"]
                low, high = edge_at(z["edges"][k], i)
                if (cl[i] - (low if side == 1 else high)) * side <= 0 or i - z["broken"] > retest_bars or visit(z, k, i, "retest", side):
                    close(z, i, "broken")
                continue
            if i - (z["touches"][-1][0] if z["touches"] else z["known"]) > max_age:
                close(z, i, "old")
                continue
            if kind == "fib" and ((hi[i] - z["move"][1]) if z["edges"][0]["side"] == SUPPORT else (z["move"][1] - lo[i])) > 0:
                close(z, i, "old")
                continue
            for k, e in enumerate(z["edges"]):
                side, (low, high) = -e["side"], edge_at(e, i)  # a support is traded up from, a resistance down
                if (cl[i] - (low if side == 1 else high)) * side < 0:
                    z.update(broken=i, broken_edge=k, broken_side=-side)
                    z["visits"][k] = {"left": False, "since": None, "past": False, "last": None}
                    event("break", -side, i, z, k, i)
                    break
                if not z["used"] and ((lo[i] - high) if side == 1 else (low - hi[i])) <= z["near"]:
                    here.add(side)
                visit(z, k, i, None, side)
        at.append(here.pop() if len(here) == 1 else 0)

        def keep(made: dict) -> None:
            z = {"id": len(zones), "kind": kind, "near": near_atr * atr[i], "known": i, "end": None, "ended": None, "broken": None, "used": False,
                 "visits": [{"left": False, "since": None, "past": False, "last": None} for _ in made["edges"]], **made}
            zones.append(z)
            on.append(z)

        for made in born.get(i, ()):
            new = made["edges"][0]
            for z in [z for z in on if kind == "fib" and z["broken"] is None]:
                close(z, i, "old")
            if not any(z["broken"] is None and not z["used"] and z["edges"][0]["side"] == new["side"] and _meet(z["edges"][0], new, i) for z in on):
                keep(made)
        if kind in MOVE_KINDS:
            continue
        p = i - swing
        points = [q for q in points if q[0] >= p - max_age]
        for sg in (1, -1):
            if p not in found[sg]:
                continue
            points.append((p, value[sg][p], sg))
            if atr[i] is None:
                continue
            joined = False
            for z in on:
                for e in z["edges"] if z["broken"] is None else ():
                    low, high = edge_at(e, p)
                    if low - z["near"] <= points[-1][1] <= high + z["near"] and (kind == "sr_zone" or sg == e["side"]):
                        z["touches"].append(points[-1])
                        joined = True
            if joined or (kind == "channel" and on):
                continue
            made = {"sr_zone": _band, "equal_hl": _equal, "channel": _channel}[kind](
                points, cl, i, atr[i], touches, {"height": height_atr, "near": near_atr, "span": min_span, "width": min_width_atr})
            if made is None or any(z["broken"] is None and any(_meet(a, b, i) for a in z["edges"] for b in made["edges"]) for z in on):
                continue
            keep(made)
    return {"zones": zones, "events": events, "at": at}


def _meet(a: dict, b: dict, i: int) -> bool:
    (l1, h1), (l2, h2) = edge_at(a, i), edge_at(b, i)
    return l1 <= h2 and l2 <= h1


def _edge(side: int, low: float, high: float, slope: float = 0.0, p: int = 0) -> dict:
    return {"side": side, "low": low, "high": high, "slope": slope, "p": p}


def _order_blocks(rows: list, op: list, hi: list, lo: list, cl: list, atr: list, swing: int) -> dict[int, list]:
    """{the candle whose close broke the swing: [order block]}: facts/zones.py's rule on this swing size."""
    from bots.tradegenome_sentinel.facts.zones import BODY_SHARE, DISPLACEMENT_ATR, FVG_MIN_ATR, OB_SEARCH_BARS

    def strong(k: int, sg: int) -> bool:  # a qualified gap around candle k; the ATR known when the candle before it opened
        a, span, body = atr[k - 2] if k >= 2 else None, hi[k] - lo[k], (cl[k] - op[k]) * sg
        gap = lo[k + 1] - hi[k - 1] if sg == 1 else lo[k - 1] - hi[k + 1]
        tiny = 1e-9 * abs(hi[k])  # prices are floats here and exact there: a body of exactly half the candle counts
        return a is not None and gap > tiny and gap >= float(FVG_MIN_ATR) * a - tiny and span >= float(DISPLACEMENT_ATR) * a - tiny and body > tiny and body >= float(BODY_SHARE) * span - tiny

    out, seen = {}, set()
    for e in structure_events(rows, swing, atr=atr)["events"]:
        if e["kind"] not in ("turn", "continue") or atr[e["i"]] is None:
            continue
        i, sg = e["i"], e["side"]
        far = min(range(e["ref"], i + 1), key=lambda k: ((lo[k] if sg == 1 else -hi[k]), -k))
        k = next((k for k in range(far, max(-1, far - OB_SEARCH_BARS - 1), -1) if (cl[k] - op[k]) * sg < 0), None)
        if k is None or (k, sg) in seen or not any(strong(m, sg) for m in range(far + 1, i)):
            continue
        seen.add((k, sg))
        out.setdefault(i, []).append({"edges": [_edge(SUPPORT if sg == 1 else RESISTANCE, lo[k], hi[k])], "touches": [], "from": k, "to": k, "ref": e["ref"], "ref_price": e["price"]})
    return out


def _gaps(hi: list, lo: list, atr: list, least: float) -> dict[int, list]:
    """{the third candle: [fair value gap]} (poi-1, owner 31 Dec 2026: "POI … OB FVG"): the gap between the first candle's high
    and the third one's low (a gap up, demand under the market) or the first one's low and the third one's high (a gap down,
    supply over it), at least `least` x ATR tall; the same gap as the builder's FVG step (ir_eval.b_fvg)."""
    out = {}
    for i in range(2, len(hi)):
        a = atr[i]
        if a is None:
            continue
        for sg, low, top in ((1, hi[i - 2], lo[i]), (-1, hi[i], lo[i - 2])):
            if top > low and top - low >= least * a:
                out.setdefault(i, []).append({"edges": [_edge(SUPPORT if sg == 1 else RESISTANCE, low, top)], "touches": [], "from": i - 2, "to": i})
    return out


def _pauses(op: list, hi: list, lo: list, cl: list, atr: list, height: float, move: float) -> dict[int, list]:
    """{the candle that closed far enough away: [supply or demand zone]}. The pause = 2 to 6 candles, together at most height x
    ATR tall, no body over half of that; the longest that fits. Price must not go against the move before it gets there."""
    out, after = {}, 0
    for i in range(3, len(cl)):
        for end in range(i - 3, i):
            a = atr[end] if end >= 0 else None
            for n in range(6, 1, -1) if a else ():
                k = end - n + 1
                if k < after:
                    continue
                top, low = max(hi[k:end + 1]), min(lo[k:end + 1])
                if top - low > height * a or any(abs(cl[q] - op[q]) > height * a / 2 for q in range(k, end + 1)):
                    continue
                sg = 1 if cl[i] - top >= move * a else -1 if low - cl[i] >= move * a else 0
                if sg and all(((lo[q] - low) if sg == 1 else (top - hi[q])) >= -0.1 * a for q in range(end + 1, i)):
                    out[i] = [{"edges": [_edge(SUPPORT if sg == 1 else RESISTANCE, low, top)], "touches": [], "from": k, "to": end}]
                    after = end + 1
                    break
            if i in out:
                break
    return out


def _moves(rows: list, op: list, hi: list, lo: list, cl: list, atr: list, swing: int, least: float, part: str, near_atr: float) -> dict[int, list]:
    """{the candle that confirms the end of a move: [its pullback zone]}. A move closed past the last swing; it runs from the far
    end before that close to the first confirmed swing from it on, at least `least` x ATR, with no close back past its start.
    Price can be back in the zone before that swing is confirmed: a comeback still going on counts, one already over does not."""
    shallow, deep = PULLBACKS[part]
    sh, sl = swing_points(hi, lo, swing, last=True)
    out = {}
    for e in structure_events(rows, swing, atr=atr)["events"]:
        i, sg = e["i"], e["side"]
        if e["kind"] not in ("turn", "continue") or atr[i] is None:
            continue
        start = min(range(e["ref"], i + 1), key=lambda k: ((lo[k] if sg == 1 else -hi[k]), -k))
        end = next((k for k in (sh if sg == 1 else sl) if k >= i), None)
        if end is None or end + swing >= len(cl):
            continue
        a, b = (lo[start], hi[end]) if sg == 1 else (hi[start], lo[end])
        if (b - a) * sg < least * atr[i] or any((cl[k] - a) * sg < 0 for k in range(start + 1, end + swing + 1)):
            continue
        low, high = sorted((b - shallow * (b - a), b - deep * (b - a)))
        near, far, close_by = (high, low, near_atr * atr[end + swing]) if sg == 1 else (low, high, near_atr * atr[end + swing])
        visit, over = {"left": True, "since": None, "past": False, "last": None}, False
        for k in range(end + 1, end + swing + 1):
            tip = lo[k] if sg == 1 else hi[k]
            if (tip - near) * sg <= close_by:
                visit.update(since=k if visit["since"] is None else visit["since"], last=k, past=visit["past"] or (tip - far) * sg < 0)
            turned = visit["since"] is not None and (cl[k] - near) * sg > 0 and (visit["last"] < k or (cl[k] - op[k]) * sg > 0)
            over |= turned or (cl[k] - far) * sg < 0
        if not over:
            out[end + swing] = [{"edges": [_edge(SUPPORT if sg == 1 else RESISTANCE, low, high)], "touches": [], "from": start, "to": end, "move": (a, b), "visits": [visit]}]
    return out


def _band(points: list, cl: list, i: int, atr: float, touches: int, st: dict) -> dict | None:
    """The band of at most height x ATR around the newest swing that holds the most swings (then the narrowest), the market outside it."""
    tall, new = st["height"] * atr, points[-1]
    near, best = sorted((q for q in points if abs(q[1] - new[1]) <= tall), key=lambda q: q[1]), None
    for base in near:
        got = [q for q in near if base[1] <= q[1] <= base[1] + tall]
        if new not in got or len(got) < touches or max(q[0] for q in got) - min(q[0] for q in got) < st["span"]:
            continue
        score = (len(got), base[1] - got[-1][1])
        if best is None or score > best[0]:
            best = score, got
    if best is None:
        return None
    low, high = best[1][0][1], best[1][-1][1]
    if low <= cl[i] <= high:
        return None
    return {"edges": [_edge(SUPPORT if cl[i] > high else RESISTANCE, low, high)], "touches": sorted(best[1])}


def _equal(points: list, cl: list, i: int, atr: float, touches: int, st: dict) -> dict | None:
    """The newest swing and earlier ones of its kind within near x ATR of it, with no close past them since the first."""
    new, sg = points[-1], points[-1][2]
    got = [new]
    for q in reversed(points[:-1]):
        prices = [x[1] for x in got] + [q[1]]
        if q[2] == sg and max(prices) - min(prices) <= st["near"] * atr:
            if any((cl[x] - (max(prices) if sg == 1 else min(prices))) * sg > 0 for x in range(q[0] + 1, i + 1)):
                break
            got.append(q)
    if len(got) < touches:
        return None
    return {"edges": [_edge(sg, min(q[1] for q in got), max(q[1] for q in got))], "touches": sorted(got)}


def _channel(points: list, cl: list, i: int, atr: float, touches: int, st: dict) -> dict | None:
    """The line through the newest swing and an earlier one of its kind, and its parallel on the outermost swings of the other
    kind: `touches` or more on each, at least width x ATR apart, no close outside; the one with the most touches, then the longest."""
    new, sg, unit, best = points[-1], points[-1][2], st["near"] * atr, None
    same, other = [q for q in points if q[2] == sg], [q for q in points if q[2] == -sg]
    for first in reversed(same[:-1]):
        if new[0] - first[0] < max(3, st["span"]):
            continue
        slope = (new[1] - first[1]) / (new[0] - first[0])
        off = {q: q[1] - (first[1] + slope * (q[0] - first[0])) for q in other if q[0] >= first[0] - (new[0] - first[0]) // 2}
        if len(off) < touches:
            continue
        wide = max(off.values(), key=lambda v: -v * sg)
        across = [q for q, v in off.items() if abs(v - wide) <= unit]
        along = [q for q in same if q[0] >= first[0] and abs(q[1] - (first[1] + slope * (q[0] - first[0]))) <= unit]
        start = min(q[0] for q in along + across)
        if -wide * sg < st["width"] * atr or len(across) < touches or len(along) < touches:
            continue
        if any((cl[x] - first[1] - slope * (x - first[0])) * sg > 0 or (cl[x] - first[1] - slope * (x - first[0]) - wide) * sg < 0 for x in range(start, i + 1)):
            continue
        score = (len(across) + len(along), -start)
        if best is None or score > best[0]:
            best = score, {"edges": sorted((_edge(sg, first[1], first[1], slope, first[0]), _edge(-sg, first[1] + wide, first[1] + wide, slope, first[0])), key=lambda e: e["side"]),
                           "touches": sorted(along + across)}
    return best and best[1]


def formed_within(zone: dict, times: list, tf_ms: int, lo: int, hi: int) -> bool:
    """zone-window-1 (owner 28 Dec 2026, videos 13 and 14: "the order blocks / FVGs formed in the pre-Asian range"): True when
    the candle whose close made the zone usable closed inside [lo, hi] (ms). One answer for every consumer: builder starts,
    charts, alerts."""
    t = times[zone["known"]] + tf_ms
    return lo <= t <= hi
