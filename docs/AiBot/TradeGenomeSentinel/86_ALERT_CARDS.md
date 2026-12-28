# 86 · Setup cards: the alert rule for every strategy with steps

Owner, 19 Nov 2026: "As 3 are steps of same trade … we must make rule of alert: if any strategy has multiple steps and
alerts, then alerts must club. This is a universal rule of alert." Choices: step 3 and the result ring, the same for
real setups, and delete cards that end without reaching step 3.

## 1 · The rule

| | |
|---|---|
| **One card per setup** | The first step sends a Telegram card. Each later step **edits** the card, which then shows its whole timeline and the newest step's full message. The step also goes as a **reply** under the card: Telegram quotes the card, and a tap on the quote opens it. |
| **Sound** | Steps before the setup is ready are **silent**: no sound, no pop-up, a one-line reply. The **ready** step and every step after it **ring**, with the full message in the reply. |
| **Pop-ups** (Web Push) | Only when a step rings. The card id is the notification tag, so a new step replaces the setup's earlier pop-up: one notification per setup on each device. |
| **Clean-up** | A card that ended before it was ever ready is **deleted from Telegram** once its IST day is over. The Alerts page keeps every step. A card still before ready with no new step for 6 h ends by itself, silently. |
| **Alerts page** | History shows one row per setup: its head, the newest step, its outcome and decision, and a fold-out with every step. Each step opens its candle. |
| **Replies and Left / Took** | A text reply to the card or to any step under it is saved on that setup (matched by Telegram message id). Left / Took sits on the card and on the ready step's reply. An edit keeps the ✓ already pressed. |

New strategies must follow it. Give each step a `card` dict (`alerts/cards.py`: id, head, step, ready / after /
end) when calling `fire()`; nothing else is needed.

## 2 · The steps per strategy

| Strategy | Card id | Silent | Ring |
|---|---|---|---|
| EMA5 | `ema5|side|return candle` | Forming · Not confirmed · ended | Setup ready · Void · Result |
| EMA5 near miss | `ema5_near|side|first gap` | Step 1 small gap · Step 2 return candle · Ended (not confirmed / no return candle) | Step 3 near miss · Result (recorded only; new: it used to have no message) |
| EMA buy 15M | `emabuy|long|return candle` | Forming | Setup ready · Skipped · Void · 1R reached · Result |
| FVG after CHoCH | `ngfvg|key` | — (its first message is the setup) | Setup · Place now · Report window pull · Place back · Filled · Cancel · No trade · Skipped · Result |
| EMA200 trendline F1 | `trend200|key` | No trade (the break never made a setup) | Setup ready · In the trade · +1R · +2R · +3R · Result |

Messages that are not strategy steps stay single messages:
- your own trade's levels;
- key levels;
- price alerts;
- account warnings;
- health and test alerts.

## 3 · Example (EMA5 near miss)

```
⚪ NOT A SETUP · GOLD · EMA5 near miss · SELL from 17:03
✓ 17:03  Step 1 of 3 · small gap
✓ 17:09  Step 2 of 3 · return candle
✓ 17:12  Step 3 of 3 · near miss (would be ready)
● 17:48  Result (recorded only)
────────
⚪ NOT A SETUP GOLD: EMA5 near miss Target reached at 17:48 …
```

## 4 · Code

| File | What |
|---|---|
| `alerts/cards.py` | the rule: `post` (record a step, deliver it), `render`, `ring`, `sweep` (expire, delete after the day), `find_by_message`; state in `alerts/<market>/cards.json` |
| `alerts/notify.py` | `telegram_post` (reply, silent), `telegram_edit`, `telegram_delete`; `push(tag=)` |
| `push/webpush.py` | `send_all(tag=)` (the service worker already replaced notifications with the same tag) |
| `alerts/__main__.py` | `fire(card=)`, `card_keyboard`; each strategy's steps (`ema5_card`, `near_card`, `emabuy_card`, `NGFVG_STEPS`, `TREND200_STEPS`); EMA5 "not confirmed"; near-miss ended and result messages; `cards.sweep` in every market pass |
| `alerts/ema5.py` | `near_view` also returns the near scan's status and its failed confirms; `near_result_text`, `near_ended_text`, `failed_text`, `card_head` |
| `alerts/board.py` | `group_cards`: one History row per setup |
| `decisions/` | `core.find_by_message`, `core.chosen` |
| tests | `test_sentinel_alert_cards.py`, plus the EMA5, EMA buy and silver loop tests |

## 5 · Everything about a strategy is in "What happened" and "All alerts" (owner 28 Dec 2026)

Older strategies and builder rules alike. One row per trade, its steps under it; Today shows them for option trades, All alerts for every card.

| What | Where it comes from |
|---|---|
| start, entry, every leg that closed or was entered again, result, the every-second check | the trade's own messages (`fired.jsonl`); `alerts/board.py` `_line` and `_said` read the result in rupees from them |
| put on paper, taken off (an open trade is followed to its own end, `irpaper.ending`) | `alerts/strategy_news.py stage_rows`, written by the alert loop from `strategy:stages`; list only, no Telegram |
| a strategy that can't be worked out for 5 minutes, and that it runs again | `trouble_rows`, list only, no Telegram |
| dry run and real orders | `order_steps`, read from `legs/` (builder rules) and `auto/` (crypto setups) as steps of the trade's own card |

The order logs are read from their end, then only what is new (`_tail`), so they can grow for years.

Watching and Live results take the builder rules and RSI 52/32 from the coach's list (`coach/trades.py`), MCX included. A new strategy needs nothing extra if it fires with `card=`.
