<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\Access\AccessScope;
use App\Support\LikePattern;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * @property Tenant $tenant
 * @property User $user
 * @property mixed $token
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $this->user = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->user, ['qualification.read']);
    $this->token = issueTenantTestToken($this->user);
});

function customerCreationInput(array $overrides = []): array
{
    return array_replace_recursive([
        'name' => 'Acme Corporation',

        'billing_address' => [
            'street' => 'Main Street',
            'house_number' => '123',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'country' => 'DE',
        ],
    ], $overrides);
}

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

describe('GET /v1/customers', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->getJson('/v1/customers');
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks customers.read permission and has no scoped customer access', function (): void {
        $response = $this->withToken($this->token)->getJson('/v1/customers');
        $response->assertForbidden();
    });

    test('returns paginated customers with valid permission', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        Customer::factory()->count(3)->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->withToken($this->token)->getJson('/v1/customers');

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'customer_number', 'name', 'billing_address', 'is_active'],
                ],
                'links',
                'meta',
            ]);
    });

    test('returns linked sites_count in customer list responses', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');
        grantTenantTestPermission($this->membership, 'sites.read');

        $customer = Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        Site::factory()->count(2)->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        $response = $this->withToken($this->token)->getJson('/v1/customers');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $customer->id)
            ->assertJsonPath('data.0.sites_count', 2);
    });

    test('filters customers by is_active status', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'is_active' => false,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/customers?is_active=1');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['is_active'])->toBeTrue();
    });

    test('searches customers by name', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Acme Corporation',
        ]);

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Tech Industries GmbH',
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/customers?search=acme');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['name'])->toBe('Acme Corporation');
    });

    test('searches customers by customer_number', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $customer1 = Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/customers?search={$customer1->customer_number}");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['customer_number'])->toBe($customer1->customer_number);
    });

    test('treats wildcard-only customer search input as a literal string', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/customers?search='.urlencode('%%%%%'));

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('binds escaped like patterns for literal backslash wildcard customer searches', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Literal foo\\%_bar customer',
        ]);

        DB::enableQueryLog();

        $response = $this->withToken($this->token)
            ->getJson('/v1/customers?search='.urlencode('foo\%_bar'));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();

        $bindings = collect($queries)
            ->pluck('bindings')
            ->flatten(1)
            ->filter(fn (mixed $binding): bool => is_string($binding));

        expect($bindings)->toContain('%'.LikePattern::escape('foo\%_bar').'%');
    });

    test('a Customer-scoped read grant sees only its Customer', function (): void {
        // User without customers.read permission
        $customer1 = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $customer2 = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        // Assign user to customer1
        grantTenantTestPermission($this->membership, 'customers.read', AccessScope::customer($customer1->id));

        $response = $this->withToken($this->token)->getJson('/v1/customers');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['id'])->toBe($customer1->id);

        $customer1->delete();
        $this->withToken($this->token)->getJson('/v1/customers')->assertUnauthorized();
        Auth::forgetGuards();
        $this->withToken(issueTenantTestToken($this->user))->getJson("/v1/customers/{$customer1->id}")->assertForbidden();
    });

    test('Site read authority does not grant Customer read authority', function (): void {
        $site = Site::factory()->forTenant($this->tenant->id)->create();
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($site->id));
        $this->withToken($this->token)->getJson('/v1/customers')->assertForbidden();
        $this->getJson("/v1/customers/{$site->customer_id}")->assertForbidden();
    });

    test('scoped user with customer read permission only receives visible sites_count in customer list', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $visibleSite = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($visibleSite->id));

        $response = $this->withToken($this->token)->getJson('/v1/customers');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $customer->id)
            ->assertJsonPath('data.0.sites_count', 1);
    });

    test('user with sites read permission receives full customer sites_count in customer list', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');
        grantTenantTestPermission($this->membership, 'sites.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $visibleSite = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($visibleSite->id));

        $response = $this->withToken($this->token)->getJson('/v1/customers');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $customer->id)
            ->assertJsonPath('data.0.sites_count', 2);
    });

    test('supports pagination with custom per_page', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        Customer::factory()->count(20)->create([
            'tenant_id' => $this->tenant->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/customers?per_page=5');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(5);
        expect($response->json('meta.per_page'))->toBe(5);
        expect($response->json('meta.total'))->toBe(20);
    });

    test('returns 422 when per_page exceeds maximum', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/customers?per_page=1000');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['per_page']);
    });
});

