<?php

namespace App\Models;

use App\WorkspaceRole;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

#[Fillable(['workspace_id', 'owner_id', 'team_id', 'name', 'description', 'status', 'privacy', 'start_date', 'due_date', 'asana_gid'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function sections(): HasMany
    {
        return $this->hasMany(ProjectSection::class)->orderBy('position');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->orderBy('position');
    }

    public function customFields(): HasMany
    {
        return $this->hasMany(CustomField::class)->orderBy('position');
    }

    public function forms(): HasMany
    {
        return $this->hasMany(ProjectForm::class)->latest();
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_members')->withPivot('role')->withTimestamps();
    }

    /**
     * People who starred the project.
     */
    public function favoritedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'project_favorites')->withTimestamps();
    }

    /**
     * Adds an is_favorite flag saying whether the person starred each project.
     */
    public function scopeWithFavoriteFlagFor(Builder $query, User $user): void
    {
        $query->withExists(['favoritedBy as is_favorite' => fn (Builder $favorites) => $favorites->whereKey($user->id)]);
    }

    public function statusUpdates(): MorphMany
    {
        return $this->morphMany(StatusUpdate::class, 'subject')->latest();
    }

    public function projectMessages(): HasMany
    {
        return $this->hasMany(ProjectMessage::class)->latest();
    }

    public function automationRules(): HasMany
    {
        return $this->hasMany(AutomationRule::class)->latest();
    }

    public function portfolios(): BelongsToMany
    {
        return $this->belongsToMany(Portfolio::class)->withTimestamps();
    }

    /**
     * Teams the project is shared with; everyone on a team gets its role.
     */
    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'project_teams')->withPivot('role')->withTimestamps();
    }

    /**
     * The person's own role on the project, or else the strongest role a team of theirs was given.
     */
    public function projectRoleFor(User $user): ?string
    {
        $ownRole = $this->members()->whereKey($user->getKey())->first()?->pivot->role;

        if ($ownRole !== null) {
            return $ownRole;
        }

        $teamRoles = $this->teams()->whereHas('members', fn (Builder $members) => $members->whereKey($user->getKey()))->pluck('project_teams.role');

        return collect(['editor', 'commenter', 'viewer'])->first(fn (string $role): bool => $teamRoles->contains($role));
    }

    /**
     * Projects the user was added to, on their own or through one of their teams.
     */
    public function scopeSharedWith(Builder $query, User $user): void
    {
        $query->where(fn (Builder $shared) => $shared
            ->whereHas('members', fn (Builder $members) => $members->whereKey($user->id))
            ->orWhereHas('teams.members', fn (Builder $members) => $members->whereKey($user->id)));
    }

    /**
     * Limit a project query to the projects the user may see: workspace-visible
     * projects for full members, plus any project the user was added to.
     */
    public function scopeVisibleTo(Builder $query, User $user, Workspace $workspace): void
    {
        $role = $workspace->roleFor($user);

        if (in_array($role, [WorkspaceRole::Owner, WorkspaceRole::Admin], true)) {
            return;
        }

        $query->where(function (Builder $visible) use ($user, $role): void {
            if ($role === WorkspaceRole::Member) {
                $visible->where('privacy', 'workspace');
            }

            $visible->orWhere('owner_id', $user->id)
                ->orWhere(fn (Builder $shared) => $shared->sharedWith($user));
        });
    }

    /**
     * Completion percentage of the project's tasks.
     */
    public function progress(): int
    {
        $total = $this->tasks()->count();

        return $total === 0 ? 0 : (int) round($this->tasks()->where('status', 'complete')->count() / $total * 100);
    }

    protected function casts(): array
    {
        return ['start_date' => 'date', 'due_date' => 'date'];
    }
}
