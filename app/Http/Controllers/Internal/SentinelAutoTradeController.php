<?php

namespace App\Http\Controllers\Internal;

use App\Domain\AutoTrade\Models\AutoTradeChange;
use App\Domain\AutoTrade\Services\AutoTradeChangeService;
use App\Domain\AutoTrade\Services\AutoTradeLease;
use App\Domain\AutoTrade\Services\AutoTradeSettings;
use App\Domain\AutoTrade\Support\AutoTradeChangeText;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\AuthorizesSentinelKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sentinel and the auto trade settings (doc 98), with the shared key and the one journal account:
 * - settings: read-only, the settings in force; Sentinel must treat a failed or invalid read as OFF;
 * - changes: the riskier changes that waited, for the Telegram line (one per save) with Undo;
 * - stop: /stop from Telegram, master OFF at once + every waiting change cancelled;
 * - cancel: Undo from Telegram. It only cancels waiting changes, which keeps the safer setting in force (doc 98 §6.2:
 *   lowering is allowed from anywhere). Nothing here can raise a setting.
 */
final class SentinelAutoTradeController extends Controller
{
    use AuthorizesSentinelKey;

    public function settings(Request $request, AutoTradeSettings $settings): JsonResponse
    {
        return response()->json($settings->forSentinel($this->authorizeKey($request)));
    }

    public function changes(Request $request, AutoTradeChangeService $changes, AutoTradeChangeText $text): JsonResponse
    {
        $userId = $this->authorizeKey($request);

        return response()->json(['changes' => $changes->waited($userId)->map(fn (AutoTradeChange $c) => [
            'id' => $c->id,
            'batch' => $c->scope.'@'.$c->requested_at->format('Y-m-d\TH:i:s.v\Z'),
            'text' => $text->line($c),
            'status' => $c->status,
            'note' => $c->note,
            'requested_at' => $c->requested_at->toIso8601ZuluString(),
            'effective_at' => $c->effective_at->toIso8601ZuluString(),
            'applied_at' => $c->applied_at?->toIso8601ZuluString(),
        ])->values()]);
    }

    /** /stop from Telegram: master OFF at once and every waiting change cancelled (it can only stop). */
    /** The single-runner lease (doc 99 §4): the auto job's heartbeat; held only by the machine the artisan command named. */
    public function lease(Request $request, AutoTradeLease $lease): JsonResponse
    {
        $this->authorizeKey($request);
        $v = $request->validate(['host' => ['required', 'string', 'regex:/^[A-Za-z0-9._-]{1,64}$/']]);

        return response()->json($lease->beat($v['host']));
    }

    public function stop(Request $request, AutoTradeChangeService $changes): JsonResponse
    {
        return response()->json($changes->stopAll($this->authorizeKey($request), 'telegram'));
    }

    public function cancel(Request $request, AutoTradeChangeService $changes): JsonResponse
    {
        $userId = $this->authorizeKey($request);
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:50'], 'ids.*' => ['integer']])['ids'];
        $done = array_values(array_filter($ids, fn ($id) => $changes->cancel($userId, (int) $id, 'telegram')));

        return response()->json(['cancelled' => array_map('intval', $done)]);
    }
}
