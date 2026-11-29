<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\DomainLookupResource;
use App\Models\TenantMembership;
use App\Repositories\CustomerSiteRepository;
use App\Repositories\EstablishmentRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\MembershipContext\CredentialMembershipService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

final class DomainLookupController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly AccessAssignmentService $access,
        private readonly EstablishmentRepository $establishments,
        private readonly CustomerSiteRepository $customers,
    ) {}

    public function customers(Request $request, string $establishment): AnonymousResourceCollection
    {
        [$user, $credential] = $this->credentials->requestCredential($request);

        return $this->credentials->withCurrent($user, $credential, static fn (): bool => true,
            function (TenantMembership $membership) use ($establishment): AnonymousResourceCollection {
                $scopes = [
                    ...$this->access->scopesFor($membership, 'sites.create'),
                    ...$this->access->scopesFor($membership, 'sites.update'),
                ];
                if ($scopes === []) {
                    throw new AuthorizationException;
                }

                $id = strtolower($establishment);
                $establishmentScope = array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant
                    || ($scope->type === AccessScopeType::Establishment && $scope->id === $id));
                $version = $this->establishments->latest($membership->tenant_id, $id);
                abort_if($version === null || $version->is_closed, 404);

                $customers = $this->customers->customersForSiteLookup($membership->tenant_id, $id, $establishmentScope, $scopes);
                abort_if(! $establishmentScope && $customers->isEmpty(), 404);

                return DomainLookupResource::collection($customers);
            });
    }
}
