<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Tenant;
use App\Models\TenantKey;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('customers stores only Tenant master data', function (): void {
    expect(Schema::hasColumns('customers', [
        'id', 'tenant_id', 'customer_number', 'name', 'vat_id',
        'billing_address', 'is_active', 'created_at', 'updated_at', 'deleted_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('customers', 'contact'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'notes'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'metadata'))->toBeFalse();
});

test('customers has tenant scoped identifiers and the functional Tenant foreign key', function (): void {
    $indexes = collect(Schema::getIndexes('customers'));
    $foreignKeys = collect(Schema::getForeignKeys('customers'));

    expect($indexes->contains(fn (array $index): bool => $index['name'] === 'unique_tenant_customer_number'
        && $index['unique'] === true
        && $index['columns'] === ['tenant_id', 'customer_number']))->toBeTrue()
        ->and($foreignKeys->contains(fn (array $foreignKey): bool => $foreignKey['foreign_table'] === 'tenants'
            && $foreignKey['columns'] === ['tenant_id']))->toBeTrue();
});

test('customers has atomic normalized duplicate guards per Tenant', function (): void {
    $columns = collect(Schema::getColumns('customers'))->keyBy('name');
    $indexes = collect(Schema::getIndexes('customers'))->keyBy('name');

    expect($columns)->toHaveKeys(['vat_id_normalized', 'name_billing_address_normalized'])
        ->and($indexes->get('customers_tenant_vat_normalized_unique')['unique'])->toBeTrue()
        ->and($indexes->get('customers_tenant_vat_normalized_unique')['columns'])
        ->toBe(['tenant_id', 'vat_id_normalized'])
        ->and($indexes->get('customers_tenant_name_address_normalized_unique')['unique'])->toBeTrue()
        ->and($indexes->get('customers_tenant_name_address_normalized_unique')['columns'])
        ->toBe(['tenant_id', 'name_billing_address_normalized'])
        ->and(DB::scalar("SELECT pg_get_indexdef('customers_tenant_name_address_normalized_unique'::regclass, 3, true)"))
        ->toContain('house_number');
});

test('customers require an existing functional Tenant', function (): void {
    $tenant = Tenant::factory()->create();
    $customer = Customer::factory()->forTenant($tenant->id)->create();
    expect(fn () => DB::transaction(fn () => DB::table('customers')->where('id', $customer->id)
        ->update(['tenant_id' => 9223372036854775807])))->toThrow(QueryException::class, '23503');
});

test('restricts tenant deletion and preserves customer master data', function (): void {
    $tenant = Tenant::factory()->create();
    $customer = Customer::factory()->create(['tenant_id' => $tenant->id]);

    expect(fn () => DB::transaction(fn () => $tenant->delete()))->toThrow(QueryException::class, '23001');

    expect(DB::table('customers')->where('id', $customer->id)->exists())->toBeTrue();
});
