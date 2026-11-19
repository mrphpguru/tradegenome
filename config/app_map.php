<?php

// The one app map (config/app_map.json, owner 19 Nov 2026): where Sentinel and the journal live in the TradeGenome
// app. Read here so Blade links never hard-code a host, port or path.
return json_decode((string) file_get_contents(__DIR__.'/app_map.json'), true) ?? [];
