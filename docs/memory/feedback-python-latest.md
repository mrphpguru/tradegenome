---
name: feedback-python-latest
description: "Owner wants the latest Python everywhere and updated regularly; one version for all (Sentinel, sidecar, research), upgrade after tests pass"
metadata:
  node_type: memory
  type: feedback
  originSessionId: a0128058-9057-4a99-891d-2fae28175a96
  modified: 2026-11-11T09:56:38.379Z
---

The owner wants **one Python version for everything**: Sentinel, the Kotak sidecar and research. It should be **the latest release**, updated regularly whenever possible. Said 2026-11-11 during the T40 setup.

**Why:** the owner asked "why not we are using latest python" when I stayed on 3.14.10 although 3.15.2 was out.

**How to apply:**
- Patch updates (3.x.y): take them routinely.
- New minor version (3.15, 3.16…): first test it in a separate venv on the T40 and run the Sentinel tests. If they pass, switch the T40 and the home PC together.
- Never stay behind silently. If a package blocks an upgrade, say which one.
- Status 2026-11-11: 3.15.2 test run started on the T40 (`bots/.venv315`). Production was still on 3.14.10 on the T40 and 3.14.8 at home.

Related: [[t40-server]], [[feedback-tradegenome-whole-not-sentinel-alone]].

**Update 23 Nov 2026 (owner: "same in php and python must update to newest"):** PHP too. T40 now PHP 8.5.13 (8.6 waits for redis/igbinary packages); Python + uv patches every Sunday 03:45 IST (tradegenome-python-patches.timer); monthly routine (1st, 10:37 IST) tests a newer PHP / Python minor beside the old and switches on a weekend. Installing php*-cli silently switches the system `php` — set update-alternatives back before testing. Related: [[feedback-ubuntu-always-up-to-date]].
