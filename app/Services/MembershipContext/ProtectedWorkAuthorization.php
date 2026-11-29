<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Contracts\WorkEndpointAuthority;
use App\Models\TenantMembership;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use Illuminate\Http\Request;

/** Protected Work callers select this boundary in server policy. */
final readonly class ProtectedWorkAuthorization
{
    public function __construct(
        private AccessAssignmentService $access,
        private ?WorkEndpointAuthority $endpoints = null,
    ) {}

    public function allows(Request $request, TenantMembership $membership, string $action, AccessScope $scope, bool $allowedByServerPolicy): bool
    {
        return $allowedByServerPolicy
            && $this->endpoints !== null
            && $this->endpoints->allows($request, $membership->tenant_id, $action, $scope)
            && $this->access->allows($membership, $action, $scope);
    }
}
