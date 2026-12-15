"""Monthly check of the standard India charges (owner 15 Dec 2026: "Yes check monthly and update if any changes occur").

On the 1st of each month (timer tradegenome-charges-watch, 04:10 IST) this reads https://zerodha.com/charges/ (the
standard, owner 15 Dec 2026), takes the rates we use from its equity, F&O and commodity tables, and compares them with
the standard versions in force (options/charges.py). When a rate changed it adds a NEW dated version, keeping the old
ones, to storage/bot-sentinel/charges/auto_versions.json (data, read by charges.py beside config/option_charges.json:
no code change and no commit needed), checks it gives sane totals, and sends the owner one short Telegram note naming
old → new. When the page can't be read or parsed it changes nothing and says a manual check is needed. Nothing changed:
no message.

    python -m bots.tradegenome_sentinel.options.charges_watch [--dry]
"""
from __future__ import annotations

import html
import json
import re
import sys
import urllib.request
from datetime import datetime, timedelta, timezone
from pathlib import Path

from bots.tradegenome_sentinel.options import charges

URL = "https://zerodha.com/charges/"
IST = timezone(timedelta(hours=5, minutes=30))
FIELDS = ("exchange_txn_pct", "stt_sell_pct", "stt_buy_pct", "stamp_buy_pct", "sebi_pct", "gst_pct")


def fetch(url: str = URL, timeout: float = 30) -> str:
    req = urllib.request.Request(url, headers={"User-Agent": "Mozilla/5.0 (TradeGenome charges check)"})
    with urllib.request.urlopen(req, timeout=timeout) as r:
        return r.read().decode("utf-8", "replace")


def tables(page: str) -> list[dict[str, dict[str, str]]]:
    """Every table as {column title: {row title: cell text}}."""
    page = re.sub(r"<script.*?</script>|<style.*?</style>", "", page, flags=re.S)
    out = []
    for tb in re.findall(r"<table.*?</table>", page, flags=re.S):
        rows = [[" ".join(html.unescape(re.sub(r"<[^>]+>", " ", c)).split()) for c in re.findall(r"<t[hd].*?</t[hd]>", r, flags=re.S)]
                for r in re.findall(r"<tr.*?</tr>", tb, flags=re.S)]
        if len(rows) < 2 or len(rows[0]) < 2:
            continue
        cols = rows[0][1:]
        t = {c: {} for c in cols}
        for r in rows[1:]:
            for c, v in zip(cols, r[1:]):
                t[c][r[0]] = v
        out.append(t)
    return out


def _pct(text: str, label: str | None = None) -> float | None:
    """The first percentage in the text (after 'label:' when given); 'BSE: 0' (no %) reads as 0."""
    if label:
        m = re.search(rf"{label}:\s*([0-9.]+)\s*%?", text)
        return float(m.group(1)) if m else None
    m = re.search(r"([0-9.]+)\s*%", text)
    return float(m.group(1)) if m else None


def _crore(text: str) -> float | None:
    """'₹10 / crore' → the % of turnover (10 / 1e7 * 100)."""
    m = re.search(r"₹\s*([0-9.]+)\s*/\s*crore", text)
    return round(float(m.group(1)) / 1e5, 7) if m else None


def parse(page: str) -> dict[str, dict[str, float]]:
    """segment → the standard rates the page gives (only the fields we use)."""
    col: dict[str, dict[str, str]] = {}
    for t in tables(page):
        for k, v in t.items():
            col.setdefault(k, v)
    need = ("Equity delivery", "Equity intraday", "F&O - Futures", "F&O - Options", "Commodity futures", "Commodity options")
    missing = [k for k in need if k not in col]
    if missing:
        raise ValueError(f"columns not found: {', '.join(missing)}")

    def base(c: dict[str, str], ex: str) -> dict[str, float]:
        stt = c.get("STT/CTT", "")
        sell = re.search(r"([0-9.]+)\s*%\s*on (?:the )?sell side", stt)
        both = re.search(r"([0-9.]+)\s*%\s*on buy\s*&\s*sell", stt)
        out = {"exchange_txn_pct": _pct(c.get("Transaction charges", ""), ex),
               "stt_sell_pct": float((both or sell).group(1)) if (both or sell) else None,
               "stt_buy_pct": float(both.group(1)) if both else 0.0,
               "stamp_buy_pct": _pct(c.get("Stamp charges", "")),
               "sebi_pct": _crore(c.get("SEBI charges", "").split("Non-agri:")[-1]),
               "gst_pct": _pct(c.get("GST", ""))}
        if any(v is None for v in out.values()):
            raise ValueError(f"could not read every rate for {ex} in {c}")
        return out
    out = {}
    for ex in ("NSE", "BSE"):
        out[f"{ex.lower()}_equity_delivery"] = base(col["Equity delivery"], ex)
        out[f"{ex.lower()}_equity_intraday"] = base(col["Equity intraday"], ex)
        out[f"{ex.lower()}_index_future"] = base(col["F&O - Futures"], ex)
        out[f"{ex.lower()}_index_option"] = base(col["F&O - Options"], ex)
    out["mcx_future"] = base(col["Commodity futures"], "MCX")
    out["mcx_option"] = base(col["Commodity options"], "MCX")
    return out


