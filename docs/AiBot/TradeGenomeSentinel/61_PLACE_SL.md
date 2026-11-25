# 61 · Place SL with your PIN

Owner, 06-11-2026: "I placed stop market trade executed. I want our sentinel place sl order placed with my permission",
with a PIN, and: "mobile is slave, nothing can be done from here if stolen". This lifts the read-only rule of docs 36
and 38 for **one action only**: the SL of a position you opened yourself, after your PIN.

## What you see

1. You enter by hand on CoinDCX.
2. Within about 15 s the account sync sees the fill. If it matches a setup Sentinel sent, Telegram says:
   `🟢 LONG GOLD filled · Entry · Qty · SL by the rule · Risk` with `🛡 Place SL …` and `Not now`.
3. Tap Place SL. The message turns into a keypad. Type your 6-digit PIN (dots only, never the digits).
4. The 6th digit submits. Sentinel reads CoinDCX again, checks everything, places the SL, reads it back and replies.
   If anything is wrong it replies `⛔ NOT placed: why. Place your SL in the CoinDCX app now.`

## The security model: the machine is the master, the phone only approves

| From the phone (Telegram) | Only on the home machine |
|---|---|
| Approve the SL Sentinel proposed, with the PIN | Set the PIN |
| `Not now` | Switch off / dry / live |
| `/lock`: turns placing off | Unlock after 3 wrong PINs |

- **The phone cannot choose anything.** Price, position, side and size come from the machine. The phone can only say yes
  to that exact SL, or no.
- **The phone cannot turn it on.** No Telegram command and no web page turns placing on, unlocks it or changes the PIN.
- **The only possible order is the position's own SL**, stop market, through CoinDCX `create_tpsl`. It can only close that
  position. A plain stop order is never used, because CoinDCX has no "reduce only" and a left-over stop can open a
  new trade (doc 38). No take profit, no entry, no cancel, no withdrawal.
- **A separate trade key**, `COINDCX_TRADE_KEY` / `COINDCX_TRADE_SECRET` in the gitignored `.env`: create it with trade
  permission, **no withdrawal**, **bound to the home machine's IP**. The read-only key stays as it is.
- **PIN:** 6 digits, no repeated or running digits, stored only as a salted scrypt hash. Typed digits live in memory
  only. **3 wrong PINs:** placing turns off and locks until unlocked on the machine.
- **Lost or stolen phone:** a thief needs your phone unlocked, your Telegram open, a fresh proposal (10 minutes) and
  your PIN. Even then the only result is an SL on your own open position. Send `/lock` from any device, or switch off on
  the machine, and end the Telegram session from another device.

## The checks (all of them, on a fresh CoinDCX read at the moment of the PIN)

- Placing is on (dry or live) and not locked; the proposal is under 10 minutes old and not handled yet.
- The position is still open, on the same side, with **exactly** the proposed size.
- It has no SL yet, and no stop order is open on that market.
- The live price is not already past the SL, and the SL is within 5% of the price.
- At most 10 SLs a day.
- **Proposals only for:** a fill in the last 15 minutes that is the **only lot** of its position, with no SL, matching a
  setup Sentinel sent to Telegram (same side, sent up to 4 hours before, entry within 1R, rule SL on the right side).
  Two lots: no proposal (the position SL would close both).

Each proposal can be placed once: it is marked "placing" before the order goes out. A failed order is told, not retried.

## Switching it on (home machine)

```
bots\.venv\Scripts\python.exe -m bots.tradegenome_sentinel.protect set-pin
bots\.venv\Scripts\python.exe -m bots.tradegenome_sentinel.protect dry
bots\.venv\Scripts\python.exe -m bots.tradegenome_sentinel.protect live      (needs the trade key)
bots\.venv\Scripts\python.exe -m bots.tradegenome_sentinel.protect off | unlock | status
```

**Rollout:** OFF now → DRY for some days (everything happens, nothing is sent) → LIVE with the smallest size → normal.

## Records

`storage/bot-sentinel/logs/protect.json` (switch, PIN hash, proposals) and `protect_audit.jsonl` (every offer, wrong
PIN, refusal, dry pass, order and CoinDCX's reply). Both gitignored: account data.

## Code

`bots/tradegenome_sentinel/protect/`: `orders.py` (the one endpoint), `core.py` (PIN, switch, matching, checks),
`flow.py` (Telegram), `__main__.py` (machine controls). Run inside the `decisions` listener. Tests:
`tests/test_sentinel_protect.py`.

## SL + TP with one PIN (owner 25 Nov 2026: "we must get option SL TP both … easy and user friendly")

The fill card now shows the rule's target beside the SL, and offers both with one PIN:

```
🔴 SHORT GOLD ₹ INR filled
Entry 3552.31 · Qty 0.25

🛡 SL 3565.73 (EMA5 rule) · −13.42 pts ≈ −$3.36
🎯 TP 3525.47 (rule target) · +26.84 pts ≈ +$6.71 · 2.0R

Approve with your PIN by 06:47 IST. It acts only on this position.
[ 🛡 SL + 🎯 TP · one PIN ]
[ 🛡 SL only ] [ 🎯 Change TP ▸ ]
[ Not now ]
```

- **The TP** is the rule's own fixed target (`core.setups`: EMA5, EMA buy without trail, EMA200 trendline, FVG). A rule
  that trails shows "🎯 No fixed target (the rule trails)" with **Place SL** and **🎯 Add a TP ▸**.
- **Change TP ▸ / Add a TP ▸**: 1R · 1.5R · 2R · 3R from the real entry (R = entry to the rule's SL) and the rule's
  target, on the market's tick; picking one goes straight to the PIN. Only offered prices are accepted.
- **Order of placing:** the SL first, with every check it always had; then the TP (`orders.place_target`,
  take-profit market, the position's own target) on its own checks from the same fresh read: no TP already on the
  position or open as an order, at or past the price refused, more than 5% away refused. A refused or failed TP
  never undoes or blocks the SL; the reply says "⚠️ TP … NOT placed: <why>. Set it under /trades → 🎯 or in the
  CoinDCX app."
- Dry run checks both and sends nothing. The audit adds `tp placed` / `tp refused` / `tp failed`. The daily cap still
  counts SLs.
- Tests: `tests/test_sentinel_protect.py` (card, both, SL only, Change TP, refused / failed TP keeps the SL, no double
  TP, trailing rule, dry run).
