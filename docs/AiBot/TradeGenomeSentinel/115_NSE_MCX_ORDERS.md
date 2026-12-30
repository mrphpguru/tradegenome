# 115 · Orders on NSE and MCX: trades with several legs

**Status, 28 Dec 2026:** built and tested against a pretend exchange. One real test order each was sent to Kotak (28 Dec) and Fyers (29 Dec) and cancelled (§9), none for a strategy, **and none can be:**
several things in §5 are still missing, and one missing thing stops every order. The rule and the whole picture are doc 114; this page is how the NSE / MCX part works.
Owner, 27 Dec 2026: "We will do end to end for nsc and mcx we will do kotack api first then fyers and dhan later."

## 0 · Taking over this work: the state on 29 Dec 2026
| | State |
|---|---|
| Done | Orders for Kotak and Fyers, trades with several legs, checks in ₹, dry run, One-click with PIN, the owner's page, holding overnight (§4) |
| **On** | The owner's NSE and MCX switches on `/admin/auto-trade`; the dry run of every NSE / MCX rule on paper (no orders) |
| **Off** | `KOTAK_ORDERS_ENABLED` and `FYERS_ORDERS_ENABLED` in the sidecars; every builder rule on One-click; Auto for all; Fyers' broker margin (owner's choice) |
| Tested with real money | One order at Kotak and one at Fyers, placed and cancelled (§9). Never seen at either: a fill, a refusal, a resting stop |
| Next | The five points below. Then the first real leg, smallest size, with the owner watching (§5) |
| First dry run on a market day | 28 Dec 09:40, NIFTY straddle: signal 138 s late, one leg's price 20.6% away, given up. Fixed: every leg's price is checked first (§4), and a clock start no longer waits for the stored minute (both live 28 Dec 14:26 IST) |
| Second market day | 29 Dec: NIFTY straddle seen 22 s after 09:40, opened, stopped and closed like the paper trade; the first call was bought back at 68.65, the paper stop was 59.05 (§2a). Natural gas version 5 seen after 15 s, skipped: 2 lots a leg. A dry run is no longer stopped by the lot limits, only a real order is |

**Missing before a real strategy trade:**
1. *Owner:* five more limits for each exchange on `/admin/auto-trade` (a trade, all open trades, number of trades, lots, safety stop); only the ₹2,500 day limit is stored.
2. *Owner:* what a strategy must pass on paper besides 30 trades, and his yes for the first real order.
3. *Builder:* a rule that starts on the clock must reach the leg trader without the 2 minutes' delay. **Done:** 15 and 22 s on 29 Dec.
4. *Builder:* the gate worked out in code (§5); today Sentinel refuses every rule because of it.
5. *Owner:* a fixed internet line. The registered address is the T40's of today; if it changes, orders are refused.

**Natural gas version 5 does not fit ₹2,500 on MCX:** 2 lots a leg plan to lose up to ₹8,410 (the stops at the exchange at 100%), 1 lot about half. It stays on paper unless he sets higher MCX limits; more than one lot also needs the freeze quantity.

**The Kotak sidecar still runs its code from before `a5306ea6`** (no "IPv4 only"; Fyers has it since 29 Dec). Harmless while Kotak orders are off. It must be restarted, on the
owner's yes, before any Kotak order: about 08:40 on a trading morning, before the 08:45 login; then check the session, a NIFTY and a crude quote.

Smaller: the rest of §8, and MCX futures are not yet closed ahead of their delivery-margin days (TODO 28 Dec).
Never send an order to try something out: each one needs the owner's yes to that exact order. His yes for Kotak and for Fyers are both used up.

## 1 · The parts
| Part | File |
|---|---|
| The owner's switches, broker, limits, One-click per rule | the Auto trade page `/admin/auto-trade` (doc 98), laid over the file by `broker/rules.owned()` |
| Fixed numbers (waits, tries, what a broker calls things, dry-run limits) | `config/live_orders.json` |
| The only code that sends to Kotak / to Fyers | `sidecar/orders.py` / `sidecar-fyers/orders.py`, the same doors (`/orders/place`, `/orders/cancel`, `/orders`, `/positions/net`, `/funds`) |
| A broker, the same calls for each | `bots/tradegenome_sentinel/broker/` (`sidecar.py`: Kotak and Fyers; `pretend.py` = the dry run; Dhan later) |
| What a rule on paper holds now | `auto/legs_feed.py`, written by `alerts/irpaper.py` each minute |
| Checks and size | `auto/legs_checks.py` |
| Which leg order goes out, and when | `auto/legs.py` |
| The job `sentinel@legs` | `auto/legs_run.py` (`show` lists the trades) |
| PIN | `auto/approve.py`, the same keypad and the same 3-wrong lock |

