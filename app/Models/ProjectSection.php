<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

#[Fillable(['project_id', 'name', 'position', 'completes_tasks', 'asana_gid'])]
class ProjectSection extends Model
{
    /**
     * Section names that mark their tasks complete unless someone turns that off.
     *
     * @var list<string>
     */
    public const DONE_NAMES = ['done', 'completed', 'complete', 'finished', 'closed'];

    protected static function booted(): void
    {
        static::creating(function (ProjectSection $section): void {
            if ($section->getAttribute('completes_tasks') === null) {
                $section->completes_tasks = in_array(Str::lower(trim((string) $section->name)), self::DONE_NAMES, true);
            }
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class, 'section_id')->orderBy('position');
    }

    protected function casts(): array
    {
        return ['completes_tasks' => 'boolean'];
    }
}
