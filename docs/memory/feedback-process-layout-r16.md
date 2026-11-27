---
name: feedback-process-layout-r16
description: RULE SC-1 R16 (owner 23 Nov 2026): industry process layout — one job per process, split by market; never mix jobs
metadata:
  type: feedback
---
Every running piece is exactly one job: feed handler (one per venue) · compute engine (one per market, later a pool ≈ cores) · one alerts job · thin pages/APIs · Laravel scheduler/queue for DB jobs. Jobs talk only via the Redis bus and MySQL in contract shapes. Moving work out of a process = shadow, proven identical, then switch market by market (doc 96).

**Why:** owner asked "what is industry standard" and decided "we will follow industry pattern … never mix up". Python = one core per process; one big worker can't use the T40's 4 cores and one crash/slow market would stop all.

**How to apply:** before adding anything, ask "which job?" and put it there; never add compute to a page, alerts or feed process. Rule text in docs/SYSTEM_CODING.md R16. Related: [[feedback-one-todo-list]], [[sentinel-owner-decisions]].
