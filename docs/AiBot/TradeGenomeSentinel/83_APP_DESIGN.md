# 83 · TradeGenome app design

> A chapter of the design system, `docs/DESIGN_SYSTEM.md` (DS-1, 20 Nov 2026), which ranks above this doc.

Approved by the owner on 19 Nov 2026 (mockup version 3: `mockups/83_app_design_mockup.html`). The rule for every page
of the one installable app; Sentinel and the journal follow it.

**Mockups:** [83](mockups/83_app_design_mockup.html) App look: Today, Alerts, Markets, Rules (built) · [136](mockups/136_markets_strategies/README.md) Markets with MCX and the Strategies page of one market (built 28 Dec 2026) · [134 v3](mockups/134_one_story/v3/README.md) the coach covers every strategy trade (his words, 28 Dec 15:11 IST: "First link builder strategy to coach so that conch guide us in home screen": Today is asked for; the chart and Story parts are built from the same drawing on our reading, his yes to them is still open). · [135](mockups/135_today_many/README.md) Today when many strategies run (built 28 Dec 2026). Owner's words: [mockup list](mockups/README.md).

## 1 · The idea

The app answers one question at a time, in the Decision Spine's order (**Day → Focus → Trust → Trigger → Self**,
`PRODUCT_PRINCIPLE_DECISION_SPINE.md`). Simplicity first: colour only where it carries meaning, one accent, few boxes.

- **Today** (the start page) opens with the coach's answer in one sentence, in the voice face:
  *"Today is a day to stand aside."* One plain line under it says why (the trader's own rule).
  **Every strategy trade (28 Dec 2026):** the coach also reads the trades that are not coach setups, from `coach/trades.py`: builder
  rules on paper or live (`stages.json` + `v{id}__{market}.json`, written by the alert loop), RSI 52/32 (`/api/rsi5232/now`) and the
  paper engines (news bracket, Asia box, Asia sweep FVG). An open trade is in the sentence, in Focus / Trust / Trigger and under its
  market: legs, distance to the strikes, rupees, what ends it, next check; a tap opens its story. Below it the month's total and the average beside the version's own backtest. A finished one stays for the day, a
  waiting rule says its next possible start (exchange calendar, `session_catalog`). MCX markets have a row without a chart. "Stand
  aside" still comes first. Builder and RSI 52/32 messages are category "setups" in `alerts/board.py`, so "What happened" shows them.
  **Everything that happens to a strategy is in both lists** (owner 28 Dec 2026 15:58 IST): see 86_ALERT_CARDS.md §5. Today lists all of the day: six rows, the rest under "n more today".
  **Nothing on Today grows with the number of strategies** (owner 28 Dec 2026 16:43 IST "Ok Build it", mockup 135): Open now shows 5
  (first what cannot run, is at 80 % of its loss limit or its stop, or has no new price for 10 minutes), Can start next 3, one row a
  market with counts and the day's rupees, its strategies behind a tap (6, then `/strategies?only=<market>`), quiet markets in one line
  from 7 markets. All / NSE / MCX / Crypto filters the lists, never the coach. The older strategies are in the same list
  (`coach/trades.py older()`, from `registry.json` + the alert loop's state), in rupees at their paper size (CoinDCX's USDT rate, read every 30 minutes).
  **On the charts (28 Dec 2026):** the same list (`/api/coach/trades` of the home service; a viewer only passes it on) gives a coach
  card per trade in Trading (legs, each in rupees, what ends it, its story), one line for open trades of other markets, and the
  trades under each name in the market list, MCX too. Drawn by `coach.js` (`COACH.trades`).
  **A page's file is live before the charts restart** (28 Dec 2026): `viewer/static/*` must also open with the answer of the older
  program. A field that may be missing gets a fallback, and the page says when it needs the restart; never a red script error.
- **Numbers of Markets and Strategies** (mockup 136): the rows are Today's own (`server.every_trade`); paper beside test comes from what the
  strategy-stats job wrote (`tracker.headline`, a few numbers kept) or the rule's own paper file (`trades.numbers`); NIFTY and MCX prices
  from the stored minutes (`home/prices.py`: previous close of the SAME contract, market hours only); tested versions from Laravel
  (`strategy:stages --tested`). All read in the background; Today, Markets and
  Strategies get the last answer at once (`server.LastAnswer`, under 15 minutes old) and ask again when it says `fresh: false`. One verdict for all, `desk.verdict`.
- **A count is a link to what it counts** (owner 28 Dec 2026: "when click on 1 open must take me to see the startegey"): "1 open", "2 closed today",
  "8 waiting" open the Strategies page with exactly those (`&show=open|closed|ready|waiting`, chips above the list, `SHOW` in `markets.html`).
  A market's name, line and price open its chart; an MCX row says "Chart coming soon".
- **The Spine**: five beats in a line (vertical on a phone), each with a word, a short line and a state colour.
- **The genome**: every market carries five small bases, one per beat: green clear, amber wait, red the trader's rule
  says no, grey nothing yet. One glance across the markets shows where each stands.
- **Settings read as sentences** with the switches inside them; a strategy's rule numbers stay read only (a change is
  a new version, doc 81).

