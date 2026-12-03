<?php

use App\Http\Controllers\Api\Auth\EmailVerificationController;
use App\Http\Controllers\Api\Auth\ForgotPasswordController;
use App\Http\Controllers\Api\Auth\LoginController;
use App\Http\Controllers\Api\Auth\LogoutController;
use App\Http\Controllers\Api\Auth\RegisterController;
use App\Http\Controllers\Api\Auth\ResetPasswordController;
use App\Http\Controllers\Api\Collection\AcquireCreatureController;
use App\Http\Controllers\Api\Collection\OwnedCreatureController;
use App\Http\Controllers\Api\Collection\SelectOwnedCreatureController;
use App\Http\Controllers\Api\Collection\StarterController;
use App\Http\Controllers\Api\CreatureController;
use App\Http\Controllers\Api\CreatureTypeController;
use App\Http\Controllers\Api\GameRulesController;
use App\Http\Controllers\Api\Profile\AvatarController;
use App\Http\Controllers\Api\Profile\AvatarStreamController;
use App\Http\Controllers\Api\Profile\MeController;
use App\Http\Controllers\Api\Profile\PublicPlayerController;
use App\Http\Controllers\Api\Profile\UpdatePasswordController;
use App\Http\Controllers\Api\Profile\UpdateProfileController;
use App\Http\Controllers\Api\Pve\AbandonBattleController;
use App\Http\Controllers\Api\Pve\AttackController;
use App\Http\Controllers\Api\Pve\BattleEventsController;
use App\Http\Controllers\Api\Pve\BattleStateController;
use App\Http\Controllers\Api\Pve\DefendController;
use App\Http\Controllers\Api\Pve\StartBattleController;
use App\Http\Controllers\Api\Pvp\AcceptInvitationController;
use App\Http\Controllers\Api\Pvp\AttackBattleController;
use App\Http\Controllers\Api\Pvp\CancelInvitationController;
use App\Http\Controllers\Api\Pvp\CreateRoomController;
use App\Http\Controllers\Api\Pvp\CurrentLobbyController;
use App\Http\Controllers\Api\Pvp\DeclineInvitationController;
use App\Http\Controllers\Api\Pvp\DefendBattleController;
use App\Http\Controllers\Api\Pvp\ForfeitBattleController;
use App\Http\Controllers\Api\Pvp\IssueSubscriptionGrantController;
use App\Http\Controllers\Api\Pvp\LeaveRoomController;
use App\Http\Controllers\Api\Pvp\ListInvitationsController;
use App\Http\Controllers\Api\Pvp\ListOnlineOpponentsController;
use App\Http\Controllers\Api\Pvp\ReadyRoomController;
use App\Http\Controllers\Api\Pvp\SelectCreatureController;
use App\Http\Controllers\Api\Pvp\ShowBattleController;
use App\Http\Controllers\Api\Pvp\ShowRoomController;
use App\Http\Controllers\Api\Realtime\IssueTicketController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ReadyController;
use App\Http\Middleware\ApplyGameRules;
use App\Http\Middleware\EnsurePvpEnabled;
use Illuminate\Support\Facades\Route;

// /health is liveness only; /ready also checks PostgreSQL and Redis.
Route::get('/health', HealthController::class);
Route::get('/ready', ReadyController::class);

// Catalog (public, read-only)
Route::middleware(ApplyGameRules::class)->group(function (): void {
    Route::get('/creatures', [CreatureController::class, 'index']);
    Route::get('/creatures/{slug}', [CreatureController::class, 'show']);
    Route::get('/creature-types', [CreatureTypeController::class, 'index']);

    // Game rules (public)
    Route::get('/game/rules', GameRulesController::class);

    // Public player data
    Route::get('/players/{handle}', [PublicPlayerController::class, 'show']);
});
Route::get('/avatars/{userId}', AvatarStreamController::class)->whereNumber('userId')->name('avatars.show');

// Authentication (public)
Route::post('/register', RegisterController::class)->middleware('throttle:auth-register');
Route::post('/login', LoginController::class)->middleware('throttle:auth-login');
Route::post('/forgot-password', ForgotPasswordController::class)->middleware('throttle:auth-recovery');
Route::post('/reset-password', ResetPasswordController::class)->middleware('throttle:auth-recovery');
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:auth-verification'])
    ->name('verification.verify');

