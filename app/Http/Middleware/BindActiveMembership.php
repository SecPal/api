<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\TenantMembership;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\MembershipContext\CredentialMembershipService;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class BindActiveMembership
{
    public function __construct(private CredentialMembershipService $credentials, private AccessAssignmentService $access) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next, ?string $scope = null): Response
    {
        [$user, $credential] = $this->credentials->requestCredential($request);
        $linkedEmployeePermission = $scope === 'fenced' ? null : $scope;
        $result = $this->credentials->withCurrent(
            $user,
            $credential,
            fn (TenantMembership $membership): bool => $linkedEmployeePermission === null
                || ($membership->employee_id !== null && $this->access->allows(
                    $membership, $linkedEmployeePermission, AccessScope::linkedEmployee($membership->employee_id),
                )),
            static function (TenantMembership $membership) use ($request, $next, $scope): TenantMembership|Response {
                $request->attributes->set(self::class, $membership);

                return $scope === null ? $membership : $next($request);
            },
        );

        return $result instanceof Response ? $result : $next($request);
    }

    public static function get(Request $request): TenantMembership
    {
        return self::optional($request) ?? throw new AuthorizationException;
    }

    public static function optional(Request $request): ?TenantMembership
    {
        $membership = $request->attributes->get(self::class);

        return $membership instanceof TenantMembership ? $membership : null;
    }
}
