<?php

namespace App\Domain\PublicLab\Support;

use Illuminate\Support\Facades\DB;

/** Daily counters for the owner's lab stats (doc 111 §10.15): counts only, no personal data. */
final class LabCounter
{
    /** Share buttons and other clicks a page may report (anything else is ignored). */
    public const CLICKS = ['share_whatsapp', 'share_x', 'share_copy', 'share_save', 'share_native'];

    public static function hit(string $metric, string $subject = ''): void
    {
        $day = now('Asia/Kolkata')->toDateString();
        $subject = mb_substr($subject, 0, 130);
        DB::table('lab_daily_stats')->insertOrIgnore(['day' => $day, 'metric' => $metric, 'subject' => $subject, 'count' => 0]);
        DB::table('lab_daily_stats')->where(['day' => $day, 'metric' => $metric, 'subject' => $subject])->increment('count');
    }

    public static function visitor(string $visitorHash): void
    {
        DB::table('lab_daily_visitors')->insertOrIgnore(['day' => now('Asia/Kolkata')->toDateString(), 'visitor' => $visitorHash]);
    }
}
