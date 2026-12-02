---
name: feedback-ubuntu-only
description: "RULE (owner, 2 Dec 2026): the system is Ubuntu (T40); no Windows links — never add, edit or test against .cmd/.ps1/.bat; Linux scripts are the only truth"
metadata:
  type: feedback
---

Owner, 2 Dec 2026: "Windows link I do not want; now the system is Ubuntu, so it must follow that."

- Everything runs on the Ubuntu T40 (systemd, `ops/linux/`). Ubuntu scripts and Python are the only source of truth.
- Never add a Windows script, never edit one to keep it "in sync", and never make a test compare Linux against a
  Windows file. Shell scripts read lists from the registries (e.g. `python -m bots.tradegenome_sentinel.markets viewers`).
- DONE 2 Dec 2026 (owner: "drop all Windows"): the 9 Windows scripts were deleted (run_archive.cmd, run_viewer.cmd,
  start_library.ps1, start/stop_sentinel.ps1, backup_data.ps1, pull_db_backup.ps1, sync_office.ps1, db-pull.bat), the
  PowerShell-only test file removed, 5 tests now check the Ubuntu setup, the Windows desktop pop-up (notify.toast) and
  the page's "Windows" alert checkbox removed — REPLACED (owner: "I want pop-up on PC and phone, it helps when I sit in
  front of my desktop") by the per-market "Pop-up (PC + phone)" checkbox = the Web Push channel (`push` setting), which
  reaches the owner's Windows PC browser and Android phone from Ubuntu; the broker-import help now describes the systemd Kotak sidecar, and
  CLAUDE.md's local-development line says Ubuntu.

**Why:** the Windows home PC is no longer how the system runs; double upkeep wastes work and hides Linux-only truth.
**How to apply:** any ops/deploy change is Linux-only; if a test fails only because a Windows file differs, fix the test
to check the Linux script instead. Related: [[t40-server]], [[t40-main-server-decision]].
