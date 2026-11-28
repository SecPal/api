<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\CostCenter;
use App\Models\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Support\SiteNumber;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use SensitiveParameter;

final class CustomerSiteRepository
{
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

    public function lockSite(int $tenantId, string $id): ?Site
    {
        return Str::isUuid($id) ? Site::query()
            ->where('tenant_id', $tenantId)->whereKey($id)->lockForUpdate()->first() : null;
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

    public function hasActiveCostCenters(Site $site): bool
    {
        return CostCenter::query()->where('tenant_id', $site->tenant_id)->where('site_id', $site->id)
            ->where('is_active', true)->exists();
    }

    public function deleteSite(Site $site): void
    {
        $site->delete();
    }
}
