<?php

namespace App\Actions;

use App\Models\User;
use App\Models\WorkspaceInvitation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AcceptWorkspaceInvitations
{
    /**
     * Add the user to every workspace that invited their email, and open the first one.
     */
    public function handle(User $user): void
    {
        $invitations = WorkspaceInvitation::query()->pending()->where('email', Str::lower($user->email))->get();

        if ($invitations->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($user, $invitations): void {
            foreach ($invitations as $invitation) {
                $invitation->workspace->members()->syncWithoutDetaching([
                    $user->id => ['role' => $invitation->role, 'status' => 'active', 'joined_at' => now()],
                ]);
                $invitation->update(['accepted_at' => now()]);
            }

            $user->update(['current_workspace_id' => $invitations->first()->workspace_id]);
        });

        $user->load(['currentWorkspace', 'workspaces']);
    }
}
