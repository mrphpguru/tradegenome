# Recent work: 24–28 Dec 2026, for the next agent

**Last updated:** 28 Dec 2026 11:45 IST. The owner asked for this page on 28 Dec: "update doc and git so that other agent can
understand what we did in few days". It summarises; the detail is in the dated lines of `docs/TODO.md` (24–28 Dec) and in
the docs named below. Correct this page when something below changes, especially after the 28 Dec afternoon deploy.

## 1 · What is live on the T40, and what is not yet
- **Live checkout `~/sentinel/tradegenome` is at `60aa1949`** (28 Dec 01:32 IST). Since 27 Dec it gained: Find a better version
  for option trades held for weeks (`3c16623b`), and its worst fall counting open losses (`60aa1949`).
- **Not on `main` yet: branch `claude/project-thread-uuzfp3`** (builder thread + live trading thread `c5968b51`). It comes
  to `main` and the T40 **after the NIFTY paper trade of 28 Dec has closed (about 14:25 IST)**, with its docs in the same merge:
  - paper that follows a trade of any length on NSE, MCX and crypto (an open trade is saved and stays in the legs feed until it closes);
  - every option leg shows strike, entry, exit, money and distance from the strike;
  - a strike picked by price skips strikes nobody quotes;
  - the leg trader's overnight fixes L1–L6;
  - from the live trading thread (branch `claude/project-thread-57ab2d`, merged into the same afternoon deploy): holding a
    trade overnight, orders over the registered IPv4 only, every leg's price checked before the first order, the Fyers test
    steps, and **doc 115 §0, the take-over page for NSE/MCX orders (state, on, off, missing): read it instead of this page's §3
    once it is on `main`**.
  The deploy restarts `sentinel@alerts`, `sentinel@leg-watch`, `sentinel@builder`, `sentinel@public-lab`.

## 2 · Strategies built in these days (builder, `/admin/system/strategy-builder`)
| Strategy | Versions (draft → version id) | Where it stands |
|---|---|---|
| NIFTY 50 straddle intraday (strategy 52) | v64 (1), v65 (2), v67 (3), v68 (4), **v69 = version 5** | v69 on paper for NIFTY since 27 Dec 20:27 IST. It failed its exam (+6,019 against version 3's +9,448). First paper trade opened 28 Dec 09:40. |
| Natural gas mini straddle (strategy 54) | v70, v72, v73 | Losing in tests (v73 run 100: 8 trades, −1,241). Not on paper. |
| Crude oil mini straddle (strategy 55) | v71 | Run 82: +65. Not on paper. |
| **Natural gas mini, sell call and put to expiry** (strategy 56) | v74 (draft 75), v75 (76), v76 (77), v77 = version 4 (78), **draft 79 = version 5, version id 78** | Version 5 = the best find of a search (profit limit ₹2,000, ₹8 options, out 3 days before expiry, leg target 50%). Backtest run 106: 10 trades, 9 won, +15,066, worst fall 1,985 (version 4, run 105: 3 trades, +7,027). **Goes on paper after the 28 Dec deploy; first trade Tue 29 Dec 10:00 on January options.** It never sat a hidden-days exam (those days were used once by search 6), so paper must prove it. All its results rest on about 3 expiries of stored option prices. Its name still says ₹4; the legs are ₹8. |
| Crude oil mini, sell call and put, held for days | not saved yet | Owner yes 28 Dec 09:31 ("Yes do"). After 14:25: save + backtest (`save_crude_days.php`), then one Find a better version search with its final exam (`search_crude_days.php`). Scripts in project files `mcx-straddle/`. |

Searches (`strategy_searches`): 3–5 on natural gas, no winner; **6** (owner pressed Start, version 77, 28 Dec 01:14 IST, old code):
no winner; its best try lost 4,242 in the exam against version 4's +5,817. Two trials outside the app (nothing recorded):
`/mnt/project-files/trial_result.json` (before the open-loss fix, do not use) and `trial2_*.json` (gave version 5).

## 3 · Broker and orders
- **Kotak test order PASSED on 28 Dec 09:30 IST** (doc 115 §9): buy 1 lot NIFTY26DEC25600CE at half the bid (₹247), open,
  cancelled, nothing bought. Record `storage/bot-sentinel/legs/try_order/kotak.json` (once per broker, ever).
  `KOTAK_ORDERS_ENABLED` is out of `sidecar/.env` again.
- **Fyers test order planned for Tue 29 Dec 09:30** (owner 28 Dec 09:34). First the owner puts his new Fyers Trading app ID
  and secret in the app `.env` **after 15:30 on 28 Dec** and says "saved"; then the sidecar and ticks are restarted and checked
  that evening. Steps: doc 115 §9.
- Real orders on NSE/MCX still need all of: page switches `fo_nse` / `fo_mcx` (on since 28 Dec 06:00), all six `fo_<venue>_<limit>`
  limits (only the two day-loss limits of ₹2,500 are set, so real orders are refused), One-click on the rule, the PIN, and the
  sidecar's own `*_ORDERS_ENABLED=true`. The dry-run leg trader runs for every rule on paper.
- Kotak facts learnt: a quote call takes at most 40 symbols; MCX quantity counts in units (crude qty 100 = 1 lot); tick size is
  stored in paise. Fyers Standard plan: 5 requests a second; the sidecar paces quotes at 2 a second.

## 4 · Known open points (the to-do lines themselves are in `docs/TODO.md`, the order in `docs/task.md`)
- A clock start is seen about 2 minutes late (NIFTY 28 Dec: signal 09:40, dry run 09:42:20, CE already moved 20%, the dry run
  gave up). To be fixed before One-click.
- Backtest pages count the worst fall from closed trades only (the search now counts open losses).
- Crypto funding is not charged on trades held for days.
- Waiting for the owner: mockup 130; judging the exam by profit and worst fall; what the gate beyond 30 paper trades must
  check; his other five limits per exchange; a fixed internet line (see `docs/task.md`).
- Later (live trading thread): RSI 52/32 into the leg trader, one risk total with crypto, Dhan, freeze quantities, delivery-margin
  days of MCX futures.
- **No strategy can send a real NSE or MCX order today**: the page switches are on, but both broker switches are off and other
  conditions are missing.
- In a backtest `trade_list`, a held option trade's `exit_ms` is the latest end the rule allows; the real close is the last
  leg's `exit_ms`.
- Kotak captured only the February natural gas chain on 28 Dec; January comes from SmartAPI (every minute).

## 5 · How the T40 is operated (lessons of these days)
- Deploys and restarts: memory `deploy-procedure`. Gate every `public-lab` restart on no search or test queued or running.
- Run every live-checkout step under umask 0022 (a `umask 077` shell made the build unreadable: pages lost their styles for
  7 minutes on 28 Dec). Changed routes need `php artisan route:cache`.
- Restarting the Kotak sidecar drops its session: run `php artisan kotak:connect` right after.
- The T40 safety check asks for the owner's own yes in the thread for live-folder changes and broker steps; another agent's
  report of his words is not enough.
- Result files stay out of git; they go to the project files.

## Read next
`docs/task.md` · `docs/strategy-builder/SB-5_BUILDER_TODAY.md` §4 · doc 113 §1d, §1e
(`AiBot/TradeGenomeSentinel/113_BACKTEST_QUEUE.md`) · doc 115 §2a, §9 (`AiBot/TradeGenomeSentinel/115_NSE_MCX_ORDERS.md`) ·
`docs/memory/rule-drafts-list.md` · `docs/memory/deploy-procedure.md` · the 24–28 Dec lines of `docs/TODO.md`.
