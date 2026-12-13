<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rulesets', function (Blueprint $table) {
            $table->id();
            $table->string('session_id', 64);
            $table->bigInteger('seq');
            $table->string('version', 128);
            $table->enum('default_decision', ['APPROVE', 'HOLD', 'DECLINE']);
            $table->string('default_reason', 64);
            $table->json('compiled_rules_json');
            $table->json('required_facts_json');
            $table->enum('compilation_status', ['COMPILED', 'FAILED']);
            $table->text('error_detail')->nullable();

            $table->unique(['session_id', 'seq'], 'uk_rulesets_session_seq');
            $table->foreign('session_id')->references('session_id')->on('night_sessions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rulesets');
    }
};
