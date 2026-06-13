make influencer_calls future-proof.Add fields like:
id
influencer_id
instrument
direction

entry_zone

target
stop

timeframe

called_at

source_url

call_type
confidence_note

metadata_json

Even if:

call_type
confidence_note
metadata_json

are unused today.

Because later you'll have:

"Watch Nifty"

"Buy Nifty"

"Educational Example"

"Live Trade"

and you'll be glad the schema already supports it.

---

# Answer — DONE (shipped in V2, commit 2123d2d)

`influencer_calls` already carries every requested field (verified against the live table):

| Field | Type | Notes |
|---|---|---|
| id | bigint PK | |
| influencer_id | fk → influencers (cascade) | |
| instrument | varchar(32) | |
| direction | varchar(8) | cast → Direction enum (bull\|bear) |
| entry_zone | decimal(15,4) null | |
| target | decimal(15,4) null | |
| stop | decimal(15,4) null | drives R-vs-% metric basis later |
| timeframe | varchar(16) | |
| called_at | timestamp | |
| **source_url** | varchar(255) **NOT NULL** | required — every call cites its origin |
| **call_type** | varchar(24) default `trade` | cast → CallType enum |
| **confidence_note** | text null | unused today, ready |
| **metadata_json** | json null | unused today, ready |

`call_type` enum already covers the four future cases: **trade** (Buy/Sell), **watch** (Watch Nifty),
**educational** (Educational Example), **live_trade** (Live Trade). So the four examples fit with no
migration. Raw facts only — no outcome/score/regime/MFE/MAE columns (those derive later, never stored).
Tested in `InfluencerCallTest` (source_url required, enum casts, metadata round-trip, default call_type).

