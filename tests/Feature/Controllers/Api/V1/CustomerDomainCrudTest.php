<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\Access\AccessScope;
use App\Services\EstablishmentService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();
    $this->tenant = Tenant::factory()->create();
    $this->user = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->user, ['customers.read', 'customers.create', 'customers.update', 'customers.delete']);
    $this->token = issueTenantTestToken($this->user);
    $this->establishment = createTestEstablishment($this->tenant);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

function domainCustomerPayload(array $overrides = []): array
{
    return array_replace_recursive([
        'name' => 'Muster Kunde GmbH',
        'vat_id' => 'DE 123-456-789',
        'billing_address' => [
            'street' => 'Hauptstraße',
            'house_number' => '1',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'country' => 'DE',
        ],
    ], $overrides);
}

test('customer duplicates return one neutral conflict response after normalization', function (): void {
    $first = $this->withToken($this->token)->postJson(
        '/v1/customers',
        domainCustomerPayload(),
    );
    $first->assertCreated();

    $vatDuplicate = $this->withToken($this->token)->postJson(
        '/v1/customers',
        domainCustomerPayload([
            'name' => 'Andere Firma',
            'vat_id' => 'de123456789',
            'billing_address' => ['street' => 'Nebenweg', 'house_number' => '8'],
        ]),
    );
    $masterDataDuplicate = $this->withToken($this->token)->postJson(
        '/v1/customers',
        domainCustomerPayload([
            'vat_id' => null,
            'name' => '  muster   kunde gmbh ',
            'billing_address' => [
                'street' => ' hauptstraße ',
                'house_number' => '1',
                'city' => ' BERLIN ',
                'postal_code' => ' 10115 ',
                'country' => 'de',
            ],
        ]),
    );

    foreach ([$vatDuplicate, $masterDataDuplicate] as $response) {
        $response->assertConflict()->assertExactJson([
            'message' => 'A matching record already exists.',
            'code' => 'DUPLICATE_RESOURCE',
        ]);
    }
    expect(Customer::query()->count())->toBe(1);
});

test('customer uniqueness is Tenant-local and ignores empty VAT IDs', function (): void {
    $this->withToken($this->token)->postJson('/v1/customers', domainCustomerPayload(['vat_id' => '   ']))->assertCreated();
    $this->postJson('/v1/customers', domainCustomerPayload(['vat_id' => '', 'name' => 'Another Customer']))->assertCreated();

    $second = Tenant::factory()->create();
    $actor = User::factory()->create();
    createTenantTestMembership($second, $actor, ['customers.create']);
    Auth::forgetGuards();
    $this->withToken(issueTenantTestToken($actor))->postJson('/v1/customers', domainCustomerPayload(['vat_id' => '']))->assertCreated();
});

test('customer billing addresses preserve the house number and distinguish different houses', function (): void {
    $payload = domainCustomerPayload([
        'vat_id' => null,
        'billing_address' => ['street' => 'Hauptstraße', 'house_number' => '12a'],
    ]);
    $created = $this->withToken($this->token)->postJson('/v1/customers', $payload)
        ->assertCreated()
        ->assertJsonPath('data.billing_address.street', 'Hauptstraße')
        ->assertJsonPath('data.billing_address.house_number', '12a');

    $payload['billing_address']['house_number'] = '14';
    $this->withToken($this->token)->postJson('/v1/customers', $payload)
        ->assertCreated();

    $payload['billing_address']['house_number'] = ' 12 A ';
    $this->withToken($this->token)->postJson('/v1/customers', $payload)
        ->assertConflict();

    $customerId = $created->json('data.id');
    $payload['billing_address']['house_number'] = '12b';
    $this->withToken($this->token)->patchJson("/v1/customers/{$customerId}", [
        'billing_address' => $payload['billing_address'],
    ])->assertOk()->assertJsonPath('data.billing_address.house_number', '12b');
});

