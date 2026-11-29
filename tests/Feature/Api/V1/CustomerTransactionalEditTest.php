<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Customer;
use App\Models\CustomerAssignment;
use App\Models\CustomerEstablishment;
use App\Models\Establishment;
use App\Models\LegalEntity;
use App\Models\OrganizationalUnit;
use App\Models\Site;
use App\Models\SiteAssignment;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Models\UserInternalOrganizationalScope;
use App\Support\CustomerRepresentationETag;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);
    Artisan::call('db:seed', ['--class' => 'RolesAndPermissionsSeeder']);

    $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->token = $this->user->createToken('transactional-edit-test')->plainTextToken;
    givePermissionWithTenant($this->user, $this->tenant->id, 'customers.read');
    givePermissionWithTenant($this->user, $this->tenant->id, 'customers.update');

    $this->legalEntity = LegalEntity::factory()
        ->forTenant((string) $this->tenant->id)
        ->create();
    $this->customer = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'name' => 'Original Customer',
    ]);
    $this->establishments = Establishment::factory()->count(3)->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
    ]);
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

/** @return array{customer: array<string, mixed>, customer_establishments: list<array<string, mixed>>} */
function transactionalCustomerPayload(
    Customer $customer,
    array $customerChanges = [],
    array $establishments = [],
): array {
    return [
        'customer' => $customerChanges,
        'customer_establishments' => $establishments,
    ];
}

function customerEtag(object $test, Customer $customer, ?string $token = null): string
{
    $response = $test->withToken($token ?? $test->token)
        ->getJson("/v1/customers/{$customer->id}")
        ->assertOk();

    $etag = $response->headers->get('ETag');
    expect($etag)->toBeString()->toMatch('/^"[^"]+"$/');

    return $etag;
}

function rawTransactionalPut(object $test, string $url, string $etag, string $content): Illuminate\Testing\TestResponse
{
    return $test->call('PUT', $url, [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer '.$test->token,
        'HTTP_IF_MATCH' => $etag,
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ], $content);
}

test('transactional customer edit requires authentication', function (): void {
    $this->putJson("/v1/customers/{$this->customer->id}/transactional-edit", [
        'customer' => [],
        'customer_establishments' => [],
    ])->assertUnauthorized();
});

test('ETag comparison reads one tenant key for the complete nested representation', function (): void {
    CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
        'phone_plain' => '+49 30 123456',
    ]);
    Site::factory()->count(5)->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
        'contact' => ['name' => 'Synthetic site contact'],
        'metadata' => ['instruction' => 'Synthetic site metadata'],
    ]);

    $tenantKeyReads = 0;
    DB::listen(static function (QueryExecuted $query) use (&$tenantKeyReads): void {
        if (str_contains($query->sql, 'from "tenant_keys"')) {
            $tenantKeyReads++;
        }
    });

    $this->withToken($this->token)->withHeader('If-Match', '"stale"')
        ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", transactionalCustomerPayload(
            $this->customer, ['name' => 'Must not persist'],
        ))->assertStatus(412);

    expect($tenantKeyReads)->toBe(1);
});

test('transactionally updates customer and replaces establishment membership with the closed projection', function (): void {
    $retained = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
        'contact_name_plain' => 'Preserved',
        'phone_plain' => 'old',
    ]);
    $removed = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[1]->id,
    ]);

    $response = $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", transactionalCustomerPayload(
            $this->customer,
            [
                'name' => 'Updated Customer',
                'billing_address' => [
                    'street' => 'Hauptstraße',
                    'house_number' => '12a',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                ],
            ],
            [
                [
                    'customer_id' => $this->customer->id,
                    'establishment_id' => $this->establishments[0]->id,
                    'phone' => null,
                ],
                [
                    'customer_id' => $this->customer->id,
                    'establishment_id' => $this->establishments[2]->id,
                    'email' => 'new@example.com',
                ],
            ],
        ));

    $response->assertOk()
        ->assertHeaderMissing('ETag')
        ->assertJsonPath('data.name', 'Updated Customer')
        ->assertJsonPath('data.billing_address.street', 'Hauptstraße')
        ->assertJsonPath('data.billing_address.house_number', '12a')
        ->assertJsonPath('data.customer_establishments.0.contact_name', 'Preserved')
        ->assertJsonPath('data.customer_establishments.0.phone', null)
        ->assertJsonMissingPath('data.sites')
        ->assertJsonMissingPath('data.assignments')
        ->assertJsonMissingPath('data.sites_count');

    expect($retained->refresh()->contact_name)->toBe('Preserved')
        ->and($retained->phone)->toBeNull()
        ->and($removed->fresh()?->trashed())->toBeTrue();

    $created = CustomerEstablishment::query()
        ->where('customer_id', $this->customer->id)
        ->where('establishment_id', $this->establishments[2]->id)
        ->firstOrFail();
    expect($created->contact_name)->toBeNull()
        ->and($created->email)->toBe('new@example.com');
});

