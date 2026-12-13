<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Request credit (doc 111 §10.14, owner 13 Dec 2026): a request the owner marks tested points at the published strategy
 * page (id__market), so the page can say "tested because N of you asked".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_test_requests', function (Blueprint $table) {
            $table->string('strategy_key', 130)->nullable()->after('status')->index();
            $table->timestamp('tested_at')->nullable()->after('strategy_key');
        });
    }

    public function down(): void
    {
        Schema::table('lab_test_requests', function (Blueprint $table) {
            $table->dropIndex(['strategy_key']);
            $table->dropColumn(['strategy_key', 'tested_at']);
        });
    }
};
