---
name: standing-deploy-approval
description: "Owner 24 Dec 2026: tested T40 deploys and alerts restarts need no per-deploy yes; charts, strategy-trade changes, real orders, deletes and going public still do"
metadata:
  type: feedback
---
Owner, 24 Dec 2026 01:51 UTC, after many "deploy?" questions: "You have permission to deploye and alert too", then "Why ask every time".

**Rule:** a T40 deploy whose tests passed in the work copy (pull, npm build, view:clear, config:cache, migrations that only add, restarts of builder / public-lab / alerts) goes ahead without asking. Report the result after.

**Still ask first:** restarting chart viewers; anything that changes a live or paper strategy's trades (show the old-vs-new engine_diff first); real-money / broker orders; deleting data; publishing anything publicly; a step the T40 safety check blocks.

**How to apply:** test in ~/work/tradegenome, deploy the named commit (ff-merge), restart only the units that load the change, read each job's log, run the live click-through ([[feedback-builder-e2e-after-deploy]]), then post the result. Related: [[deploy-procedure]], [[standing-go-ahead-plan-2026-11-23]].
