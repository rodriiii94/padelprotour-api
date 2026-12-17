<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AvatarController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ChatMessageController;
use App\Http\Controllers\Api\CircuitController;
use App\Http\Controllers\Api\CircuitRegistrationController;
use App\Http\Controllers\Api\CompetitionController;
use App\Http\Controllers\Api\InviteController;
use App\Http\Controllers\Api\MatchBookingController;
use App\Http\Controllers\Api\MatchController;
use App\Http\Controllers\Api\MatchdayPairingController;
use App\Http\Controllers\Api\MatchMessageController;
use App\Http\Controllers\Api\MatchResultController;
use App\Http\Controllers\Api\MatchRetirementController;
use App\Http\Controllers\Api\MatchSetController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\ModerationController;
use App\Http\Controllers\Api\PairController;
use App\Http\Controllers\Api\PhaseController;
use App\Http\Controllers\Api\PlayoffController;
use App\Http\Controllers\Api\RankingController;
use App\Http\Controllers\Api\RegistrationController;
use App\Http\Controllers\Api\RoundRobinController;
use App\Http\Controllers\Api\TournamentController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;

// Rutas públicas (sin token)
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:register');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
Route::post('/auth/google', [AuthController::class, 'loginWithGoogle'])->middleware('throttle:social-login');
Route::post('/auth/apple', [AuthController::class, 'loginWithApple'])->middleware('throttle:social-login');
Route::post('/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:email-verify');
Route::post('/email/resend', [AuthController::class, 'resendVerificationEmail'])->middleware('throttle:email-verify');

// Rutas protegidas: exigen "Authorization: Bearer <token>"
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::put('/me', [AuthController::class, 'update']);
    Route::delete('/me', [AuthController::class, 'destroy'])->middleware('throttle:account-delete');
    Route::post('/me/avatar', [AvatarController::class, 'store'])->middleware('throttle:20,1');
    Route::delete('/me/avatar', [AvatarController::class, 'destroy']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/me/accept-terms', [ModerationController::class, 'acceptTerms']);
    Route::get('/me/registrations', [MeController::class, 'registrations']);
    Route::get('/me/competitions', [MeController::class, 'competitions']);
    Route::get('/me/clubs', [MeController::class, 'clubs']);

    Route::get('/users', [UserController::class, 'index']);
    Route::get('/users/{user}', [UserController::class, 'show']);
    Route::post('/users/{user}/follow', [UserController::class, 'follow']);
    Route::delete('/users/{user}/follow', [UserController::class, 'unfollow']);
    Route::post('/users/{user}/block', [ModerationController::class, 'block']);
    Route::delete('/users/{user}/block', [ModerationController::class, 'unblock']);
    Route::post('/users/{user}/report', [ModerationController::class, 'reportUser'])->middleware('throttle:10,1');
    Route::get('/users/{user}/followers', [UserController::class, 'followers']);
    Route::get('/users/{user}/following', [UserController::class, 'following']);

    // A partir de aquí van los endpoints de dominio (competitions,
    // categories, registrations, matches, rankings, chat-messages...)
    // según se vayan construyendo los controladores correspondientes.
    Route::apiResource('pairs', PairController::class)->only(['index', 'store', 'show']);

    Route::get('/invites/{token}', [InviteController::class, 'show'])->middleware('throttle:invite');
    Route::get('/invites/{token}/categories', [InviteController::class, 'categories'])->middleware('throttle:invite');

    Route::apiResource('competitions', CompetitionController::class);
    Route::post('/competitions/{competition}/cancel', [CompetitionController::class, 'cancel']);
    Route::post('/competitions/{competition}/regenerate-invite', [CompetitionController::class, 'regenerateInvite']);
    Route::apiResource('competitions.categories', CategoryController::class)->shallow();
    Route::apiResource('categories.registrations', RegistrationController::class)->shallow();
    Route::apiResource('categories.phases', PhaseController::class)->shallow();
    Route::apiResource('phases.matches', MatchController::class)->shallow();
    Route::apiResource('phases.matchday-pairings', MatchdayPairingController::class)->shallow();
    Route::post('/categories/{category}/round-robin', [RoundRobinController::class, 'generate']);
    Route::get('/categories/{category}/playoff', [PlayoffController::class, 'show']);
    Route::post('/categories/{category}/playoff', [PlayoffController::class, 'store']);
    Route::delete('/categories/{category}/playoff', [PlayoffController::class, 'destroy']);
    Route::get('/categories/{category}/tournament', [TournamentController::class, 'show']);
    Route::post('/categories/{category}/tournament', [TournamentController::class, 'store']);
    Route::delete('/categories/{category}/tournament', [TournamentController::class, 'destroy']);
    Route::get('/competitions/{competition}/circuit', [CircuitController::class, 'show']);
    Route::post('/categories/{category}/circuit-registrations', [CircuitRegistrationController::class, 'store']);
    Route::post('/registrations/{registration}/accept', [CircuitRegistrationController::class, 'accept']);
    Route::post('/matches/{match}/retirement', [MatchRetirementController::class, 'store']);
    Route::apiResource('matches.sets', MatchSetController::class)->shallow();
    Route::get('/matches/{match}/messages', [MatchMessageController::class, 'index']);
    Route::post('/matches/{match}/messages', [MatchMessageController::class, 'store'])->middleware('throttle:60,1');
    Route::delete('/match-messages/{message}', [MatchMessageController::class, 'destroy']);
    Route::post('/match-messages/{message}/report', [ModerationController::class, 'reportMessage'])->middleware('throttle:10,1');
    Route::put('/matches/{match}/booking', [MatchBookingController::class, 'update']);
    Route::post('/matches/{match}/result-proposal', [MatchResultController::class, 'propose']);
    Route::post('/matches/{match}/result-proposal/confirm', [MatchResultController::class, 'confirm']);
    Route::post('/matches/{match}/result-proposal/reject', [MatchResultController::class, 'reject']);

    Route::get('/categories/{category}/rankings', [RankingController::class, 'index']);
    Route::post('/categories/{category}/rankings/recalculate', [RankingController::class, 'recalculate']);

    Route::apiResource('competitions.chat-messages', ChatMessageController::class)
        ->shallow()
        ->only(['index', 'store', 'destroy']);
});