// Authenticated (Sanctum: session cookie for web, bearer token for mobile)
Route::middleware(['auth:sanctum', ApplyGameRules::class])->group(function (): void {
    Route::post('/logout', LogoutController::class);

    Route::post('/realtime/tickets', IssueTicketController::class)
        ->middleware('throttle:realtime-tickets');

    Route::get('/me', [MeController::class, 'show']);
    Route::patch('/me/profile', UpdateProfileController::class);
    Route::patch('/me/password', UpdatePasswordController::class);
    Route::post('/me/avatar', [AvatarController::class, 'store']);
    Route::delete('/me/avatar', [AvatarController::class, 'destroy']);

    Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])
        ->middleware('throttle:auth-verification');

    Route::get('/me/creatures', [OwnedCreatureController::class, 'index']);
    Route::post('/me/starter', StarterController::class);
    Route::post('/me/creatures/acquire', AcquireCreatureController::class);
    Route::get('/me/creatures/{id}', [OwnedCreatureController::class, 'show'])->whereNumber('id');
    Route::patch('/me/creatures/{id}/select', SelectOwnedCreatureController::class)->whereNumber('id');

    Route::post('/pve/battles', StartBattleController::class)
        ->middleware('throttle:pve-actions');
    Route::get('/pve/battles/{battle}', BattleStateController::class);
    Route::get('/pve/battles/{battle}/events', BattleEventsController::class);
    Route::post('/pve/battles/{battle}/attack', AttackController::class)
        ->middleware('throttle:pve-actions');
    Route::post('/pve/battles/{battle}/defend', DefendController::class)
        ->middleware('throttle:pve-actions');
    Route::post('/pve/battles/{battle}/abandon', AbandonBattleController::class)
        ->middleware('throttle:pve-actions');

    // Every PvP route sits behind the master switch (game.features.pvp).
    Route::middleware(EnsurePvpEnabled::class)->group(function (): void {
        // Phase 5B.1 — private PvP lobbies and invitations
        Route::post('/pvp/rooms', CreateRoomController::class)
            ->middleware('throttle:pvp-mutations');
        Route::get('/pvp/online', ListOnlineOpponentsController::class)
            ->middleware('throttle:60,1');
        Route::get('/pvp/lobby', CurrentLobbyController::class);
        Route::get('/pvp/invitations', ListInvitationsController::class);
        Route::post('/pvp/invitations/{invitation}/accept', AcceptInvitationController::class)
            ->middleware('throttle:pvp-mutations');
        Route::post('/pvp/invitations/{invitation}/decline', DeclineInvitationController::class)
            ->middleware('throttle:pvp-mutations');
        Route::post('/pvp/invitations/{invitation}/cancel', CancelInvitationController::class)
            ->middleware('throttle:pvp-mutations');
        Route::get('/pvp/rooms/{room}', ShowRoomController::class);
        Route::post('/pvp/rooms/{room}/leave', LeaveRoomController::class)
            ->middleware('throttle:pvp-mutations');
        Route::post('/pvp/rooms/{room}/subscription-grants', IssueSubscriptionGrantController::class)
            ->middleware('throttle:pvp-grants');

        // Phase 5B.2 — authoritative two-human PvP combat
        Route::put('/pvp/rooms/{room}/selection', SelectCreatureController::class)
            ->middleware('throttle:pvp-mutations');
        Route::post('/pvp/rooms/{room}/ready', ReadyRoomController::class)
            ->middleware('throttle:pvp-mutations');
        Route::get('/pvp/battles/{battle}', ShowBattleController::class);
        Route::get('/pvp/battles/{battle}/events', App\Http\Controllers\Api\Pvp\BattleEventsController::class);
        Route::post('/pvp/battles/{battle}/attack', AttackBattleController::class)
            ->middleware('throttle:pvp-mutations');
        Route::post('/pvp/battles/{battle}/defend', DefendBattleController::class)
            ->middleware('throttle:pvp-mutations');
        // Phase 5B.4 — explicit forfeit (leave during battle stays blocked)
        Route::post('/pvp/battles/{battle}/forfeit', ForfeitBattleController::class)
            ->middleware('throttle:pvp-mutations');
    });
});

require __DIR__.'/swagger.php';
