<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;
use App\WorkspaceRole;

class ProjectPolicy
{
    /**
     * Owners and admins see everything. Members see workspace-visible projects and
     * private projects they belong to. Guests only see projects they were added to.
     */
    public function view(User $user, Project $project): bool
    {
        $role = $project->workspace->roleFor($user);

        return match ($role) {
            WorkspaceRole::Owner, WorkspaceRole::Admin => $user->hasWorkspaceRole($project->workspace, $role),
            WorkspaceRole::Member => $user->hasWorkspaceRole($project->workspace, $role) && ($project->privacy === 'workspace' || $this->belongsToProject($user, $project)),
            WorkspaceRole::Guest => $user->hasWorkspaceRole($project->workspace, $role) && $this->belongsToProject($user, $project),
            default => false,
        };
    }

    public function create(User $user, int $workspaceId): bool
    {
        return $user->workspaceMemberships()
            ->where('workspace_id', $workspaceId)
            ->where('status', 'active')
            ->whereIn('role', [WorkspaceRole::Owner->value, WorkspaceRole::Admin->value, WorkspaceRole::Member->value])
            ->exists();
    }

    /**
     * Editing work inside a project: owners, admins and the project owner always can;
     * otherwise the user's project role decides, and workspace members without an
     * explicit role may edit workspace-visible projects.
     */
    public function update(User $user, Project $project): bool
    {
        if ($this->manage($user, $project)) {
            return true;
        }

        if (! $this->view($user, $project)) {
            return false;
        }

        $projectRole = $project->projectRoleFor($user);

        if ($projectRole !== null) {
            return $projectRole === 'editor';
        }

        return $project->workspace->roleFor($user) === WorkspaceRole::Member;
    }

    /**
     * Commenting is allowed for editors and commenters, but not for viewers.
     */
    public function comment(User $user, Project $project): bool
    {
        return $this->update($user, $project) || ($this->view($user, $project) && $project->projectRoleFor($user) === 'commenter');
    }

    /**
     * Managing project settings, sharing and rules.
     */
    public function manage(User $user, Project $project): bool
    {
        return $user->hasWorkspaceRole($project->workspace, WorkspaceRole::Owner, WorkspaceRole::Admin)
            || $project->owner_id === $user->id;
    }

    private function belongsToProject(User $user, Project $project): bool
    {
        return $project->owner_id === $user->id || Project::query()->whereKey($project->id)->sharedWith($user)->exists();
    }
}