test('operation authorization precedes customer lookup and is closed', function (): void {
    $unauthorized = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $token = $unauthorized->createToken('unauthorized')->plainTextToken;
    $missing = fake()->uuid();
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);

    foreach ([$this->customer->id, $missing, $otherCustomer->id] as $customerId) {
        $this->withToken($token)
            ->withHeader('If-Match', '"anything"')
            ->putJson("/v1/customers/{$customerId}/transactional-edit", transactionalCustomerPayload($this->customer))
            ->assertForbidden()
            ->assertExactJson([
                'message' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ]);
    }

    $scope = OrganizationalUnit::factory()->create(['tenant_id' => $this->tenant->id]);
    UserInternalOrganizationalScope::create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $this->user->id,
        'organizational_unit_id' => $scope->id,
        'access_level' => 'manage',
    ]);

    $this->withToken($this->token)
        ->withHeader('If-Match', '"anything"')
        ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", transactionalCustomerPayload($this->customer))
        ->assertForbidden()
        ->assertExactJson([
            'message' => 'Insufficient permissions',
            'code' => 'FORBIDDEN',
        ]);
});

test('authorized missing and tenant-inaccessible customers share the closed response', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);

    foreach ([fake()->uuid(), $otherCustomer->id] as $customerId) {
        $this->withToken($this->token)
            ->withHeader('If-Match', '"anything"')
            ->putJson("/v1/customers/{$customerId}/transactional-edit", transactionalCustomerPayload(
                $this->customer,
                ['name' => 'Ignored'],
            ))
            ->assertNotFound()
            ->assertExactJson([
                'message' => 'Resource not found',
                'code' => 'NOT_FOUND',
            ]);
    }
});

test('rejects structural, unknown-property, duplicate, and path-identity failures neutrally', function (): void {
    $etag = customerEtag($this, $this->customer);
    $url = "/v1/customers/{$this->customer->id}/transactional-edit";

    $this->withToken($this->token)->withHeader('If-Match', $etag)
        ->putJson($url, [
            'customer' => ['name' => 'Valid'],
            'customer_establishments' => [],
            'internal_flag' => true,
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'The request body is invalid.');

    $this->withToken($this->token)->withHeader('If-Match', $etag)
        ->putJson($url, [
            'customer' => ['unknown' => 'secret'],
            'customer_establishments' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.customer.0', 'The customer payload is invalid.')
        ->assertJsonMissingPath('errors.unknown');

    $this->withToken($this->token)->withHeader('If-Match', $etag)
        ->putJson($url, [
            'customer' => [
                'billing_address' => [
                    'street' => 'Hauptstrasse',
                    'house_number' => '1',
                    'city' => 'Berlin',
                    'postal_code' => '10115',
                    'country' => 'DE',
                    'internal_account_id' => 'must-not-be-accepted',
                ],
            ],
            'customer_establishments' => [],
        ])
        ->assertUnprocessable()
        ->assertJsonPath('errors.customer.0', 'The customer payload is invalid.')
        ->assertJsonMissingPath('errors.internal_account_id');

    $this->withToken($this->token)->withHeader('If-Match', $etag)
        ->putJson($url, transactionalCustomerPayload(
            $this->customer,
            ['name' => 'Valid'],
            [
                [
                    'customer_id' => $this->customer->id,
                    'establishment_id' => $this->establishments[0]->id,
                    'contact_name' => 'First',
                ],
                [
                    'customer_id' => $this->customer->id,
                    'establishment_id' => $this->establishments[0]->id,
                    'contact_name' => 'Different',
                ],
            ],
        ))
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.customer_establishments.0',
            'Each establishment may be assigned at most once.',
        );

    $identityResponse = $this->withToken($this->token)->withHeader('If-Match', $etag)
        ->putJson($url, transactionalCustomerPayload(
            $this->customer,
            ['name' => 'Valid'],
            [[
                'customer_id' => fake()->uuid(),
                'establishment_id' => $this->establishments[0]->id,
            ]],
        ))
        ->assertUnprocessable();

    expect($identityResponse->json('errors')['customer_establishments.0.customer_id'])
        ->toBe(['The selected customer is invalid.']);
});

test('rejects invalid assignment collections without global locks or mutation', function (string $invalid): void {
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[1]->id,
    ]);
    $before = $this->customer->refresh()->getRawOriginal();
    $linkBefore = $link->refresh()->getRawOriginal();
    $etag = customerEtag($this, $this->customer);
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    $assignment = [
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ];

    $assignments = match ($invalid) {
        '101 duplicates' => array_fill(0, 101, $assignment),
        'invalid UUID' => [array_replace($assignment, ['establishment_id' => 'invalid'])],
        'non-object item' => [null],
        'unknown property' => [array_replace($assignment, ['unexpected' => true])],
        'non-array collection' => null,
    };

    $this->withToken($this->token)
        ->withHeader('If-Match', $etag)
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            ['customer' => ['name' => 'Must not persist'], 'customer_establishments' => $assignments],
        )
        ->assertUnprocessable();

    expect(collect($queries)->contains(
        fn (string $query): bool => str_contains(strtolower($query), 'lock table'),
    ))->toBeFalse()
        ->and($this->customer->refresh()->getRawOriginal())->toBe($before)
        ->and($link->refresh()->getRawOriginal())->toBe($linkBefore)
        ->and(CustomerEstablishment::query()->where('customer_id', $this->customer->id)->count())->toBe(1);
})->with(['101 duplicates', 'invalid UUID', 'non-object item', 'unknown property', 'non-array collection']);

