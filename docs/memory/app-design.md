---
name: app-design
description: Doc 83 app design approved 19 Nov 2026 (coach sentence, Spine, genome bars, settings as sentences); Today + Alerts built, Markets/Rules/charts next
metadata:
  type: project
---

Owner approved mockup v3 on 19 Nov 2026 after rejecting v1/v2 as not professional; asked for creativity, simplicity, no references. Built the same day (e232cd5b, 062f285e): shared home/static/tg.css + tgshell.js (rail desktop, bottom bar phone, dark default + light per device), Today at /s/ (home/today.py, /api/today), Alerts rebuilt at /s/alerts. Old home moved to /s/markets. Doc 83_APP_DESIGN.md is the rule for new pages.

**Why:** owner said the installed Windows app UI was "not upto professional"; wants one product feel.
**How to apply:** Markets + Rules moved 19 Nov (eae935f2), charts got palette, fonts, light theme (TH.c in app.js for on-chart near-greys) and the rail (d4a3835e). Your decisions + the journal (public/css/tg-journal.css swaps Tailwind scales in dark; resources/views/components/tg/head + header-links; OI terminal layout deliberately left out) done 19 Nov. Every page of the app is now on the design; owner rule 19 Nov: every journal page, signed out too (login/register/forgot), has a way back to Sentinel (guest layout "Back to Sentinel"), and / redirects to sign-in, not the Laravel stock page; any page accepts ?theme=light|dark (remembered). A viewer caches config/app_map.json (lru_cache): restart viewers after changing it. Always check dark + light, phone + desktop screenshots before shipping. Related: [[home-page]], [[feedback-no-hardcoded-hosts]], [[decision-coach-plan]].
