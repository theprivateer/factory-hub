<?php

use App\Http\Controllers\Auth\SignInController;
use App\Http\Controllers\Auth\SignInLinkController;
use App\Http\Controllers\Auth\SignOutController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [SignInController::class, 'create'])->name('login');
    Route::post('/login', [SignInController::class, 'store'])
        ->middleware('throttle:sign-in-links')
        ->name('login.send');
});

Route::get('/login/{token}', SignInLinkController::class)->name('login.link');

Route::middleware('auth')->group(function () {
    Route::view('/', 'home')->name('home');
    Route::post('/logout', SignOutController::class)->name('logout');
});
