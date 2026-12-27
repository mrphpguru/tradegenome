# 65 · Two wallets: an INR and a USDT position on the same market

**Status:** live since 2026-11-09, 07:42 IST. Every Sentinel job that reads positions now keeps them apart by wallet.

**Mockups:** [93](mockups/93_two_wallets_chart_mockup.html) two wallets on the chart (built). Owner's words: [mockup list](mockups/README.md).

## Why
- The owner trades a 15-minute setup and a 5-minute setup at the same time, sometimes in opposite directions.
- Inside one CoinDCX wallet every order nets into the single position. A sell closes part of the buy. This was tested
  live on 07-11.
- **Live test, 09-11-2026, 07:16 IST.** Gold INR SELL 0.002 and gold USDT BUY 0.002 stayed **two separate positions**.
  Each had its own id, entry, SL and liquidation price.
- The USDT wallet needs USDT in the Futures wallet. On 09-11 the owner bought USDT with INR and transferred about 9.9 USDT.

## The rule for the owner
**One setup per wallet.** The INR wallet holds one position per market and the USDT wallet holds another. Orders inside
one wallet still merge into its position, and Sentinel shows them as lots A, B, C…

| What you do | What CoinDCX holds |
|---|---|
| INR buy, then INR buy again | one INR long, 2 lots |
| INR buy, then USDT sell | INR long **and** USDT short, independent |
| INR buy, then INR sell | the INR long is reduced or closed (netting) |

## How Sentinel handles it (`account/wallets.py`)
- **A "book"** is one wallet's position of one pair. The INR book keeps the plain pair as its key, so all older state
  still means INR. Other wallets use `pair@WALLET`, for example `B-XAU_USDT@USDT`.
- **account-sync**
  - Each wallet's fills make their own lots and journal trades, checked against that wallet's position size.
  - The state key is `xau` for INR and `xau@USDT` for USDT. The USDT book starts on 2026-11-09 (`WALLET_FROM`).
  - A wallet with no fills and no position makes no book.
- **/trades**
  - Every line starts with `₹ INR ·` or `$ USDT ·`, and shows `· lot B` when a wallet holds several lots.
  - When one wallet is long and the other short, a `↔` line says so.
  - The trail line belongs to its own wallet.
- **Buttons:** one row per open position, for example `✖ Close GOLD ₹ INR | 🛡 SL | 🎯 Target`. The callbacks are
  `cx|xau|USDT` and so on. A button sent before this change (`cx|xau`) means INR.
- **Close / SL / Target / Book 50%**
  - Each offer carries its wallet.
  - Every check after the PIN reads that wallet's position and orders only.
  - A position that isn't open in that wallet is refused.
- **Trail**
  - Each trail stores its wallet, and `active()` is keyed by book. A trail on the USDT position never ends or moves the
    INR one's.
  - A trail armed before this change follows INR.
- **Place SL (doc 61):** proposals are made per wallet. The check looks only at that wallet's SL and stop orders.
- **News warnings and alerts:** these use every wallet's lots.

## Not changed
- **The viewer chart page** still draws one position per market: the INR one, or the only one open. The portfolio list
  and the lots on the account page show both.
- **No new order types.** Same PIN, switches, expiry and read-backs as docs 61, 63 and 64.

## Tests
- `tests/test_sentinel_wallets.py` has 10 tests: books and lookups, per-wallet fills / size / TP-SL, `/trades` text,
  buttons, Close on USDT only, an old button meaning INR, a missing wallet, USDT SL labels, a trail per wallet, and
  Place SL per wallet.
- All 245 tests of the related modules pass.
- The dry-run on the live account reconciled both books: INR −0.002 from 391 orders, USDT +0.002 from 1 order.
