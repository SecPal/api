<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use App\Contracts\TenantMembershipGrantBasis;
use App\Models\TenantMembership;
use App\Repositories\AccessAssignmentRepository;
use App\Repositories\AccessScopeRepository;
use Carbon\CarbonImmutable;

final readonly class AccessGrantBasis implements TenantMembershipGrantBasis
{
    public function __construct(private AccessAssignmentRepository $assignments, private AccessScopeRepository $scope) {}

    public function intervals(TenantMembership $membership, CarbonImmutable $at): iterable
    {
        foreach ($this->effective($membership, $at) as $grant) {
            yield ['from' => $grant->assignment->valid_from, 'until' => $grant->assignment->valid_until];
        }
    }

    /** @return iterable<EffectiveAccessAssignment> */
    public function effective(TenantMembership $membership, CarbonImmutable $at): iterable
    {
        if ($membership->user_id === null) {
            return;
        }
        foreach ($this->assignments->currentOrFuture($membership, $at) as $assignment) {
            $permissions = match (true) {
                $assignment->permission !== null => [$assignment->permission],
                $assignment->role_id !== null => array_values(array_intersect(
                    $this->assignments->rolePermissions($assignment->tenant_id, $assignment->role_id),
                    $assignment->role_permission_ceiling ?? [],
                )),
                default => [],
            };
            $targets = $this->assignments->targets($assignment);
            if (! AccessPermissionCatalog::permitsAll($permissions, $targets)
                || ! array_all($targets, fn (AccessScope $target): bool => $this->scope->isApplicable($membership, $target))) {
                continue;
            }

            yield new EffectiveAccessAssignment($assignment, $permissions, $targets);
        }
    }
}
