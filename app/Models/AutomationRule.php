<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['project_id', 'creator_id', 'name', 'trigger', 'trigger_value', 'action', 'action_value', 'is_active', 'run_count', 'last_run_at'])]
class AutomationRule extends Model
{
    /** @var list<string> */
    public const TRIGGERS = ['task_created', 'task_completed', 'status_changed', 'priority_changed', 'assignee_changed', 'approval_decided'];

    /** @var list<string> */
    public const ACTIONS = ['assign_to', 'set_priority', 'set_status', 'move_to_section', 'add_comment', 'set_due_in_days'];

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
