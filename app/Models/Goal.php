<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['workspace_id', 'owner_id', 'team_id', 'parent_id', 'title', 'description', 'period', 'due_date', 'metric', 'start_value', 'target_value', 'current_value', 'status'])]
class Goal extends Model
{
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function subgoals(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function projects(): BelongsToMany
    {
        return $this->belongsToMany(Project::class)->withTimestamps();
    }

    public function statusUpdates(): MorphMany
    {
        return $this->morphMany(StatusUpdate::class, 'subject')->latest();
    }

    /**
     * Progress from 0 to 100. Project-based goals use the completion of supporting
     * projects' tasks, sub-goal goals average their children, and numeric goals
     * measure the current value between the start and target values.
     */
    public function progress(): int
    {
        if ($this->metric === 'projects') {
            $projectIds = $this->projects->pluck('id');
            $total = Task::query()->whereIn('project_id', $projectIds)->count();

            return $total === 0 ? 0 : (int) round(Task::query()->whereIn('project_id', $projectIds)->where('status', 'complete')->count() / $total * 100);
        }

        if ($this->metric === 'subgoals') {
            $children = $this->subgoals()->with('projects')->get();

            return $children->isEmpty() ? 0 : (int) round($children->avg(fn (self $goal): int => $goal->progress()));
        }

        $range = (float) $this->target_value - (float) $this->start_value;

        if ($range == 0.0) {
            return 0;
        }

        return (int) max(0, min(100, round(((float) $this->current_value - (float) $this->start_value) / $range * 100)));
    }

    protected function casts(): array
    {
        return ['due_date' => 'date', 'start_value' => 'float', 'target_value' => 'float', 'current_value' => 'float'];
    }
}
