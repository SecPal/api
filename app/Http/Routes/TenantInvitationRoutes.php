<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Routes;

use App\Http\Controllers\TenantInvitationController;
use App\Models\User;
use Illuminate\Support\Facades\Route;

/** Register in the v1 API group when functional membership authorization is activated. */
final class TenantInvitationRoutes
{
    public static function register(): void
    {
        Route::post('/invitations', [TenantInvitationController::class, 'store'])
            ->middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY, 'throttle:tenant-invitations']);
        Route::delete('/invitations/{invitation}', [TenantInvitationController::class, 'revoke'])
            ->middleware(['auth:sanctum', 'ability:'.User::API_ACCESS_ABILITY]);
        Route::post('/invitations/{invitation}/consume', [TenantInvitationController::class, 'consume'])
            ->middleware('throttle:tenant-invitation-consume');
    }
}
