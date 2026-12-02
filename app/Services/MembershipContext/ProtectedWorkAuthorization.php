<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Contracts\WorkEndpointAuthority;
use App\Models\TenantMembership;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use Closure;
use Illuminate\Http\Request;

/** Protected Work callers select this boundary in server policy. */
final readonly class ProtectedWorkAuthorization
{
    public function __construct(
        private AccessAssignmentService $access,
        private ?WorkEndpointAuthority $endpoints = null,
    ) {}

    /** @return (Closure(TenantMembership, bool): bool)|null */
    public function prepare(Request $request, string $action, AccessScope $scope): ?Closure
    {
        $endpoint = $this->endpoints?->prepare($request, $action, $scope);
        if ($endpoint === null) {
            return null;
        }

        return fn (TenantMembership $membership, bool $allowedByServerPolicy): bool => $allowedByServerPolicy
            && $endpoint($membership->tenant_id)
            && $this->access->allows($membership, $action, $scope);
    }
}
