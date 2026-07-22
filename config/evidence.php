<?php

return [
    /*
     | Where signature telemetry goes during live sessions. Calibration is impossible without it —
     | an expiry session that passes unlogged is simply spent. Never surfaced to the trader.
     */
    'log_channel' => env('EVIDENCE_LOG_CHANNEL', 'stack'),

    'log_signatures' => (bool) env('EVIDENCE_LOG_SIGNATURES', true),
];
