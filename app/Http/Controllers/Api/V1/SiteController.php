<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\BindActiveMembership;
use App\Http\Requests\Api\V1\IndexSiteRequest;
use App\Http\Requests\Api\V1\StoreSiteRequest;
use App\Http\Requests\Api\V1\UpdateSiteRequest;
use App\Http\Resources\SiteResource;
use App\Models\Organization\Site;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\CustomerSiteService;
use App\Services\TenantDekReader;
use App\Support\LikePattern;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class SiteController extends Controller
{
    public function __construct(
        private readonly CustomerSiteService $sites,
        private readonly AccessAssignmentService $access,
        private readonly TenantDekReader $keys,
    ) {}

    public function index(IndexSiteRequest $request): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'sites.read');
        $query = $this->sites->visibleSites($actor, $tenantId)->with('customer');
        if ($request->filled('search')) {
            $search = '%'.LikePattern::escape($request->string('search')->toString()).'%';
            $query->where(static fn (Builder $sites) => $sites->where('name', 'ilike', $search)
                ->orWhere('site_number', 'ilike', $search));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        foreach (['type', 'customer_id', 'establishment_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->string($filter)->toString());
            }
        }

        return $this->keys->withinTenant($tenantId, function () use ($query, $request, $actor, $tenantId): JsonResponse {
            $sites = $query->orderBy('id')->paginate($request->integer('per_page', 15))
                ->through(fn (Site $site): SiteResource => $this->resource($actor, $tenantId, $site));

            return SiteResource::collection($sites)->response($request);
        });
    }

    public function store(StoreSiteRequest $request): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'sites.create');
        /** @var array{customer_id: string, establishment_id: string} $data */
        $data = $request->validated();
        $site = $this->sites->createSite($actor, $tenantId, strtolower($data['customer_id']), strtolower($data['establishment_id']), $data);

        return $this->respond($request, $actor, $tenantId, $site)->setStatusCode(201);
    }

    public function show(Request $request, string $site): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'sites.read');
        $record = $this->sites->visibleSites($actor, $tenantId)->with('customer')->whereKey(strtolower($site))->firstOrFail();

        return $this->respond($request, $actor, $tenantId, $record);
    }

    public function update(UpdateSiteRequest $request, string $site): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'sites.update');
        $record = $this->sites->updateSite($actor, $tenantId, strtolower($site), $request->validated());

        return $this->respond($request, $actor, $tenantId, $record);
    }

    public function destroy(Request $request, string $site): Response
    {
        [$actor, $tenantId] = $this->authority($request, 'sites.delete');
        $this->sites->deleteSite($actor, $tenantId, strtolower($site));

        return response()->noContent();
    }

    private function respond(Request $request, User $actor, int $tenantId, Site $site): JsonResponse
    {
        return $this->keys->withinTenant($tenantId, fn (): JsonResponse => $this->resource($actor, $tenantId, $site)->response($request));
    }

    private function resource(User $actor, int $tenantId, Site $site): SiteResource
    {
        return new SiteResource($site, $this->sites->internalSiteFields($actor, $tenantId, $site));
    }

    /** @return array{User, int} */
    private function authority(Request $request, string $permission): array
    {
        $actor = $request->user();
        $membership = BindActiveMembership::get($request);
        if (! $actor instanceof User || $this->access->scopesFor($membership, $permission) === []) {
            throw new AuthorizationException;
        }

        return [$actor, $membership->tenant_id];
    }
}
