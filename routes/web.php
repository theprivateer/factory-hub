<?php

use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignInLinkController;
use App\Http\Controllers\Auth\SignOutController;
use App\Http\Controllers\FinishUploadController;
use App\Http\Controllers\StartUploadController;
use App\Http\Controllers\UploadController;
use App\Http\Middleware\EnsureTokenFitsActor;
use App\Http\Middleware\RecordTokenUse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [SignInController::class, 'create'])->name('login');
    Route::post('/login', [SignInController::class, 'store'])
        ->middleware('throttle:sign-in-links')
        ->name('login.send');
});

Route::get('/login/{token}', SignInLinkController::class)->name('login.link');

// A file, for a person signed in or with a token, or a program with one. So it isn't in the `auth` group below. Only a
// UUID reaches it, since Postgres fails on anything else.
Route::get('/uploads/{upload}', UploadController::class)
    ->middleware(['auth:web,api,program', EnsureTokenFitsActor::class, RecordTokenUse::class])
    ->whereUuid('upload')
    ->name('uploads.show');

Route::middleware('auth')->group(function () {
    Route::get('/', fn (): RedirectResponse => to_route('triage'))->name('home');

    Route::livewire('/triage', 'pages::triage')->name('triage');
    Route::livewire('/projects/{project:key}', 'pages::project-issues')->name('projects.show');
    Route::livewire('/projects/{project:key}/triage', 'pages::triage')->name('projects.triage');

    Route::livewire('/issues/new', 'pages::new-issue')->name('issues.create');
    Route::livewire('/issues/{identifier}', 'pages::issue')->name('issues.show');

    Route::livewire('/initiatives', 'pages::initiatives')->name('initiatives');
    Route::livewire('/initiatives/new', 'pages::new-initiative')->name('initiatives.create');
    // No more digits than an id can have, since Postgres fails on a bigger number.
    Route::livewire('/initiatives/{initiative}', 'pages::initiative')->where('initiative', '[1-9][0-9]{0,17}')->name('initiatives.show');

    Route::livewire('/search', 'pages::search')->name('search');

    Route::view('/admin', 'admin')->middleware('can:admin')->name('admin');

    // For uploads.js, on Hub's own pages. Programs don't use these.
    Route::post('/uploads', StartUploadController::class)->name('uploads.start');
    Route::post('/uploads/{upload}/finish', FinishUploadController::class)->whereUuid('upload')->name('uploads.finish');

    Route::post('/logout', SignOutController::class)->name('logout');
});
