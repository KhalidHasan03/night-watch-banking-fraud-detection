<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('confirmed_fraud_counterparties', function (Blueprint $table) {
            $table->string('session_id', 64);
            $table->string('counterparty_account_id', 64);
            $table->bigInteger('confirmed_by_seq');

            $table->primary(['session_id', 'counterparty_account_id']);
            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('confirmed_fraud_counterparties');
    }
};
