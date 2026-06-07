<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broker_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32)->default('smartapi');
            $table->string('client_code')->nullable();
            // Token columns are written through the Eloquent `encrypted` cast,
            // so what lands in MySQL is ciphertext, never the raw token.
            $table->text('jwt_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('feed_token')->nullable();
            $table->string('status', 16)->default('expired');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broker_sessions');
    }
};
