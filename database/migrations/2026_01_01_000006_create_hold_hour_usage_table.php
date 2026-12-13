<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hold_hour_usage', function (Blueprint $table) {
            $table->string('session_id', 64);
            $table->char('dhaka_hour_bucket', 13);
            $table->integer('used_count')->default(0);

            $table->primary(['session_id', 'dhaka_hour_bucket']);
            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hold_hour_usage');
    }
};
