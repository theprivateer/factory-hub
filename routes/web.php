<?php

use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignInLinkController;
use App\Http\Controllers\Auth\SignOutController;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [SignInController::class, 'create'])->name('login');
    Route::post('/login', [SignInController::class, 'store'])
        ->middleware('throttle:sign-in-links')
        ->name('login.send');
});

Route::get('/login/{token}', SignInLinkController::class)->name('login.link');

Route::middleware('auth')->group(function () {
    Route::get('/', fn (): RedirectResponse => to_route('triage'))->name('home');

    Route::livewire('/triage', 'pages::triage')->name('triage');
    Route::livewire('/projects/{project:key}/triage', 'pages::triage')->name('projects.triage');

    // Only the title and description until HUB-12 builds the rest.
    Route::get('/issues/{identifier}', fn (string $identifier): View => view('issues.show', [
        'issue' => Issue::findByIdentifier($identifier) ?? abort(404),
    ]))->name('issues.show');

    // Pages that aren't built yet. Each one's own issue replaces what's behind its route name.
    Route::get('/projects/{project:key}', fn (Project $project): View => view('not-built', ['heading' => "{$project->name} issues"]))
        ->name('projects.show');
    Route::view('/initiatives', 'not-built', ['heading' => 'Initiatives'])->name('initiatives');
    Route::view('/search', 'not-built', ['heading' => 'Search'])->name('search');
    Route::view('/admin', 'not-built', ['heading' => 'Admin'])->middleware('can:admin')->name('admin');

    if (app()->environment(['local', 'testing'])) {
        Route::view('/markdown-sample', 'markdown-sample')->name('markdown-sample');
    }

    Route::post('/logout', SignOutController::class)->name('logout');
});
