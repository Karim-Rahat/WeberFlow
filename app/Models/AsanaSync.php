<?php

namespace App\Models;

use Database\Factories\AsanaSyncFactory;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * One import (or dry run) from Asana. It records which project and task it reached, so a stopped
 * or failed run carries on from there instead of starting again.
 *
 * @property list<array{gid: string, name: string, archived: bool}>|null $projects
 * @property array<string, array<string, mixed>>|null $results
 * @property array{archived?: bool, only?: list<string>, asana_workspace?: string|null, skip?: list<string>, comments?: bool, attachments?: bool}|null $options
 */
#[Fillable(['workspace_id', 'user_id', 'dry_run', 'status', 'options', 'projects', 'project_index', 'task_index', 'task_count', 'results', 'summary', 'unmatched_people', 'error', 'started_at', 'finished_at'])]
class AsanaSync extends Model
{
    /** @use HasFactory<AsanaSyncFactory> */
    use HasFactory;

    public const UNFINISHED = ['queued', 'running', 'cancelling'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'queued', 'project_index' => 0, 'task_index' => 0, 'task_count' => 0];

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Mark runs that say they are running but that no worker has touched for a while as failed, so they
     * can be resumed instead of blocking new runs.
     */
    public static function closeAbandoned(int $workspaceId): void
    {
        self::query()
            ->where('workspace_id', $workspaceId)
            ->whereIn('status', ['running', 'cancelling'])
            ->where('updated_at', '<', now()->subMinutes(10))
            ->get()
            ->filter(fn (self $sync): bool => $sync->isIdle())
            ->each(fn (self $sync) => $sync->forceFill([
                'status' => $sync->status === 'cancelling' ? 'cancelled' : 'failed',
                'error' => $sync->status === 'cancelling' ? null : 'The import stopped unexpectedly. Continue it to carry on from here.',
                'finished_at' => now(),
            ])->save());
    }

    /**
     * The lock a worker holds while it moves this run on.
     */
    public function lock(int $seconds = 600): Lock
    {
        return Cache::lock("asana-sync-{$this->id}", $seconds);
    }

    /**
     * Whether no worker is moving this run on right now.
     */
    public function isIdle(): bool
    {
        $lock = $this->lock(10);

        if (! $lock->get()) {
            return false;
        }

        $lock->release();

        return true;
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::UNFINISHED, true);
    }

    /**
     * Share of the work done, counting the current project's tasks as a fraction of that project.
     */
    public function percent(): float
    {
        $projectCount = count($this->projects ?? []);

        if ($this->status === 'completed') {
            return 100.0;
        }

        if ($projectCount === 0) {
            return 0.0;
        }

        $current = $this->task_count > 0 ? min($this->task_index / $this->task_count, 1) : 0;

        return round(min(($this->project_index + $current) / $projectCount, 1) * 100, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        $projects = $this->projects ?? [];

        return [
            'id' => $this->id,
            'dry_run' => $this->dry_run,
            'status' => $this->status,
            'percent' => $this->percent(),
            'project_index' => $this->project_index,
            'project_count' => count($projects),
            'current_project' => $this->isActive() ? ($projects[$this->project_index]['name'] ?? null) : null,
            'task_index' => $this->task_index,
            'task_count' => $this->task_count,
            'results' => array_values($this->results ?? []),
            'teams' => array_values($this->summary['teams'] ?? []),
            'photos' => array_values($this->summary['photos'] ?? []),
            'unmatched_people' => $this->unmatched_people ?? [],
            'error' => $this->error,
            'started_by' => $this->user?->name,
            'started_at' => $this->started_at?->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    protected function casts(): array
    {
        return [
            'dry_run' => 'boolean',
            'options' => 'array',
            'projects' => 'array',
            'results' => 'array',
            'summary' => 'array',
            'unmatched_people' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
