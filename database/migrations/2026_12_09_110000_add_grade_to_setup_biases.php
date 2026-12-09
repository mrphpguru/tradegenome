<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The setup's grade A / B / C when its card went out (config/setup_grades.json; owner 9 Dec 2026). Null = no recipe. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('setup_biases', function (Blueprint $table) {
            $table->char('grade', 1)->nullable()->after('relation');
        });
    }

    public function down(): void
    {
        Schema::table('setup_biases', function (Blueprint $table) {
            $table->dropColumn('grade');
        });
    }
};
