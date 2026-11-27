---
name: sentinel-power-cut-2026-11-02
description: "2026-11-02 power cut recovery - what was hardened, and open owner items (expired CoinDCX key, Laragon Start All)"
metadata:
  node_type: memory
  type: project
  originSessionId: 53146504-999b-424e-8a65-817fb77718aa
  modified: 2026-11-03T17:38:16.055Z
---

Commit 3089188 (main, pushed 2026-11-02) holds the power-cut recovery plus all earlier uncommitted EMA5, EMA buy and strategy-library work. Behaviour table: docs/AiBot/TradeGenomeSentinel/11_LIVE_VIEWER.md "Power cuts and restarts".

Open owner items as of 2026-11-02:
- CoinDCX key: replaced on home 2026-11-02 and missed fills imported (journal #229-236). New keys must be bound to one IP; this one is bound to home's 49.37.0.59, so the office needs its own key or a support request. If home's IP changes, account sync fails until the key is redone. Date fix in account/sync.py date_chunks pushed to main as cf83dfb on 2026-11-03.
- Laragon runs at boot but MySQL only starts on Start All (11 min late on 2 Nov); owner was asked to enable auto start.

The supervisor MySQL hold ran for real on the 2026-11-03 restart: logged 23:03 IST, MySQL up 23:04, gold viewer started 23:04:53, no damage. Its alert has still not fired (only fires after the wait limit).

**Why:** the session that found these may be gone by the next outage.
**How to apply:** after any unclean shutdown read supervisor.log and damaged_lines / refilled_minutes in /api/live/status. Restart supervisor by stopping its powershell process then Start-ScheduledTask. Related: [[sentinel-owner-decisions]], [[ema5-status]], [[ema-buy-reverse-status]]

Handover to the office written 2026-11-02 (HANDOVER.md top section, home to office). EMA research now on exp/ema5-snapback at 1025899, no longer uncommitted in tg-ema5.

2026-11-11 power cut (down ~09:02–09:25 IST, Sentinel back 09:35, MySQL 09:37): everything recovered by itself, no candle gaps, except `decisions` crash-looped because `storage/bot-sentinel/decisions/listener.json` was zeroed (98 NUL bytes). The file is saved with a plain write_text (decisions/__main__.py ~line 277), not a temp file + replace. Fixed by restoring it from git HEAD after confirming that Telegram getUpdates had nothing pending past the saved offset. Atomic-write fix offered to owner, not done. After any power cut: scan recent storage/bot-sentinel files for NUL bytes.
