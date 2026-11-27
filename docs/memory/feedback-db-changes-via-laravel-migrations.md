---
name: feedback-db-changes-via-laravel-migrations
description: "Every DB change must be tracked — Laravel tables via Laravel migrations, Sentinel tables via numbered database/sentinel/ddl files (own ledger); one command builds both; never raw DDL by hand"
metadata:
  node_type: memory
  type: feedback
  originSessionId: fe9355c6-fe38-4a74-9f47-b6f93dbabc4d
  modified: 2026-11-09T02:47:45.101Z
---

The owner set this rule on 2026-11-09 and refined it the same day. **Every schema change is tracked and reproducible with one simple command. There is no export/import of the schema.**

- **Laravel / journal tables** (strategy_executions etc.): a **Laravel migration** in `database/migrations/`, applied by `php artisan migrate`.
- **Sentinel tables** (`sentinel_*`): a new numbered file in `database/sentinel/ddl/NNNN_*.sql`, applied by `database/sentinel/sentinel_db.php migrate` and tracked in `sentinel_schema_migrations` with checksums.
  - That tool also handles the append-only triggers, the runtime users and grants, and check/verify/backup.
  - The owner agreed **not** to convert it to Laravel migrations.
- **New server:** the single command `php artisan tradegenome:db-setup` runs both in order.

**Why:**
- Sentinel and Laravel share one MySQL database.
- The owner wants a new machine (office, the T40 server) to get the whole schema from one command, without export/import.

**How to apply:**
- Never run `CREATE TABLE` / `ALTER TABLE` by hand or from Python runtime code.
- Never edit an applied DDL file: its checksum is checked. Add a new numbered file instead.

Related: [[news-risk-engine]], [[t40-server]].
