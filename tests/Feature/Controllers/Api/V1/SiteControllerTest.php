<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Establishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\Access\AccessScope;
use App\Services\EstablishmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * @property Tenant $tenant
 * @property User $user
 * @property string $token
 * @property Customer $customer
 * @property Establishment $establishment
 */
beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $this->user = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->user, ['qualification.read']);
    $this->token = issueTenantTestToken($this->user);

    // Create customer for site assignments
    $this->customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $this->establishment = createTestEstablishment($this->tenant);
    CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,

        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishment->id,
    ]);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

describe('GET /v1/sites', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->getJson('/v1/sites');
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks sites.read permission and has no scoped site access', function (): void {
        $response = $this->withToken($this->token)->getJson('/v1/sites');
        $response->assertForbidden();
    });

    test('returns 403 before validating filters when user lacks sites.read permission and has no scoped site access', function (): void {
        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?customer_id=not-a-uuid');

        $response->assertForbidden();
    });

    test('returns paginated sites with valid permission', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        Site::factory()->count(3)->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->getJson('/v1/sites');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'site_number',
                        'name',
                        'type',
                        'address',
                        'full_address',
                        'is_active',
                        'is_expired',
                        'customer_id',
                        'establishment_id',
                    ],
                ],
                'links',
                'meta',
            ]);
    });

    test('filters sites by is_active status', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'is_active' => true,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'is_active' => false,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?is_active=1');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['is_active'])->toBeTrue();
    });

    test('filters sites by type', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'type' => 'permanent',
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'type' => 'temporary',
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?type=permanent');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['type'])->toBe('permanent');
    });

    test('filters sites by customer_id', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $customer2 = Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer2->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/sites?customer_id={$this->customer->id}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['customer_id'])->toBe($this->customer->id);
    });

    test('returns 422 for invalid customer_id filter format', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?customer_id=1');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);
    });

    test('returns empty list for foreign-tenant customer_id filter', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $otherTenant = Tenant::factory()->create();
        $foreignCustomer = Customer::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/sites?customer_id={$foreignCustomer->id}");

        $response->assertOk();
        expect($response->json('data'))->toBeArray();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('filters sites by establishment_id', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $establishment2 = createTestEstablishment($this->tenant);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $establishment2->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/sites?establishment_id={$this->establishment->id}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['establishment_id'])->toBe($this->establishment->id);
    });

    test('returns 422 for invalid establishment_id filter format', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?establishment_id=1');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['establishment_id']);
    });

    test('returns empty list for foreign-tenant establishment_id filter', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $otherTenant = Tenant::factory()->create();
        $foreignEstablishment = createTestEstablishment($otherTenant);

        $response = $this->withToken($this->token)
            ->getJson("/v1/sites?establishment_id={$foreignEstablishment->id}");

        $response->assertOk();
        expect($response->json('data'))->toBeArray();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('searches sites by name', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'name' => 'Airport Terminal 1',
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'name' => 'Shopping Mall',
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?search=airport');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['name'])->toBe('Airport Terminal 1');
    });

    test('searches sites by site_number', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $site1 = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/sites?search={$site1->site_number}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['site_number'])->toBe($site1->site_number);
    });

    test('treats wildcard-only site search input as a literal string', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?search='.urlencode('%%%%%'));

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('site-scoped read grants expose only their target', function (): void {
        $site1 = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $site2 = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($site1->id));

        $response = $this->withToken($this->token)->getJson('/v1/sites');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['id'])->toBe($site1->id);

        $site1->delete();

        $this->withToken($this->token)->getJson('/v1/sites')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken(issueTenantTestToken($this->user))->getJson("/v1/sites/{$site1->id}")->assertForbidden();
    });

    test('supports pagination with custom per_page', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        Site::factory()->count(20)->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/sites?per_page=5');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(5);
        expect($response->json('meta.per_page'))->toBe(5);
        expect($response->json('meta.total'))->toBe(20);
    });
});

