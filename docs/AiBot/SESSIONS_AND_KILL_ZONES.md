# Trading day, sessions and Kill Zones (display only)

Status: **built 2026-10-13** · code `bots/xau_screenshot/sessions.py` · never an input to the six rules

## Trading day (owner decision 2026-10-13)

"Today" starts at **05:30 IST = 00:00 UTC** everywhere in the coach: the Today's Timeline window, Candle Read, the
Early Watch log and the Market Map day line. 05:30 IST is where CoinDCX starts its daily candle and where the coach
already starts its 4H candles. It never moves with daylight saving, so every day is 96 fifteen-minute candles. A
candle before 05:30 belongs to the previous trading day (03:00 IST on 13 Oct is trading day 12 Oct).

## Sessions — selectable (Trading Rules → *Chart display*)

| Preset | Asia (Tokyo) | London | New York |
|---|---|---|---|
| **Standard forex hours** (default) | 09:00–18:00 Tokyo | 08:00–17:00 London | 08:00–17:00 New York |
| ICT session ranges | 20:00–00:00 New York | 02:00–05:00 New York | 07:00–10:00 New York |

## ICT Kill Zones (all four, New York time)

Asian 20:00–22:00 · London Open 02:00–05:00 · New York Open 07:00–10:00 · London Close 10:00–12:00.

Each window is defined in its own city's time and converted with the time-zone database, so the IST times change
automatically. London's clocks change on 25 Oct 2026 and New York's on 1 Nov 2026:

| | 13 Oct | 28 Oct (London changed) | 3 Nov (both changed) |
|---|---|---|---|
| London session | 12:30–21:30 | 13:30–22:30 | 13:30–22:30 |
| New York session | 17:30–02:30 | 17:30–02:30 | 18:30–03:30 |
| Asian / LO / NYO / LC Kill Zones | 05:30 · 11:30 · 16:30 · 19:30 | same | 06:30 · 12:30 · 17:30 · 20:30 |

## Where it shows

- **Market Map:**
  - sessions as a two-lane strip above the chart (Asia and New York share a lane, London has its own);
  - Kill Zones shaded behind the candles, with their label when wide enough;
  - a dashed line with the date at each 05:30 trading-day start;
  - the hover readout names the session and Kill Zone.
- **Candle Read:** for example "Session: Asia (Tokyo) · Asian Kill Zone (05:30–07:30 IST) · trading day 13 Oct".
- **Early Watch log:** every row records `trading_day`, `sessions` and `kill_zone`, for later analysis. The 13 Oct
  07:15 sweep was inside the Asian Kill Zone.

## Settings storage

The chart display settings live in `storage/bot-rules/display.json` (session hours, show sessions, show Kill
Zones). They are written atomically and saved at once from the Trading Rules window's *Chart display* tab, which
redraws the map. They are **not** part of any rule version or its hash, so v1.0 `4f12017437a9` and every result
pinned to it stay unchanged. A missing or broken file falls back to the defaults.

Tests: `tests/test_xau_sessions.py`, `tests/test_xau_map_axes.py`. `test_xau_timeline.py`'s synthetic history was
shifted 22 candles to keep its "first candles without a full window" case under the 05:30 day start.
