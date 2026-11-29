<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\BindActiveMembership;
use App\Http\Requests\Api\V1\IndexCustomerEstablishmentRequest;
use App\Http\Requests\Api\V1\StoreCustomerEstablishmentRequest;
use App\Http\Requests\Api\V1\UpdateCustomerEstablishmentRequest;
use App\Http\Resources\Api\V1\CustomerEstablishmentResource;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\CustomerSiteService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CustomerEstablishmentController extends Controller
{
    public function __construct(
        private readonly CustomerSiteService $service,
        private readonly AccessAssignmentService $access,
    ) {}

    public function index(IndexCustomerEstablishmentRequest $request): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'customers.read');
        $query = $this->service->visibleRelationships($actor, $tenantId);

        foreach (['customer_id', 'establishment_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where($filter, $request->string($filter)->toString());
            }
        }

        return CustomerEstablishmentResource::collection(
            $query->orderBy('id')->paginate($request->integer('per_page', 15)),
        )->response($request);
    }

    public function store(StoreCustomerEstablishmentRequest $request): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'customers.update');
        /** @var array{customer_id: string, establishment_id: string, contact_name?: ?string, phone?: ?string, email?: ?string, comments?: ?string} $data */
        $data = $request->validated();
        $link = $this->service->linkCustomer($actor, $tenantId, strtolower($data['customer_id']), strtolower($data['establishment_id']), $data);

        return (new CustomerEstablishmentResource($link))->response($request)->setStatusCode(201);
    }

    public function show(Request $request, string $customer_establishment): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'customers.read');
        $link = $this->service->visibleRelationships($actor, $tenantId)->whereKey(strtolower($customer_establishment))->firstOrFail();

        return (new CustomerEstablishmentResource($link))->response($request);
    }

    public function update(UpdateCustomerEstablishmentRequest $request, string $customer_establishment): JsonResponse
    {
        [$actor, $tenantId] = $this->authority($request, 'customers.update');
        $link = $this->service->updateRelationship($actor, $tenantId, strtolower($customer_establishment), $request->validated());

        return (new CustomerEstablishmentResource($link))->response($request);
    }

    public function destroy(Request $request, string $customer_establishment): Response
    {
        [$actor, $tenantId] = $this->authority($request, 'customers.update');
        $this->service->deleteRelationship($actor, $tenantId, strtolower($customer_establishment));

        return response()->noContent();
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