test('invalid content preserves authentication tenant and precondition priorities without global locks', function (): void {
    $otherTenant = Tenant::factory()->create();
    $otherCustomer = Customer::factory()->create(['tenant_id' => $otherTenant->id]);
    $unauthorized = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $unauthorizedToken = $unauthorized->createToken('forbidden-edit')->plainTextToken;
    $etag = customerEtag($this, $this->customer);
    $before = $this->customer->refresh()->getRawOriginal();
    $otherBefore = $otherCustomer->refresh()->getRawOriginal();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    foreach ([
        [null, $this->customer->id, $etag, 401],
        [$unauthorizedToken, $this->customer->id, $etag, 403],
        [$this->token, $otherCustomer->id, $etag, 404],
        [$this->token, fake()->uuid(), $etag, 404],
        [$this->token, $this->customer->id, null, 400],
        [$this->token, $this->customer->id, 'W/"weak"', 400],
        [$this->token, $this->customer->id, '"stale"', 412],
        [$this->token, $this->customer->id, $etag, 422],
    ] as [$token, $id, $validator, $status]) {
        $this->app['auth']->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $token === null ? $this->withoutToken() : $this->withToken($token);
        $validator === null ? $this->withoutHeader('If-Match') : $this->withHeader('If-Match', $validator);
        $this->putJson("/v1/customers/{$id}/transactional-edit", [
            'customer' => ['name' => 'Must not persist'],
            'customer_establishments' => [[
                'customer_id' => $this->customer->id,
                'establishment_id' => 'invalid',
            ]],
        ])->assertStatus($status);
    }

    expect(collect($queries)->contains(
        fn (string $query): bool => str_contains(strtolower($query), 'lock table'),
    ))->toBeFalse()
        ->and($this->customer->refresh()->getRawOriginal())->toBe($before)
        ->and($otherCustomer->refresh()->getRawOriginal())->toBe($otherBefore);
});

test('accepts complete valid collections without inventing a 100-link product limit', function (int $count): void {
    $establishments = Establishment::factory()->count($count)->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
    ]);
    $assignments = $establishments->map(fn (Establishment $establishment): array => [
        'customer_id' => $this->customer->id,
        'establishment_id' => $establishment->id,
    ])->all();

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson("/v1/customers/{$this->customer->id}/transactional-edit", transactionalCustomerPayload(
            $this->customer,
            ['name' => 'Complete membership'],
            $assignments,
        ))
        ->assertOk()
        ->assertJsonCount($count, 'data.customer_establishments');

    expect(CustomerEstablishment::query()->where('customer_id', $this->customer->id)->count())->toBe($count);
})->with([100, 101]);

