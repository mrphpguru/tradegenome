<?php

namespace App\Http\Controllers\Internal;

use App\Domain\BrokerFeed\Credentials\CredentialService;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Internal\Concerns\AuthorizesSentinelKey;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Sentinel reads an API key kept in TradeGenome (docs/api-work/19_BROKER_CONNECTIONS.md §2 rule 4): the Sentinel key AND
 * a request from this machine itself; anything else is 404. No row for the slot = 404, and Sentinel uses its .env.
 */
final class SentinelCredentialController extends Controller
{
    use AuthorizesSentinelKey;

    public function show(Request $request, CredentialService $credentials, string $slot): JsonResponse
    {
        abort_unless(in_array($request->server('REMOTE_ADDR'), ['127.0.0.1', '::1'], true), 404);
        $this->authorizeKey($request);
        $values = $credentials->values($slot);
        abort_if($values === null, 404);

        return response()->json(['slot' => $slot, 'fields' => $values])->header('Cache-Control', 'no-store');
    }
}
