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

