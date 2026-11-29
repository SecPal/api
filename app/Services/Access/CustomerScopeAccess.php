<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace App\Services\Access;

use App\Http\Middleware\BindActiveMembership;
use App\Models\User;

/** Customer-scoped authority for records whose owner is the Contract's Customer. */
final readonly class CustomerScopeAccess
{
    public function __construct(private AccessAssignmentService $access) {}

    /** @return list<string>|null Null covers the entire Tenant. */
    public function customerIds(User $user, string $permission, ?int $tenantId = null): ?array
    {
        $membership = BindActiveMembership::optional(request());
        if ($membership === null || $membership->user_id !== $user->id
            || ($tenantId !== null && $tenantId !== $membership->tenant_id)) {
            return [];
        }

        $ids = [];
        foreach ($this->access->scopesFor($membership, $permission) as $scope) {
            if ($scope->type === AccessScopeType::Tenant) {
                return null;
            }
            if ($scope->type === AccessScopeType::Customer && $scope->id !== null) {
                $ids[] = $scope->id;
            }
        }

        return $ids;
    }

    public function allows(User $user, string $permission, int $tenantId, string $customer): bool
    {
        $scope = $this->customerIds($user, $permission, $tenantId);

        return $scope === null || in_array($customer, $scope, true);
    }
}
