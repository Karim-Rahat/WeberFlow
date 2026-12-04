<?php

namespace Tests\Feature;

use App\Actions\CreateUserWithWorkspace;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Notifications\WorkspaceInvitationSent;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class WorkspaceManagementTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_member_lists_only_their_workspaces(): void
    {
        $user = $this->createUserWithWorkspace('member@example.com', 'Member Workspace');
        $this->createUserWithWorkspace('other@example.com', 'Hidden Workspace');

        $response = $this->actingAs($user)->getJson('/api/v1/workspaces');

        $response
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Member Workspace');
    }

    public function test_authenticated_user_can_create_a_workspace_and_becomes_its_owner(): void
    {
        $user = $this->createUserWithWorkspace('owner@example.com', 'First Workspace');

        $response = $this->actingAs($user)->postJson('/api/v1/workspaces', [
            'name' => 'Second Workspace',
            'timezone' => 'Asia/Dhaka',
        ]);

        $response->assertCreated()->assertJsonPath('data.name', 'Second Workspace');
        $workspaceId = $response->json('data.id');
        $this->assertDatabaseHas('workspace_members', [
            'workspace_id' => $workspaceId,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
        $this->assertSame($workspaceId, $user->fresh()->current_workspace_id);
    }

    public function test_member_can_switch_to_their_workspace(): void
    {
        $user = $this->createUserWithWorkspace('owner@example.com', 'First Workspace');
        $second = $this->actingAs($user)->postJson('/api/v1/workspaces', ['name' => 'Second Workspace'])->json('data');
        $firstWorkspaceId = $user->current_workspace_id;
        $user->update(['current_workspace_id' => $firstWorkspaceId]);

        $response = $this->actingAs($user)->putJson('/api/v1/current-workspace', [
            'workspace_id' => $second['id'],
        ]);

        $response->assertOk()->assertJsonPath('data.id', $second['id']);
        $this->assertSame($second['id'], $user->fresh()->current_workspace_id);
    }

    public function test_member_cannot_discover_or_switch_to_another_users_workspace(): void
    {
        $user = $this->createUserWithWorkspace('member@example.com', 'Member Workspace');
        $other = $this->createUserWithWorkspace('other@example.com', 'Hidden Workspace');

        $this->actingAs($user)
            ->getJson('/api/v1/workspaces/'.$other->current_workspace_id)
            ->assertNotFound();

        $this->actingAs($user)
            ->putJson('/api/v1/current-workspace', ['workspace_id' => $other->current_workspace_id])
            ->assertNotFound();

        $this->assertNotSame($other->current_workspace_id, $user->fresh()->current_workspace_id);
    }

    public function test_owner_can_add_an_existing_user_to_the_workspace(): void
    {
        $owner = $this->createUserWithWorkspace('owner@example.com', 'Owner Workspace');
        $member = $this->createUserWithWorkspace('member@example.com', 'Member Workspace');

        $response = $this->actingAs($owner)->postJson('/api/v1/workspaces/'.$owner->current_workspace_id.'/members', [
            'email' => $member->email,
            'role' => 'member',
        ]);

        $response
            ->assertCreated()
            ->assertJsonPath('data.email', $member->email)
            ->assertJsonPath('data.role', 'member');
        $this->assertDatabaseHas('workspace_members', [
            'workspace_id' => $owner->current_workspace_id,
            'user_id' => $member->id,
            'role' => 'member',
            'status' => 'active',
        ]);
    }

    public function test_regular_member_cannot_manage_workspace_members(): void
    {
        $owner = $this->createUserWithWorkspace('owner@example.com', 'Owner Workspace');
        $member = $this->createUserWithWorkspace('member@example.com', 'Member Workspace');
        $target = $this->createUserWithWorkspace('target@example.com', 'Target Workspace');
        $owner->currentWorkspace->members()->attach($member->id, ['role' => 'member', 'status' => 'active', 'joined_at' => now()]);

        $this->actingAs($member)
            ->postJson('/api/v1/workspaces/'.$owner->current_workspace_id.'/members', ['email' => $target->email, 'role' => 'member'])
            ->assertForbidden();
    }

    public function test_owner_can_invite_someone_without_an_account_who_joins_on_sign_up(): void
    {
        Notification::fake();
        $owner = $this->createUserWithWorkspace('owner@example.com', 'Owner Workspace');

        $this->actingAs($owner)
            ->postJson('/api/v1/workspaces/'.$owner->current_workspace_id.'/members', ['email' => 'New.Person@Example.com', 'role' => 'admin'])
            ->assertAccepted()
            ->assertJsonPath('data.invited', true)
            ->assertJsonPath('data.email', 'new.person@example.com');

        Notification::assertSentOnDemand(WorkspaceInvitationSent::class, fn (WorkspaceInvitationSent $notification, array $channels, object $notifiable): bool => $notifiable->routes['mail'] === 'new.person@example.com'
            && $notification->toMail($notifiable)->actionUrl === route('app', ['invite' => 'new.person@example.com']));
        $this->actingAs($owner)->getJson('/api/v1/workspaces/'.$owner->current_workspace_id.'/invitations')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.role', 'admin');
    }

    public function test_an_invited_person_joins_the_workspace_when_they_sign_up(): void
    {
        $owner = $this->createUserWithWorkspace('owner@example.com', 'Owner Workspace');
        $owner->currentWorkspace->invitations()->create(['email' => 'new.person@example.com', 'role' => 'admin', 'invited_by' => $owner->id]);

        $this->withHeader('Origin', config('app.url'))->postJson('/api/v1/auth/register', [
            'name' => 'New Person', 'email' => 'new.person@example.com', 'password' => 'Secure123', 'password_confirmation' => 'Secure123', 'workspace_name' => 'Own Space', 'timezone' => 'UTC',
        ])->assertCreated();

        $newcomer = User::query()->where('email', 'new.person@example.com')->sole();
        $this->assertSame($owner->current_workspace_id, $newcomer->current_workspace_id);
        $this->assertDatabaseHas('workspace_members', ['workspace_id' => $owner->current_workspace_id, 'user_id' => $newcomer->id, 'role' => 'admin']);
        $this->assertNotNull(WorkspaceInvitation::query()->sole()->accepted_at);
    }

    public function test_an_invited_person_can_sign_up_without_naming_a_workspace(): void
    {
        $owner = $this->createUserWithWorkspace('owner@example.com', 'Owner Workspace');
        $owner->currentWorkspace->invitations()->create(['email' => 'new.person@example.com', 'role' => 'member', 'invited_by' => $owner->id]);

        $this->withHeader('Origin', config('app.url'))->postJson('/api/v1/auth/register', [
            'name' => 'New Person', 'email' => 'new.person@example.com', 'password' => 'Secure123', 'password_confirmation' => 'Secure123', 'timezone' => 'UTC',
        ])->assertCreated();

        $newcomer = User::query()->where('email', 'new.person@example.com')->sole();
        $this->assertSame($owner->current_workspace_id, $newcomer->current_workspace_id);
        $this->assertSame(1, $newcomer->workspaces()->count());
        $this->assertDatabaseCount('workspaces', 1);
    }

    public function test_people_without_an_invitation_must_name_a_workspace(): void
    {
        $this->withHeader('Origin', config('app.url'))->postJson('/api/v1/auth/register', [
            'name' => 'New Person', 'email' => 'new.person@example.com', 'password' => 'Secure123', 'password_confirmation' => 'Secure123', 'timezone' => 'UTC',
        ])->assertUnprocessable()->assertJsonValidationErrors('workspace_name');
    }

    public function test_invite_links_open_the_app_with_the_invited_email(): void
    {
        $this->get('/?invite=new.person%40example.com')->assertRedirect(route('app', ['invite' => 'new.person@example.com']));
        $this->get('/')->assertRedirect('/flowchart.html');
    }

    public function test_owner_can_cancel_a_pending_invitation(): void
    {
        Notification::fake();
        $owner = $this->createUserWithWorkspace('owner@example.com', 'Owner Workspace');
        $this->actingAs($owner)->postJson('/api/v1/workspaces/'.$owner->current_workspace_id.'/members', ['email' => 'later@example.com', 'role' => 'member'])->assertAccepted();

        $this->actingAs($owner)->deleteJson('/api/v1/workspaces/'.$owner->current_workspace_id.'/invitations/'.WorkspaceInvitation::query()->sole()->id)->assertNoContent();

        $this->assertDatabaseCount('workspace_invitations', 0);
    }

    private function createUserWithWorkspace(string $email, string $workspaceName): User
    {
        return app(CreateUserWithWorkspace::class)->handle([
            'name' => 'Workspace Owner',
            'email' => $email,
            'password' => 'password',
            'workspace_name' => $workspaceName,
            'timezone' => 'UTC',
        ]);
    }
}
