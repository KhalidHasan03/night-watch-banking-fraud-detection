<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_holds', function (Blueprint $table) {
            $table->string('session_id', 64);
            $table->bigInteger('seq');
            $table->string('account_id', 64);
            $table->string('event_type', 32);
            $table->string('rail', 16)->nullable();
            $table->string('counterparty_account_id', 64)->nullable();
            $table->bigInteger('amount');
            $table->char('dhaka_hour_bucket', 13);
            $table->enum('status', ['OPEN', 'RELEASED_FRAUD', 'CAPTURED_LEGIT'])->default('OPEN');
            $table->bigInteger('resolved_by_seq')->nullable();

            $table->primary(['session_id', 'seq']);
            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_holds');
    }
};
