<?php

use App\Http\Controllers\Api\Admin\Rules\AuditLogController;
use App\Http\Controllers\Api\Admin\Rules\DashboardController;
use App\Http\Controllers\Api\Admin\Rules\GameRulesController;
use App\Http\Middleware\Admin\EnsureAdminAuthenticated;
use Illuminate\Support\Facades\Route;

/*
 * Loaded under /api/admin with the `admin` middleware group (see bootstrap/app.php).
 * Every route is deny-by-default: authenticated session plus a named permission.
 */

Route::middleware(EnsureAdminAuthenticated::class)->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->middleware('admin.permission:dashboard.view')->name('dashboard');
    Route::get('/audit-logs', AuditLogController::class)->middleware('admin.permission:audit.view')->name('audit');

    Route::prefix('game-rules')->name('rules.')->group(function (): void {
        Route::middleware('admin.permission:rules.view')->group(function (): void {
            Route::get('/', [GameRulesController::class, 'index'])->name('index');
            Route::get('/active', [GameRulesController::class, 'active'])->name('active');
            Route::get('/{ruleset}', [GameRulesController::class, 'show'])->whereNumber('ruleset')->name('show');
            Route::get('/{ruleset}/impact', [GameRulesController::class, 'preview'])->whereNumber('ruleset')->name('impact');
            Route::get('/{ruleset}/compare/{other}', [GameRulesController::class, 'compare'])->whereNumber(['ruleset', 'other'])->name('compare');
        });

        Route::middleware('admin.permission:rules.edit')->group(function (): void {
            Route::post('/drafts', [GameRulesController::class, 'createDraft'])->name('drafts.create');
            Route::patch('/drafts/{ruleset}', [GameRulesController::class, 'updateDraft'])->whereNumber('ruleset')->name('drafts.update');
            Route::post('/drafts/{ruleset}/validate', [GameRulesController::class, 'validateDraft'])->whereNumber('ruleset')->name('drafts.validate');
        });

        Route::middleware(['admin.permission:rules.publish', 'throttle:admin-stepup'])->group(function (): void {
            Route::post('/drafts/{ruleset}/publish', [GameRulesController::class, 'publish'])->whereNumber('ruleset')->name('publish');
            Route::post('/{ruleset}/rollback', [GameRulesController::class, 'rollback'])->whereNumber('ruleset')->name('rollback');
        });
    });
});
