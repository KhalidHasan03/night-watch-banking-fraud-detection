<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('night_sessions', function (Blueprint $table) {
            $table->string('session_id', 64)->primary();
            $table->bigInteger('night_start_epoch');
            $table->bigInteger('night_end_epoch');
            $table->integer('hold_capacity_per_hour');
            $table->integer('gap_timeout_ms');
            $table->bigInteger('next_expected_seq')->default(1);
            $table->unsignedBigInteger('active_ruleset_id')->nullable();
            $table->enum('default_decision', ['APPROVE', 'HOLD', 'DECLINE'])->default('APPROVE');
            $table->string('default_reason', 64)->default('NONE');
            $table->enum('status', ['ACTIVE', 'ENDED'])->default('ACTIVE');
            $table->timestamp('created_at', 3)->useCurrent();
            $table->timestamp('updated_at', 3)->useCurrent()->useCurrentOnUpdate();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('night_sessions');
    }
};
