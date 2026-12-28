# Mockups: every picture, what the owner said, and the doc it belongs to

**RULE (owner, 27 Dec 2026):** "every approved mockup must saved in doc and link with doc so other agent can easily access it."

1. Save the mockup **here**, in the repo, before showing it: `NNN_name/index.html` (or one `NNN_name_mockup.html`). A private link alone does not count.
2. Add a row below in the same commit, with its owning doc.
3. The owning doc links back to it (its "Mockups" line).
4. When the owner answers, write his words and the date here. Approved: re-save the version he approved. Built: change the status, and say what differs.
5. **Building from a mockup? Open it beside the live page and compare.** A page that drifts from its mockup is not done.
6. Option prices and other licensed data (`data.json`) never go in git; the page must still open without them.

`docs_check.py` stops a push when a mockup has no row here or its doc has no link back.

**Status:** BUILT = live or on main · PARTLY = part built, the rest is named · WAITS = the owner has not said yes, **do not build** · REJECTED = do not use.
Next number: **135**. "View" is the owner's private link, for the phone; it is the same page.

| # | Mockup | What it shows | Status | Owner's word | Belongs to | View |
|---|---|---|---|---|---|---|
| 134 | [`134_one_story/v3/`](134_one_story/v3/README.md) | v3: the coach covers every open strategy trade inside the real Sentinel pages: Today (sentence, five beats, market rows), chart (coach card, market sheet), Story (each leg and the total under the same chart). v1 / v2 (separate page, `134_one_story/index.html`) REJECTED 28 Dec 14:50 | **WAITS** | 28 Dec 14:50: "The design is totally diff from our current sentinel design"; 14:51: "Coach must take care every things . It's duty is to guide me"; 14:52: "from coach or market page I can switch"; 14:53: "Read coach page properly" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md), [RSI 52/32 104](../104_RSI_5232_NIFTY.md) | [open](https://claude.ai/artifact/S8JooavWpfpDBh3nUABgBi) |
| 133 | [`133_paper_live/`](133_paper_live/index.html) | Paper trades, live: every open paper trade in one place | **NOT TO BUILD as a screen** (28 Dec 13:13: goes on the Strategies page instead, under discussion) | 28 Dec, asked 12:44: "How and where we can see the paper test performance in live market" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/9oJjk329hWbn4H8G43oBnb) |
| 132 | [`132_auto_trade_nse_mcx/`](132_auto_trade_nse_mcx/index.html) | Auto trade page: NSE and MCX switches, broker, limits; One-click switch per builder rule | **BUILT** | 27 Dec 15:18 IST: "We have settings page for auto trade That must be used to controle everything's"; 15:38 IST on the screens: "Yes start" | [Auto trade panel 98](../98_AUTO_TRADE_CONTROL_PANEL.md) | pictures in the thread |
| 131 | [`131_multi_leg_story/`](131_multi_leg_story/index.html) | Story of a multi-leg trade, legs and money on one clock | **PARTLY** | 27 Dec 13:15 IST: "Clear but Can you explain How and where it will implement"; plan answered; 16:25 IST: "Ok I will go with your plan Now let's go back where we left on builder work" (he did not say "build it"). Built for option legs. Differs: strike label on the right. Left: rows for a trade without legs | [Story rule 102](../102_CHART_STORY_RULE.md) | [open](https://claude.ai/artifact/TYXmHPJHcg4FkDAtXmDnfo) |
| 130 | [`130_why_it_loses/`](130_why_it_loses/index.html) | Why a strategy loses: losses sorted by reason | **WAITS** | 27 Dec: shown, no answer yet | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/48nFQgeZ9AUn9atw6k9Ve5) |
| 129 | [`129_find_better_version/`](129_find_better_version/index.html) | Find a better version (search) | **BUILT** | 26 Dec: "Yes it seems ok … Build it", plus the tested dates | [Backtest queue 113 §1d](../113_BACKTEST_QUEUE.md) | [open](https://claude.ai/artifact/WrDFbrHhCMyZHoQU35F681) |
| 128 | [`128_strategy_versions/`](128_strategy_versions/index.html) | One strategy, all versions side by side | **BUILT** | 26 Dec: "Build it as shown" | [Backtest queue 113 §1d](../113_BACKTEST_QUEUE.md) | [open](https://claude.ai/artifact/EBzeGbMJdjD7xRm6nDbsXR) |
| 127 | [`127_waiting_and_list/`](127_waiting_and_list/index.html) | Waiting screen with our logo, calmer list | **BUILT** | 26 Dec: "Great implement it" | [Backtest queue 113 §1d](../113_BACKTEST_QUEUE.md) | [open](https://claude.ai/artifact/9sperLa2tteezQkQhsGA6p) |
| 126 | [`126_leg_exits/`](126_leg_exits/index.html) | Each leg on its own | **BUILT** | 26 Dec: "Correct I love it implement in nsc and mcx" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/4xduu8FEDL6rYXis8f6dBj) |
| 125 | [`125_strategy_details/`](125_strategy_details/index.html) | Strategy details page, tidied | **BUILT** | 26 Dec: "Looks good", then "Yes do" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/JsXvciz5g5R7kJc3PuGLdS) |
| 124 | [`124_archive_delete_strategy_mockup.html`](124_archive_delete_strategy_mockup.html) | Archive, restore, delete a strategy | **BUILT** | 26 Dec: "Build it as shown" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/6C55R1QEiQpDjbx1f3DBUH) |
| 123 | [`123_rule_drafts_list_mockup.html`](123_rule_drafts_list_mockup.html) | Ideas and rule drafts as a list | **BUILT** | 26 Dec: "Build it as shown" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/25eqpYJaj54jgyrMQ18EZc) |
| 122 v2 | [`122_v2/`](122_v2/index.html) | Crypto builder, one step at a time | **BUILT** | 23 Dec: "Ok build. Follow coding rules, use library" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/CHf8N1ne93KnYxZcGhrZPh) |
| 122 v1 | [`122_guided_builder_mockup.html`](122_guided_builder_mockup.html) | First guided builder | **REJECTED** | 23 Dec: "very bad and unprofessional … check what we have" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | file |
| 121 | [`121_mcx_trade_story_mockup.html`](121_mcx_trade_story_mockup.html) | Story of an MCX trade | **BUILT** | 24 Dec: "Do the mcx work my ans is yes" | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/QiEGDHYr5HPVFc82J2gay6) |
| 120 | [`120_trade_start_mockup.html`](120_trade_start_mockup.html) | When should the trade start? | **BUILT** | 21 Dec: "build and deployee"; All / Any then replaced by Buy if / Sell if | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | file |
| 119 legs | [`119_multi_leg_builder_mockup.html`](119_multi_leg_builder_mockup.html) | Multi-leg builder, chain and payoff | **BUILT** | 20 Dec: "let build it end to end"; step 2 then changed to one view per market | [Builder SB-5](../../../strategy-builder/SB-5_BUILDER_TODAY.md) | [open](https://claude.ai/artifact/B88eSwXRy7MC45cqtA3f56) |
| 119 factory | [`119_strategy_factory_mockup.html`](119_strategy_factory_mockup.html) | Strategy factory: video in, verdict out | **PARTLY** | 18 Dec: "Ok build now"; the inspector (screen 2) is not built | [Factory SB-4](../../../strategy-builder/SB-4_STRATEGY_FACTORY_PLAN.md) | [open](https://claude.ai/artifact/WVPioDWCB2zGtR3vNCJUiJ) |
| 118 | [`118_rule_picture_mockup.html`](118_rule_picture_mockup.html) | A rule as a picture, checks that fix themselves | **BUILT** | 17 Dec: "Ok great implement it" | [SB-3 §4g](../../../strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md) | [open](https://claude.ai/artifact/CVAFStqicyXkpmTV3unBkd) |
| 117 | [`117_strategy_builder_mockup.html`](117_strategy_builder_mockup.html) | The one strategy builder | **BUILT** | 14 Dec: "build skeleton, wait for review, we will go slow" | [SB-3 §4e](../../../strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md) | file |
| 116 | [`116_restart_charts_mockup.html`](116_restart_charts_mockup.html) | Restart the charts with one click | **BUILT** | 14 Dec: "Ok" | [Feed plan 17](../../../api-work/17_ZERO_LOSS_FEED_PLAN.md) | file |
| 115 | [`115_strategy_control_panel_mockup.html`](115_strategy_control_panel_mockup.html) | Control panel of one strategy: test, paper, live | **PARTLY** | 14 Dec: "Ok do let me see"; live, One-click and Auto are not built | [SB-3 §4c](../../../strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md) | file |
| 114 | [`114_rule_draft_approval_mockup.html`](114_rule_draft_approval_mockup.html) | Approve a rule draft | **BUILT** | 13 Dec: "Build as planned" | [SB-3](../../../strategy-builder/SB-3_FIRST_SLICE_TEST_QUEUE.md) | file |
| 113 | [`113_admin_shell_mockup.html`](113_admin_shell_mockup.html) | Menu and frame of every logged-in page | **BUILT** | 13 Dec: "Build as shown" | [Design system DS-1](../../../DESIGN_SYSTEM.md) | file |
| 111 | [`111_truth_lab_strategy_page_mockup.html`](111_truth_lab_strategy_page_mockup.html) | Truth Lab strategy page | **BUILT** | 11 Dec: "Build wave 1" | [Truth Lab 111](../111_STRATEGY_TRUTH_LAB_PLAN.md) | file |
| 108 | [`108_three_views_mockup.html`](108_three_views_mockup.html) | Analysis, Story, Trading switch | **PARTLY** | 10 Dec: only part C (the switch); no learning marks (A, B dropped) | [Story rule 102 §6](../102_CHART_STORY_RULE.md) | file |
| 104 | [`104_rsi5232_trade_story_mockup.html`](104_rsi5232_trade_story_mockup.html) | Story of an RSI 52/32 trade | **BUILT** | 6 Dec: "do end to end work" | [RSI 52/32 104](../104_RSI_5232_NIFTY.md) | file |
| 102 | [`102_chart_story_mockup.html`](102_chart_story_mockup.html) | Chart story, numbered marks | **BUILT** | 1 Dec: approved | [Story rule 102](../102_CHART_STORY_RULE.md) | file |
| 98 | [`98_auto_trade_panel_mockup.html`](98_auto_trade_panel_mockup.html) | Auto trade panel | **BUILT** | 26 Nov: "No need mockup. Build."; later screens differ | [Auto trade 98 §7](../98_AUTO_TRADE_CONTROL_PANEL.md) | file |
| 97 | [`97_ask_bot_mockup.html`](97_ask_bot_mockup.html) | Lens, the evening bot | **BUILT** | 24 Nov: "Yes"; runs on the T40 | [Ask bot 97](../97_ASK_BOT.md) | file |
| 95 | [`95_multichart_links_mockup.html`](95_multichart_links_mockup.html) | Several charts, linked | **BUILT** | 22 Nov | [Layout rule 90](../90_SCREEN_AND_LAYOUT_RULE.md) | file |
| 94 | [`94_account_extras_mockup.html`](94_account_extras_mockup.html) | Account extras | **BUILT** | 22 Nov | [Account ledger ACC-1](../../../ACC-1_ACCOUNT_LEDGER.md) | file |
| 93 | [`93_two_wallets_chart_mockup.html`](93_two_wallets_chart_mockup.html) | Two wallets on the chart | **BUILT** | 22 Nov | [Two wallets 65](../65_TWO_WALLETS.md) | file |
| 91 | [`91_phone_chart_sheet_mockup.html`](91_phone_chart_sheet_mockup.html) | Phone chart sheet | **BUILT** | 20 Nov: approved | [Design system DS-1](../../../DESIGN_SYSTEM.md) | file |
| 90 v2 | [`90_chart_desktop_mockup.html`](90_chart_desktop_mockup.html) | Desktop chart page | **PARTLY** | 20 Nov; open pieces are F36 to F44 in DS-1 §14 | [Layout rule 90](../90_SCREEN_AND_LAYOUT_RULE.md) | file |
| 83 | [`83_app_design_mockup.html`](83_app_design_mockup.html) | App look: Today, Alerts, Markets, Rules | **BUILT** | 19 Nov: approved | [App design 83](../83_APP_DESIGN.md) | file |
| 79 | [`79_coach_cockpit_mockup.html`](79_coach_cockpit_mockup.html) | Decision coach | **PARTLY** | 18 Nov; step C1 built | [Coach 79](../79_TRADING_VIEW_DECISION_COACH_PLAN.md) | file |
| 49 | [`49_strategy_page_compact_mockup.html`](49_strategy_page_compact_mockup.html) | Compact strategy page | **BUILT** | 6 Dec: "Ok" | [Tracking 49](../49_STRATEGY_TRACKING.md) | file |

130 and 131 need a `data.json` with real option prices, so in git they open without numbers; the private link has them.

Older, not part of this list: [`docs/mockups/oi-development.html`](../../../mockups/oi-development.html) (June).
