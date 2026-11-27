---
name: feedback-never-test-in-live-checkout
description: RULE after the 23 Nov 2026 incident: never run php artisan test in the live checkout (~/sentinel/tradegenome); a cached config made tests wipe the T40 production MySQL
metadata:
  type: feedback
---
Never run `php artisan test` (or phpunit) in /home/sunanda/sentinel/tradegenome. Run tests only in the work copy (/home/sunanda/work/tradegenome, with APP_KEY env, no cached config).

**Why:** 23 Nov 2026 I ran `config:cache` then `artisan test` in the live checkout; a cached config ignores phpunit.xml, so RefreshDatabase reset the real MySQL (whole DB wiped; restored from the 03:34 IST nightly backup). tests/TestCase.php now refuses unless SQLite :memory: and no cached config — but never rely on the guard alone.

**How to apply:** live checkout = deploy + run services only. Before any destructive-capable command on the T40, check which database it will touch. Related: [[feedback-t40-data-never-deleted]].
