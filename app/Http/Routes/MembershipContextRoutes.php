<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Routes;

use App\Http\Controllers\MembershipContextController;
use App\Http\Controllers\MembershipUiAuthorizationController;
use App\Http\Middleware\RestoreSessionFromRememberToken;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/** Registered in the v1 route group by the coordinated functional cutover. */
final class MembershipContextRoutes
{
    public static function register(): void
    {
        Route::middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY])->group(static function (): void {
            Route::get('/auth/membership-context', [MembershipContextController::class, 'show']);
            Route::put('/auth/membership-context', [MembershipContextController::class, 'selectBrowser']);
            Route::get('/auth/membership-context/ui-authorization', [MembershipUiAuthorizationController::class, 'show']);
            Route::get('/auth/membership-context/ui-authorization/{resourceKind}/{resourceId}', [MembershipUiAuthorizationController::class, 'resource'])
                ->whereIn('resourceKind', ['customer', 'site', 'employee'])->whereUuid('resourceId');
            Route::put('/auth/token/membership-context', [MembershipContextController::class, 'prepareNative']);
            Route::put('/me/membership-preference', [MembershipContextController::class, 'updatePreference']);
        });
        Route::withoutMiddleware([EnsureFrontendRequestsAreStateful::class, RestoreSessionFromRememberToken::class])
            ->middleware('throttle:60,1')->prefix('/auth/token/membership-context/adoptions')->group(static function (): void {
                Route::post('/{revision}/confirm', [MembershipContextController::class, 'confirmNative'])->whereUuid('revision');
                Route::delete('/{revision}', [MembershipContextController::class, 'cancelNative'])->whereUuid('revision');
            });
    }
}