It is a job of its own beside `sentinel@auto` (R16): following an order for 45 seconds must never hold up a crypto trade.

## 2 · The paper trade is the brain
The live trade opens what the paper trade opened and closes what it closed, leg by leg: stops, targets, trails, "enter
again", time and money exits. There is no second copy of those rules, so what runs is what was tested (doc 101).
- **Dry run:** every NSE / MCX rule on paper gets one by itself, while the page's master switch is DRY or LIVE. Real contracts and real Kotak prices, a pretend exchange.
- **One-click:** the rule must be switched on at the Auto trade page › Strategies › Your builder rules. The offer lives 5 minutes; after the PIN every check runs again.

### 2a · The every-second check (owner 27 Dec 2026, "Yes build it"), paper only
The paper trade looks at stored prices about once a minute, as the backtest does. `sentinel@leg-watch` (`alerts/legwatch.py`) follows the
same trade beside it on live prices, so that 30 trades can show which way of checking earns more.

`legs_feed` (what is open) → Redis `md:want` (Fyers symbols) → `sidecar-fyers/ticks.py` on its one socket → `md:quote:<symbol>`,
`md:ticks:alive` → once a second a steadied price (the middle one of 3 seconds, `options/seconds.py`), kept in `storage/bot-sentinel/leg-seconds/`
→ `options/position.py` over `SecondsChain`: **the same evaluator, no second copy of a rule** → `strategy-paper-seconds/v<id>__<market>.json`.

- Shown on the version's page under Paper trading and as one more step on the trade's Telegram card. **The minute record stays the one that
  counts** (30 trades, the leg trader, the gate).
- No live price for 10 s: the stored prices go on. A minute without them during a trade is told once on the card.
- It opens at the minute trade's entry; only the closing differs. A trade with a future leg is not watched.
- Real trades still follow the minute record. Following the seconds is the owner's choice after the 30 trades.
- A trade open for days goes on from its kept state (`.kept.json` beside the rows); with the market shut it looks once a minute. `legs_feed`
  keeps every open trade however old, with the strikes of its opening, and a closed one for a day.
- Numbers: `config/option_rules.json › seconds`. Tests: `test_sentinel_leg_seconds.py`. Not yet seen: Fyers sending option legs in open market hours.

## 3 · How a trade moves
1. **Buys before sells, always:** the bought leg first on the way in, the sold leg first on the way out.
2. Limit orders only, at the other side's price plus a little (`protect_pct`), at most `slip_pct` from the paper price.
3. Not filled in 5 s: cancelled, read back, sent again for the rest. 3 tries, then **the whole trade is taken back**.
4. Each sold option leg gets a **stop resting at the exchange** at `safety_stop_pct` above its fill. This answers the open
   point of doc 114 §6. It is a day order, so it is put back each morning. If the exchange refuses it twice, the trade is closed.
5. Before a leg is bought back its stop is cancelled and read back, so both can never fill.

What the resting stop does not cover: a gap beyond its limit price, and the night. A bought leg needs none: its loss is what it cost.

## 4 · When something goes wrong (each has a test in `test_sentinel_legs.py` or `test_sentinel_legs_run.py`)
| Case | What happens |
|---|---|
| One leg refused, the other filled | the filled one is closed again |
| One leg's price has run away from the rule's | checked for every leg before the first order leaves, so nothing is opened and closed again (seen in the first dry run, 28 Dec) |
| Part of a leg filled | only the rest is sent |
| No clear answer from Kotak | looked up in the order book, **never sent again**; not there after 60 s = it never arrived |
| Crash in the middle | the record was saved before the order left; the next start goes on from it |
| The exchange's stop filled while we were away | that leg is over, the others follow the rule |
| You closed a leg in the Kotak app | that leg is over here too, its stop is taken away, nothing is sold twice |
| Positions lag a fresh fill | waits 20 s before it believes a leg is gone |
| A leg of an earlier day is missing from the positions in the morning | not loaded yet, or gone: nothing is sent for it, you are told, the other legs keep their stops; after 15 minutes it counts as closed |
| A leg closed while we were away | its price is the fill in today's order book; without one it is our guess, the worse one (a sold leg: its stop's limit), and the message says so |
| Exchange closed, holiday or NSE pre-open (09:00 to 09:15) | nothing is sent: `legs_checks.hours` = Laravel's trading calendar for today, else the usual hours. A stop also waits for a seller's price |
| The rule has not closed the trade and the expiry is here | the whole trade is closed 10 minutes before the close, NSE on the expiry day, MCX the trading day before (options become futures there); `venues.*.out_before_expiry` |
| The rule changes all its legs at once | the new legs open in the same trade and the old ones close, buys first |
| Exit refused | tried again every 30 s, and you are told |
| `/stop` | no new trade; an open one is left with its stops and you are told; a half-open one is still completed or taken back |
| Another machine holds the lease, or Kotak cannot be read | nothing is sent |
| The rule goes silent or is paused | no new trade; the open one keeps its stops and you are told |

