<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Middleware\BindActiveMembership;
use App\Http\Requests\Api\V1\IndexCustomerRequest;
use App\Http\Requests\Api\V1\IndexCustomerSitesRequest;
use App\Http\Requests\Api\V1\StoreCustomerRequest;
use App\Http\Requests\Api\V1\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\SiteResource;
use App\Models\Customer;
use App\Models\Organization\Site;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\CustomerService;
use App\Services\CustomerSiteService;
use App\Services\CustomerTransactionalEditService;
use App\Services\TenantDekReader;
use App\Support\CustomerRepresentationETag;
use App\Support\LikePattern;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class CustomerController extends Controller
{
    public function __construct(
        private readonly CustomerSiteService $domain,
        private readonly CustomerService $customers,
        private readonly CustomerTransactionalEditService $aggregate,
        private readonly AccessAssignmentService $access,
        private readonly TenantDekReader $keys,
    ) {}

    public function index(IndexCustomerRequest $request): JsonResponse
    {
        [$actor, $membership] = $this->authority($request, 'customers.read');
        $query = $this->customers->visibleQuery($actor, $membership->tenant_id);
        if ($request->filled('search')) {
            $search = '%'.LikePattern::escape($request->string('search')->toString()).'%';
            $query->where(static fn (Builder $customers) => $customers->where('name', 'ilike', $search)
                ->orWhere('customer_number', 'ilike', $search));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        return $this->keys->withinTenant($membership->tenant_id, function () use ($query, $request): JsonResponse {
            $customers = $query->orderBy('id')->paginate($request->integer('per_page', 15))
                ->through(static fn (Customer $customer): CustomerResource => new CustomerResource($customer));

            return CustomerResource::collection($customers)->response($request);
        });
    }

    public function store(StoreCustomerRequest $request): JsonResponse
    {
        [$actor, $membership] = $this->authority($request, 'customers.create');
        $customer = $this->domain->createCustomer($actor, $membership->tenant_id, $request->validated());
        $this->customers->loadVisibleCustomerEstablishments($actor, $membership->tenant_id, $customer);

        return (new CustomerResource($customer))->response($request)->setStatusCode(201);
    }

    public function show(Request $request, string $customer): JsonResponse
    {
        [$actor, $membership] = $this->authority($request, 'customers.read');
        $record = $this->domain->visibleCustomers($actor, $membership->tenant_id)->whereKey(strtolower($customer))->firstOrFail();
        $body = $this->customers->representation($actor, $record);
        $response = response()->json($body);
        if ($this->access->allows($membership, 'customers.read', AccessScope::tenant())) {
            $response->header('ETag', CustomerRepresentationETag::strong($body));
        }

        return $response;
    }

    public function transactionalEdit(Request $request, string $customer): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof User) {
            throw new AuthorizationException;
        }
        $membership = BindActiveMembership::get($request);
        $record = $this->aggregate->edit(
            $actor,
            $membership->tenant_id,
            strtolower($customer),
            $request->header('If-Match'),
            $request->getContent(),
            [
                'customer' => $request->input('customer'),
                'customer_establishments' => $request->input('customer_establishments'),
            ],
        );

        return (new CustomerResource($record))->response($request);
    }

    public function update(UpdateCustomerRequest $request, string $customer): JsonResponse
    {
        [$actor, $membership] = $this->authority($request, 'customers.update');
        $record = $this->domain->updateCustomer($actor, $membership->tenant_id, strtolower($customer), $request->validated());
        $this->customers->loadVisibleCustomerEstablishments($actor, $membership->tenant_id, $record);

        return (new CustomerResource($record))->response($request);
    }

    public function destroy(Request $request, string $customer): Response
    {
        [$actor, $membership] = $this->authority($request, 'customers.delete');
        $this->domain->deleteCustomer($actor, $membership->tenant_id, strtolower($customer));

        return response()->noContent();
    }

    public function sites(IndexCustomerSitesRequest $request, string $customer): JsonResponse
    {
        [$actor, $membership] = $this->authority($request, 'customers.read');
        $record = $this->domain->visibleCustomers($actor, $membership->tenant_id)->whereKey(strtolower($customer))->firstOrFail();
        $query = $this->domain->visibleSites($actor, $membership->tenant_id)->where('customer_id', $record->id);
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('type')) {
            $query->where('type', $request->string('type')->toString());
        }

        return $this->keys->withinTenant($membership->tenant_id, function () use ($query, $request, $actor): JsonResponse {
            $sites = $query->orderBy('id')->paginate($request->integer('per_page', 15))
                ->through(fn (Site $site): SiteResource => $this->customers->siteResource($actor, $site));

            return SiteResource::collection($sites)->response($request);
        });
    }

    /** @return array{User, TenantMembership} */
    private function authority(Request $request, string $permission): array
    {
        $actor = $request->user();
        $membership = BindActiveMembership::get($request);
        if (! $actor instanceof User || $this->access->scopesFor($membership, $permission) === []) {
            throw new AuthorizationException;
        }

        return [$actor, $membership];
    }
}
