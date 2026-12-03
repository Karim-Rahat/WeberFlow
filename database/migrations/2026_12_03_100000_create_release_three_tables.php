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
        Schema::create('teams', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });

        Schema::create('team_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('team_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('member');
            $table->timestamps();
            $table->unique(['team_id', 'user_id']);
        });

        Schema::table('projects', function (Blueprint $table): void {
            $table->foreignId('team_id')->nullable()->after('owner_id')->constrained()->nullOnDelete();
            $table->string('privacy')->default('workspace')->after('status');
        });

        Schema::create('project_members', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role')->default('editor');
            $table->timestamps();
            $table->unique(['project_id', 'user_id']);
        });

        Schema::create('status_updates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->morphs('subject');
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('status');
            $table->string('title');
            $table->text('body')->nullable();
            $table->timestamps();
            $table->index(['subject_type', 'subject_id', 'created_at']);
        });

        Schema::create('messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->string('title');
            $table->text('body');
            $table->timestamps();
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::create('portfolios', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->text('description')->nullable();
            $table->string('color')->default('green');
            $table->timestamps();
        });

        Schema::create('portfolio_project', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('portfolio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['portfolio_id', 'project_id']);
        });

        Schema::create('goals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('goals')->nullOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->string('period')->nullable();
            $table->date('due_date')->nullable();
            $table->string('metric')->default('projects');
            $table->decimal('start_value', 14, 2)->default(0);
            $table->decimal('target_value', 14, 2)->default(100);
            $table->decimal('current_value', 14, 2)->default(0);
            $table->string('status')->default('on_track');
            $table->timestamps();
            $table->index(['workspace_id', 'parent_id']);
        });

        Schema::create('goal_project', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('goal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['goal_id', 'project_id']);
        });

        Schema::table('tasks', function (Blueprint $table): void {
            $table->string('type')->default('task')->after('parent_id');
            $table->string('approval_status')->nullable()->after('status');
            $table->foreignId('approval_decided_by')->nullable()->after('approval_status')->constrained('users')->nullOnDelete();
            $table->timestamp('approval_decided_at')->nullable()->after('approval_decided_by');
            $table->unsignedInteger('estimated_minutes')->nullable()->after('due_date');
            $table->timestamp('due_reminder_sent_at')->nullable()->after('completed_at');
        });

        Schema::create('time_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('minutes')->default(0);
            $table->date('entry_date');
            $table->timestamp('started_at')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['task_id', 'entry_date']);
            $table->index(['user_id', 'started_at']);
        });

        Schema::create('automation_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('creator_id')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->string('trigger');
            $table->string('trigger_value')->nullable();
            $table->string('action');
            $table->string('action_value')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('run_count')->default(0);
            $table->timestamp('last_run_at')->nullable();
            $table->timestamps();
            $table->index(['project_id', 'trigger', 'is_active']);
        });

        Schema::create('saved_reports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('group_by')->default('status');
            $table->json('filters')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('saved_reports');
        Schema::dropIfExists('automation_rules');
        Schema::dropIfExists('time_entries');
        Schema::table('tasks', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('approval_decided_by');
            $table->dropColumn(['type', 'approval_status', 'approval_decided_at', 'estimated_minutes', 'due_reminder_sent_at']);
        });
        Schema::dropIfExists('goal_project');
        Schema::dropIfExists('goals');
        Schema::dropIfExists('portfolio_project');
        Schema::dropIfExists('portfolios');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('status_updates');
        Schema::dropIfExists('project_members');
        Schema::table('projects', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_id');
            $table->dropColumn('privacy');
        });
        Schema::dropIfExists('team_members');
        Schema::dropIfExists('teams');
    }
};
