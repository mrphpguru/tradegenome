<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Would you take it?" with your own stop (doc 111 §10.12, owner 13 Dec 2026): the stop the visitor picked as a multiple of
 * the rule's stop, what the trade gave with it (R of the rule's risk) and what the rule's own trade gave, for the score.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_challenge_answers', function (Blueprint $table) {
            $table->decimal('stop_mult', 4, 2)->nullable()->after('choice');
            $table->decimal('outcome_r', 8, 3)->nullable()->after('stop_mult');
            $table->decimal('rule_r', 8, 3)->nullable()->after('outcome_r');
            $table->index('visitor');
        });
    }

    public function down(): void
    {
        Schema::table('lab_challenge_answers', function (Blueprint $table) {
            $table->dropIndex(['visitor']);
            $table->dropColumn(['stop_mult', 'outcome_r', 'rule_r']);
        });
    }
};
