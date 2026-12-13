<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_accounts', function (Blueprint $table) {
            $table->string('session_id', 64);
            $table->string('account_id', 64);
            $table->string('customer_id', 64);
            $table->bigInteger('opening_balance');
            $table->bigInteger('available_balance');
            $table->bigInteger('reserved_balance')->default(0);
            $table->boolean('is_frozen')->default(false);
            $table->bigInteger('frozen_at_seq')->nullable();

            $table->primary(['session_id', 'account_id']);
            $table->index(['session_id', 'customer_id'], 'idx_accounts_session_customer');
            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_accounts');
    }
};
