<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Routes;

use App\Http\Controllers\PersonnelEvidenceController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

final class PersonnelEvidenceRoutes
{
    public static function register(): void
    {
        Route::prefix('employees/{employee}')
            ->middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY, 'verified', 'membership.active'])
            ->controller(PersonnelEvidenceController::class)
            ->group(static function (): void {
                Route::post('/bwr/evidence', 'recordBwr');
                Route::post('/employment-periods/{period}/end-boundary-reviews', 'reviewEndBoundary');
                Route::post('/employment-periods/{period}/end-decisions', 'decideEnd');
                Route::get('/personnel-evidence', 'index');
                Route::post('/personnel-evidence', 'create');
                Route::prefix('personnel-evidence/{evidence}')->group(static function (): void {
                    Route::post('/corrections', 'correct');
                    Route::get('/content', 'content');
                    Route::get('/download', 'download');
                    Route::post('/release', 'release');
                    Route::post('/observations', 'observe');
                    Route::post('/holds', 'hold');
                    Route::post('/holds/{hold}/release', 'releaseHold');
                    Route::get('/purposes', 'purposes');
                    Route::post('/purposes/{purpose}/decisions', 'purposeDecision');
                    Route::post('/erasure-requests', 'erase');
                });
            });
    }
}
