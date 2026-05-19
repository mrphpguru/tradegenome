<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase AN-1: per-user timezone for analytics period boundaries.
 *
 * The analytics layer computes period boundaries (day/week/month/quarter
 * buckets) in the trader's local timezone. The DB stores UTC; only the
 * read-side query layer converts. Default Asia/Kolkata matches the
 * product's MCX-first positioning but is not hardcoded — traders can
 * change this once a profile UI exposes it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('timezone', 64)
                ->default('Asia/Kolkata')
                ->after('email_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('timezone');
        });
    }
};