describe('POST /v1/sites', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->postJson('/v1/sites', [
            'name' => 'New Site',
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'type' => 'permanent',
            'address' => [
                'street' => 'Main St',
                'house_number' => '1',
                'city' => 'Berlin',
                'postal_code' => '10115',
                'country' => 'DE',
            ],
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user lacks sites.create permission', function (): void {
        $response = $this->withToken($this->token)->postJson('/v1/sites', [
            'name' => 'New Site',
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'type' => 'permanent',
            'address' => [
                'street' => 'Main St',
                'house_number' => '1',
                'city' => 'Berlin',
                'postal_code' => '10115',
                'country' => 'DE',
            ],
        ]);

        $response->assertStatus(403);
    });

    test('returns 422 when required fields are missing', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'name',
                'customer_id',
                'establishment_id',
                'type',
                'address',
            ]);
    });

    test('rejects inactive or deleted site domain assignments', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $payload = [
            'name' => 'Invalid Domain Site',
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'type' => 'permanent',
            'address' => [
                'street' => 'Main St',
                'house_number' => '1',
                'city' => 'Berlin',
                'postal_code' => '10115',
                'country' => 'DE',
            ],
        ];

        $this->customer->update(['is_active' => false]);
        $this->withToken($this->token)->postJson('/v1/sites', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['establishment_id']);

        $this->customer->update(['is_active' => true]);
        app(EstablishmentService::class)->close($this->tenant->id, $this->establishment->id);
        $this->postJson('/v1/sites', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors(['establishment_id']);

        expect(Site::query()->where('name', 'Invalid Domain Site')->exists())->toBeFalse();
    });

    test('rejects the legacy organizational unit field on site writes', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');
        grantTenantTestPermission($this->membership, 'sites.update');

        $this->withToken($this->token)->postJson('/v1/sites', [
            'name' => 'Legacy Domain Site',
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'organizational_unit_id' => (string) Illuminate\Support\Str::uuid7(),
            'type' => 'permanent',
            'address' => [
                'street' => 'Main St',
                'house_number' => '1',
                'city' => 'Berlin',
                'postal_code' => '10115',
                'country' => 'DE',
            ],
        ])->assertUnprocessable()->assertJsonValidationErrors(['organizational_unit_id']);

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $this->withToken($this->token)
            ->patchJson("/v1/sites/{$site->id}", ['organizational_unit_id' => (string) Illuminate\Support\Str::uuid7()])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['organizational_unit_id']);
    });

    test('returns 422 when address is incomplete', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'New Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Main St',
                    'house_number' => '1',
                    // Missing city, postal_code, country
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'address.city',
                'address.postal_code',
                'address.country',
            ]);
    });

    test('creates site with auto-generated site_number', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Airport Terminal 1',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Airport Ring',
                    'house_number' => '1a',
                    'city' => 'Berlin',
                    'postal_code' => '12529',
                    'country' => 'DE',
                    'latitude' => 52.3667,
                    'longitude' => 13.5033,
                ],
                'contact' => [
                    'name' => 'Jane Smith',
                    'email' => 'jane@airport.com',
                    'phone' => '+49 30 987654',
                ],
                'access_instructions' => 'Gate 5, Security Check',
                'notes' => 'Important location',
            ]);

        $response->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'site_number',
                    'name',
                    'type',
                    'address',
                    'full_address',
                    'is_active',
                    'is_expired',
                    'customer_id',
                    'establishment_id',
                    'created_at',
                ],
            ]);

        $siteNumber = $response->json('data.site_number');
        expect($siteNumber)->toMatch('/^OBJ-\d{4}-\d{4}$/');
        expect($response->json('data.name'))->toBe('Airport Terminal 1');
        expect($response->json('data.type'))->toBe('permanent');
        expect($response->json('data.is_active'))->toBeTrue();
        $response->assertJsonPath('data.address.street', 'Airport Ring')
            ->assertJsonPath('data.address.house_number', '1a')
            ->assertJsonPath('data.full_address', 'Airport Ring 1a, 12529, Berlin');
    });

    test('creates site with custom site_number', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Custom Site',
                'site_number' => 'CUSTOM-SITE-001',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'temporary',
                'address' => [
                    'street' => 'Event Str',
                    'house_number' => '42',
                    'city' => 'Munich',
                    'postal_code' => '80331',
                    'country' => 'DE',
                ],
            ]);

        $response->assertCreated();
        expect($response->json('data.site_number'))->toBe('CUSTOM-SITE-001');
    });

    test('generates unique site_number per tenant', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response1 = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'First Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                ],
            ]);

        $response2 = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Second Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '2',
                    'city' => 'Hamburg',
                    'postal_code' => '20095',
                    'country' => 'DE',
                ],
            ]);

        $response1->assertCreated();
        $response2->assertCreated();

        $number1 = $response1->json('data.site_number');
        $number2 = $response2->json('data.site_number');

        expect($number1)->not->toBe($number2);
        expect($number1)->toMatch('/^OBJ-\d{4}-\d{4}$/');
        expect($number2)->toMatch('/^OBJ-\d{4}-\d{4}$/');
    });

    test('validates type must be permanent or temporary', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Invalid Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'invalid-type',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['type']);
    });

    test('validates valid_until must be after valid_from', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Temporary Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'temporary',
                'valid_from' => '2025-06-01',
                'valid_until' => '2025-05-01', // Before valid_from
                'address' => [
                    'street' => 'Event Str',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['valid_until']);
    });

    test('validates customer_id must exist in tenant', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Invalid Site',
                'customer_id' => '550e8400-e29b-41d4-a716-446655440000', // Non-existent UUID

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['establishment_id']);
    });

    test('validates establishment_id must exist in tenant', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Invalid Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => '550e8400-e29b-41d4-a716-446655440000', // Non-existent UUID
                'type' => 'permanent',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['establishment_id']);
    });

    test('validates latitude range', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Invalid GPS Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                    'latitude' => 95.0, // Invalid: > 90
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['address.latitude']);
    });

    test('validates longitude range', function (): void {
        grantTenantTestPermission($this->membership, 'sites.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/sites', [
                'name' => 'Invalid GPS Site',
                'customer_id' => $this->customer->id,

                'establishment_id' => $this->establishment->id,
                'type' => 'permanent',
                'address' => [
                    'street' => 'Street',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                    'longitude' => 200.0, // Invalid: > 180
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['address.longitude']);
    });
});