describe('POST /v1/customers', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->postJson('/v1/customers', [
            'name' => 'New Customer',
            'billing_address' => [
                'street' => 'Main St',
                'house_number' => '1',
                'city' => 'Berlin',
                'postal_code' => '10115',
                'country' => 'DE',
            ],
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user lacks customers.create permission', function (): void {

        $response = $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput());

        $response->assertStatus(403);
    });

    test('returns 422 when required fields are missing', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/customers', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'name',

                'billing_address',
            ]);
    });

    test('returns 422 when billing_address is incomplete', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/customers', [
                'name' => 'New Customer',
                'billing_address' => [
                    'street' => 'Main St',
                    'house_number' => '1',
                    // Missing city, postal_code, country
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'billing_address.city',
                'billing_address.postal_code',
                'billing_address.country',
            ]);
    });

    test('creates customer with auto-generated customer_number', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput());

        $response->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'id',

                    'customer_number',
                    'name',
                    'billing_address',
                    'is_active',
                    'created_at',
                ],
            ]);

        $customerNumber = $response->json('data.customer_number');
        expect($customerNumber)->toMatch('/^KD-\d{4}-\d{4}$/');
        expect($response->json('data.name'))->toBe('Acme Corporation');
        expect($response->json('data.is_active'))->toBeTrue();
    });

    test('creates customer with custom customer_number', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput([
                'name' => 'Tech Industries',
                'customer_number' => 'CUSTOM-001',
            ]));

        $response->assertCreated();
        expect($response->json('data.customer_number'))->toBe('CUSTOM-001');
    });

    test('creates customer with an optional VAT ID', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput([
                'vat_id' => 'DE123456789',
            ]))
            ->assertCreated()
            ->assertJsonPath('data.vat_id', 'DE123456789');

        $this->assertDatabaseHas('customers', [
            'tenant_id' => $this->tenant->id,
            'vat_id' => 'DE123456789',
        ]);
    });

    test('generates unique customer_number per tenant', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $response1 = $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput([
                'name' => 'First Customer',
            ]));

        $response2 = $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput([
                'name' => 'Second Customer',
                'billing_address' => [
                    'city' => 'Hamburg',
                ],
            ]));

        $response1->assertCreated();
        $response2->assertCreated();

        $number1 = $response1->json('data.customer_number');
        $number2 = $response2->json('data.customer_number');

        expect($number1)->not->toBe($number2);
        expect($number1)->toMatch('/^KD-\d{4}-\d{4}$/');
        expect($number2)->toMatch('/^KD-\d{4}-\d{4}$/');
    });

    test('validates country code format (ISO 3166-1 alpha-2)', function (): void {
        grantTenantTestPermission($this->membership, 'customers.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/customers', customerCreationInput([
                'name' => 'Invalid Customer',
                'billing_address' => [
                    'country' => 'DEU', // Invalid: should be 2 characters
                ],
            ]));

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['billing_address.country']);
    });

});

describe('GET /v1/customers/{customer}', function () {
    test('returns 401 when not authenticated', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->getJson("/v1/customers/{$customer->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user cannot view customer', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}");
        $response->assertStatus(403);
    });

    test('returns customer details with relationships when authorized', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        grantTenantTestPermission($this->membership, 'customers.read', AccessScope::customer($customer->id));
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::customer($customer->id));

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',

                    'customer_number',
                    'name',
                    'billing_address',
                    'is_active',
                    'created_at',
                    'updated_at',
                ],
            ]);

        expect($response->json('data.id'))->toBe($customer->id);
    });

    test('returns linked sites_count in customer detail responses', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        grantTenantTestPermission($this->membership, 'customers.read', AccessScope::customer($customer->id));
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::customer($customer->id));

        Site::factory()->count(3)->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}");

        $response->assertOk()
            ->assertJsonPath('data.sites_count', 3);
    });

    test('returns only independently visible sites in customer detail for scoped users', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $visibleSite = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);
        $hiddenSite = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($visibleSite->id));

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}");

        $response->assertOk()
            ->assertJsonPath('data.sites_count', 1)
            ->assertJsonCount(1, 'data.sites')
            ->assertJsonPath('data.sites.0.id', $visibleSite->id);

        expect(collect($response->json('data.sites'))->pluck('id'))->not->toContain($hiddenSite->id);
    });

    test('user with sites read permission receives full customer sites_count in customer detail', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');
        grantTenantTestPermission($this->membership, 'sites.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $visibleSite = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($visibleSite->id));

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}");

        $response->assertOk()
            ->assertJsonPath('data.sites_count', 2);
    });

    test('returns 404 when user tries to access customer from different tenant', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $otherTenant = Tenant::factory()->create();
        $customer = Customer::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}");

        $response->assertNotFound();
    });

    test('returns 404 for non-existent customer', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $fakeId = '00000000-0000-0000-0000-000000000000';
        $response = $this->withToken($this->token)->getJson("/v1/customers/{$fakeId}");

        $response->assertStatus(404);
    });

    test('returns 404 for invalid customer id format', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $response = $this->withToken($this->token)->getJson('/v1/customers/1');

        $response->assertNotFound()
            ->assertExactJson([
                'message' => 'Resource not found.',
            ]);
    });
});

