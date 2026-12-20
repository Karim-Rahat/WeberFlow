<?php

use App\Http\Controllers\Api\V1\Admin\AdminDashboardController;
use App\Http\Controllers\Api\V1\Admin\AdminUserController;
use App\Http\Controllers\Api\V1\Admin\AdminWorkspaceController;
use App\Http\Controllers\Api\V1\AsanaSyncController;
use App\Http\Controllers\Api\V1\Auth\EmailVerificationNotificationController;
use App\Http\Controllers\Api\V1\Auth\NewPasswordController;
use App\Http\Controllers\Api\V1\Auth\PasswordResetLinkController;
use App\Http\Controllers\Api\V1\Auth\RegisteredUserController;
use App\Http\Controllers\Api\V1\Auth\SessionController;
use App\Http\Controllers\Api\V1\Auth\VerifyEmailController;
use App\Http\Controllers\Api\V1\AutomationRuleController;
use App\Http\Controllers\Api\V1\CurrentWorkspaceController;
use App\Http\Controllers\Api\V1\DashboardController;
use App\Http\Controllers\Api\V1\DeviceTokenController;
use App\Http\Controllers\Api\V1\GoalController;
use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\NotificationPreferenceController;
use App\Http\Controllers\Api\V1\PortfolioController;
use App\Http\Controllers\Api\V1\ProfileController;
use App\Http\Controllers\Api\V1\ProjectController;
use App\Http\Controllers\Api\V1\ProjectCustomFieldController;
use App\Http\Controllers\Api\V1\ProjectFavoriteController;
use App\Http\Controllers\Api\V1\ProjectFormController;
use App\Http\Controllers\Api\V1\ProjectMemberController;
use App\Http\Controllers\Api\V1\ProjectMessageController;
use App\Http\Controllers\Api\V1\ProjectSectionController;
use App\Http\Controllers\Api\V1\ProjectTaskController;
use App\Http\Controllers\Api\V1\ProjectTaskCsvController;
use App\Http\Controllers\Api\V1\ProjectTeamController;
use App\Http\Controllers\Api\V1\ProjectTemplateController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\SavedSearchController;
use App\Http\Controllers\Api\V1\SearchController;
use App\Http\Controllers\Api\V1\StatusUpdateController;
use App\Http\Controllers\Api\V1\TagController;
use App\Http\Controllers\Api\V1\TaskApprovalController;
use App\Http\Controllers\Api\V1\TaskAttachmentController;
use App\Http\Controllers\Api\V1\TaskCommentController;
use App\Http\Controllers\Api\V1\TaskController;
use App\Http\Controllers\Api\V1\TaskDependencyController;
use App\Http\Controllers\Api\V1\TaskTagController;
use App\Http\Controllers\Api\V1\TeamController;
use App\Http\Controllers\Api\V1\TimeEntryController;
use App\Http\Controllers\Api\V1\WorkspaceController;
use App\Http\Controllers\Api\V1\WorkspaceMemberController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::post('/auth/register', RegisteredUserController::class)->name('api.auth.register');
        Route::post('/auth/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('api.auth.login');
        Route::post('/auth/forgot-password', PasswordResetLinkController::class)->middleware('throttle:auth-email')->name('password.email');
        Route::post('/auth/reset-password', NewPasswordController::class)->name('password.store');
    });

    // The signed link proves who it is for, so it works in any browser, signed in or not.
    Route::get('/email/verify/{id}/{hash}', VerifyEmailController::class)
        ->middleware(['signed', 'throttle:6,1'])
        ->name('verification.verify');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::delete('/auth/session', [SessionController::class, 'destroy'])->name('api.auth.logout');
        Route::get('/me', [ProfileController::class, 'show'])->name('api.profile.show');
        Route::patch('/me', [ProfileController::class, 'update'])->name('api.profile.update');
        Route::get('/search', SearchController::class)->name('api.search');
        Route::get('/saved-searches', [SavedSearchController::class, 'index'])->name('api.saved-searches.index');
        Route::post('/saved-searches', [SavedSearchController::class, 'store'])->name('api.saved-searches.store');
        Route::delete('/saved-searches/{savedSearch}', [SavedSearchController::class, 'destroy'])->name('api.saved-searches.destroy');

        Route::post('/email/verification-notification', EmailVerificationNotificationController::class)
            ->middleware('throttle:auth-email')
            ->name('verification.send');

        Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('api.workspaces.index');
        Route::post('/workspaces', [WorkspaceController::class, 'store'])->name('api.workspaces.store');
        Route::get('/workspaces/{workspace}', [WorkspaceController::class, 'show'])->name('api.workspaces.show');
        Route::get('/workspaces/{workspace}/members', [WorkspaceController::class, 'members'])->name('api.workspaces.members');
        Route::post('/workspaces/{workspace}/members', [WorkspaceMemberController::class, 'store'])->name('api.workspace-members.store');
        Route::get('/workspaces/{workspace}/invitations', [WorkspaceMemberController::class, 'invitations'])->name('api.workspace-invitations.index');
        Route::delete('/workspaces/{workspace}/invitations/{invitation}', [WorkspaceMemberController::class, 'cancelInvitation'])->name('api.workspace-invitations.destroy');
        Route::patch('/workspaces/{workspace}/members/{member}', [WorkspaceMemberController::class, 'update'])->name('api.workspace-members.update');
        Route::delete('/workspaces/{workspace}/members/{member}', [WorkspaceMemberController::class, 'destroy'])->name('api.workspace-members.destroy');
        Route::get('/workspaces/{workspace}/asana-sync', [AsanaSyncController::class, 'show'])->name('api.asana-sync.show');
        Route::post('/workspaces/{workspace}/asana-sync', [AsanaSyncController::class, 'store'])->name('api.asana-sync.store');
        Route::put('/workspaces/{workspace}/asana-sync/skipped-projects', [AsanaSyncController::class, 'skip'])->name('api.asana-sync.skip');
        Route::post('/workspaces/{workspace}/asana-sync/{asanaSync}/cancel', [AsanaSyncController::class, 'cancel'])->name('api.asana-sync.cancel');
        Route::put('/current-workspace', CurrentWorkspaceController::class)->name('api.current-workspace.update');

        Route::get('/workspaces/{workspace}/tags', [TagController::class, 'index'])->name('api.tags.index');
        Route::get('/workspaces/{workspace}/projects', [ProjectController::class, 'index'])->name('api.projects.index');
        Route::post('/workspaces/{workspace}/projects', [ProjectController::class, 'store'])->name('api.projects.store');
        Route::get('/projects/{project}', [ProjectController::class, 'show'])->name('api.projects.show');
        Route::patch('/projects/{project}', [ProjectController::class, 'update'])->name('api.projects.update');
        Route::get('/projects/{project}/workload', [ProjectController::class, 'workload'])->name('api.projects.workload');
        Route::put('/projects/{project}/favorite', [ProjectFavoriteController::class, 'store'])->name('api.project-favorites.store');
        Route::delete('/projects/{project}/favorite', [ProjectFavoriteController::class, 'destroy'])->name('api.project-favorites.destroy');
        Route::post('/projects/{project}/sections', [ProjectSectionController::class, 'store'])->name('api.project-sections.store');
        Route::patch('/sections/{projectSection}', [ProjectSectionController::class, 'update'])->name('api.project-sections.update');
        Route::delete('/sections/{projectSection}', [ProjectSectionController::class, 'destroy'])->name('api.project-sections.destroy');
        Route::get('/projects/{project}/messages', [ProjectMessageController::class, 'index'])->name('api.project-messages.index');
        Route::post('/projects/{project}/messages', [ProjectMessageController::class, 'store'])->name('api.project-messages.store');
        Route::delete('/projects/{project}/messages/{projectMessage}', [ProjectMessageController::class, 'destroy'])->name('api.project-messages.destroy');
        Route::post('/projects/{project}/tasks', [ProjectTaskController::class, 'store'])->name('api.project-tasks.store');
        Route::post('/projects/{project}/tasks/import', [ProjectTaskCsvController::class, 'import'])->name('api.project-tasks.import');
        Route::post('/projects/{project}/custom-fields', [ProjectCustomFieldController::class, 'store'])->name('api.project-custom-fields.store');
        Route::delete('/projects/{project}/custom-fields/{customField}', [ProjectCustomFieldController::class, 'destroy'])->name('api.project-custom-fields.destroy');
        Route::post('/projects/{project}/forms', [ProjectFormController::class, 'store'])->name('api.project-forms.store');
        Route::delete('/projects/{project}/forms/{projectForm}', [ProjectFormController::class, 'destroy'])->name('api.project-forms.destroy');
        Route::post('/forms/{projectForm}/submissions', [ProjectFormController::class, 'submit'])->name('api.project-forms.submit');
        Route::get('/workspaces/{workspace}/templates', [ProjectTemplateController::class, 'index'])->name('api.project-templates.index');
        Route::post('/projects/{project}/templates', [ProjectTemplateController::class, 'store'])->name('api.project-templates.store');
        Route::post('/workspaces/{workspace}/templates/{projectTemplate}', [ProjectTemplateController::class, 'apply'])->name('api.project-templates.apply');
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->name('api.tasks.show');
        Route::patch('/tasks/{task}', [TaskController::class, 'update'])->name('api.tasks.update');
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->name('api.tasks.destroy');
        Route::get('/tasks/{task}/comments', [TaskCommentController::class, 'index'])->name('api.task-comments.index');
        Route::post('/tasks/{task}/comments', [TaskCommentController::class, 'store'])->name('api.task-comments.store');
        Route::post('/tasks/{task}/attachments', [TaskAttachmentController::class, 'store'])->name('api.task-attachments.store');
        Route::delete('/attachments/{attachment}', [TaskAttachmentController::class, 'destroy'])->name('api.attachments.destroy');
        Route::post('/tasks/{task}/tags', [TaskTagController::class, 'store'])->name('api.task-tags.store');
        Route::delete('/tasks/{task}/tags/{tag}', [TaskTagController::class, 'destroy'])->name('api.task-tags.destroy');
        Route::post('/tasks/{task}/dependencies', [TaskDependencyController::class, 'store'])->name('api.task-dependencies.store');
        Route::delete('/tasks/{task}/dependencies', [TaskDependencyController::class, 'destroy'])->name('api.task-dependencies.destroy');
        Route::get('/workspaces/{workspace}/messages', [MessageController::class, 'index'])->name('api.messages.index');
        Route::post('/workspaces/{workspace}/messages', [MessageController::class, 'store'])->name('api.messages.store');
        Route::get('/workspaces/{workspace}/messages/{user}', [MessageController::class, 'thread'])->name('api.messages.thread');

        Route::get('/dashboard', DashboardController::class)->name('api.dashboard');

        Route::get('/workspaces/{workspace}/teams', [TeamController::class, 'index'])->name('api.teams.index');
        Route::post('/workspaces/{workspace}/teams', [TeamController::class, 'store'])->name('api.teams.store');
        Route::get('/teams/{team}', [TeamController::class, 'show'])->name('api.teams.show');
        Route::patch('/teams/{team}', [TeamController::class, 'update'])->name('api.teams.update');
        Route::delete('/teams/{team}', [TeamController::class, 'destroy'])->name('api.teams.destroy');
        Route::post('/teams/{team}/members', [TeamController::class, 'addMember'])->name('api.team-members.store');
        Route::delete('/teams/{team}/members/{userId}', [TeamController::class, 'removeMember'])->whereNumber('userId')->name('api.team-members.destroy');

        Route::get('/projects/{project}/members', [ProjectMemberController::class, 'index'])->name('api.project-members.index');
        Route::post('/projects/{project}/members', [ProjectMemberController::class, 'store'])->name('api.project-members.store');
        Route::delete('/projects/{project}/members/{userId}', [ProjectMemberController::class, 'destroy'])->whereNumber('userId')->name('api.project-members.destroy');
        Route::get('/projects/{project}/teams', [ProjectTeamController::class, 'index'])->name('api.project-teams.index');
        Route::post('/projects/{project}/teams', [ProjectTeamController::class, 'store'])->name('api.project-teams.store');
        Route::delete('/projects/{project}/teams/{teamId}', [ProjectTeamController::class, 'destroy'])->whereNumber('teamId')->name('api.project-teams.destroy');
        Route::get('/projects/{project}/rules', [AutomationRuleController::class, 'index'])->name('api.automation-rules.index');
        Route::post('/projects/{project}/rules', [AutomationRuleController::class, 'store'])->name('api.automation-rules.store');
        Route::patch('/rules/{automationRule}', [AutomationRuleController::class, 'update'])->name('api.automation-rules.update');
        Route::delete('/rules/{automationRule}', [AutomationRuleController::class, 'destroy'])->name('api.automation-rules.destroy');

        Route::get('/{subjectType}/{subjectId}/status-updates', [StatusUpdateController::class, 'index'])->whereIn('subjectType', ['projects', 'portfolios', 'goals'])->whereNumber('subjectId')->name('api.status-updates.index');
        Route::post('/{subjectType}/{subjectId}/status-updates', [StatusUpdateController::class, 'store'])->whereIn('subjectType', ['projects', 'portfolios', 'goals'])->whereNumber('subjectId')->name('api.status-updates.store');

        Route::get('/workspaces/{workspace}/portfolios', [PortfolioController::class, 'index'])->name('api.portfolios.index');
        Route::post('/workspaces/{workspace}/portfolios', [PortfolioController::class, 'store'])->name('api.portfolios.store');
        Route::get('/portfolios/{portfolio}', [PortfolioController::class, 'show'])->name('api.portfolios.show');
        Route::patch('/portfolios/{portfolio}', [PortfolioController::class, 'update'])->name('api.portfolios.update');
        Route::delete('/portfolios/{portfolio}', [PortfolioController::class, 'destroy'])->name('api.portfolios.destroy');

        Route::get('/workspaces/{workspace}/goals', [GoalController::class, 'index'])->name('api.goals.index');
        Route::post('/workspaces/{workspace}/goals', [GoalController::class, 'store'])->name('api.goals.store');
        Route::patch('/goals/{goal}', [GoalController::class, 'update'])->name('api.goals.update');
        Route::delete('/goals/{goal}', [GoalController::class, 'destroy'])->name('api.goals.destroy');

        Route::post('/tasks/{task}/approval', TaskApprovalController::class)->name('api.task-approvals.store');
        Route::post('/tasks/{task}/time-entries', [TimeEntryController::class, 'store'])->name('api.time-entries.store');
        Route::post('/tasks/{task}/timer', [TimeEntryController::class, 'start'])->name('api.timer.start');
        Route::get('/timer', [TimeEntryController::class, 'running'])->name('api.timer.show');
        Route::delete('/timer', [TimeEntryController::class, 'stop'])->name('api.timer.stop');
        Route::delete('/time-entries/{timeEntry}', [TimeEntryController::class, 'destroy'])->name('api.time-entries.destroy');
        Route::get('/workspaces/{workspace}/timesheet', [TimeEntryController::class, 'timesheet'])->name('api.timesheet');

        Route::post('/workspaces/{workspace}/reports/run', [ReportController::class, 'run'])->name('api.reports.run');
        Route::get('/workspaces/{workspace}/reports', [ReportController::class, 'index'])->name('api.reports.index');
        Route::post('/workspaces/{workspace}/reports', [ReportController::class, 'store'])->name('api.reports.store');
        Route::get('/reports/{savedReport}', [ReportController::class, 'show'])->name('api.reports.show');
        Route::delete('/reports/{savedReport}', [ReportController::class, 'destroy'])->name('api.reports.destroy');

        Route::get('/notifications', [NotificationController::class, 'index'])->name('api.notifications.index');
        Route::get('/push', [DeviceTokenController::class, 'config'])->name('api.push.config');
        Route::post('/push/devices', [DeviceTokenController::class, 'store'])->name('api.push.devices.store');
        Route::delete('/push/devices', [DeviceTokenController::class, 'destroy'])->name('api.push.devices.destroy');
        Route::post('/notifications/read-all', [NotificationController::class, 'readAll'])->name('api.notifications.read-all');
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'read'])->name('api.notifications.read');

        Route::get('/notification-preferences', [NotificationPreferenceController::class, 'show'])->name('api.notification-preferences.show');
        Route::put('/notification-preferences', [NotificationPreferenceController::class, 'update'])->name('api.notification-preferences.update');

        Route::prefix('admin')->middleware('platform-admin')->group(function (): void {
            Route::get('/dashboard', AdminDashboardController::class)->name('api.admin.dashboard');
            Route::patch('/users/{user}', [AdminUserController::class, 'update'])->name('api.admin.users.update');
            Route::put('/workspaces/{workspace}/owner', [AdminWorkspaceController::class, 'transferOwner'])->name('api.admin.workspaces.owner');
        });
    });
});