test('bounds validation by the published request byte budget before global locks', function (): void {
    $etag = customerEtag($this, $this->customer);
    $before = $this->customer->refresh()->getRawOriginal();
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });
    $content = json_encode([
        'customer' => ['name' => str_repeat('x', 12 * 1024 * 1024)],
        'customer_establishments' => [],
    ], JSON_THROW_ON_ERROR);

    rawTransactionalPut($this, "/v1/customers/{$this->customer->id}/transactional-edit", $etag, $content)
        ->assertUnprocessable()
        ->assertJsonPath('errors.request.0', 'The request body is invalid.');

    expect(collect($queries)->contains(
        fn (string $query): bool => str_contains(strtolower($query), 'lock table'),
    ))->toBeFalse()
        ->and($this->customer->refresh()->getRawOriginal())->toBe($before)
        ->and(CustomerEstablishment::query()->where('customer_id', $this->customer->id)->exists())->toBeFalse();
});

test('rejects every ineligible desired establishment without disclosing why', function (): void {
    $otherLegalEntity = LegalEntity::factory()
        ->forTenant((string) $this->tenant->id)
        ->create();
    $wrongLegalEntity = Establishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $otherLegalEntity->id,
    ]);
    $inactive = Establishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'is_active' => false,
    ]);
    $deleted = Establishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
    ]);
    $deleted->delete();
    $otherTenant = Tenant::factory()->create();
    $otherEstablishment = Establishment::factory()->forTenant($otherTenant->id)->create();

    foreach ([fake()->uuid(), $wrongLegalEntity->id, $inactive->id, $deleted->id, $otherEstablishment->id] as $id) {
        $response = $this->withToken($this->token)
            ->withHeader('If-Match', customerEtag($this, $this->customer))
            ->putJson(
                "/v1/customers/{$this->customer->id}/transactional-edit",
                transactionalCustomerPayload(
                    $this->customer,
                    ['name' => 'Valid'],
                    [[
                        'customer_id' => $this->customer->id,
                        'establishment_id' => $id,
                    ]],
                ),
            )
            ->assertUnprocessable();

        expect($response->json('errors')['customer_establishments.0.establishment_id'])
            ->toBe(['The selected establishment is invalid.']);
    }
});

test('treats UUID identities canonically and rejects case-variant duplicate establishments', function (): void {
    $uppercaseCustomerId = strtoupper($this->customer->id);
    $uppercaseLegalEntityId = strtoupper($this->legalEntity->id);
    $uppercaseEstablishmentId = strtoupper($this->establishments[0]->id);

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload(
                $this->customer,
                ['legal_entity_id' => $uppercaseLegalEntityId],
                [[
                    'customer_id' => $uppercaseCustomerId,
                    'establishment_id' => $uppercaseEstablishmentId,
                ]],
            ),
        )
        ->assertOk();

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload(
                $this->customer,
                ['name' => 'Original Customer'],
                [
                    [
                        'customer_id' => $this->customer->id,
                        'establishment_id' => $this->establishments[0]->id,
                    ],
                    [
                        'customer_id' => $uppercaseCustomerId,
                        'establishment_id' => $uppercaseEstablishmentId,
                    ],
                ],
            ),
        )
        ->assertUnprocessable()
        ->assertJsonPath(
            'errors.customer_establishments.0',
            'Each establishment may be assigned at most once.',
        );
});

test('requires a billing address object with every required member', function (): void {
    $url = "/v1/customers/{$this->customer->id}/transactional-edit";
    $etag = customerEtag($this, $this->customer);

    $this->withToken($this->token)
        ->withHeader('If-Match', $etag)
        ->putJson($url, transactionalCustomerPayload(
            $this->customer,
            ['billing_address' => []],
        ))
        ->assertUnprocessable()
        ->assertJsonPath('errors.customer.0', 'The customer payload is invalid.');

    $emptyAddressResponse = rawTransactionalPut(
        $this,
        $url,
        $etag,
        json_encode([
            'customer' => ['billing_address' => (object) []],
            'customer_establishments' => [],
        ], JSON_THROW_ON_ERROR),
    )
        ->assertUnprocessable();
    expect($emptyAddressResponse->json('errors')['customer.billing_address.street'][0])
        ->toBe('The customer field is invalid.');
});

