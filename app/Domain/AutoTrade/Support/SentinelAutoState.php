<?php

namespace App\Domain\AutoTrade\Support;

/**
 * What the Sentinel auto job sees right now (doc 99 §12–13), read-only from its own files: the STOP file (set by Telegram
 * /stop or on the T40; cleared only on the T40) and status.json (the job's last pass). Sentinel owns both files.
 */
final class SentinelAutoState
{
    /** @return array{stopped: ?array, status: ?array, age_s: ?int} */
    public function read(): array
    {
        $root = rtrim((string) config('sentinel.auto_root'), '/');
        $stop = null;
        if ($root !== '' && is_file($root.'/STOP')) {
            $stop = json_decode((string) @file_get_contents($root.'/STOP'), true) ?: ['by' => 'unknown', 'at' => null];
        }
        $status = null;
        $age = null;
        if ($root !== '' && is_file($root.'/status.json')) {
            $status = json_decode((string) @file_get_contents($root.'/status.json'), true) ?: null;
            $age = time() - (int) filemtime($root.'/status.json');
        }

        return ['stopped' => $stop, 'status' => $status, 'age_s' => $age];
    }
}
