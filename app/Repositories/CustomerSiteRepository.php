<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Support\SiteNumber;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SensitiveParameter;

final class CustomerSiteRepository
{
    /**
     * @param  list<AccessScope>  $scopes
     * @return Collection<int, Customer>
     */
    public function customersForSiteLookup(int $tenantId, string $establishmentId, bool $establishmentScope, array $scopes): Collection
    {
        $links = CustomerEstablishment::query()->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)->select('customer_id');
        $customers = Customer::query()->where('tenant_id', $tenantId)->where('is_active', true)
            ->whereIn('id', $links);

        if (! $establishmentScope) {
            $byType = [];
            foreach ($scopes as $scope) {
                if ($scope->id !== null) {
                    $byType[$scope->type->value][] = $scope->id;
                }
            }
            $sites = Site::query()->where('tenant_id', $tenantId)->where('establishment_id', $establishmentId)
                ->whereKey($byType[AccessScopeType::Site->value] ?? [])->select('customer_id');
            $customers->where(static function (Builder $query) use ($byType, $sites): void {
                $query->whereIn('id', $byType[AccessScopeType::Customer->value] ?? [])->orWhereIn('id', $sites);
            });
        }

        return $customers->orderBy('name')->orderBy('id')->get(['id', 'name']);
    }

    public function fenceWrites(int $tenantId): void
    {
        // A non-key update invalidates older allocation snapshots and is
        // compatible with foreign-key checks on the tenant.
        DB::table('tenants')->where('id', $tenantId)->update(['updated_at' => DB::raw('updated_at')]);
    }

    /**
     * Apply the policy in a subquery and keep a separate tenant constraint on
     * the outer query. Only IDs returned by the policy can become visible.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @param  Closure(Builder<T>): bool  $constrain
     * @return Builder<T>
     */
    public function visible(string $model, int $tenantId, Closure $constrain): Builder
    {
        $records = $model::query();
        $table = $records->getModel()->getTable();
        $records->where($table.'.tenant_id', $tenantId);
        $authorized = $model::query()->where($table.'.tenant_id', $tenantId);
        if (! $constrain($authorized)) {
            return $records->whereRaw('FALSE');
        }

        return $records->whereIn($table.'.id', $authorized->select($table.'.id'));
    }

    public function lockRelationship(int $tenantId, string $id): ?CustomerEstablishment
    {
        return Str::isUuid($id) ? CustomerEstablishment::query()
            ->where('tenant_id', $tenantId)->whereKey($id)->lockForUpdate()->first() : null;
    }

    public function findSite(int $tenantId, string $id, bool $lock = false): ?Site
    {
        if (! Str::isUuid($id)) {
            return null;
        }
        $query = Site::query()->where('tenant_id', $tenantId)->whereKey($id);

        return ($lock ? $query->lockForUpdate() : $query->sharedLock())->first();
    }

    public function lockPair(int $tenantId, string $customerId, string $establishmentId): ?CustomerEstablishment
    {
        return CustomerEstablishment::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('customer_id', $customerId)
            ->where('establishment_id', $establishmentId)
            ->lockForUpdate()
            ->first();
    }

    /** @return Collection<int, CustomerEstablishment> */
    public function lockCustomerRelationships(int $tenantId, string $customerId): Collection
    {
        return CustomerEstablishment::withTrashed()->where('tenant_id', $tenantId)->where('customer_id', $customerId)
            ->orderBy('establishment_id')->lockForUpdate()->get();
    }

    /** @param array<string, mixed> $attributes */
    public function createRelationship(#[SensitiveParameter] array $attributes): CustomerEstablishment
    {
        return CustomerEstablishment::query()->create($attributes)->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public function updateRelationship(CustomerEstablishment $relationship, #[SensitiveParameter] array $attributes): CustomerEstablishment
    {
        $relationship->update($attributes);

        return $relationship->refresh();
    }

    /** @param array<string, mixed> $attributes */
    public function restoreRelationship(CustomerEstablishment $relationship, #[SensitiveParameter] array $attributes): CustomerEstablishment
    {
        $relationship->restore();

        return $this->updateRelationship($relationship, $attributes);
    }

    public function deleteRelationship(CustomerEstablishment $relationship): void
    {
        $relationship->delete();
    }

    /** @param array<string, mixed> $attributes */
    public function createSite(#[SensitiveParameter] array $attributes): Site
    {
        return Site::query()->create($attributes)->refresh();
    }

    public function nextSiteNumber(int $tenantId): string
    {
        return SiteNumber::next($tenantId);
    }

    /** @param array<string, mixed> $attributes */
    public function updateSite(Site $site, #[SensitiveParameter] array $attributes): Site
    {
        $site->update($attributes);

        return $site->refresh();
    }

    public function deleteSite(Site $site): void
    {
        $site->delete();
    }
}
