---
name: feedback-design-system
description: RULE: docs/DESIGN_SYSTEM.md (DS-1) governs every screen in every project — industry standard, ten standards, definition of done
metadata:
  type: feedback
---

Owner, 20 Nov 2026: "It must be followed by every project. As our project grows we have to meet the industry standard: proper rules must be defined and followed." The rule is docs/DESIGN_SYSTEM.md. Its ten standards:
- S1 tokens from one source (design/tokens.json → tg.css + Tailwind);
- S2 layout by space, not device (doc 90);
- S3 shared components;
- S4 gallery /s/design;
- S5 one system for Sentinel + Laravel;
- S6 WCAG 2.2 AA;
- S7 visual tests at 400/1366/2560/3840;
- S8 performance budget;
- S9 interaction rules;
- S10 decisions recorded.

Build order is DS0–DS5, each approved by the owner. DS0 done 20 Nov: edit design/tokens.json → python3 design/build_tokens.py → (Laravel) npm run build (5 s, scans only code); test_design_tokens.py guards it. DS1 built 20 Nov: gallery /s/design, components block in tg.css (tg- classes, rem); approved 20 Nov (plain colours kept: simplicity explains the trade story). DS2 built 20 Nov: run `bots/.venv/bin/python design/check.py` in ~/sentinel/tradegenome before every UI commit (≈15 min all pages; --page X for one; --accept only to shrink the baseline); results on /s/design → Checks. Restart sentinel@home (sudo -n systemctl restart) after home/server.py changes. Doc 83 and doc 90 are its chapters; the phone is not exempt.

**Why:** the work kept being redone per screen or page; the owner wants rules that make growth (new screens, a 65 inch, new pages) need no redesign.
**How to apply:** before any UI work, read DESIGN_SYSTEM.md and meet its §10 definition of done. No raw colours or sizes in pages. Mockup first. Related: [[feedback-design-for-space-not-device]], [[app-design]], [[feedback-chart-big-candles]].

**7 Dec 2026, owner: "Keep a standard template throughout the site" and "keep UI/UX the same; be a professional coder, not doing one thing and ignoring others".** After the countdown chip wrapped the phone header on every market, the owner asked for one template everywhere. **How to apply:** every change to a shared surface (header, ribbon, footer line, settings) is checked on ALL markets (NIFTY, gold, silver, crude, natgas), live and replay, at 360 / 400 px and a laptop. An exchange may differ only where the market really differs (sessions, closed state). Run `node bots/tradegenome_sentinel/tests/e2e/story_journeys.cjs` (J8 = layout on every market) before reporting.

**Admin pages ARE on the tokens (corrected 13 Dec 2026):** `public/css/tg-journal.css` (DESIGN_SYSTEM F16, generated from
`design/tokens.json`, loaded by `components/tg/head`) remaps Tailwind's slate / gray / primary / emerald / rose steps
onto `--tg-*` tokens, so `text-slate-500`, `bg-primary-600` … in an admin view already render token colours in both
themes. Do not tell the owner the admin is "off the design system" because it uses slate/primary classes (a session
did, 13 Dec); DS3 for Laravel is only class-name tidying. New admin views: use those classes + the shared components.
