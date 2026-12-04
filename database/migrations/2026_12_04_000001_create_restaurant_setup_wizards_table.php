<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per restaurant: the owner's first-time setup assistant.
     *
     * `answers` is only ever a DRAFT of the owner's answers (spaces, table groups, staff cards): saving it creates
     * nothing operational. `status` moves draft -> applied (zones, tables and layout were created, atomically) ->
     * completed (the owner closed the assistant). `applied_plan_hash` / `applied_result` make the apply idempotent.
     */
    public function up(): void
    {
        Schema::create('restaurant_setup_wizards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('status', 16)->default('draft');
            $table->string('step', 32)->default('welcome');
            $table->unsignedInteger('revision')->default(1);
            $table->jsonb('answers');
            $table->string('applied_plan_hash', 64)->nullable();
            $table->jsonb('applied_result')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('restaurant_setup_wizards');
    }
};
