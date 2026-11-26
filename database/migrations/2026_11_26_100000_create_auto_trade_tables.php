<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Auto trade control panel (docs/AiBot/TradeGenomeSentinel/98_AUTO_TRADE_CONTROL_PANEL.md).
// auto_trade_settings: the value in force for one rule. scope = account (limits, master switch, change wait), default
// (the Default rules) or strategy:<registry id> (that strategy's own rule; no row = it uses Default), mode (key
// <strategy>|<market>|<wallet>). No row = the catalog's default value.
// auto_trade_changes: every change asked for, applied at once (safer) or waiting until effective_at (riskier); each row
// carries the previous row's hash so an edit or a gap in the log shows.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_trade_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 64);
            $table->string('key', 96);
            $table->json('value');
            $table->foreignId('change_id')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'scope', 'key'], 'ats_user_scope_key_unique');
        });

        Schema::create('auto_trade_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('scope', 64);
            $table->string('key', 96);
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->boolean('to_default')->default(false);   // a strategy's own rule removed: it uses Default again
            $table->string('direction', 8);                  // safer | riskier | neutral
            $table->string('status', 12);                    // applied | pending | cancelled | replaced | refused
            $table->string('channel', 16);                   // panel | api | console
            $table->dateTime('requested_at', 3);             // UTC
            $table->dateTime('effective_at', 3);             // UTC
            $table->dateTime('applied_at', 3)->nullable();
            $table->string('note', 255)->nullable();
            $table->char('prev_hash', 64)->nullable();
            $table->char('hash', 64);
            $table->timestamps();
            $table->index(['user_id', 'status', 'effective_at'], 'atc_user_status_time_idx');
            $table->index(['user_id', 'scope', 'key', 'status'], 'atc_user_scope_key_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_trade_changes');
        Schema::dropIfExists('auto_trade_settings');
    }
};
