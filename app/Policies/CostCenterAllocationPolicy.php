<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Policies;

use App\Http\Middleware\BindActiveMembership;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;

final readonly class CostCenterAllocationPolicy
{
    public function __construct(private AccessAssignmentService $access) {}

    public function viewAny(User $user): bool
    {
        return $this->hasCapability($user, 'cost_center_allocations.read');
    }

    public function update(User $user): bool
    {
        return $this->hasCapability($user, 'cost_center_allocations.update');
    }

    private function hasCapability(User $user, string $permission): bool
    {
        $membership = BindActiveMembership::optional(request());

        return $membership !== null && $membership->user_id === $user->id
            && $this->access->allows($membership, $permission, AccessScope::tenant());
    }
}
