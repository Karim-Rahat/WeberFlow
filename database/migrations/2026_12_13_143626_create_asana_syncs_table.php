<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('asana_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->boolean('dry_run')->default(false);
            $table->string('status', 20)->default('queued')->index();
            $table->json('options')->nullable();
            $table->json('projects')->nullable();
            $table->unsignedInteger('project_index')->default(0);
            $table->unsignedInteger('task_index')->default(0);
            $table->unsignedInteger('task_count')->default(0);
            $table->json('results')->nullable();
            $table->json('unmatched_people')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'dry_run', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('asana_syncs');
    }
};
