<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\BindActiveMembership;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\MembershipContext\MembershipUiAuthorization;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MembershipUiAuthorizationController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly MembershipUiAuthorization $projection,
    ) {}

    public function show(Request $request): JsonResponse
    {
        return $this->respond($request, $this->projection->summary(...));
    }

    public function resource(Request $request, string $resourceKind, string $resourceId): JsonResponse
    {
        return $this->respond($request, fn (User $actor, TenantMembership $membership, ?CarbonImmutable $credentialExpiry): ?array => $this->projection->resource(
            $actor, $membership, $resourceKind, strtolower($resourceId), $credentialExpiry,
        ));
    }

    /** @param Closure(User, TenantMembership, ?CarbonImmutable): (?array<string, mixed>) $project */
    private function respond(Request $request, Closure $project): JsonResponse
    {
        [$actor, $credential] = $this->credentials->requestCredential($request);
        try {
            $authorization = $this->credentials->withCurrent(
                $actor, $credential, static fn (): bool => true,
                function (TenantMembership $membership) use ($request, $actor, $project, $credential): ?array {
                    $request->attributes->set(BindActiveMembership::class, $membership);

                    return $project($actor, $membership, $this->credentials->currentExpiry($actor, $credential));
                },
            );
        } catch (AuthorizationException) {
            $authorization = null;
        }

        return response()->json(['authorization' => $authorization], headers: ['Cache-Control' => 'no-store, private']);
    }
}
