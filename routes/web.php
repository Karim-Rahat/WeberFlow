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

Route::view('/app', 'app')->name('app');

Route::view('/app/reset-password/{token}', 'app')->name('password.reset');

Route::view('/app/{workspace}/{project}', 'app')
    ->whereNumber('project')
    ->name('projects.open');

Route::get('/implementation-plan', function () {
    return response()->file(base_path('IMPLEMENTATION_PLAN.md'), [
        'Content-Type' => 'text/markdown; charset=UTF-8',
    ]);
})->name('implementation-plan');
