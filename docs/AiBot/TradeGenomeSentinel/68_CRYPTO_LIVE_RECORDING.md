# 68 · Bitcoin and ether — viewers, live recording, full history

Status: **built 10 Nov 2026** (owner: "collect BTC and ETH as we do gold", "create viewer for both as we have other
instrument", "back fill all the data"). Wired as silver and crude. Values are PROPOSED. No EMA5 / EMA buy / FVG rules on
them (those are rules tested on their own markets). No orders.

## What runs

| | Bitcoin | Ether |
|---|---|---|
| CoinDCX pair | B-BTC_USDT (tick 0.1) | B-ETH_USDT (tick 0.01) |
| Viewer (records live 1M) | `http://127.0.0.1:8776/` · supervisor `viewer-btc` | `:8778` · `viewer-eth` |
| Stage A tracker | `tracker-btc` → `instruments/btc/stagea_forward` | `tracker-eth` |
| Live 1M files | `storage/bot-sentinel/instruments/btc/live/1m/<UTC day>.jsonl` | `…/eth/live/1m/…` |
| Viewer cache (from 9 Jan 2026) | `instruments/btc/cache/btc_usdt_1m.json` (gate 10 Nov: 440,302 rows, 2 minutes missing) | `eth_usdt_1m.json` (440,305 rows, none missing) |
| Daily archive + MySQL | from **31 Dec 2020** (CoinDCX's first row) | from **31 Jul 2022** |

Also wired as the other markets: home page cards, price / zone alerts, Telegram buttons, `/price btc`, account sync
(journal strategies "CoinDCX Bitcoin" / "CoinDCX Ether", from 10 Nov), close / trail steps, feed watch.

## Profile (instrument/profile.py `_crypto`)

- Unit values = gold's × the ATR(5M) ratio (CoinDCX 1 Apr – 20 Oct 2026): BTC/XAU **27.88**, ETH/XAU **1.10**, on the
  tick. Alert distances the same way (BTC 27.9 / 55.8, ETH 1.10 / 2.20).
- Fee: CoinDCX's listed taker 0.059% per fill (maker 0.0236%), not yet confirmed by the owner.
- **24/7** (`always_open`): the live feed has no session window, so it is LIVE at the weekend and the feed watch alerts a
  stall at any hour. The chart's session bars still follow the metals' calendar (data/sessions is one calendar for all):
  weekend and daily-break minutes are recorded but not built into session bars. A crypto calendar is a separate step.
- `/price` reads the viewers' recordings; while one is more than 3 min behind it fetches CoinDCX itself.
