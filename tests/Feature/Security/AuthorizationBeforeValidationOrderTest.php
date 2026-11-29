<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('active membership without resource rights is denied before request validation', function (string $action): void {
    $tenant = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $user = User::factory()->create();
    createTenantTestMembership($tenant, $user, ['qualification.read']);
    $this->withToken(issueTenantTestToken($user));

    $site = Site::factory()->forTenant($tenant->id)->create();
    $customer = Customer::query()->findOrFail($site->customer_id);
    $employee = Employee::factory()->create(['tenant_id' => $tenant->id]);
    $link = CustomerEstablishment::query()->where('customer_id', $customer->id)->sole();
    $foreignCustomer = Customer::factory()->forTenant($other->id)->create();
    $foreignEstablishment = createTestEstablishment($other);
    $foreignSiteTarget = ['customer_id' => $foreignCustomer->id, 'establishment_id' => $foreignEstablishment->id];

    $response = match ($action) {
        'site.index' => $this->getJson('/v1/sites?establishment_id=invalid'),
        'site.create' => $this->postJson('/v1/sites', $foreignSiteTarget),
        'site.update' => $this->patchJson("/v1/sites/{$site->id}", [...$foreignSiteTarget, 'valid_until' => 'invalid']),
        'customer.index' => $this->getJson('/v1/customers?per_page=invalid'),
        'customer.create' => $this->postJson('/v1/customers', ['tenant_id' => $other->id]),
        'customer.update' => $this->patchJson("/v1/customers/{$customer->id}", ['billing_address' => ['street' => false]]),
        'customer.sites' => $this->getJson("/v1/customers/{$customer->id}/sites?type=invalid"),
        'link.create' => $this->postJson('/v1/customer-establishments', ['customer_id' => 'invalid']),
        'link.update' => $this->patchJson("/v1/customer-establishments/{$link->id}", ['phone' => ['invalid']]),
        'employee.create' => $this->postJson('/v1/employees', ['tenant_id' => $other->id]),
        'employee.update' => $this->patchJson("/v1/employees/{$employee->id}", ['date_of_birth' => 'invalid']),
        'activity.index' => $this->getJson('/v1/activity-logs?from_date=invalid'),
    };

    $response->assertForbidden()->assertJsonMissingPath('errors');
})->with([
    'site.index', 'site.create', 'site.update', 'customer.index', 'customer.create', 'customer.update', 'customer.sites',
    'link.create', 'link.update', 'employee.create', 'employee.update', 'activity.index',
]);