## 5 · What must be true before the first real order
All of these are checked in code; one missing and nothing is sent.

| Need | Whose | Today |
|---|---|---|
| Limits in ₹, open trades, lots, safety stop (Auto trade page) | owner | only the day limit (₹2,500 for each exchange, seen 28 Dec); the other five are empty |
| Real orders on NSE / MCX (Auto trade page) | owner switches it himself, with his password | **on** for both (seen 28 Dec); alone it sends nothing |
| `KOTAK_ORDERS_ENABLED=true` in the sidecar's `.env` | owner's yes, on the T40 | off |
| A fixed internet address registered in Kotak Neo › Trade API | owner | **registered at Kotak 27 Dec 16:02 IST** (primary = the T40's IPv4 of today; not a fixed line: it changed once around 29 Nov, one change in 7 days). Only place / modify / cancel need it; reading works without. The login must come from the same address |
| The rule on One-click, paper gate passed | owner, and the gate | the switch opens at 30 paper trades; the rest of the gate is not worked out, so Sentinel still refuses |
| Kotak's order book words (`ordSt`, field names) seen on the real account | test order, 28 Dec 09:30 | **seen:** `open`, `cancelled`. A fill, a refusal and a resting stop are not seen yet. An unknown word counts as "still open" |
| MCX: does Kotak count units or lots | Kotak's own margin check, 27 Dec 2026 (no order sent) | **units**: crude with 1 = "please provide valid lotwise quantity (1009)", with 100 = accepted, margin ₹2,36,476 for one lot. Set in `config/live_orders.json`; a commodity whose list lot is not ours is still refused |
| Freeze quantity per order | exchange circular | not filled in: more than 1 lot is refused |

Then: the smallest size first, one NIFTY leg bought and sold again, with the owner watching.

**His limits (owner, 27 Dec 2026, 15:52 IST: "You do set for both 2500 max Nsc and mcx seperatly"):** for each exchange ₹2,500 a trade,
₹2,500 a day, ₹2,500 for all open trades. Not named by him, so the smallest: 1 open trade, 1 lot, safety stop 100%. **Stored so far: only the day limit.** He types the
rest on the page with his password, in force from the next 06:00 IST. A rule that plans to lose more, like a
NIFTY straddle with only 40% leg stops (about ₹4,500), is refused; versions 3 and 5 of his straddle have a ₹2,000 loss exit and fit. A rule's own ₹ loss exit must be below about ₹2,350.

**The Kotak login we already have is the one orders use** (owner's question, 27 Dec). Same sidecar, app and session as the prices;
Kotak checks the registered address only on place, modify and cancel, and on 22 Nov none was registered.

## 6 · Kotak facts (SDK 2.0.0, read on the T40, 27 Dec 2026)
- The SDK **returns** its errors (`{"Error": exception}`) instead of raising them: a lost connection looks like an answer. `orders._swallowed` handles it.
- Every value is text; validity is DAY or IOC; the MCX segment is `mcx_fo`.
- The list's tick size is in paise (5.0 = ₹0.05). There is no freeze quantity in it.
- A quote call of exactly 50 symbols is refused: ask at most 40 (`options/kotak_chain.BATCH`).
- Up to 10 orders a second; the sidecar sends at most 5 calls a second in all.
- Fixed address: two allowed, one change in 7 days, IPv4 ([Kotak](https://www.kotakneo.com/platform/kotak-neo-trade-api/static-ip-details/)).

## 7 · Fyers (built 27 Dec 2026, switched off)
- **The T40 uses his Trading app since 29 Dec 08:39 IST** (App ID ends in `-200`); it gives the prices, chains and live ticks too. The old data app could not place orders (checked 27 Dec): Fyers allows order placement only from its
  one Trading app per user, activated on the API Dashboard with a primary static IP; its App ID ends in `-200`, and it reads data too
  ([app types](https://fyers.in/api-docs/v3/getting-started/create-an-app/individual-app/), [activation](https://support.fyers.in/portal/en/kb/articles/how-do-i-activate-the-new-app-for-api-trading-after-april-1-2026)).
  The IP can change once in 7 days. The new ID and secret replace the data app's in the app `.env`; give it the same redirect URL (the TOTP login sends it).
- The plan allows 5 calls a second for the whole account (seen 27 Dec): Sentinel asks for prices at most twice a second and repeats a call refused for speed.
- Same path, same checks. The Auto trade page names the broker for new trades; an open trade stays where it was opened.
- Its own switch: `FYERS_ORDERS_ENABLED=true` in the app's `.env`. It also needs the fixed internet address (doc 114 §6).
- MCX is counted in lots there (its own contract list says 1 lot). Status numbers and field names are from
  [Fyers' order book page](https://fyers.in/api-docs/v3/api/trading/order-book/get-orders/); seen on the real account 29 Dec: 6 = open, 1 = cancelled. A fill (2) and a refusal (5) not yet.
- Fyers returns each order's tag, so an order without an answer is found by its tag. Its code -99 means "not known", never "no".

## 8 · Not built yet
The gate worked out · Dhan · one risk total together with crypto · RSI 52/32
(it has its own paper runner, not the feed of §2) · a check of real fills against the broker's contract note.

## 9 · The first real test order (owner's yes, 27 Dec 2026 16:15 IST, for ONE order on Monday 28 Dec at 09:30)
`python -m bots.tradegenome_sentinel.broker.try_order` shows the order; `--send 2026-12-28` sends it. One lot of a NIFTY call whose
whole premium is at most ₹500, a buy limit at half the best bid so it rests; read back, cancelled, read back. Once per broker ever
(record: `storage` › legs/try_order/kotak.json). It never sells: if it fills, tell the owner. The page switches, limits and the
30-trade gate are neither used nor changed. Its `words` are Kotak's real status words: check them against `sidecar/orders.py state()`.

Steps on the T40: before 09:00 put `KOTAK_ORDERS_ENABLED=true` in `sidecar/.env` and restart the Kotak sidecar (login must answer) →
09:25 show it → 09:30 send it → take the line out again and restart the sidecar, whatever the result → `php artisan kotak:connect` (a restart drops the login) → prices running again.

**Result, Kotak, 28 Dec 2026: PASSED.** NIFTY26DEC25600CE, 65 at 3.80 (bid 7.6, ask 7.65): placed 09:30:00, `open`, cancel accepted, `cancelled`, 8 seconds in all, nothing bought. Switched off again 09:30:21.

**Fyers done 29 Dec 2026 09:30 IST: PASSED** (new app ID live from 08:39; buy 65 NIFTY2710526150CE at 3.3, open → cancelled, nothing bought; the Fyers session survives a sidecar restart). **Done 28 Dec 2026 09:30 IST: PASSED** (buy 65 NIFTY26DEC25600CE at 3.8, open → cancelled, nothing bought). A sidecar restart drops the Kotak session: run `php artisan kotak:connect` right after it.

**The same test for Fyers** (owner, 27 Dec 2026 16:22 IST: "make ready for fyers too"): `--broker fyers`, same order, cap and rules, its own record file, so
one order per broker. Before it: his new Trading app's ID and secret in the app `.env` (§7), sidecar restarted, login and prices
checked, then `FYERS_ORDERS_ENABLED=true` for the test only. **It needs its own yes with a day:** the yes above was for Kotak.

**Steps for Fyers** (owner, 28 Dec 2026 09:34 IST: "Ok tomorow we will do fyers testing" = Tue 29 Dec):
1. *Evening before, after 15:30 (nothing on NSE then needs Fyers):* he puts the Trading app's ID and secret in the app `.env` himself. Then: restart
   `tradegenome-sidecar-fyers` → `php artisan fyers:connect` (forces a login with the new app) → `config:cache` → restart `tradegenome-fyers-ticks` (it keeps
   the app ID from its start) → check: session connected, a NIFTY quote, "connected, subscribed" in the ticks log, the preview `--broker fyers`.
2. *If the login fails* (a new app may want one approval in the browser): put the old app back the same evening and restart the same two:
   `sed -i -E '/^FYERS_(API_ID|API_SECRET|REDIRECT_URL)=/d; s/^#old (FYERS_)/\1/' .env`. Never print those lines.
3. *Test day:* 08:50 (after the 08:40 login) `FYERS_ORDERS_ENABLED=true` in the app `.env`, restart only the Fyers sidecar (its login stays) → 09:25 preview →
   09:30 `--broker fyers --send <day>`, once → take the line out, restart the sidecar, check a quote. The live ticks run in their own job and do not stop.
Done by 09:32, before the paper trades of 09:40 and 10:00. Both sidecars leave over IPv4 only: the registered address is the T40's IPv4.

**Result, Fyers, 29 Dec 2026: PASSED.** NSE:NIFTY2710526150CE, 65 at 3.30 (bid 6.6, ask 6.7) = ₹214: placed 09:30, status 6 (open), cancel accepted, status 1 (cancelled), 10 seconds
in all, nothing bought. Switched off again by 09:30:33, session and quotes fine, live ticks untouched. The switch to the new app took place the same morning at 08:39 on his
yes; no browser approval was needed. His yes for the order: 08:39 IST, "Yes, do the Fyers test today".
