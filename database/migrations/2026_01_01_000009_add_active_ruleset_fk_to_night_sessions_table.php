<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('night_sessions', function (Blueprint $table) {
            $table->foreign('active_ruleset_id')->references('id')->on('rulesets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('night_sessions', function (Blueprint $table) {
            $table->dropForeign(['active_ruleset_id']);
        });
    }
};