describe('PATCH /v1/customers/{customer}', function () {
    test('returns 401 when not authenticated', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->patchJson("/v1/customers/{$customer->id}", [
            'name' => 'Updated Name',
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user cannot update customer', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
            'name' => 'Updated Name',
        ]);

        $response->assertStatus(403);
    });

    test('updates customer when user has permission', function (): void {
        grantTenantTestPermission($this->membership, 'customers.update');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
            'name' => 'Updated Corporation',
        ]);

        $response->assertOk();
        expect($response->json('data.name'))->toBe('Updated Corporation');

        $customer->refresh();
        expect($customer->name)->toBe('Updated Corporation');
    });

    test('updates customer with an explicit Customer write grant', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        grantTenantTestPermission($this->membership, 'customers.update', AccessScope::customer($customer->id));

        $response = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
            'name' => 'Updated via Assignment',
        ]);

        $response->assertOk();
        expect($response->json('data.name'))->toBe('Updated via Assignment');
    });

    test('updates and clears an optional VAT ID', function (): void {
        grantTenantTestPermission($this->membership, 'customers.update');
        $customer = Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'vat_id' => 'DE123456789',
        ]);

        $this->withToken($this->token)
            ->patchJson("/v1/customers/{$customer->id}", ['vat_id' => 'DE987654321'])
            ->assertOk()
            ->assertJsonPath('data.vat_id', 'DE987654321');

        $this->withToken($this->token)
            ->patchJson("/v1/customers/{$customer->id}", ['vat_id' => null])
            ->assertOk()
            ->assertJsonPath('data.vat_id', null);

        expect($customer->refresh()->vat_id)->toBeNull();
    });

    test('allows partial updates', function (): void {
        grantTenantTestPermission($this->membership, 'customers.update');

        $customer = Customer::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Original Name',
            'is_active' => true,
        ]);

        $response = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
            'is_active' => false,
        ]);

        $response->assertOk();
        expect($response->json('data.name'))->toBe('Original Name');
        expect($response->json('data.is_active'))->toBeFalse();
    });

    test('validates billing_address when provided', function (): void {
        grantTenantTestPermission($this->membership, 'customers.update');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
            'billing_address' => [
                'street' => 'New Street',
                // Missing required fields
            ],
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'billing_address.city',
                'billing_address.postal_code',
                'billing_address.country',
            ]);
    });
});

