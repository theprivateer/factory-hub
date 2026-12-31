<?php

use App\Http\Controllers\Api\V1\CreateIssueController;
use App\Http\Controllers\Api\V1\FinishUploadController;
use App\Http\Controllers\Api\V1\ListIssuesController;
use App\Http\Controllers\Api\V1\ListLabelsController;
use App\Http\Controllers\Api\V1\ListProjectsController;
use App\Http\Controllers\Api\V1\StartUploadController;
use Illuminate\Support\Facades\Route;

// The HTTP API for programs, under /api (bootstrap/app.php), with no session, cookies or CSRF token. Each route calls
// the action its MCP tool calls. docs/api.md says how to use it, and has to name every route here.

Route::prefix('v1')->name('api.v1.')->middleware(['program-auth', 'throttle:api'])->group(function () {
    Route::get('/projects', ListProjectsController::class)->name('projects.index');
    Route::get('/labels', ListLabelsController::class)->name('labels.index');

    // Not a UUID here: FinishUpload refuses any other id as an unknown upload.
    Route::post('/uploads', StartUploadController::class)->name('uploads.start');
    Route::post('/uploads/{id}/finish', FinishUploadController::class)->name('uploads.finish');

    Route::get('/issues', ListIssuesController::class)->name('issues.index');
    Route::post('/issues', CreateIssueController::class)->name('issues.create');
});
