<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The T40's market archive (docs/api-work/15_SERVER_TO_T40_ARCHIVE_PLAN.md): every sync run of a table, and every
 * table-day the T40 has proven identical to the server (rows + checksum). The server deletes only confirmed days.
 * Written by the Python archive worker (bots/tradegenome_sentinel/archive/server_sync.py); read by its status line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('market_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->string('table_name', 64);
            $table->string('mode', 16);
            $table->string('from_mark', 32)->nullable();
            $table->string('to_mark', 32)->nullable();
            $table->unsignedBigInteger('rows')->default(0);
            $table->decimal('seconds', 10, 2)->default(0);
            $table->boolean('ok')->default(false);
            $table->string('error', 500)->nullable();
            $table->timestamp('started_at')->useCurrent();
            $table->index(['table_name', 'started_at']);
        });

        Schema::create('market_archive_days', function (Blueprint $table) {
            $table->id();
            $table->string('table_name', 64);
            $table->date('day');
            $table->unsignedBigInteger('server_rows');
            $table->unsignedBigInteger('local_rows');
            $table->string('server_checksum', 24);
            $table->string('local_checksum', 24);
            $table->string('status', 16); // confirmed | different | recopied
            $table->timestamp('checked_at')->useCurrent();
            $table->timestamp('purged_at')->nullable();
            $table->unique(['table_name', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('market_archive_days');
        Schema::dropIfExists('market_sync_runs');
    }
};
