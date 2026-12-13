<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_events', function (Blueprint $table) {
            $table->id();
            $table->string('session_id', 64);
            $table->bigInteger('seq');
            $table->string('event_type', 32);
            $table->bigInteger('ts_epoch')->nullable();
            $table->string('ts_iso', 32)->nullable();
            $table->date('dhaka_date')->nullable();
            $table->char('dhaka_hour_bucket', 13)->nullable();
            $table->char('payload_hash', 64);
            $table->enum('status', ['WAITING', 'COMPLETED', 'FAILED_COMPILATION', 'GIVEN_UP']);
            $table->bigInteger('first_seen_at_ms');
            $table->bigInteger('lease_expires_at_ms')->nullable();
            $table->smallInteger('http_status')->nullable();
            $table->string('decision', 16)->nullable();
            $table->string('customer_id', 64)->nullable();
            $table->string('account_id', 64)->nullable();
            $table->bigInteger('amount')->nullable();
            $table->string('rail', 16)->nullable();
            $table->string('device_id', 64)->nullable();
            $table->string('card_id', 64)->nullable();
            $table->string('agent_id', 64)->nullable();
            $table->string('counterparty_account_id', 64)->nullable();
            $table->boolean('counterparty_first_seen_null')->nullable();
            $table->boolean('login_success')->nullable();
            $table->text('memo')->nullable();
            $table->string('reset_method', 128)->nullable();
            $table->string('new_device_id', 64)->nullable();
            $table->string('beneficiary_account_id', 64)->nullable();
            $table->json('raw_payload_json')->nullable();

            $table->unique(['session_id', 'seq'], 'uk_session_seq');
            $table->index(['session_id', 'status', 'seq'], 'idx_seq_status');
            $table->index(['session_id', 'status', 'account_id', 'event_type', 'ts_epoch', 'seq'], 'idx_feat_account');
            $table->index(['session_id', 'status', 'customer_id', 'event_type', 'ts_epoch', 'seq'], 'idx_feat_customer');
            $table->index(['session_id', 'status', 'card_id', 'event_type', 'ts_epoch', 'seq'], 'idx_feat_card');
            $table->index(['session_id', 'status', 'device_id', 'event_type', 'ts_epoch', 'seq'], 'idx_feat_device');
            $table->index(['session_id', 'status', 'counterparty_account_id', 'event_type', 'ts_epoch', 'seq'], 'idx_feat_cp');

            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE `session_events` ADD COLUMN `response_json` MEDIUMBLOB NULL AFTER `http_status`');
    }

    public function down(): void
    {
        Schema::dropIfExists('session_events');
    }
};