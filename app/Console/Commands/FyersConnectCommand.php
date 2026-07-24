<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Daily unattended Fyers login through the isolated sidecar (port 8766). With FYERS_PIN +
 * FYERS_TOTP_SECRET set the login is fully hands-off (SEBI-compliant TOTP flow now that Fyers has
 * discontinued refresh tokens). Scheduled before market open, and available as a manual
 * "re-connect" for hosts where the scheduler isn't running (e.g. local). Mirrors kotak:connect.
 */
class FyersConnectCommand extends Command
{
    protected $signature = 'fyers:connect';

    protected $description = 'Establish the Fyers session via the sidecar (unattended TOTP login).';

    public function handle(): int
    {
        $base = rtrim((string) config('fyers.sidecar_url'), '/');

        try {
            $r = Http::withHeaders(['X-Sidecar-Key' => config('fyers.sidecar_secret')])
                ->timeout(30)
                ->post($base.'/session/login');
        } catch (Throwable $e) {
            $this->error('Fyers connect failed: '.$e->getMessage());
            $this->line('Is the sidecar running? (cd sidecar-fyers; uvicorn main:app --port 8766)');

            return self::FAILURE;
        }

        if (! $r->successful()) {
            $this->error('Fyers login failed: '.($r->json('detail') ?? $r->body()));

            return self::FAILURE;
        }

        $this->info('Fyers connected via '.($r->json('via') ?? 'totp').'.');

        return self::SUCCESS;
    }
}
