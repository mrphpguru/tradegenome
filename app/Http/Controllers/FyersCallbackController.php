<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * Fyers OAuth redirect target (the app's registered redirect_uri).
 *
 * Fyers sends the browser here with ?auth_code=…&s=ok&code=200&state=…. The code is short-lived
 * and is worthless without the app secret, but it is still a credential: it is written to private
 * storage (never public disk) and shown once so it can be copied.
 *
 * The token exchange deliberately does NOT happen here. Fyers' Cloudflare currently 403s this
 * server's IP, so an exchange attempted from prod would fail — the code is captured for exchange
 * from a host that can reach api-t1.fyers.in. Once the IP is allowlisted this is where the
 * exchange belongs.
 *
 * Unauthenticated by necessity: an OAuth redirect cannot assume an app session, and bouncing to
 * login would discard the code. It therefore reveals nothing it was not just handed.
 */
class FyersCallbackController extends Controller
{
    private const STORE = 'fyers/authcode.json';

    public function __invoke(Request $request)
    {
        $authCode = (string) $request->query('auth_code', '');
        $status = (string) $request->query('s', '');
        $state = (string) $request->query('state', '');
        $message = (string) $request->query('message', '');

        if ($authCode !== '') {
            Storage::put(self::STORE, json_encode([
                'auth_code' => $authCode,
                'state' => $state,
                'received_at' => Carbon::now()->toIso8601String(),
                'ip' => $request->ip(),
            ], JSON_PRETTY_PRINT));
        }

        return response()
            ->view('fyers.callback', [
                'ok' => $authCode !== '' && $status !== 'error',
                'authCode' => $authCode,
                'status' => $status,
                'state' => $state,
                'message' => $message,
                'storedAt' => $authCode !== '' ? Carbon::now()->timezone('Asia/Kolkata')->format('d M Y, H:i:s') : null,
            ], $authCode !== '' ? 200 : 400)
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private');
    }
}