test('rejects a whitespace-only customer name through Laravel request normalization', function (): void {
    $response = $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload($this->customer, ['name' => '   ']),
        )
        ->assertUnprocessable();

    expect($response->json('errors')['customer.name'][0])->toBe('The customer field is invalid.')
        ->and($this->customer->refresh()->name)->toBe('Original Customer');
});

test('persists Laravel-normalized padded customer input', function (): void {
    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload($this->customer, ['name' => '  Padded Customer  ']),
        )
        ->assertOk()
        ->assertJsonPath('data.name', 'Padded Customer');

    expect($this->customer->refresh()->name)->toBe('Padded Customer');
});

test('applies If-Match before request validation and dependency conflicts', function (): void {
    CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);
    Site::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);
    $newLegalEntity = LegalEntity::factory()->forTenant((string) $this->tenant->id)->create();
    $stale = customerEtag($this, $this->customer);
    $this->customer->update(['name' => 'Concurrent Change']);
    $url = "/v1/customers/{$this->customer->id}/transactional-edit";

    foreach ([
        '{"customer":',
        json_encode(transactionalCustomerPayload(
            $this->customer,
            ['name' => null, 'legal_entity_id' => $newLegalEntity->id],
        ), JSON_THROW_ON_ERROR),
        json_encode(transactionalCustomerPayload(
            $this->customer,
            ['name' => 'Valid', 'legal_entity_id' => $newLegalEntity->id],
        ), JSON_THROW_ON_ERROR),
    ] as $content) {
        rawTransactionalPut($this, $url, $stale, $content)
            ->assertStatus(412)
            ->assertExactJson([
                'message' => 'The customer edit snapshot is stale.',
                'code' => 'CUSTOMER_EDIT_STALE',
            ]);
    }

    rawTransactionalPut($this, $url, 'W/"weak"', '{"customer":')
        ->assertBadRequest()
        ->assertExactJson([
            'message' => 'Invalid request parameters',
            'code' => 'BAD_REQUEST',
        ]);

    $current = customerEtag($this, $this->customer);
    rawTransactionalPut($this, $url, $current, '{"customer":')
        ->assertBadRequest()
        ->assertExactJson([
            'message' => 'Invalid request parameters',
            'code' => 'BAD_REQUEST',
        ]);

    $this->withToken($this->token)->withHeader('If-Match', $current)
        ->putJson($url, transactionalCustomerPayload(
            $this->customer,
            ['name' => null, 'legal_entity_id' => $newLegalEntity->id],
        ))
        ->assertUnprocessable();

    $this->withToken($this->token)->withHeader('If-Match', $current)
        ->putJson($url, transactionalCustomerPayload(
            $this->customer,
            ['name' => 'Valid', 'legal_entity_id' => $newLegalEntity->id],
        ))
        ->assertConflict()
        ->assertExactJson([
            'message' => 'The customer edit conflicts with the current resource state.',
            'code' => 'CUSTOMER_EDIT_CONFLICT',
        ]);
});

test('blocks omission of a site-dependent relationship and rolls back customer changes', function (): void {
    CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);
    Site::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload($this->customer, ['name' => 'Must Roll Back']),
        )
        ->assertConflict();

    expect($this->customer->refresh()->name)->toBe('Original Customer');
});

test('changes Legal Entity with zero Sites and replaces incompatible establishment links', function (): void {
    $oldLink = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);
    $newLegalEntity = LegalEntity::factory()
        ->forTenant((string) $this->tenant->id)
        ->create();
    $newEstablishment = Establishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $newLegalEntity->id,
    ]);

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload(
                $this->customer,
                ['legal_entity_id' => $newLegalEntity->id],
                [[
                    'customer_id' => $this->customer->id,
                    'establishment_id' => $newEstablishment->id,
                ]],
            ),
        )
        ->assertOk()
        ->assertJsonPath('data.legal_entity_id', $newLegalEntity->id)
        ->assertJsonPath('data.customer_establishments.0.establishment_id', $newEstablishment->id);

    expect($this->customer->refresh()->legal_entity_id)->toBe($newLegalEntity->id)
        ->and(CustomerEstablishment::withTrashed()->find($oldLink->id))->toBeNull();
});

