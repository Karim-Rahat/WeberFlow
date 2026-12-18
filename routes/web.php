<?php

use App\Http\Controllers\Api\V1\MessageController;
use App\Http\Controllers\Api\V1\ProjectTaskCsvController;
use App\Http\Controllers\Api\V1\TaskAttachmentController;
use App\Models\Task;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function (Request $request) {
    return $request->filled('invite')
        ? redirect()->route('app', ['invite' => $request->string('invite')->toString()])
        : redirect('/flowchart.html');
})->name('project-flow');

Route::get('/app', function (Request $request) {
    // Older emails link to /app?task=ID; send people who may see that task straight to it.
    $task = $request->integer('task') > 0 ? Task::query()->with('project')->find($request->integer('task')) : null;

    if ($task?->project && $request->user()?->can('view', $task->project)) {
        return redirect($task->appUrl());
    }

    return view('app');
})->name('app');

Route::view('/app/reset-password/{token}', 'app')->name('password.reset');

Route::view('/app/{workspace}/{project}', 'app')
    ->whereNumber('project')
    ->name('projects.open');

// Every other screen has its own address too (settings sections, inbox threads, project tabs and so on);
// the app reads the rest of the path itself.
Route::view('/app/{workspace}/{page}', 'app')
    ->where('page', '.+')
    ->name('app.page');

Route::get('/implementation-plan', function () {
    return response()->file(base_path('IMPLEMENTATION_PLAN.md'), [
        'Content-Type' => 'text/markdown; charset=UTF-8',
    ]);
})->name('implementation-plan');

/*
 * Files people open in a new tab or by address. Served with the web session so they work
 * without the Referer header that the API's single-page-app sign-in check relies on.
 */
Route::prefix('api/v1')->middleware('auth:sanctum')->group(function (): void {
    Route::get('/projects/{project}/tasks/export', [ProjectTaskCsvController::class, 'export'])->name('api.project-tasks.export');
    Route::get('/attachments/{attachment}', [TaskAttachmentController::class, 'show'])->name('api.attachments.show');
    Route::get('/messages/{message}/image', [MessageController::class, 'image'])->name('api.messages.image');
});
