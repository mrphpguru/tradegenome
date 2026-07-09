<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Derive the option.* fact graph on capture
    |--------------------------------------------------------------------------
    |
    | When true, each newly ingested OptionChainCapture is run through the same
    | canonical OptionStructurePipeline the backfill uses (Primary → Dynamics →
    | Archetype). Off by default so enabling live derivation is a deliberate,
    | reversible switch; historical data is filled by `option-structure:backfill`.
    | Fact derivation is error-isolated — it can never break capture ingestion.
    |
    */
    'derive_on_capture' => env('OPTION_STRUCTURE_DERIVE_ON_CAPTURE', false),
];