test('customer update cannot collide by either normalized identity', function (): void {
    Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Bestandskunde GmbH',
        'vat_id' => 'DE999888777',
        'billing_address' => [
            'street' => 'Bestandsweg',
            'house_number' => '4',
            'city' => 'Hamburg',
            'postal_code' => '20095',
            'country' => 'DE',
        ],
    ]);
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $vatResponse = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
        'vat_id' => 'de 999-888-777',
    ]);
    $nameAddressResponse = $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
        'name' => ' bestandskunde   gmbh ',
        'billing_address' => [
            'street' => 'bestandsweg',
            'house_number' => '4',
            'city' => 'hamburg',
            'postal_code' => '20095',
            'country' => 'de',
        ],
    ]);

    foreach ([$vatResponse, $nameAddressResponse] as $response) {
        $response->assertConflict()->assertExactJson([
            'message' => 'A matching record already exists.',
            'code' => 'DUPLICATE_RESOURCE',
        ]);
    }
});

test('customer CRUD embeds customer establishments and returns an empty collection when none exist', function (): void {
    $created = $this->withToken($this->token)->postJson(
        '/v1/customers',
        domainCustomerPayload(),
    );

    $created->assertCreated()
        ->assertJsonPath('data.customer_establishments', []);

    $customer = Customer::query()->findOrFail($created->json('data.id'));
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
        'contact_name_plain' => 'Lokaler Kontakt',
    ]);

    $this->withToken($this->token)->getJson('/v1/customers')
        ->assertOk()
        ->assertJsonPath('data.0.customer_establishments.0.id', $link->id);
    $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}")
        ->assertOk()
        ->assertJsonPath('data.customer_establishments.0.id', $link->id);
    $this->withToken($this->token)->patchJson("/v1/customers/{$customer->id}", [
        'name' => 'Aktualisierter Kunde GmbH',
    ])->assertOk()
        ->assertJsonPath('data.customer_establishments.0.id', $link->id);
});

test('customer establishment CRUD exposes local contacts through customer and dedicated resources', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $created = $this->withToken($this->token)->postJson('/v1/customer-establishments', [
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
        'contact_name' => 'Lokaler Kontakt',
        'phone' => '+49 30 123456',
        'email' => 'local@example.com',
        'comments' => 'Nur für diese Betriebsstätte',
    ]);

    $created->assertCreated()
        ->assertJsonMissingPath('data.organizational_unit_id')
        ->assertJsonPath('data.customer_id', $customer->id)
        ->assertJsonPath('data.establishment_id', $this->establishment->id)
        ->assertJsonPath('data.contact_name', 'Lokaler Kontakt');

    $storedLink = CustomerEstablishment::query()->findOrFail($created->json('data.id'));
    foreach (['contact_name_enc', 'phone_enc', 'email_enc', 'comments_enc'] as $encryptedField) {
        expect($storedLink->getRawOriginal($encryptedField))->not->toContain('Lokaler Kontakt')
            ->not->toContain('local@example.com');
    }

    $linkId = $created->json('data.id');
    $this->withToken($this->token)
        ->patchJson("/v1/customer-establishments/{$linkId}", ['contact_name' => 'Neuer Kontakt'])
        ->assertOk()
        ->assertJsonPath('data.contact_name', 'Neuer Kontakt');

    $this->withToken($this->token)->getJson('/v1/customers')
        ->assertOk()
        ->assertJsonPath('data.0.customer_establishments.0.id', $linkId)
        ->assertJsonMissingPath('data.0.organizational_unit_id');
    $this->withToken($this->token)->getJson("/v1/customers/{$customer->id}")
        ->assertOk()
        ->assertJsonPath('data.customer_establishments.0.id', $linkId)
        ->assertJsonMissingPath('data.organizational_unit_id');
    $this->withToken($this->token)->getJson("/v1/customer-establishments/{$linkId}")
        ->assertOk()
        ->assertJsonPath('data.email', 'local@example.com');

    $this->withToken($this->token)
        ->deleteJson("/v1/customer-establishments/{$linkId}")
        ->assertNoContent();
    expect(CustomerEstablishment::query()->find($linkId))->toBeNull();
});

test('customer-scoped readers need customers.update to update customer establishment links', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $assignedUser = User::factory()->create();
    $membership = createTenantTestMembership($this->tenant, $assignedUser, ['qualification.read']);
    grantTenantTestPermission($membership, 'customers.read', AccessScope::customer($customer->id));
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
        'contact_name_plain' => 'Original Contact',
    ]);

    $this->withToken(issueTenantTestToken($assignedUser))
        ->patchJson("/v1/customer-establishments/{$link->id}", ['contact_name' => 'Unauthorized Change'])
        ->assertForbidden();

    expect($link->refresh()->contact_name)->toBe('Original Contact');
});

