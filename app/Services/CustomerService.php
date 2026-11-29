<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Http\Resources\CustomerResource;
use App\Http\Resources\SiteResource;
use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

final readonly class CustomerService
{
    public function __construct(private CustomerSiteService $domain, private TenantDekReader $keys) {}

    /** @return Builder<Customer> */
    public function visibleQuery(User $actor, int $tenantId): Builder
    {
        $links = $this->domain->visibleRelationships($actor, $tenantId)->select('customer_establishments.id');
        $sites = $this->domain->visibleSites($actor, $tenantId)->select('sites.id');

        return $this->domain->visibleCustomers($actor, $tenantId)
            ->with(['customerEstablishments' => static fn (HasMany $relationship) => $relationship->whereIn('id', $links)->orderBy('id')])
            ->withCount(['sites' => static fn (Builder $relationship) => $relationship->whereIn('sites.id', $sites)]);
    }

    public function loadVisibleCustomerEstablishments(User $actor, int $tenantId, Customer $customer): Customer
    {
        $links = $this->domain->visibleRelationships($actor, $tenantId)
            ->where('customer_id', $customer->id)->orderBy('id')->get();
        $customer->setRelation('customerEstablishments', $links);

        return $customer;
    }

    /** @return array{data: array<string, mixed>} */
    public function representation(User $actor, Customer $customer): array
    {
        $customer = clone $customer;

        return $this->keys->withinTenant($customer->tenant_id, function () use ($actor, $customer): array {
            $this->loadVisibleCustomerEstablishments($actor, $customer->tenant_id, $customer);
            $sites = $this->domain->visibleSites($actor, $customer->tenant_id)
                ->where('customer_id', $customer->id)->orderBy('id')->get();
            $customer->setAttribute('sites_count', $sites->count());
            $resources = array_values($sites->map(fn (Site $site): SiteResource => $this->siteResource($actor, $site))->all());

            /** @var array{data: array<string, mixed>} $body */
            $body = (new CustomerResource($customer, $resources))->response()->getData(true);

            return $body;
        });
    }

    public function loadTransactionalCustomerResult(Customer $customer): Customer
    {
        $customer->refresh();
        $customer->unsetRelations();
        $links = CustomerEstablishment::query()->where('tenant_id', $customer->tenant_id)
            ->where('customer_id', $customer->id)->orderBy('id')->get();
        $customer->setRelation('customerEstablishments', $links);

        return $customer;
    }

    public function siteResource(User $actor, Site $site): SiteResource
    {
        return new SiteResource($site, $this->domain->internalSiteFields($actor, $site->tenant_id, $site));
    }
}
