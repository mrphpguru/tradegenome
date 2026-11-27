<?php

namespace App\Domain\MarketData\Identity\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Who holds a broker token (one owner for the futures and the option registrar).
 *
 * Brokers REUSE a contract's token after it expires (seen 27 Nov 2026: SmartAPI gave the Aug-2026 NIFTY/BANKNIFTY/
 * FINNIFTY/MIDCPNIFTY futures' tokens to MIDCPNIFTY Jan-2027 options, and NIFTY Dec-2026 futures' token was held by an
 * expired BANKNIFTY Aug option). `provider_instrument_map` allows one instrument per (provider, token), so the expired
 * holder blocked the new contract from ever being mapped — and kept receiving the new instrument's prices.
 *
 * Rule: a token held by a contract PAST its expiry is released (the old row is kept for history, inactive, its token
 * tagged "<token>@expired:<date>"); a token held by a contract that is still live is a real conflict and stays put.
 */
final class ProviderTokenClaims
{
    /** The instrument id still holding the token (a real conflict), or null when it is free for $wantedBy. */
    public function free(string $provider, string $token, int $wantedBy, ?string $today = null): ?int
    {
        $row = DB::table('provider_instrument_map')->where('provider', $provider)->where('provider_token', $token)
            ->first(['id', 'instrument_id']);
        if ($row === null || (int) $row->instrument_id === $wantedBy) {
            return null;
        }
        $expiry = DB::table('instruments')->where('id', $row->instrument_id)->value('expiry_date');
        $today ??= CarbonImmutable::now('Asia/Kolkata')->toDateString();
        if ($expiry === null || substr((string) $expiry, 0, 10) >= $today) {
            return (int) $row->instrument_id;
        }

        $expiryDay = substr((string) $expiry, 0, 10);
        DB::table('provider_instrument_map')->where('id', $row->id)->update([
            'provider_token' => $token.'@expired:'.$expiryDay,
            'is_active' => false,
            'updated_at' => now(),
        ]);
        Log::info('Provider token released from an expired contract (the broker reused it)', [
            'provider' => $provider, 'token' => $token, 'expired_instrument_id' => (int) $row->instrument_id,
            'expired_on' => $expiryDay, 'now_for_instrument_id' => $wantedBy,
        ]);

        return null;
    }
}
