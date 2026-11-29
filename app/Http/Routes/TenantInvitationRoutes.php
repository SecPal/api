<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Routes;

use App\Http\Controllers\TenantInvitationController;
use App\Http\Middleware\RestoreSessionFromRememberToken;
use App\Http\Middleware\SetLocaleFromHeader;
use App\Models\User;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

/** Register in the v1 API group when functional membership authorization is activated. */
final class TenantInvitationRoutes
{
    public static function register(): void
    {
        Route::post('/invitations', [TenantInvitationController::class, 'store'])
            ->middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY, 'throttle:tenant-invitations']);
        Route::post('/auth/invitations/{operationId}/accept', [TenantInvitationController::class, 'accept'])
            ->middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY, 'throttle:tenant-invitation-consume'])
            ->name('identity.invitations.accept');
        Route::post('/auth/invitations/{operationId}/register', [TenantInvitationController::class, 'accept'])
            ->withoutMiddleware([EnsureFrontendRequestsAreStateful::class, RestoreSessionFromRememberToken::class, SetLocaleFromHeader::class])
            ->middleware('throttle:tenant-invitation-consume')
            ->name('identity.invitations.register');
    }
}