test('inactive customer state cannot create or restore an establishment relationship', function (
    bool $alreadyInactive,
    bool $restore,
): void {
    if ($alreadyInactive) {
        $this->customer->update(['is_active' => false]);
    }

    $existing = null;
    if ($restore) {
        $existing = CustomerEstablishment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'legal_entity_id' => $this->legalEntity->id,
            'customer_id' => $this->customer->id,
            'establishment_id' => $this->establishments[0]->id,
        ]);
        $existing->delete();
    }

    $response = $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload(
                $this->customer,
                [
                    'name' => 'Must Roll Back',
                    ...($alreadyInactive ? [] : ['is_active' => false]),
                ],
                [[
                    'customer_id' => $this->customer->id,
                    'establishment_id' => $this->establishments[0]->id,
                ]],
            ),
        )
        ->assertUnprocessable();

    expect($response->json('errors')['customer_establishments.0.establishment_id'][0])
        ->toBe('The selected establishment is invalid.')
        ->and($this->customer->refresh()->name)->toBe('Original Customer')
        ->and($this->customer->is_active)->toBe(! $alreadyInactive);

    $persisted = CustomerEstablishment::withTrashed()
        ->where('customer_id', $this->customer->id)
        ->where('establishment_id', $this->establishments[0]->id)
        ->first();
    if ($restore) {
        expect($persisted?->id)->toBe($existing?->id)
            ->and($persisted?->trashed())->toBeTrue();
    } else {
        expect($persisted)->toBeNull();
    }
})->with([
    'already inactive, new relationship' => [true, false],
    'already inactive, restored relationship' => [true, true],
    'resulting inactive, new relationship' => [false, false],
    'resulting inactive, restored relationship' => [false, true],
]);

test('strong GET validator is stable and covers every emitted aggregate relationship family', function (): void {
    $etag = customerEtag($this, $this->customer);
    expect(customerEtag($this, $this->customer))->toBe($etag);

    $this->customer->update(['name' => 'Changed']);
    $afterCustomer = customerEtag($this, $this->customer);

    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);
    $afterLink = customerEtag($this, $this->customer);

    Site::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $link->establishment_id,
    ]);
    $afterSite = customerEtag($this, $this->customer);

    $assignedUser = User::factory()->create(['tenant_id' => $this->tenant->id]);
    $assignment = $this->customer->assignments()->create([
        'tenant_id' => $this->tenant->id,
        'user_id' => $assignedUser->id,
        'role' => 'Contact',
    ]);
    $afterAssignment = customerEtag($this, $this->customer);

    $assignedUser->update(['name' => 'Representation changed']);
    $afterUser = customerEtag($this, $this->customer);

    expect([$etag, $afterCustomer, $afterLink, $afterSite, $afterAssignment, $afterUser])
        ->each->toMatch('/^"[^"]+"$/')
        ->and(array_unique([$etag, $afterCustomer, $afterLink, $afterSite, $afterAssignment, $afterUser]))
        ->toHaveCount(6)
        ->and($assignment->exists)->toBeTrue();
});

test('strong GET validator hashes the exact emitted body and is omitted for filtered readers', function (): void {
    $assignedUser = User::factory()->create(['tenant_id' => $this->tenant->id]);
    CustomerAssignment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'customer_id' => $this->customer->id,
        'user_id' => $assignedUser->id,
    ]);
    $site = Site::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
        'access_instructions' => 'Gate-dependent instructions',
        'notes' => 'Gate-dependent notes',
    ]);
    SiteAssignment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'site_id' => $site->id,
        'user_id' => $assignedUser->id,
    ]);
    $siteUpdateChecks = 0;
    Gate::before(static function (User $user, string $ability) use (&$siteUpdateChecks): ?bool {
        if ($ability !== 'update') {
            return null;
        }

        $allowed = $siteUpdateChecks % 2 === 0;
        $siteUpdateChecks++;

        return $allowed;
    });

    $response = $this->withToken($this->token)
        ->getJson("/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->assertJsonPath('data.assignments.0.user.email', $assignedUser->emailForDisplay())
        ->assertJsonMissingPath('data.sites.0.assignments');

    expect($response->headers->get('ETag'))
        ->toBe(CustomerRepresentationETag::strong($response->json()))
        ->and($siteUpdateChecks)->toBe(1);

    expect($assignedUser->can('customers.read'))->toBeFalse();
    $this->withoutHeader('Authorization')
        ->actingAs($assignedUser, 'sanctum')
        ->getJson("/v1/customers/{$this->customer->id}")
        ->assertOk()
        ->assertHeaderMissing('ETag');
});

