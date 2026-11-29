<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Policies;

use App\Enums\TenantMembershipState;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\TenantMembershipService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class UserMfaPolicy
{
    public function __construct(private AccessAssignmentService $access, private TenantMembershipService $memberships) {}

    public function target(TenantMembership $membership, string $userId): User
    {
        if ($membership->user_id === $userId || ! $this->access->allows($membership, 'users.reset_mfa', AccessScope::tenant())) {
            throw new AuthorizationException;
        }

        try {
            $memberships = $this->memberships->reconcileForAccount($userId);
        } catch (ModelNotFoundException) {
            abort(404);
        }

        $active = false;
        foreach ($memberships as $target) {
            if ($target->tenant_id === $membership->tenant_id) {
                $active = $target->state === TenantMembershipState::Active;
            } elseif ($this->memberships->hasBasis($target)) {
                abort(404);
            }
        }
        abort_unless($active, 404);

        return User::query()->findOrFail($userId);
    }
}
