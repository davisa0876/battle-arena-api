<?php

use App\Http\Controllers\Api\Admin\Auth\CsrfTokenController;
use App\Http\Controllers\Api\Admin\Auth\LoginController;
use App\Http\Controllers\Api\Admin\Auth\LogoutController;
use App\Http\Controllers\Api\Admin\Auth\MeController;
use App\Http\Controllers\Api\Admin\Auth\VerifyMfaController;
use App\Http\Middleware\Admin\EnsureAdminAuthenticated;
use Illuminate\Support\Facades\Route;

/*
 * Loaded from bootstrap/app.php under /api/admin with the `admin` middleware group.
 * Deliberately outside the `api` group so Sanctum's stateful player session never applies.
 * No registration or password-reset routes: accounts are managed with admin:* commands.
 */

Route::get('/csrf-cookie', CsrfTokenController::class)->middleware('throttle:admin-session')->name('csrf');
Route::post('/login', LoginController::class)->middleware('throttle:admin-login')->name('login');
Route::post('/mfa/verify', VerifyMfaController::class)->middleware('throttle:admin-mfa')->name('mfa.verify');

Route::middleware(EnsureAdminAuthenticated::class)->group(function (): void {
    Route::get('/me', MeController::class)->name('me');
    Route::post('/logout', LogoutController::class)->name('logout');
});
