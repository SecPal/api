<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\AccessScope;
use App\Services\EstablishmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('lists only active linked Customers with the minimal Site lookup representation', function (): void {
    $tenant = Tenant::factory()->create();
    $establishment = createTestEstablishment($tenant);
    $active = Customer::factory()->forTenant($tenant->id)->create();
    $unlinked = Customer::factory()->forTenant($tenant->id)->create();
    $inactive = Customer::factory()->forTenant($tenant->id)->create(['is_active' => false]);
    foreach ([$active, $inactive] as $customer) {
        CustomerEstablishment::factory()->create([
            'tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'establishment_id' => $establishment->id,
        ]);
    }
    $actor = User::factory()->create();
    $route = "/v1/lookups/establishments/{$establishment->id}/customers";
    $this->getJson($route)->assertUnauthorized();

    $membership = createTenantTestMembership($tenant, $actor, ['customers.read']);
    $this->withToken(issueTenantTestToken($actor))->getJson($route)->assertForbidden();
    grantTenantTestPermission($membership, 'sites.create', AccessScope::establishment($establishment->id));
    $this->getJson($route)->assertOk()->assertExactJson(['data' => [['id' => $active->id, 'name' => $active->name]]])
        ->assertJsonMissing(['id' => $unlinked->id]);
});

it('checks the stored Site scope and returns one neutral unavailable response for closed or foreign Establishments', function (): void {
    $tenant = Tenant::factory()->create();
    $site = Site::factory()->forTenant($tenant->id)->create();
    $branch = createTestEstablishment($tenant);
    $foreign = createTestEstablishment(Tenant::factory()->create());
    $actor = User::factory()->create();
    $membership = createTenantTestMembership($tenant, $actor, ['qualification.read']);
    grantTenantTestPermission($membership, 'sites.update', AccessScope::site($site->id));
    $this->withToken(issueTenantTestToken($actor));
    $route = fn (string $id): string => "/v1/lookups/establishments/{$id}/customers";
    $customer = $site->customer;
    $this->getJson($route($site->establishment_id))->assertOk()
        ->assertExactJson(['data' => [['id' => $customer->id, 'name' => $customer->name]]]);
    app(EstablishmentService::class)->close($tenant->id, $branch->id);
    $absent = $this->getJson($route((string) Str::uuid7()))->assertNotFound()->json();
    foreach ([$branch->id, $foreign->id] as $unavailable) {
        $this->getJson($route($unavailable))->assertNotFound()->assertExactJson($absent);
    }
});
