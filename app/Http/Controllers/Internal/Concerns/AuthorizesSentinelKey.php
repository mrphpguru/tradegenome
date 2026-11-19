<?php

namespace App\Http\Controllers\Internal\Concerns;

use Illuminate\Http\Request;

/** Sentinel → journal calls: the shared key (X-Sentinel-Key) and the one journal account it may act for (config sentinel.journal). */
trait AuthorizesSentinelKey
{
    private function authorizeKey(Request $request): int
    {
        $secret = (string) config('sentinel.journal.key');
        $userId = (int) config('sentinel.journal.user_id');
        if ($secret === '' || $userId <= 0 || ! hash_equals($secret, (string) $request->header('X-Sentinel-Key', ''))) {
            abort(401, 'Invalid Sentinel key.');
        }

        return $userId;
    }
}
