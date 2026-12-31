# task.md — the live hand-over (read first, update last)

**Last updated:** 29 Dec 2026. **What happened 24–28 Dec, for a new agent: [`RECENT_WORK.md`](RECENT_WORK.md).** Everyone works from this page, on several machines. **Start:** `git pull`, read this, then the
newest dated lines of `docs/TODO.md`, then check the feed (`php artisan market:health-json` in the T40 live checkout,
read-only; fix what is short). **With the work, same commit:** the owning doc or a memory file and a dated `docs/TODO.md` line
(compulsory, SC-1 R20; a push without them is stopped). Keep this page **short and true**: a finished item leaves it and
gets its line in `docs/PROGRESS.md`. Older text, word for word: `docs/archive/task_until_2026-12-27.md`.

## Active now
- **Builder = workshop, Sentinel = the job** (owner, 29 Dec): rule written, Sentinel doc 116. Its §5 (chart leg rows, Sentinel's own Story, Pause / Stop in Sentinel) is split: drawing 137 is approved (29 Dec, 15:50 IST) and item 116-1 (the chart) is BUILT on main 2026-12-29 16:19 IST, not live, waits for his yes to deploy; 116-2 to 116-8 wait for his yes one by one.
- **Two Claude accounts, two jobs** (owner, 29 Dec): mrphpguru = strategy builder and the only one that edits `strategies/ir_eval.py`; dev1 = doc 116, in its own git worktree. Rules: memory `two-accounts-split`.
- **116-2 Sentinel's own Story job LIVE 30 Dec 13:22 IST** (`sentinel@stories`, TODO 116-2).
- **Drawing 140: the phone Trading view is LIVE** since 31 Dec 17:54 IST (`395fd52c`). The phone Story is on a private copy since 18:25 IST (branch `claude/project-thread-uuzfp3`); Story and Analysis WAIT for the owner, no code on main before his yes: `mockups/140_trade_story_view/`.
- **116-3 phone clean-up LIVE 31 Dec about 15:00 IST** (`22a1bd18`; owner's picture 14:48). RSI 52/32 v0.2's money still needs his NIFTY chart restart; then check `/api/rsi5232/now`.
- **116-3 switch between open trades LIVE 31 Dec 13:53 IST** (`91df4481`, no restart). Next in doc 116: 116-4 Pause and Stop, a drawing first, only after the owner's yes.
- **116-1 leg rows LIVE 29 Dec 18:31 IST (2b3e728a)**; the charts show them after the owner's "Sentinel charts" press. Not live yet: 3446e1b7, 31b98acd, dea25e96 (see `RECENT_WORK.md` §1).
- **Waiting to go live** (29 Dec): what is on `main` but not on the T40, and what it needs, is listed in `RECENT_WORK.md` §1. It goes
  live before the chart work of doc 116 starts. (The 28 Dec afternoon deploy, natural gas version 5 on paper and the crude search are done.)
- **NSE and MCX live trading, end to end** (owner, 27 Dec: "finish one by one … kotack api first then fyers and dhan later"). Docs
  114 and 115; **taking over: doc 115 §0** (what is on, off, missing). Built, orders switched off at the brokers. Test orders passed:
  Kotak 28 Dec, Fyers 29 Dec. Clock starts are seen in 15 to 22 s (29 Dec). Next: the gate, his other five limits on the Auto trade page. **No real order without his yes.**
- **Docs compulsory** (owner, 27 Dec): SC-1 R20, `docs/docs_check.py`. Each clone needs once `git config core.hooksPath .githooks`.
- **Option strategies held for days or weeks** (owner, 28 Dec): paper follows a trade of any length, on NSE, MCX and crypto; Find a better version works on them.
  Natural gas mini version 5 on paper from Tue 29 Dec 10:00 IST; crude oil mini is built and searched next. Memory `mcx-option-selling`, SB-5 §4, doc 113 §1d / §1e.
- **On paper:** RSI 52/32 v0.1 and v0.2 (NIFTY), News bracket (gold, silver), Asia sweep FVG (gold). Judge at about 30 trades.
- **One-click on 8 crypto cells**, master switch DRY (▶ Place + PIN still sends a real order).

## Waiting for the owner
| What | Where |
|---|---|
| Mockup 130 "Why it loses" and two stricter search checks (enter one minute later, leave out thin-price days) | `AiBot/TradeGenomeSentinel/mockups/README.md`, TODO 27 Dec |
| Should the final exam judge by profit and worst fall, his rule for best, instead of profit only | TODO 27 Dec 20:45, `publiclab/search.py exam` |
| His look at the new Story of a multi-leg trade (mockup 131, built 27 Dec) | SB-5 §4 |
| What a strategy must pass on paper before One-click; the gate from One-click to Auto | doc 114 §7 |
| The other five limits for NSE and MCX; what a strategy must pass on paper; a fixed internet line | doc 115 §0, §9 |
| His look at what went live on 26 Dec: waiting screen, versions, Find a better version (only he presses Start) | SB-5 |
| Lens bot runs; did he replace its token, which was once pasted in a chat? If not: revoke in BotFather, new one in the T40 `.env` (`SENTINEL_LENS_TELEGRAM_TOKEN`), never through chat | doc 97, TODO AB16 |
| BANKNIFTY, FINNIFTY, MIDCPNIFTY day end at 15:14 | TODO 9 Dec |

## Next, in order (after his answers)
1. Prove builder paper: NIFTY straddle version 5 (since 28 Dec) and natural gas version 5 to closed trades, compared with their tests on the same days.
   A rule that starts on the clock was seen about 2 minutes late on NSE / MCX: fixed, live 28 Dec 14:26 IST; must be seen on a real signal before One-click (doc 115 §0).
2. The rest of doc 114 §9 and doc 115 §8. The test orders passed at Kotak (28 Dec) and Fyers (29 Dec) (doc 115 §9).
3. Mockup 130, once he says yes. Story player: rows for trades without legs (SB-5 §4).
4. Grade recipes reviewed about 9 Jan 2027 (doc 106 §6); first monthly charges check on 1 Jan 2027 (doc 104 §2).

## Parked by the owner (don't raise)
Fyers' broker margin (26 Dec: "Not now, use our estimate") · Fyers Prime history · updating the public site's code (24 Dec) ·
BTC / ETH charts until more RAM.

## Found on 27 Dec, still open
- CI on `main` has been red since before 27 Dec: code style in 6 files of `app/Domain/StrategyCompiler/Blocks`, then 256 static-analysis
  findings (TODO 27 Dec). The new `docs` job is separate, so its result can be seen.

## Backlog (detail in `docs/TODO.md`)
0c contracts as JSON Schema · 0e garbage clean · 0f engines PHP to Python (proven identical first) · 6g data growth · doc 96 W2
chart worker (tried on crude 11 Dec, rolled back on memory) · multi-chart / mockup 90 v2 · Kotak option-token reuse · NIFTY gate
report, then level and zone alerts · RSI 52/32 as a builder rule.

## Standing limits (always ask first)
Strategy-rule or alert-threshold changes · real-money or broker-order actions · restarting the charts · deleting data not proven
intact elsewhere · anything public · anything outside the plan. Schema changes only as Laravel migrations. Never run tests in the
live checkout. Run only the touched module's tests.