describe('DELETE /v1/customers/{customer}', function () {
    test('returns 401 when not authenticated', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->deleteJson("/v1/customers/{$customer->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks customers.delete permission', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'is_active' => false,
        ]);

        $response = $this->withToken($this->token)->deleteJson("/v1/customers/{$customer->id}");
        $response->assertStatus(403);

        expect(Customer::find($customer->id))->not->toBeNull();
    });

    test('soft deletes customer when authorized', function (): void {
        grantTenantTestPermission($this->membership, 'customers.delete');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->deleteJson("/v1/customers/{$customer->id}");

        $response->assertNoContent();

        expect(Customer::withTrashed()->find($customer->id))->not->toBeNull();
        expect(Customer::find($customer->id))->toBeNull();
    });

    test('returns 409 without deleting customer when it has active sites', function (): void {
        grantTenantTestPermission($this->membership, 'customers.delete');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        // Create active site for customer
        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'is_active' => true,
        ]);

        $response = $this->withToken($this->token)->deleteJson("/v1/customers/{$customer->id}");

        $response->assertConflict()
            ->assertExactJson([
                'message' => 'The request cannot be completed in the current resource state.',
                'code' => 'CONFLICT',
            ]);

        expect(Customer::find($customer->id))->not->toBeNull();
    });

    test('returns 409 without deleting customer when it has inactive sites', function (): void {
        grantTenantTestPermission($this->membership, 'customers.delete');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        // Create inactive site
        $site = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'is_active' => false,
        ]);

        $response = $this->withToken($this->token)->deleteJson("/v1/customers/{$customer->id}");

        $response->assertConflict()
            ->assertExactJson([
                'message' => 'The request cannot be completed in the current resource state.',
                'code' => 'CONFLICT',
            ]);

        expect(Customer::find($customer->id))->not->toBeNull()
            ->and($customer->sites()->whereKey($site->id)->exists())->toBeTrue();
    });

    test('returns 409 without deleting customer when establishment links exist', function (): void {
        grantTenantTestPermission($this->membership, 'customers.delete');
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);
        $establishment = createTestEstablishment($this->tenant);
        $link = CustomerEstablishment::factory()->create([
            'tenant_id' => $this->tenant->id,

            'customer_id' => $customer->id,
            'establishment_id' => $establishment->id,
        ]);

        $this->withToken($this->token)
            ->deleteJson("/v1/customers/{$customer->id}")
            ->assertConflict()
            ->assertExactJson([
                'message' => 'The request cannot be completed in the current resource state.',
                'code' => 'CONFLICT',
            ]);

        expect(Customer::find($customer->id))->not->toBeNull()
            ->and($link->fresh()?->trashed())->toBeFalse();
    });

    test('returns 404 for non-existent customer', function (): void {
        grantTenantTestPermission($this->membership, 'customers.delete');

        $fakeId = '00000000-0000-0000-0000-000000000000';
        $response = $this->withToken($this->token)->deleteJson("/v1/customers/{$fakeId}");

        $response->assertStatus(404);
    });

    test('does not disclose cross-tenant dependencies', function (): void {
        grantTenantTestPermission($this->membership, 'customers.delete');
        $otherTenant = Tenant::factory()->create();
        $customer = Customer::factory()->forTenant($otherTenant->id)->create();
        $establishment = createTestEstablishment($otherTenant);
        CustomerEstablishment::factory()->create([
            'tenant_id' => $otherTenant->id,

            'customer_id' => $customer->id,
            'establishment_id' => $establishment->id,
        ]);

        $this->withToken($this->token)
            ->deleteJson("/v1/customers/{$customer->id}")
            ->assertNotFound();

        expect(Customer::query()->withoutGlobalScopes()->find($customer->id))->not->toBeNull();
    });
});

describe('GET /v1/customers/{customer}/sites', function () {
    test('returns 401 when not authenticated', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->getJson("/v1/customers/{$customer->id}/sites");
        $response->assertStatus(401);
    });

    test('returns 403 when user cannot view customer', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}/sites");
        $response->assertStatus(403);
    });

    test('returns paginated sites for customer', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        grantTenantTestPermission($this->membership, 'customers.read', AccessScope::customer($customer->id));
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::customer($customer->id));

        Site::factory()->count(3)->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}/sites");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'site_number', 'name', 'address', 'is_active'],
                ],
                'meta' => ['current_page', 'last_page', 'per_page', 'total'],
            ]);

        expect($response->json('data'))->toHaveCount(3);
    });

    test('returns only independently visible customer sites for scoped users', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $visibleSite = Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::site($visibleSite->id));

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}/sites");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data.0.id'))->toBe($visibleSite->id);
    });

    test('filters customer sites by type', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        grantTenantTestPermission($this->membership, 'customers.read', AccessScope::customer($customer->id));
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::customer($customer->id));

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'type' => 'permanent',
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'type' => 'temporary',
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/customers/{$customer->id}/sites?type=temporary");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data.0.type'))->toBe('temporary');
    });

    test('filters customer sites by active status', function (): void {
        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        grantTenantTestPermission($this->membership, 'customers.read', AccessScope::customer($customer->id));
        grantTenantTestPermission($this->membership, 'sites.read', AccessScope::customer($customer->id));

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'is_active' => true,
        ]);

        Site::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
            'is_active' => false,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/customers/{$customer->id}/sites?is_active=0");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data.0.is_active'))->toBeFalse();
    });

    test('supports custom per_page for sites', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');
        grantTenantTestPermission($this->membership, 'sites.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        Site::factory()->count(10)->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $customer->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/customers/{$customer->id}/sites?per_page=5");

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(5);
        expect($response->json('meta.per_page'))->toBe(5);
        expect($response->json('meta.total'))->toBe(10);
    });

    test('returns empty array when customer has no sites', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}/sites");

        $response->assertOk();
        expect($response->json('data'))->toBeArray();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('returns 422 for invalid type filter on customer sites', function (): void {
        grantTenantTestPermission($this->membership, 'customers.read');

        $customer = Customer::factory()->create(['tenant_id' => $this->tenant->id]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/customers/{$customer->id}/sites?type=invalid");

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['type']);
    });
});
