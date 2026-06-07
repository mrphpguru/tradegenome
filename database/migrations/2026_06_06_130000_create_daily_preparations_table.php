<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('daily_preparations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The trading day this prep belongs to, in the trader's timezone.
            $table->date('prep_date');
            $table->string('market_bias', 16)->nullable();
            // Conviction in the day-bias: 20/40/60/80/100.
            $table->unsignedTinyInteger('bias_confidence')->nullable();
            // Instruments the trader is watching today, e.g. ["NIFTY","CRUDEOIL"].
            $table->json('watchlist')->nullable();
            $table->text('news_summary')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'prep_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('daily_preparations');
    }
};
