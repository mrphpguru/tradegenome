---
name: feedback-t40-data-never-deleted
description: "RULE: T40 data is never deleted without the owner's permission — but the owner wants no garbage: once data is PROVEN intact elsewhere, old copies/tables are to be deleted (via Laravel migrations)"
metadata:
  node_type: memory
  type: feedback
  originSessionId: 7644c9bc-a25e-52b0-9e59-426418090049
  modified: 2026-11-22T07:42:02.744Z
---

T40 data is never deleted without the owner's explicit permission — no row deletes, truncates, drops or archive-file removal on the T40 as a side effect, even for a repair. Back up first.

**But (owner, 22 Nov 2026): "I do not want garbage. Confirm we have all data intact, then delete the unnecessary tables."** So a superseded copy is NOT kept forever: once its data is proven intact in its new home (counts + checksums / identical answers), the old table or copy is deleted — tables via a Laravel migration (see [[feedback-db-changes-via-laravel-migrations]]), after a dependency check, keeping a final dump until the owner says. Report the proof and the deletion plan; the owner's standing decision covers it.

**Why:** 21 Nov a repair deleted the T40's own duplicate captures without asking; the owner made the T40 the one store of everything ([[t40-main-server-decision]]) and also wants no leftover garbage (SC-1 R12).

**How to apply:** server purge (nightly, 30/60 days) is allowed by the archive plan. Old copies queued for deletion after proof (22 Nov): /var/lib/mysql.hdd-2026-11-22 (after a week stable), sentinel_raw_candles etc. after P3, retired market_candles, empty tables of removed features — listed in docs/TODO.md.
