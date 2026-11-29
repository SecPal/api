<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Employee;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('uses the selected membership for listing and conceals foreign resource reads and writes', function (string $resource): void {
    $local = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $actor = User::factory()->create();
    $fixture = match ($resource) {
        'customers' => fn (Tenant $tenant): Customer => Customer::factory()->forTenant($tenant->id)->create(),
        'sites' => fn (Tenant $tenant): Site => Site::factory()->forTenant($tenant->id)->create(),
        'employees' => fn (Tenant $tenant): Employee => Employee::factory()->create(['tenant_id' => $tenant->id]),
    };
    $visible = $fixture($local);
    $foreign = $fixture($other)->refresh();
    $permissions = ["{$resource}.read", "{$resource}.update", "{$resource}.delete"];
    createTenantTestMembership($local, $actor, $permissions);
    $token = issueTenantTestToken($actor);
    createTenantTestMembership($other, $actor, $permissions);
    $endpoint = "/v1/{$resource}";
    $this->withToken($token)->withHeaders(['X-Tenant' => (string) $other->id, 'X-Tenant-ID' => (string) $other->id]);
    $this->getJson($endpoint.'?tenant_id='.$other->id)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $visible->id)->assertJsonMissing(['id' => $foreign->id]);

    $missing = $endpoint.'/'.Str::uuid7();
    $foreignPath = $endpoint.'/'.$foreign->id;
    $mutation = $resource === 'employees' ? ['first_name' => 'Forbidden change'] : ['name' => 'Forbidden change'];
    foreach (['GET', 'PATCH', 'DELETE'] as $method) {
        $expected = $this->json($method, $missing, $method === 'PATCH' ? $mutation : [])->assertNotFound()->json();
        $this->json($method, $foreignPath, $method === 'PATCH' ? $mutation : [])->assertNotFound()->assertExactJson($expected);
    }
    expect($foreign->fresh()?->getRawOriginal())->toBe($foreign->getRawOriginal());
})->with(['customers', 'sites', 'employees']);

it('rejects a Tenant override in customer creation and keeps successful writes local', function (): void {
    $tenant = Tenant::factory()->create();
    $other = Tenant::factory()->create();
    $actor = User::factory()->create();
    createTenantTestMembership($tenant, $actor, ['customers.create']);
    $payload = ['name' => 'Synthetic Customer', 'billing_address' => [
        'street' => 'Hafenstraße', 'house_number' => '1', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]];
    $this->withToken(issueTenantTestToken($actor))->withHeader('X-Tenant-ID', (string) $other->id);
    $this->postJson('/v1/customers', [...$payload, 'tenant_id' => $other->id])->assertUnprocessable();
    $this->assertDatabaseCount('customers', 0);
    $id = $this->postJson('/v1/customers', $payload)->assertCreated()->json('data.id');
    $this->assertDatabaseHas('customers', ['tenant_id' => $tenant->id, 'id' => $id]);
    $this->assertDatabaseMissing('customers', ['tenant_id' => $other->id]);
});
