# 60 · Your decisions on Sentinel's messages

Owner, 05-11-2026: reply on Telegram to say why a trade was left or what happened on a real one, save it against that
trade, and review the effect by week, month and quarter. Reason: a gold EMA5 sell was left because the SL looked too far
(25.43 points), and it reached its target (+24.61 points on paper). That decision had nowhere to be recorded.

## What the trader does

- **Buttons:** FVG after CHoCH, EMA5, EMA buy and Stage A setup messages show `Left` and `Took it`. Press again to change
  it: the newest counts.
- **Reply:** swipe-reply to any trade message and type. The bot confirms what it saved and on which trade.
- **`/review`:** this week, this month and this quarter on Telegram.
- **Page:** `/decisions` on the home server (8760), linked from Quick links.

## What gets saved

| Message replied to | Saved in |
|---|---|
| A setup or paper trade message | `storage/bot-sentinel/decisions/decisions.jsonl` |
| A message about your own open trade (`LONG` or `SHORT`, trade number) | That file, and the trade's journal notes (`POST /internal/sentinel/trades/{id}/note`) |

If the journal does not answer, the note stays in the file and the bot says it is not in the journal.

## Rules

- **The paper record never changes.** Decisions sit beside it. The paper trade still runs to its result.
- **Only the configured chat.** Anything from another chat is ignored without an answer.
- **Notes only.** The listener places no orders, changes no rule or setting, and writes only the note to the journal,
  keeping the entry's other fields.
- **Only the primary machine listens,** the same machine that sends Telegram, so there is one listener.
- **No guessing.** A reply that links to no trade is not saved, and the bot says so. A reply never sets left or took by
  reading the words; the bot asks with the buttons.
- **Messages sent before this existed** have no buttons. A reply still links to them by their text.

## The reviews

Each review counts setups, took, left and no decision, with won, lost and R for each group. Every setup is accounted
for: won, breakeven (0R), lost, still open, or ended with no trade (void, skipped, not filled, outside the session).

- **A setup counts only if it was asked:** its buttons reached Telegram, or you pressed Left or Took it. Setups recorded
  late, while paused or with Telegram off are not counted. A note on your own trade is listed on the page, not counted.
- **Effect of leaving** shows both sides: R missed on left winners, R avoided on left losers, and the net.
- **"Over N closed"** counts only trades with an R. Closed trades without one are named apart.
- **A review that fails to send** (Telegram down at 07:00) is retried on the next loop, not marked as sent.

- **R and USD are the rule's paper result after fees and slippage, not the trader's real fill.** "Took" therefore means
  "took it, and here is what the rule's trade did".
- **Effect of leaving:** the R the left trades made on paper. Plus is what was missed, minus is what was avoided.
- **Under 30 closed trades** every review says the sample is small. No verdict is given.
- **Sent by itself** at 07:00 IST: weekly on Monday, monthly on the 1st, quarterly on the 1st of Jan, Apr, Jul and Oct,
  only if that period had a setup. Periods are by IST date, by when the setup message went out.
- **Stage A setups and your own trades have no paper result here,** so they count as setups with no R. Stage A records
  have no target.

## Not done

- A real trade's own result is not joined to the setup it came from, because a setup and a real trade are not linked
  yet. The journal holds the real results.
- Reasons are free text and are listed, not grouped.
- Notes are text only.

## Code

`bots/tradegenome_sentinel/decisions/` (`core.py` record and reviews, `__main__.py` the listener, supervisor job
`decisions`), `alerts/__main__.py` `fire` (buttons, and the result stored on each result message), `home/static/decisions.html`,
`app/Http/Controllers/Internal/SentinelTradeController.php` `note`. Tests: `tests/test_sentinel_decisions.py`,
`tests/Feature/Domain/Execution/SentinelTradeTicketTest.php`.