test('customer-scoped readers need customers.update to delete customer establishment links', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $assignedUser = User::factory()->create();
    $membership = createTenantTestMembership($this->tenant, $assignedUser, ['qualification.read']);
    grantTenantTestPermission($membership, 'customers.read', AccessScope::customer($customer->id));
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
    ]);

    $this->withToken(issueTenantTestToken($assignedUser))
        ->deleteJson("/v1/customer-establishments/{$link->id}")
        ->assertForbidden();

    expect($link->fresh()?->trashed())->toBeFalse();
});

test('customer establishment mutations fail closed for another tenant', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);
    $otherEstablishment = createTestEstablishment($otherTenant);
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $otherTenant->id,
        'customer_id' => $otherCustomer->id,
        'establishment_id' => $otherEstablishment->id,
        'contact_name_plain' => 'Other Tenant Contact',
    ]);

    $this->withToken($this->token)
        ->patchJson("/v1/customer-establishments/{$link->id}", ['contact_name' => 'Unauthorized Change'])
        ->assertNotFound();
    $this->withToken($this->token)
        ->deleteJson("/v1/customer-establishments/{$link->id}")
        ->assertNotFound();

    expect($link->refresh()->contact_name)->toBe('Other Tenant Contact')
        ->and($link->fresh()?->trashed())->toBeFalse();
});

test('duplicate customer establishment pair uses the neutral conflict response', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $payload = [
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
    ];

    $this->withToken($this->token)->postJson('/v1/customer-establishments', $payload)->assertCreated();
    $this->withToken($this->token)->postJson('/v1/customer-establishments', $payload)
        ->assertConflict()
        ->assertExactJson([
            'message' => 'A matching record already exists.',
            'code' => 'DUPLICATE_RESOURCE',
        ]);
});

test('customer establishment deletion is blocked while sites reference the link', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
    ]);
    Site::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
    ]);

    $this->withToken($this->token)
        ->deleteJson("/v1/customer-establishments/{$link->id}")
        ->assertConflict();

    expect($link->fresh()?->trashed())->toBeFalse();
});

test('a deleted customer establishment can be recreated but cannot authorize a site while deleted', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
        'contact_name_plain' => 'Stale Contact',
        'phone_plain' => '+49 30 000000',
        'email_plain' => 'stale@example.com',
        'comments_plain' => 'Stale comments',
    ]);
    $link->delete();

    grantTenantTestPermission($this->membership, 'sites.create');
    $this->withToken($this->token)->postJson('/v1/sites', [
        'name' => 'Rejected Site',
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
        'type' => 'permanent',
        'address' => [
            'street' => 'Main Street',
            'house_number' => '1',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'country' => 'DE',
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['establishment_id']);

    $this->withToken($this->token)->postJson('/v1/customer-establishments', [
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
        'contact_name' => 'Restored Contact',
    ])->assertCreated();

    expect($link->fresh()?->trashed())->toBeFalse()
        ->and($link->fresh()?->contact_name)->toBe('Restored Contact')
        ->and($link->fresh()?->phone)->toBeNull()
        ->and($link->fresh()?->email)->toBeNull()
        ->and($link->fresh()?->comments)->toBeNull();
});

test('customer establishment rejects cross-Tenant links', function (): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
    $otherEstablishment = createTestEstablishment(Tenant::factory()->create());

    $this->withToken($this->token)->postJson('/v1/customer-establishments', [
        'customer_id' => $customer->id,
        'establishment_id' => $otherEstablishment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['establishment_id']);
});

test('customer establishment rejects inactive customer domains', function (string $inactiveModel): void {
    $customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    match ($inactiveModel) {
        'customer' => $customer->update(['is_active' => false]),
        'closed establishment' => app(EstablishmentService::class)->close($this->tenant->id, $this->establishment->id),
    };

    $this->withToken($this->token)->postJson('/v1/customer-establishments', [
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['establishment_id']);

    $this->assertDatabaseMissing('customer_establishments', [
        'customer_id' => $customer->id,
        'establishment_id' => $this->establishment->id,
    ]);
})->with(['customer', 'closed establishment']);