describe('GET /v1/sites/{site}', function () {
    test('returns 401 when not authenticated', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->getJson("/v1/sites/{$site->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user cannot view site', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/sites/{$site->id}");
        $response->assertStatus(403);
    });

    test('returns site details with relationships when authorized', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($site->id));

        $response = $this->withToken($this->token)->getJson("/v1/sites/{$site->id}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'site_number',
                    'name',
                    'type',
                    'address',
                    'full_address',
                    'is_active',
                    'is_expired',
                    'customer',
                    'establishment_id',
                    'created_at',
                    'updated_at',
                ],
            ]);

        expect($response->json('data.id'))->toBe($site->id);
    });

    test('includes access_instructions and notes when user can update site', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');
        grantTenantTestPermission($this->membership, 'sites.update');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'access_instructions_plain' => 'Secret gate code: 1234',
            'notes_plain' => 'Confidential notes',
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/sites/{$site->id}");

        $response->assertOk();
        expect($response->json('data.access_instructions'))->toBe('Secret gate code: 1234');
        expect($response->json('data.notes'))->toBe('Confidential notes');
    });

    test('hides access_instructions and notes when user cannot update site', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'access_instructions_plain' => 'Secret gate code: 1234',
            'notes_plain' => 'Confidential notes',
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/sites/{$site->id}");

        $response->assertOk();
        expect($response->json('data'))->not->toHaveKey('access_instructions');
        expect($response->json('data'))->not->toHaveKey('notes');
    });

    test('returns 404 when user tries to access site from different tenant', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $otherTenant = Tenant::factory()->create();
        $otherTenantCustomer = Customer::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);
        $site = Site::factory()->create([
            'tenant_id' => $otherTenant->id,
            'customer_id' => $otherTenantCustomer->id,
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/sites/{$site->id}");

        $response->assertNotFound();
    });

    test('returns 404 for non-existent site', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $fakeId = '00000000-0000-0000-0000-000000000000';
        $response = $this->withToken($this->token)->getJson("/v1/sites/{$fakeId}");

        $response->assertStatus(404);
    });

    test('returns 404 for invalid site id format', function (): void {
        grantTenantTestPermission($this->membership, 'sites.read');

        $response = $this->withToken($this->token)->getJson('/v1/sites/1');

        $response->assertNotFound()
            ->assertExactJson([
                'message' => 'Resource not found.',
            ]);
    });
});

