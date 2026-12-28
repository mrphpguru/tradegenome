---
name: mcx-option-selling
description: Natural gas mini and crude oil mini, sold options held for days or weeks (27 to 28 Dec 2026): versions, results, what they do not prove, what is next
metadata:
  type: project
---
**Natural gas mini, "sell ₹4 call and put to expiry"** (owner, 27 Dec 2026: "Sell 4 rs or near by call a put 2 lots hold before
expiry 1 day"). All versions share this name, also version 5, which sells ₹8 options: the list joins versions by name.

| Version | Draft / version id | What it is | Backtest 3 Aug to 24 Oct 2026 |
|---|---|---|---|
| 1, 2 | 75 / 74, 76 / 75 | ₹4, without and with leg stop, target, profit lock | first tries |
| 4 | 78 / 77 | leg target 90 %, enters again once, out 2 days before expiry | 3 trades, +7,027 (run 105) |
| **5** | **79 / 78** | the best find of Find a better version: ₹8, profit limit ₹2,000, leg target 50 %, stop 150 %, out 3 trading days before expiry | 10 trades, 9 won, +15,066 (run 106) |

- **Version 5 goes on paper, only version 5** (owner 28 Dec 07:12 IST: "We will go for version 5 best find by algo"). First start Tue 29 Dec 10:00 IST,
  January options (expiry 21 Jan 2027, last day 18 Jan). It may trade 3 or 4 times in one expiry, never two trades at once.
- **What it does not prove:** option prices are stored since June 2026 only, so all of this stands on about 3 expiries, and version 5 never sat the exam on
  hidden days. Its profit limit is a spike (₹3,000 instead of ₹2,000 falls below version 4), and a close relative lost 4,242 in the exam of search 6, where
  version 4 made +5,817. Paper decides.
- Worst fall: a backtest page counts closed trades only; the search counts open losses too (version 5: 2,843, version 4: 3,251). Don't compare the two.

**Crude oil mini, "sell call and put, held for days"** (owner 28 Dec 08:04 IST: "Let's build a strategy and optimize it"): 1 lot each near ₹200, out at ₹1,000 or
3 trading days before expiry, leg target 50 %, stop 150 %. The search may use its hidden days once. Results: newest `docs/TODO.md` lines.

**Tried and dropped:** the one-day straddles at the money: natural gas 55 trades −5,483, crude 55 trades +65; three searches on the natural gas one found nothing that earned.

**How to apply:** `trade_list[].exit_ms` is the latest end the rule allows; the real close is the last leg's `exit_ms`. Say how many expiries stand behind a number.
A search is started by the owner, or when he asks for it in words. See [[rule-drafts-list]], doc 113 §1d (search) and §1e (paper), SB-5 §4.

**Clock starts (28 Dec 2026):** a rule that needs no candle (`ir_eval.clock_only`: time-of-day start, no chart stop / target / exit) runs on
the option capture of the minute (`irpaper.on_the_clock`), so a 09:40 start is seen at about 09:40:30, not 09:42:20. Any chart condition → it waits for the candle.

**A result always rings (28 Dec 2026):** the first builder paper result (NIFTY v69, −₹2,143) was written but not sent ("late"): the card's age was counted from the
chart's own exit, still empty when the legs close first. It counts from the real close now (`irpaper._end`), and a result may come up to a day late.
