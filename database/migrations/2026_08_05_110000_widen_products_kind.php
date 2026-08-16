<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `products.kind` was varchar(16) while `instruments.kind` is varchar(24), so the two planes
 * disagreed about how long a kind may be. `continuous_future` is 17 characters: it stores fine on
 * an instrument and truncates on a product, which made onboarding any commodity's continuous
 * series fail at the insert with "Data too long for column 'kind'".
 *
 * Widened to match instruments rather than shortening the token, because the value is the same
 * vocabulary on both planes and shortening it here would leave two spellings of one kind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('kind', 24)->change();
        });
    }

    public function down(): void
    {
        // Only reversible while no row needs the extra width.
        Schema::table('products', function (Blueprint $table) {
            $table->string('kind', 16)->change();
        });
    }
};
