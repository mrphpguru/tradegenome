<?php

namespace App\Http\Controllers\Internal;

use App\Domain\AutoTrade\Services\AutoTradeSettings;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\AuthorizesSentinelKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sentinel reads the auto trade settings in force (doc 98): read-only, the shared key, the one journal account.
 * Sentinel must treat a failed or invalid read as OFF.
 */
final class SentinelAutoTradeController extends Controller
{
    use AuthorizesSentinelKey;

    public function settings(Request $request, AutoTradeSettings $settings): JsonResponse
    {
        return response()->json($settings->forSentinel($this->authorizeKey($request)));
    }
}
