<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'creator_id', 'name', 'trigger', 'trigger_value', 'action', 'action_value', 'is_active', 'run_count', 'last_run_at'])]
class AutomationRule extends Model
{
    /**
     * Events a rule can listen for. Some take a value to narrow them, such as the
     * section a task moved to or how many days before the due date to run.
     *
     * @var list<string>
     */
    public const TRIGGERS = [
        'task_created',
        'task_completed',
        'task_incomplete',
        'moved_to_section',
        'status_changed',
        'priority_changed',
        'assignee_changed',
        'due_date_changed',
        'due_soon',
        'task_overdue',
        'comment_added',
        'subtasks_completed',
        'approval_decided',
    ];

    /** @var list<string> */
    public const ACTIONS = [
        'mark_complete',
        'mark_incomplete',
        'move_to_section',
        'move_to_project',
        'assign_to',
        'unassign',
        'set_priority',
        'set_status',
        'set_due_in_days',
        'clear_due_date',
        'add_comment',
        'add_subtask',
    ];

    /**
     * Actions that need a value, such as the person to assign or the comment to post.
     *
     * @var list<string>
     */
    public const ACTIONS_WITH_VALUE = ['move_to_section', 'move_to_project', 'assign_to', 'set_priority', 'set_status', 'set_due_in_days', 'add_comment', 'add_subtask'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creator_id');
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'run_count' => 'integer', 'last_run_at' => 'datetime'];
    }
}