## 2 · Parts (`bots/tradegenome_sentinel/home/static/tg.css`, `tgshell.js`)

| Part | Use |
|---|---|
| Tokens | `--bg --s1 --s2 --s3 --rule --rule-2 --ink --ink-2 --ink-3 --accent --go --hold --stop`; dark default, light with the same names |
| Type | Geist (UI), Geist Mono (every number), Instrument Serif (the coach's sentence and day headings only) |
| Frame | `TG.shell()`: icon rail on desktop, bottom bar on a phone (≤ 760 px), title + tabs, theme switch remembered per device (`tg.theme`) |
| Words | descriptive only; the coach's vocabulary guard applies to Today and Alerts |
| Feedback | a toast where the change happened ("Saved · Pop-ups on every market"); no dialogs (delete is a second tap) |

## 3 · Where it is

| Page | Address in the app | State |
|---|---|---|
| Today | `/s/` | built 19 Nov (`today.html`, `home/today.py`, `/api/today`) |
| Alerts | `/s/alerts` | built 19 Nov: Watching · History · Settings |
| Markets | `/s/markets` | 28 Dec 2026 (mockup 136): NSE, MCX and Crypto, one row a market (price, small line, strategies and open money, buttons), then five links under More. `markets.html`, `home/desk.py`, `/api/desk` |
| Strategies of one market | `/s/strategies?market=<key>`, `market=all` | the same file and answer as Markets. Running (open, finished today, waiting; 8 + 5 rows, the rest behind a tap) with paper beside its own test and one verdict; Tested, not running folded. A row opens the strategy's own page (doc 49 §4), a chart's `/strategies` without an id leads here, the old table by date stays at `/strategies?grid=1` |
| Experiments and docs | `/s/research` | what the earlier Markets page listed (`research.html`), with its search |
| Rules | `/s/rules` | moved onto the design 19 Nov (switches, hairline tables, the Save bar above the bottom bar) |
| Charts | `/s/<market>/` | 19 Nov: the app palette and fonts, light theme (every page colour named with a light twin; `TH.c` for near-greys drawn on the chart), the rail on desktop, the bottom bar on a phone; the chart layout itself kept |
| Your decisions | `/s/decisions` | moved onto the design 19 Nov (Alerts in the bar; hairline tables) |
| Journal | `/` (Laravel) | 19 Nov: Geist fonts, dark by default with the same `tg.theme` switch (`public/css/tg-journal.css` swaps the Tailwind colour scales; deep panels keep their own colours), header link back to Sentinel from `config/app_map.json`, the journal's layout kept. The OI terminal stays its own dark screen |

## 4 · Rules for new pages

- Start from `TG.shell()` and `tg.css`; no page-local colours, fonts or controls.
- Addresses only through `AppLinks` (`config/app_map.json`), never a host or port (the owner's rule).
- Prices and every other number in Geist Mono; times in IST.
- A page must read correctly in dark and light, at phone width and on desktop, before it ships.
