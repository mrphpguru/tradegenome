---
name: alert-cards-rule
description: RULE (owner 19 Nov 2026, doc 86): every strategy alert with steps = one Telegram card per setup, edited per step + reply; silent before ready, rings from ready; pop-up tag per setup; ended-before-ready cards deleted after the day
metadata:
  type: feedback
---

Owner 19 Nov 2026: "if any strategy has multiple steps and alerts then alerts must club. This is universal rule of
alert." Choices: step 3 and the result ring; the same for real setups; delete cards that end without reaching ready.

Built in ea462cda (alerts/cards.py; doc 86_ALERT_CARDS.md):
- `fire(card={id, head, step, ready, after, end})`;
- the card is edited at each step, and the step goes as a reply under it (silent one-line before ready, full and
  ringing from ready on);
- Web Push uses `tag` = card id;
- `cards.sweep` runs every pass;
- History shows one row per setup (board.group_cards);
- replies are found by message id (decisions core.find_by_message).

Tested live on the real bot with a TEST card (ids 1406–1408).

**Why:** the steps of one setup arrived as unrelated messages and the owner could not tell which belonged together.
**How to apply:** any new strategy or new step message must pass a `card` to fire(). Non-strategy alerts (own trade
levels, key levels, price alerts, account, health) stay single messages. Related: [[trade-decisions]], [[ema5-near-research]].

**9 Dec 2026 (owner):** the ready step is a SHORT card for every strategy and market (doc 106 §6): what + Grade ·
numbers · Take by · Why; long text kept as `detail`. A new strategy passes `brief=` at its ready fire. Buttons: ✅ Took
it / ✋ Skip (+ one-tap reason); ▶ Take it (PIN) records Took. Grades only from `config/setup_grades.json` per
strategy × market.
