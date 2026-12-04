<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Notifications\WorkspaceInvitationSent;
use App\WorkspaceRole;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class WorkspaceMemberController extends Controller
{
    public function store(Request $request, Workspace $workspace): JsonResponse
    {
        Gate::authorize('update', $workspace);

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', Rule::in($this->manageableRoles())],
        ]);
        $email = Str::lower(trim($validated['email']));
        $member = User::query()->where('email', $email)->first();

        if ($member === null) {
            return $this->invite($request, $workspace, $email, $validated['role']);
        }

        abort_if($member->id === $workspace->owner_id, 422, 'The workspace owner is already a member.');

        $workspace->members()->syncWithoutDetaching([
            $member->id => ['role' => $validated['role'], 'status' => 'active', 'joined_at' => now()],
        ]);
        $workspace->members()->updateExistingPivot($member->id, [
            'role' => $validated['role'],
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return response()->json(['data' => $this->memberData($workspace, $member)], 201);
    }

    public function update(Request $request, Workspace $workspace, User $member): JsonResponse
    {
        Gate::authorize('update', $workspace);
        $this->ensureManageableMember($workspace, $member);

        $validated = $request->validate([
            'role' => ['required', Rule::in($this->manageableRoles())],
        ]);
        $workspace->members()->updateExistingPivot($member->id, ['role' => $validated['role']]);

        return response()->json(['data' => $this->memberData($workspace, $member)]);
    }

    public function destroy(Request $request, Workspace $workspace, User $member): JsonResponse
    {
        Gate::authorize('update', $workspace);
        $this->ensureManageableMember($workspace, $member);
        $workspace->members()->detach($member->id);

        return response()->json(status: 204);
    }

    /**
     * Invitations still waiting for someone to sign up.
     */
    public function invitations(Workspace $workspace): JsonResponse
    {
        Gate::authorize('update', $workspace);

        return response()->json(['data' => $workspace->invitations()->pending()->with('inviter:id,name')->latest()->get()
            ->map(fn (WorkspaceInvitation $invitation): array => ['id' => $invitation->id, 'email' => $invitation->email, 'role' => $invitation->role, 'invited_by' => $invitation->inviter?->name, 'created_at' => $invitation->created_at?->toIso8601String()])]);
    }

    public function cancelInvitation(Workspace $workspace, WorkspaceInvitation $invitation): JsonResponse
    {
        Gate::authorize('update', $workspace);
        abort_unless($invitation->workspace_id === $workspace->id, 404);
        $invitation->delete();

        return response()->json(status: 204);
    }

    private function invite(Request $request, Workspace $workspace, string $email, string $role): JsonResponse
    {
        $invitation = $workspace->invitations()->updateOrCreate(['email' => $email], ['role' => $role, 'invited_by' => $request->user()->id, 'accepted_at' => null]);

        try {
            Notification::route('mail', $email)->notify(new WorkspaceInvitationSent($invitation->load(['workspace', 'inviter'])));
        } catch (TransportExceptionInterface $exception) {
            report($exception);

            return response()->json(['message' => 'The invitation was saved, but the email could not be sent. Check the mail settings and try again.', 'data' => ['invited' => true, 'email' => $email, 'role' => $role, 'emailed' => false]], 202);
        }

        return response()->json(['data' => ['invited' => true, 'email' => $email, 'role' => $role, 'emailed' => true]], 202);
    }

    /** @return list<string> */
    private function manageableRoles(): array
    {
        return [WorkspaceRole::Admin->value, WorkspaceRole::Member->value, WorkspaceRole::Guest->value];
    }

    private function ensureManageableMember(Workspace $workspace, User $member): void
    {
        abort_if($member->id === $workspace->owner_id, 422, 'The workspace owner cannot be changed or removed.');
        abort_unless($workspace->members()->whereKey($member->id)->exists(), 404);
    }

    /** @return array{id: int, name: string, email: string, role: string} */
    private function memberData(Workspace $workspace, User $member): array
    {
        $role = $workspace->members()->whereKey($member->id)->firstOrFail()->pivot->role;

        return [
            'id' => $member->id,
            'name' => $member->name,
            'email' => $member->email,
            'role' => $role instanceof WorkspaceRole ? $role->value : $role,
        ];
    }
}
