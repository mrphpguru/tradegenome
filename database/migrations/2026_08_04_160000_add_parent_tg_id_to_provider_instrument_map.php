<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Family parent on the broker token row: derived contracts (futures/options) point at the
 * durable TG identity (`instruments.id`). Identity map rows leave parent_tg_id NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('provider_instrument_map', 'parent_tg_id')) {
            return;
        }

        Schema::table('provider_instrument_map', function (Blueprint $table) {
            $table->foreignId('parent_tg_id')
                ->nullable()
                ->after('instrument_id')
                ->constrained('instruments')
                ->nullOnDelete();
            $table->index('parent_tg_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('provider_instrument_map', 'parent_tg_id')) {
            return;
        }

        Schema::table('provider_instrument_map', function (Blueprint $table) {
            $table->dropForeign(['parent_tg_id']);
            $table->dropIndex(['parent_tg_id']);
            $table->dropColumn('parent_tg_id');
        });
    }
};