def compare(found: dict[str, dict[str, float]]) -> list[tuple[str, str, float, float]]:
    """(segment, field, old, new) for every rate that differs from the standard version in force."""
    diffs = []
    for seg, rates in found.items():
        try:
            cur = charges.segment(seg)
        except KeyError:
            continue
        for f in FIELDS:
            old, new = float(cur.get(f, 0.0)), float(rates[f])
            if abs(old - new) > 1e-9:
                diffs.append((seg, f, old, new))
    return diffs


def apply(diffs, found, today: str, path: Path | None = None) -> list[str]:
    """A new dated version per changed segment (the old ones stay), written to the auto-versions data file."""
    path = path or charges.AUTO
    data = json.loads(path.read_text(encoding="utf-8")) if path.exists() else {"segments": {}}
    added = []
    for seg in sorted({d[0] for d in diffs}):
        cur = charges.segment(seg)
        v = {**{k: x for k, x in cur.items() if k not in ("id", "from", "source", "broker", "estimate")}, **found[seg],
             "id": f"{seg}-zerodha-auto-{today}", "from": today,
             "source": f"{URL} read {today} by the monthly charges check (options/charges_watch.py); changed: "
                       + ", ".join(f"{f} {o:g} → {n:g}" for s, f, o, n in diffs if s == seg)}
        data["segments"].setdefault(seg, []).append(v)
        added.append(v["id"])
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(".tmp")
    tmp.write_text(json.dumps(data, indent=2, ensure_ascii=False), encoding="utf-8")
    tmp.replace(path)
    return added


def sane() -> bool:
    """The totals still make sense after a change (a NIFTY future round trip between Rs 100 and Rs 5,000)."""
    t = charges.round_trip_pts("nse_index_future", 26000.0, 26000.0, 1, 65) * 65
    return 100 < t < 5000


def say(text: str) -> None:
    from bots.tradegenome_sentinel.alerts import notify
    notify.send("TradeGenome · charges check", text, "", ("telegram",))


def run(dry: bool = False, page: str | None = None, today: str | None = None, path: Path | None = None, tell=say) -> dict:
    today = today or datetime.now(IST).date().isoformat()
    try:
        found = parse(page if page is not None else fetch())
    except Exception as e:  # noqa: BLE001 - the page changed or was unreachable: nothing changes, a person looks
        if not dry:
            tell(f"Monthly charges check: could not read {URL} ({type(e).__name__}: {str(e)[:120]}). "
                 "Nothing was changed; a manual check is needed.")
        return {"ok": False, "why": str(e)[:300]}
    diffs = compare(found)
    if not diffs or dry:
        return {"ok": True, "changed": [list(d) for d in diffs], "applied": []}
    added = apply(diffs, found, today, path)
    if not sane():
        tell("Monthly charges check: Zerodha's page changed, but the new totals look wrong, so the change was kept aside "
             "and needs a manual check.")
        return {"ok": False, "why": "insane totals", "added": added}
    lines = [f"• {seg.replace('_', ' ')}: {f.replace('_pct', '').replace('_', ' ')} {o:g} % → {n:g} %" for seg, f, o, n in diffs]
    tell("Monthly charges check: Zerodha's published charges changed; tests now use the new rates from " + today
         + " (older trades keep the old ones).\n" + "\n".join(lines))
    return {"ok": True, "changed": [list(d) for d in diffs], "applied": added}


if __name__ == "__main__":
    print(json.dumps(run(dry="--dry" in sys.argv), ensure_ascii=False, indent=1))
