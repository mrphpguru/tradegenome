<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Owner's yes, 24 Nov 2026: 129 older minutes (20 Jul – 22 Nov 2026, server history) had two live boards, one from Kotak
 * and one from SmartAPI. Per pair [removed, kept]: the board a day's opening baseline points to is kept, else the fuller
 * board, else the first saved. The removed board goes with its strikes and pattern records (derived from it); its
 * commentary note moves to the kept board (which had none). Saved first: storage/bot-sentinel/archive/
 * 2026-11-24-older-duplicate-captures-removed.sql (+ -pairs.txt). A board is removed only while the kept board of the
 * same (underlying, expiry, minute) exists, so a minute can never be left empty on any database.
 */
return new class extends Migration
{
    private const PAIRS = [[79344, 79333], [307201, 307200], [386099, 386089], [413356, 413346], [518768, 518757], [526368, 526357], [594270, 594260], [616966, 616957], [690178, 690168], [690763, 690754], [707075, 707063], [709262, 709254], [711440, 711435], [715475, 715466], [715721, 715714], [715806, 715795], [715829, 715822], [716301, 716293], [717013, 717006], [717257, 717246], [717618, 717606], [719083, 719071], [719207, 719197], [719348, 719338], [732104, 732093], [740574, 740564], [744077, 744069], [748792, 748782], [757324, 757314], [758208, 758198], [760667, 760660], [760906, 760897], [760950, 760943], [761499, 761487], [761612, 761602], [761728, 761719], [83796, 83805], [96189, 96178], [98079, 98068], [99609, 99598], [102253, 102233], [108725, 108714], [108856, 108845], [108911, 108900], [109284, 109273], [109876, 109865], [110505, 110494], [115368, 115357], [123405, 123394], [139131, 139139], [102258, 102234], [258734, 258740], [77557, 77556], [79342, 79331], [90896, 90884], [91344, 91333], [91754, 91743], [93727, 93716], [97809, 97798], [102844, 102833], [103526, 103515], [106460, 106449], [110443, 110431], [110516, 110506], [111447, 111436], [112612, 112601], [132177, 132189], [136512, 136496], [138466, 138472], [138603, 138587], [145055, 145039], [146651, 146664], [149119, 149103], [171628, 171619], [173945, 173931], [178855, 178839], [189211, 189195], [223151, 223135], [259309, 259306], [263408, 263392], [333099, 333083], [399663, 399647], [425949, 425935], [449572, 449559], [462250, 462234], [494723, 494707], [516596, 516583], [519973, 519957], [526367, 526353], [563952, 563936], [568250, 568236], [593284, 593272], [599261, 599249], [616965, 616954], [624696, 624681], [635276, 635260], [681734, 681718], [683197, 683189], [690177, 690163], [691696, 691680], [694015, 694002], [709261, 709252], [711050, 711036], [715474, 715463], [715493, 715487], [715720, 715712], [717256, 717241], [717617, 717602], [719082, 719067], [719347, 719335], [719750, 719735], [731960, 731944], [732103, 732089], [740573, 740560], [742392, 742382], [744076, 744065], [748791, 748778], [757323, 757310], [757447, 757435], [758180, 758170], [760199, 760184], [760905, 760893], [760949, 760940], [760977, 760965], [761497, 761484], [761727, 761715], [765612, 765598], [49781, 49773], [50138, 50129]];

    public function up(): void
    {
        foreach (self::PAIRS as [$gone, $kept]) {
            $a = DB::table('option_chain_captures')->where('id', $gone)->where('source', '!=', 'bhavcopy')->first();
            $b = DB::table('option_chain_captures')->where('id', $kept)->where('source', '!=', 'bhavcopy')->first();
            if (! $a || ! $b || $a->underlying !== $b->underlying || $a->expiry_date !== $b->expiry_date
                || $a->captured_at !== $b->captured_at) {
                continue;
            }
            DB::transaction(function () use ($gone, $kept) {
                if (! DB::table('option_chain_commentary_snapshots')->where('capture_id', $kept)->exists()) {
                    DB::table('option_chain_commentary_snapshots')->where('capture_id', $gone)->update(['capture_id' => $kept]);
                }
                DB::table('option_chain_commentary_snapshots')->where('capture_id', $gone)->delete();
                DB::table('option_chain_pattern_occurrences')->where('capture_id', $gone)->delete();
                DB::table('option_chain_strikes')->where('capture_id', $gone)->delete();
                DB::table('option_chain_captures')->where('id', $gone)->delete();
            });
        }
    }

    public function down(): void
    {
        // restore from storage/bot-sentinel/archive/2026-11-24-older-duplicate-captures-removed.sql if ever needed
    }
};
