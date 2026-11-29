<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

namespace App\Policies;

use App\Models\CostCenter;
use App\Models\Organization\Site;
use App\Models\User;
use App\Services\Access\ActiveCustomerSiteAccess;

final readonly class CostCenterPolicy
{
    public function __construct(private ActiveCustomerSiteAccess $access) {}

    public function viewAny(User $user, Site $site): bool
    {
        return $this->allows($user, $site, 'cost-centers.read', 'sites.read');
    }

    public function view(User $user, CostCenter $costCenter, Site $site): bool
    {
        return $this->belongsToSite($costCenter, $site) && $this->viewAny($user, $site);
    }

    public function create(User $user, Site $site): bool
    {
        return $this->allows($user, $site, 'cost-centers.create', 'sites.update');
    }

    public function update(User $user, CostCenter $costCenter, Site $site): bool
    {
        return $this->belongsToSite($costCenter, $site)
            && $this->allows($user, $site, 'cost-centers.update', 'sites.update');
    }

    public function delete(User $user, CostCenter $costCenter, Site $site): bool
    {
        return $this->belongsToSite($costCenter, $site)
            && $this->allows($user, $site, 'cost-centers.delete', 'sites.update');
    }

    private function belongsToSite(CostCenter $costCenter, Site $site): bool
    {
        return $costCenter->tenant_id === $site->tenant_id && $costCenter->site_id === $site->id;
    }

    private function allows(User $user, Site $site, string $permission, string $sitePermission): bool
    {
        $targets = ['customer' => $site->customer_id, 'establishment' => $site->establishment_id, 'site' => $site->id];

        return $this->access->allows($user, $site->tenant_id, $permission, $targets)
            && $this->access->allows($user, $site->tenant_id, $sitePermission, $targets);
    }
}