test('stale retry needs a fresh GET and successful PUT emits no successor validator', function (): void {
    $url = "/v1/customers/{$this->customer->id}/transactional-edit";
    $firstEtag = customerEtag($this, $this->customer);
    $payload = transactionalCustomerPayload($this->customer, ['name' => 'First Edit']);

    $this->withToken($this->token)
        ->withHeader('If-Match', $firstEtag)
        ->putJson($url, $payload)
        ->assertOk()
        ->assertHeaderMissing('ETag');

    $this->withToken($this->token)
        ->withHeader('If-Match', $firstEtag)
        ->putJson($url, transactionalCustomerPayload($this->customer, ['name' => 'Stale Edit']))
        ->assertStatus(412);

    $freshEtag = customerEtag($this, $this->customer);
    expect($freshEtag)->not->toBe($firstEtag);

    $this->withToken($this->token)
        ->withHeader('If-Match', $freshEtag)
        ->putJson($url, transactionalCustomerPayload($this->customer, ['name' => 'Retry Edit']))
        ->assertOk()
        ->assertJsonPath('data.name', 'Retry Edit');
});

test('wall clock progression after the initial comparison does not stale the edit', function (): void {
    $initialTime = Carbon::parse('2026-09-13 23:59:59 UTC');
    Carbon::setTestNow($initialTime);

    try {
        $assignment = CustomerAssignment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'customer_id' => $this->customer->id,
            'valid_until' => $initialTime->toDateString(),
        ]);
        $etag = customerEtag($this, $this->customer);
        $clockAdvanced = false;

        DB::listen(function (QueryExecuted $query) use (&$clockAdvanced, $initialTime): void {
            if (! $clockAdvanced
                && str_contains($query->sql, 'customer_establishments')
                && str_contains(strtolower($query->sql), 'for update')) {
                Carbon::setTestNow($initialTime->copy()->addDay());
                $clockAdvanced = true;
            }
        });

        $this->withToken($this->token)
            ->withHeader('If-Match', $etag)
            ->putJson(
                "/v1/customers/{$this->customer->id}/transactional-edit",
                transactionalCustomerPayload($this->customer, ['name' => 'Clock-safe edit']),
            )
            ->assertOk()
            ->assertJsonPath('data.name', 'Clock-safe edit');

        expect($clockAdvanced)->toBeTrue()
            ->and($assignment->fresh()?->is_active)->toBeFalse()
            ->and($this->customer->refresh()->name)->toBe('Clock-safe edit');
    } finally {
        Carbon::setTestNow();
    }
});

test('customer write failure rolls back relationship reconciliation', function (): void {
    $link = CustomerEstablishment::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'customer_id' => $this->customer->id,
        'establishment_id' => $this->establishments[0]->id,
    ]);
    $duplicate = Customer::factory()->create([
        'tenant_id' => $this->tenant->id,
        'legal_entity_id' => $this->legalEntity->id,
        'name' => 'Duplicate GmbH',
        'billing_address' => [
            'street' => 'Same',
            'house_number' => '1',
            'city' => 'Berlin',
            'postal_code' => '10115',
            'country' => 'DE',
        ],
    ]);

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload($this->customer, [
                'name' => $duplicate->name,
                'billing_address' => $duplicate->billing_address,
            ]),
        )
        ->assertConflict();

    expect($link->fresh()?->trashed())->toBeFalse()
        ->and($this->customer->refresh()->name)->toBe('Original Customer');
});

