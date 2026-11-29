<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Organization\EstablishmentVersion;
use App\Models\TenantMembership;
use App\Repositories\EstablishmentRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Support\ApiTimestamp;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class EstablishmentController extends Controller
{
    public function __construct(
        private readonly CredentialMembershipService $credentials,
        private readonly AccessAssignmentService $access,
        private readonly EstablishmentRepository $establishments,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->within($request, fn (Builder $versions): JsonResponse => response()->json(
            $versions->orderBy('name')->orderBy('establishment_id')->get()->map($this->projection(...))->all(),
        ));
    }

    public function show(Request $request, string $establishment): JsonResponse
    {
        return $this->within($request, fn (Builder $versions): JsonResponse => response()->json(
            $this->projection($versions->where('establishment_id', $establishment)->firstOrFail()),
        ));
    }

    /** @param Closure(Builder<EstablishmentVersion>): JsonResponse $action */
    private function within(Request $request, Closure $action): JsonResponse
    {
        [$user, $credential] = $this->credentials->requestCredential($request);

        return $this->credentials->withCurrent($user, $credential, static fn (): bool => true,
            function (TenantMembership $membership) use ($action): JsonResponse {
                $scopes = $this->access->scopesFor($membership, 'establishments.read');
                if ($scopes === []) {
                    throw new AuthorizationException;
                }
                $query = $this->establishments->currentVersions($membership->tenant_id);
                if (! array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant)) {
                    $query->whereIn('establishment_id', array_map(static fn (AccessScope $scope): ?string => $scope->id, $scopes));
                }

                return $action($query);
            },
        );
    }

    /** @return array<string, mixed> */
    private function projection(EstablishmentVersion $version): array
    {
        return [
            'id' => $version->establishment_id,
            'name' => $version->name,
            'code' => $version->code,
            'address' => $version->address,
            'closed_at' => ApiTimestamp::nullable($version->closedAt()),
        ];
    }
}