describe('PATCH /v1/sites/{site}', function () {
    test('rejects coverage expansions in inactive domains without resubmitting domain identifiers', function (string $inactiveDomain, string $expansion): void {
        grantTenantTestPermission($this->membership, 'sites.update');

        match ($inactiveDomain) {
            'customer' => $this->customer->update(['is_active' => false]),
            'establishment' => app(EstablishmentService::class)->close($this->tenant->id, $this->establishment->id),
        };
        [$initialValues, $updatedValues] = match ($expansion) {
            'reactivation' => [
                ['is_active' => false],
                ['is_active' => true],
            ],
            'expired extension' => [
                ['valid_until' => now()->subDay()],
                ['valid_until' => now()->addWeek()->toDateString()],
            ],
            'active extension' => [
                ['valid_until' => now()->addDay()],
                ['valid_until' => now()->addWeek()->toDateString()],
            ],
        };
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            ...$initialValues,
        ]);

        $this->withToken($this->token)
            ->patchJson("/v1/sites/{$site->id}", $updatedValues)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['establishment_id']);

        $site->refresh();
        expect($site->is_active)->toBe($initialValues['is_active'] ?? true)
            ->and($site->valid_until?->toDateString())
            ->toBe(($initialValues['valid_until'] ?? null)?->toDateString());
    })->with(['customer', 'establishment'])
        ->with(['reactivation', 'expired extension', 'active extension']);

    test('allows correcting past-only site coverage in an inactive establishment', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');
        app(EstablishmentService::class)->close($this->tenant->id, $this->establishment->id);
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'valid_from' => now()->subWeeks(3),
            'valid_until' => now()->subWeeks(2),
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'valid_until' => now()->subWeek()->toDateString(),
        ]);

        $response->assertOk()
            ->assertJsonPath('data.valid_until', now()->subWeek()->toDateString());
    });

    test('allows activating an expired site in an inactive establishment without future coverage', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');
        app(EstablishmentService::class)->close($this->tenant->id, $this->establishment->id);
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'is_active' => false,
            'valid_until' => now()->subDay(),
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'is_active' => true,
        ]);

        $response->assertOk()
            ->assertJsonPath('data.is_active', true);
    });

    test('allows reactivating a site while moving it to another establishment', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');
        app(EstablishmentService::class)->close($this->tenant->id, $this->establishment->id);
        $targetEstablishment = createTestEstablishment($this->tenant);
        CustomerEstablishment::factory()->create([
            'tenant_id' => $this->tenant->id,

            'customer_id' => $this->customer->id,
            'establishment_id' => $targetEstablishment->id,
        ]);
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'is_active' => false,
        ]);
        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [

            'establishment_id' => $targetEstablishment->id,
            'is_active' => true,
        ]);

        $response->assertOk();
        $this->assertDatabaseHas('sites', [
            'id' => $site->id,
            'establishment_id' => $targetEstablishment->id,
            'is_active' => true,
        ]);
    });

    test('allows resubmitting an unchanged active domain during a non-lifecycle update', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/sites/{$site->id}", [

                'establishment_id' => $this->establishment->id,
                'name' => 'Updated Terminal',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.name', 'Updated Terminal');
    });

    test('returns 401 when not authenticated', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->patchJson("/v1/sites/{$site->id}", [
            'name' => 'Updated Name',
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user cannot update site', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'name' => 'Updated Name',
        ]);

        $response->assertStatus(403);
    });

    test('updates site when user has permission', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'name' => 'Updated Terminal',
            'address' => [
                'street' => 'Airport Ring',
                'house_number' => '5b',
                'city' => 'Berlin',
                'postal_code' => '12529',
                'country' => 'DE',
            ],
        ]);

        $response->assertOk()->assertJsonPath('data.address.house_number', '5b');
        expect($response->json('data.name'))->toBe('Updated Terminal');

        $site->refresh();
        expect($site->name)->toBe('Updated Terminal');
    });

    test('updates site with an explicit Site write grant', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.update', AccessScope::site($site->id));

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'name' => 'Updated via Assignment',
        ]);

        $response->assertOk();
        expect($response->json('data.name'))->toBe('Updated via Assignment');
    });

    test('Site readers need sites.update when a domain relationship field is supplied', function (string $field): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($site->id));
        $originalDomain = $site->only(['customer_id', 'establishment_id']);

        $this->withToken($this->token)
            ->patchJson("/v1/sites/{$site->id}", [$field => $site->getAttribute($field)])
            ->assertForbidden();

        expect($site->refresh()->only(array_keys($originalDomain)))->toBe($originalDomain);
    })->with(['customer_id', 'establishment_id']);

    test('a Site write grant cannot move the Site to another Establishment', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id, 'customer_id' => $this->customer->id, 'establishment_id' => $this->establishment->id,
        ]);
        $other = createTestEstablishment($this->tenant, 'Other Establishment');
        CustomerEstablishment::factory()->create([
            'tenant_id' => $this->tenant->id, 'customer_id' => $site->customer_id, 'establishment_id' => $other->id,
        ]);
        grantTenantTestPermission($this->membership, 'sites.update', AccessScope::site($site->id));
        $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", ['establishment_id' => $other->id])->assertForbidden();
        expect($site->refresh()->establishment_id)->toBe($this->establishment->id);
    });

    test('allows partial updates', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'name' => 'Original Name',
            'is_active' => true,
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'is_active' => false,
        ]);

        $response->assertOk();
        expect($response->json('data.name'))->toBe('Original Name');
        expect($response->json('data.is_active'))->toBeFalse();
    });

    test('rejects a partial customer reassignment when the resulting domain tuple is invalid', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);
        $otherCustomer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $this->withToken($this->token)
            ->patchJson("/v1/sites/{$site->id}", ['customer_id' => $otherCustomer->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['establishment_id']);

        expect($site->refresh()->customer_id)->toBe($this->customer->id);
    });

    test('validates address when provided', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'address' => [
                'street' => 'New Street',
                // Missing required fields
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'address.city',
                'address.postal_code',
                'address.country',
            ]);
    });

    test('validates valid_until against existing valid_from in partial updates', function (): void {
        grantTenantTestPermission($this->membership, 'sites.update');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
            'valid_from' => '2025-01-01',
            'valid_until' => null,
        ]);

        // Try to set valid_until before existing valid_from
        $response = $this->withToken($this->token)->patchJson("/v1/sites/{$site->id}", [
            'valid_until' => '2024-12-31', // Before existing valid_from (2025-01-01)
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['valid_until']);
    });
});

describe('DELETE /v1/sites/{site}', function () {
    test('returns 401 when not authenticated', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->deleteJson("/v1/sites/{$site->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks sites.delete permission', function (): void {
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->deleteJson("/v1/sites/{$site->id}");
        $response->assertStatus(403);
    });

    test('soft deletes site when authorized', function (): void {
        grantTenantTestPermission($this->membership, 'sites.delete');

        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,

            'establishment_id' => $this->establishment->id,
        ]);

        $response = $this->withToken($this->token)->deleteJson("/v1/sites/{$site->id}");

        $response->assertNoContent();

        expect(Site::withTrashed()->find($site->id))->not->toBeNull();
        expect(Site::find($site->id))->toBeNull();
    });

    // Note: Active cost centers blocking tests will be added when CostCenter CRUD endpoints are implemented

    test('returns 404 for non-existent site', function (): void {
        grantTenantTestPermission($this->membership, 'sites.delete');

        $fakeId = '00000000-0000-0000-0000-000000000000';
        $response = $this->withToken($this->token)->deleteJson("/v1/sites/{$fakeId}");

        $response->assertStatus(404);
    });
});
