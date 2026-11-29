<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * Unit tests for Site model.
 *
 * @covers \App\Models\Organization\Site
 */
uses(RefreshDatabase::class)->group('unit', 'models', 'site');

/**
 * @property Tenant $tenant
 */
beforeEach(function () {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());

    TenantKey::ensureKekExists();

    // Create tenant for testing
    if (! Tenant::first()) {

        $this->tenant = Tenant::factory()->create();
    } else {
        $this->tenant = Tenant::first();
    }
});

afterEach(function () {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('site can be created with factory', function () {
    $site = Site::factory()->create();

    expect($site->id)->not->toBeNull();
    expect($site->site_number)->not->toBeNull();
    expect($site->name)->not->toBeNull();
    expect($site->address)->toBeArray();
    expect($site->is_active)->toBeTrue();
});

test('site factory restores an existing soft-deleted customer establishment link', function () {
    $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
    $establishment = createTestEstablishment($this->tenant);
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,

        'customer_id' => $customer->id,
        'establishment_id' => $establishment->id,
    ]);
    $link->delete();

    Site::factory()->create([
        'tenant_id' => $this->tenant->id,

        'customer_id' => $customer->id,
        'establishment_id' => $establishment->id,
    ]);

    expect($link->fresh()?->trashed())->toBeFalse();
});

test('site number is auto generated with correct format', function () {
    $site = Site::factory()->create();

    // Format: OBJ-YYYY-NNNN
    $pattern = '/^OBJ-\d{4}-\d{4}$/';
    expect($site->site_number)->toMatch($pattern);
});

test('site has customer relationship', function () {
    $customer = Customer::factory()->create();
    $site = Site::factory()->forCustomer($customer)->create();

    expect($site->customer)->toBeInstanceOf(Customer::class);
    expect($site->customer->id)->toBe($customer->id);
});

test('site has cost centers relationship', function () {
    $site = Site::factory()->create();

    expect($site->costCenters())->toBeInstanceOf(Illuminate\Database\Eloquent\Relations\HasMany::class);
    expect($site->costCenters)->toBeInstanceOf(Illuminate\Database\Eloquent\Collection::class);
});

test('full address accessor formats address correctly', function () {
    $site = Site::factory()->create([
        'address' => [
            'street' => 'Teststr. 123',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'country' => 'DE',
        ],
    ]);

    $expected = 'Teststr. 123, 10115, Berlin';
    expect($site->full_address)->toBe($expected);
});

test('full address accessor handles missing fields', function () {
    $site = Site::factory()->create([
        'address' => [
            'street' => 'Teststr. 123',
            'city' => 'Berlin',
            // postal_code missing
            'country' => 'DE',
        ],
    ]);

    $expected = 'Teststr. 123, Berlin';
    expect($site->full_address)->toBe($expected);
});

test('full address accessor ignores non-string address parts', function () {
    $site = Site::factory()->create([
        'address' => [
            'street' => 'Teststr. 123',
            'postal_code' => 10115,
            'city' => 'Berlin',
        ],
    ]);

    expect($site->full_address)->toBe('Teststr. 123, Berlin');
});

test('is expired accessor returns true for expired sites', function () {
    $site = Site::factory()->expired()->create();

    expect($site->is_expired)->toBeTrue();
});

test('is expired accessor returns false for valid sites', function () {
    $site = Site::factory()->create([
        'valid_from' => now()->subDays(10),
        'valid_until' => now()->addDays(10),
    ]);

    expect($site->is_expired)->toBeFalse();
});

test('is expired accessor returns false for sites without validity', function () {
    $site = Site::factory()->create([
        'valid_from' => null,
        'valid_until' => null,
    ]);

    expect($site->is_expired)->toBeFalse();
});

test('site address is cast to array', function () {
    $site = Site::factory()->create([
        'address' => [
            'street' => 'Teststr. 123',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'country' => 'DE',
            'lat' => 52.5200,
            'lng' => 13.4050,
        ],
    ]);

    expect($site->address)->toBeArray();
    expect($site->address['street'])->toBe('Teststr. 123');
    expect($site->address['lat'])->toBe(52.5200);
});

test('site can be soft deleted', function () {
    $site = Site::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $siteId = $site->id;

    $site->delete();

    $this->assertSoftDeleted('sites', ['id' => $siteId]);
    expect($site->fresh()?->deleted_at)->not->toBeNull();
});

test('site can be inactive', function () {
    $site = Site::factory()->inactive()->create();

    expect($site->is_active)->toBeFalse();
});
