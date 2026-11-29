<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Policies;

use App\Http\Middleware\BindActiveMembership;
use App\Models\Qualification;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;

final readonly class QualificationPolicy
{
    public function __construct(private AccessAssignmentService $access) {}

    public function viewAny(User $user): bool
    {
        return $this->allows($user, 'qualification.read');
    }

    public function view(User $user, Qualification $qualification): bool
    {
        return ($qualification->tenant_id !== null || $qualification->is_system_qualification)
            && $this->allows($user, 'qualification.read', $qualification->tenant_id);
    }

    public function create(User $user): bool
    {
        return $this->allows($user, 'qualification.write');
    }

    public function update(User $user, Qualification $qualification): bool
    {
        return ! $qualification->is_system_qualification && $qualification->tenant_id !== null
            && $this->allows($user, 'qualification.write', $qualification->tenant_id);
    }

    public function delete(User $user, Qualification $qualification): bool
    {
        return $this->update($user, $qualification);
    }

    private function allows(User $user, string $permission, ?int $tenantId = null): bool
    {
        $membership = BindActiveMembership::optional(request());

        return $membership !== null && $membership->user_id === $user->id
            && ($tenantId === null || $tenantId === $membership->tenant_id)
            && $this->access->allows($membership, $permission, AccessScope::tenant());
    }
}
