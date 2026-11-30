<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Broker connections (docs/api-work/19_BROKER_CONNECTIONS.md): every API key in one place.
// broker_credentials: one row per key slot (e.g. coindcx_read); `fields` is the encrypted JSON of its values (APP_KEY),
// never shown again once saved; key_last4 is the only part a page may show. No row = the reader's .env fallback.
// broker_credential_changes: who changed which key, when, old → new last 4 characters — never a value.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('broker_credentials', function (Blueprint $table) {
            $table->id();
            $table->string('slot', 48)->unique();
            $table->text('fields');
            $table->string('key_last4', 8)->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('broker_credential_changes', function (Blueprint $table) {
            $table->id();
            $table->string('slot', 48)->index();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('old_last4', 8)->nullable();
            $table->string('new_last4', 8)->nullable();
            $table->string('channel', 24)->default('panel');
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broker_credential_changes');
        Schema::dropIfExists('broker_credentials');
    }
};
