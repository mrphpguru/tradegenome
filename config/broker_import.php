<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Contract-note PDF text extractor (IMP-2)
    |--------------------------------------------------------------------------
    |
    | Path to a poppler/Xpdf `pdftotext` binary, used to decrypt and extract
    | password-protected contract notes in a single call (via -upw). Pin an
    | explicit binary in production; do not rely on the copy bundled with
    | Laragon's Git. See docs/IMP-2_CONTRACT_NOTE_IMPORT.md §3 / D1.
    |
    */

    'pdftotext_path' => env('BROKER_IMPORT_PDFTOTEXT_PATH', 'pdftotext'),

    'pdftotext_timeout' => (int) env('BROKER_IMPORT_PDFTOTEXT_TIMEOUT', 30),

];
