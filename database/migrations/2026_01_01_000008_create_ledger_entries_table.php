<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->string('session_id', 64);
            $table->bigInteger('seq');
            $table->string('account_id', 64);
            $table->enum('entry_type', ['CREDIT', 'DEBIT', 'HOLD_RESERVE', 'HOLD_RELEASE', 'HOLD_CAPTURE']);
            $table->bigInteger('amount');
            $table->bigInteger('available_balance_after');
            $table->timestamp('created_at', 3)->useCurrent();

            $table->index(['session_id', 'account_id', 'id'], 'idx_ledger_session_acc');
            $table->index(['session_id', 'seq'], 'idx_ledger_session_seq');
            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
