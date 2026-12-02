<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Models\TenantMembership;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use Closure;
use Illuminate\Http\Request;

/** Functional route and queue owners select the applicable authority in server code. */
final readonly class MembershipRequestAuthorization
{
    public function __construct(
        private CredentialMembershipService $credentials,
        private AccessAssignmentService $access,
        private ProtectedWorkAuthorization $work,
    ) {}

    /**
     * @template T
     *
     * @param  Closure(TenantMembership, AuthorizationGeneration): T  $operation
     * @return T
     */
    public function runUser(Request $request, string $action, AccessScope $scope, Closure $operation): mixed
    {
        [$user, $credential] = $this->credentials->requestCredential($request);

        return $this->credentials->withCurrent(
            $user,
            $credential,
            fn (TenantMembership $membership): bool => $this->access->allows($membership, $action, $scope),
            $operation,
        );
    }

    /**
     * @template T
     *
     * @param  Closure(TenantMembership): bool  $serverPolicyAllows
     * @param  Closure(TenantMembership): T  $operation
     * @return T
     */
    public function runWork(Request $request, string $action, AccessScope $scope, Closure $serverPolicyAllows, Closure $operation): mixed
    {
        [$user, $credential] = $this->credentials->requestCredential($request);
        $allows = $this->work->prepare($request, $action, $scope);

        return $this->credentials->withCurrent(
            $user,
            $credential,
            fn (TenantMembership $membership): bool => $allows?->__invoke($membership, $serverPolicyAllows($membership)) ?? false,
            $operation,
        );
    }

    /**
     * Revalidate pending USER work under the same credential and membership fence.
     *
     * @template T
     *
     * @param  Closure(TenantMembership): T  $operation
     * @return T
     */
    public function runQueuedUser(AuthorizationGeneration $generation, string $action, AccessScope $scope, Closure $operation): mixed
    {
        return $this->credentials->withGeneration(
            $generation,
            fn (TenantMembership $membership): bool => $this->access->allows($membership, $action, $scope),
            $operation,
        );
    }
}