test('relationship write failure rolls back customer master data', function (): void {
    $targetId = $this->establishments[0]->id;
    DB::unprepared(<<<SQL
        CREATE FUNCTION reject_transactional_relationship_test()
        RETURNS trigger
        LANGUAGE plpgsql
        AS \$\$
        BEGIN
            IF NEW.establishment_id = '{$targetId}'::uuid THEN
                RAISE EXCEPTION 'injected relationship failure';
            END IF;
            RETURN NEW;
        END
        \$\$;
        CREATE TRIGGER reject_transactional_relationship_test
        BEFORE INSERT ON customer_establishments
        FOR EACH ROW EXECUTE FUNCTION reject_transactional_relationship_test();
        SQL);

    try {
        $this->withoutExceptionHandling();

        expect(fn () => $this->withToken($this->token)
            ->withHeader('If-Match', customerEtag($this, $this->customer))
            ->putJson(
                "/v1/customers/{$this->customer->id}/transactional-edit",
                transactionalCustomerPayload(
                    $this->customer,
                    ['name' => 'Must Roll Back'],
                    [[
                        'customer_id' => $this->customer->id,
                        'establishment_id' => $targetId,
                    ]],
                ),
            ))->toThrow(Illuminate\Database\QueryException::class);
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS reject_transactional_relationship_test ON customer_establishments');
        DB::unprepared('DROP FUNCTION IF EXISTS reject_transactional_relationship_test()');
    }

    expect($this->customer->refresh()->name)->toBe('Original Customer')
        ->and(CustomerEstablishment::query()
            ->where('customer_id', $this->customer->id)
            ->exists())->toBeFalse();
});

test('reconciles an existing membership swap without partial or duplicate state', function (): void {
    foreach ($this->establishments->take(2) as $establishment) {
        CustomerEstablishment::factory()->create([
            'tenant_id' => $this->tenant->id,
            'legal_entity_id' => $this->legalEntity->id,
            'customer_id' => $this->customer->id,
            'establishment_id' => $establishment->id,
        ]);
    }

    $desired = [
        [
            'customer_id' => $this->customer->id,
            'establishment_id' => $this->establishments[1]->id,
            'contact_name' => 'Second',
        ],
        [
            'customer_id' => $this->customer->id,
            'establishment_id' => $this->establishments[2]->id,
            'contact_name' => 'Third',
        ],
    ];

    $this->withToken($this->token)
        ->withHeader('If-Match', customerEtag($this, $this->customer))
        ->putJson(
            "/v1/customers/{$this->customer->id}/transactional-edit",
            transactionalCustomerPayload($this->customer, ['name' => 'Swapped'], $desired),
        )
        ->assertOk();

    expect(CustomerEstablishment::query()
        ->where('customer_id', $this->customer->id)
        ->pluck('establishment_id')
        ->sort()
        ->values()
        ->all())->toBe(collect([$this->establishments[1]->id, $this->establishments[2]->id])
        ->sort()
        ->values()
        ->all());
});

test('authorization drift inside the aggregate transaction aborts and rolls back', function (): void {
    $permissionId = (int) DB::table('permissions')
        ->where('name', 'customers.update')
        ->value('id');
    $userId = $this->user->id;
    $tenantId = $this->tenant->id;

    DB::unprepared(<<<SQL
        CREATE FUNCTION revoke_transactional_permission_test()
        RETURNS trigger
        LANGUAGE plpgsql
        AS \$\$
        BEGIN
            DELETE FROM model_has_permissions
            WHERE permission_id = {$permissionId}
              AND model_type = 'App\\Models\\User'
              AND model_id = '{$userId}'
              AND tenant_id = {$tenantId};
            RETURN NEW;
        END
        \$\$;
        CREATE TRIGGER revoke_transactional_permission_test
        AFTER UPDATE ON customers
        FOR EACH ROW EXECUTE FUNCTION revoke_transactional_permission_test();
        SQL);

    try {
        $this->withToken($this->token)
            ->withHeader('If-Match', customerEtag($this, $this->customer))
            ->putJson(
                "/v1/customers/{$this->customer->id}/transactional-edit",
                transactionalCustomerPayload($this->customer, ['name' => 'Must Roll Back']),
            )
            ->assertForbidden()
            ->assertExactJson([
                'message' => 'Insufficient permissions',
                'code' => 'FORBIDDEN',
            ]);
    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS revoke_transactional_permission_test ON customers');
        DB::unprepared('DROP FUNCTION IF EXISTS revoke_transactional_permission_test()');
    }

    expect($this->customer->refresh()->name)->toBe('Original Customer')
        ->and($this->user->refresh()->can('customers.update'))->toBeTrue();
});
