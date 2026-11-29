<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\CostCenter;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\CostCenterPolicy;
use App\Services\Access\AccessScope;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('requires both the cost center action and the parent Site action in the exact scope', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $membership = createTenantTestMembership($tenant, $actor, ['qualification.read']);
    bindTenantTestMembership($membership);
    $site = Site::factory()->forTenant($tenant->id)->create();
    $other = Site::factory()->forTenant($tenant->id)->create();
    $center = CostCenter::factory()->create(['tenant_id' => $tenant->id, 'site_id' => $site->id]);
    $scope = AccessScope::site($site->id);
    $policy = app(CostCenterPolicy::class);

    grantTenantTestPermission($membership, 'cost-centers.read', $scope);
    expect($policy->viewAny($actor, $site))->toBeFalse();
    grantTenantTestPermission($membership, 'sites.read', $scope);
    expect($policy->view($actor, $center, $site))->toBeTrue()
        ->and($policy->view($actor, $center, $other))->toBeFalse()
        ->and($policy->create($actor, $site))->toBeFalse();

    grantTenantTestPermission($membership, 'cost-centers.create', $scope);
    expect($policy->create($actor, $site))->toBeFalse();
    grantTenantTestPermission($membership, 'sites.update', $scope);
    expect($policy->create($actor, $site))->toBeTrue()
        ->and($policy->create($actor, $other))->toBeFalse()
        ->and($policy->delete($actor, $center, $site))->toBeFalse();
});
