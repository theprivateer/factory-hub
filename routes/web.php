<?php

use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignInLinkController;
use App\Http\Controllers\Auth\SignOutController;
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
    Route::livewire('/projects/{project:key}', 'pages::project-issues')->name('projects.show');
    Route::livewire('/projects/{project:key}/triage', 'pages::triage')->name('projects.triage');

    Route::livewire('/issues/new', 'pages::new-issue')->name('issues.create');
    Route::livewire('/issues/{identifier}', 'pages::issue')->name('issues.show');

    // Pages that aren't built yet. Each one's own issue replaces what's behind its route name.
    Route::view('/initiatives', 'not-built', ['heading' => 'Initiatives'])->name('initiatives');
    Route::view('/search', 'not-built', ['heading' => 'Search'])->name('search');
    Route::view('/admin', 'not-built', ['heading' => 'Admin'])->middleware('can:admin')->name('admin');

    Route::post('/logout', SignOutController::class)->name('logout');
});
