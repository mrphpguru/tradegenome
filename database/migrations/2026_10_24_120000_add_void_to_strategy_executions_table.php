<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Void (36_COINDCX_ACCOUNT_SYNC.md P2): a recorded trade that did not happen as recorded is retired with a reason and
// kept for the record. Status 'voided' (string column); analytics count closed trades only, so voided ones drop out.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->timestamp('voided_at')->nullable()->after('closed_at');
            $table->string('void_reason', 255)->nullable()->after('voided_at');
        });
    }

    public function down(): void
    {
        Schema::table('strategy_executions', function (Blueprint $table) {
            $table->dropColumn(['voided_at', 'void_reason']);
        });
    }
};
