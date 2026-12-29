<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Profile\Controllers\SkillController;
use App\Modules\Profile\Controllers\TechnicianProfileController;
use App\Modules\Profile\Controllers\TechnicianSkillController;
use App\Modules\Profile\Controllers\AgencyController;
use App\Modules\Profile\Controllers\AgencyMemberController;
use App\Modules\Profile\Controllers\AgencyInvitationController;

Route::get('/skills', [SkillController::class, 'index']);
Route::get('/technicians', [\App\Modules\Profile\Controllers\TechnicianSearchController::class, 'index']);
Route::get('/technicians/{id}/profile', [TechnicianProfileController::class, 'show']);

Route::middleware('auth:sanctum')->group(function () {
    Route::prefix('technician')->middleware('role:technicien|admin')->group(function () {
        Route::get('/profile', [TechnicianProfileController::class, 'show']);
        Route::get('/stats', [TechnicianProfileController::class, 'stats']);
        Route::put('/profile', [TechnicianProfileController::class, 'updateProfile']);
        Route::put('/location', [TechnicianProfileController::class, 'updateLocation']);
        
        Route::get('/skills', [TechnicianSkillController::class, 'index']);
        Route::post('/skills', [TechnicianSkillController::class, 'store']);
        Route::delete('/skills/{id}', [TechnicianSkillController::class, 'destroy']);
    });

    // Client/General Location Management
    Route::prefix('locations')->group(function () {
        Route::get('/', [\App\Modules\Profile\Controllers\UserLocationController::class, 'index']);
        Route::post('/', [\App\Modules\Profile\Controllers\UserLocationController::class, 'store']);
        Route::delete('/{id}', [\App\Modules\Profile\Controllers\UserLocationController::class, 'destroy']);
        Route::patch('/{id}/default', [\App\Modules\Profile\Controllers\UserLocationController::class, 'setDefault']);
    });

    // ── Agencies ─────────────────────────────────────────────
    Route::get('agencies', [AgencyController::class, 'index'])->middleware('role:admin');
    Route::post('agencies', [AgencyController::class, 'store']);
    Route::get('agencies/{id}', [AgencyController::class, 'show']);
    Route::put('agencies/{id}', [AgencyController::class, 'update']);
    Route::get('agencies/{id}/members', [AgencyMemberController::class, 'index']);
    // Conservée pour les applications déjà installées : l'ajout passe lui aussi par une invitation.
    Route::post('agencies/{id}/members', [AgencyInvitationController::class, 'store'])->middleware('throttle:30,60');
    Route::delete('agencies/{id}/members/{userId}', [AgencyMemberController::class, 'destroy']);
    Route::get('my-agency', [AgencyController::class, 'myAgency']);
    Route::post('my-agency/leave', [AgencyInvitationController::class, 'leave']);
    Route::put('admin/agencies/{id}/validation', [AgencyController::class, 'validation'])->middleware('role:admin');

    // ── Invitations d'agence ─────────────────────────────────
    Route::get('agencies/{id}/invitations', [AgencyInvitationController::class, 'index']);
    Route::post('agencies/{id}/invitations', [AgencyInvitationController::class, 'store'])->middleware('throttle:30,60');
    Route::delete('agencies/{id}/invitations/{invitationId}', [AgencyInvitationController::class, 'destroy']);
    Route::prefix('agency-invitations')->middleware('role:technicien')->group(function () {
        Route::get('/', [AgencyInvitationController::class, 'mine']);
        Route::post('/{id}/accept', [AgencyInvitationController::class, 'accept']);
        Route::post('/{id}/decline', [AgencyInvitationController::class, 'decline']);
    });
});
