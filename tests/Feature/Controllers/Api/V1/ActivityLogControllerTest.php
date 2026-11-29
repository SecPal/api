<?php

/*
 * SPDX-FileCopyrightText: 2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Http\Controllers\Api\V1\ActivityLogController;
use App\Http\Requests\Api\V1\IndexActivityLogRequest;
use App\Models\Activity;
use App\Models\Customer;
use App\Models\Organization\Site;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\TenantMembership;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Services\MembershipContext\CredentialMembershipService;
use App\Services\TenantMembershipService;
use App\Support\LikePattern;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\getJson;

/** @return array{tenant: Tenant, membership: TenantMembership, user: User} */
function createActivityLogContext(): array
{
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $user->id, null);
    grantTenantTestPermission($membership, 'access_assignments.read');

    return ['tenant' => $tenant, 'membership' => $membership, 'user' => $user];
}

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

describe('GET /v1/activity-logs', function () {
    test('returns 401 when not authenticated', function (): void {
        createActivityLogContext();

        $response = getJson('/v1/activity-logs');
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks activity_log.read permission', function (): void {
        ['user' => $user] = createActivityLogContext();

        $this->withToken(issueTenantTestToken($user));

        $response = getJson('/v1/activity-logs');
        $response->assertStatus(403);
    });

    test('returns empty list when user has permission but no accessible logs', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $response = getJson('/v1/activity-logs');

        $response->assertOk();
        expect($response->json('data'))->toBeArray();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('returns tenant activities to members with a Tenant-wide read grant', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'authentication',
            'description' => 'User logged in',
        ]);

        $response = getJson('/v1/activity-logs');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['log_name'])->toBe('authentication');
    });

    test('excludes global privileged-user activities without read_system permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $systemUser = User::factory()->create();

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'causer_type' => User::class,
            'causer_id' => $systemUser->id,
            'log_name' => 'authentication',
            'description' => 'Privileged global activity',
        ]);

        $response = getJson('/v1/activity-logs');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('keeps own global privileged-user activities visible without read_system permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'causer_type' => User::class,
            'causer_id' => $user->id,
            'log_name' => 'authentication',
            'description' => 'Own privileged global activity',
        ]);

        $response = getJson('/v1/activity-logs');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1)
            ->and($response->json('data.0.description'))->toBe('Own privileged global activity');
    });

    test('requires the separate system-read grant for system activities', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();
        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));
        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'causer_type' => User::class,
            'causer_id' => $user->id,
            'log_name' => 'system',
        ]);

        $this->getJson('/v1/activity-logs')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/v1/activity-logs/{$activity->id}")->assertNotFound();
        grantTenantTestPermission($membership, 'activity_log.read_system');
        $this->getJson('/v1/activity-logs')->assertOk()->assertJsonPath('data.0.id', (string) $activity->id);
        $this->getJson("/v1/activity-logs/{$activity->id}/verify")->assertOk();
    });

    test('filters by date range', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'Old activity',
            'created_at' => now()->subDays(10),
        ]);

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'Recent activity',
            'created_at' => now()->subDays(2),
        ]);

        $response = getJson('/v1/activity-logs?from_date='.now()->subDays(3)->toDateString());

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['description'])->toBe('Recent activity');
    });

    test('filters by log_name', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'authentication',
            'description' => 'User logged in',
        ]);

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'hr_access',
            'description' => 'HR data accessed',
        ]);

        $response = getJson('/v1/activity-logs?log_name=hr_access');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['log_name'])->toBe('hr_access');
    });

    test('searches in description', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'Employee contract updated',
        ]);

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'User logged out',
        ]);

        $response = getJson('/v1/activity-logs?search=contract');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['description'])->toContain('contract');
    });

    test('finds customer and site create delete history by searchable subject metadata', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $customer = Customer::factory()->create([
            'tenant_id' => $tenant->id,
            'customer_number' => 'KD-2026-1213',
            'name' => 'Observability Customer',
        ]);
        $site = Site::factory()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'site_number' => 'OBJ-2026-1213',
            'name' => 'Observability Site',
        ]);

        $site->delete();
        $customer->customerEstablishments()->sole()->delete();
        $customer->delete();

        $customerResponse = getJson('/v1/activity-logs?search=Observability%20Customer');
        $customerResponse->assertOk();
        expect($customerResponse->json('data'))->toHaveCount(2);
        expect(collect($customerResponse->json('data'))->pluck('description')->sort()->values()->all())
            ->toBe(['created', 'deleted']);
        expect(collect($customerResponse->json('data'))->pluck('properties.subject_name')->unique()->all())
            ->toBe(['Observability Customer']);

        $siteResponse = getJson('/v1/activity-logs?search=OBJ-2026-1213');
        $siteResponse->assertOk();
        expect($siteResponse->json('data'))->toHaveCount(2);
        expect(collect($siteResponse->json('data'))->pluck('description')->sort()->values()->all())
            ->toBe(['created', 'deleted']);
        expect(collect($siteResponse->json('data'))->pluck('properties.subject_identifier')->unique()->all())
            ->toBe(['OBJ-2026-1213']);
    });

    test('finds legacy customer and site history through attribute changes when subject metadata is absent', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'customer_changes',
            'description' => 'created',
            'attribute_changes' => [
                'attributes' => [
                    'name' => 'Legacy Customer',
                    'customer_number' => 'KD-2025-0042',
                ],
            ],
            'properties' => null,
        ]);

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'site_management',
            'description' => 'deleted',
            'attribute_changes' => [
                'old' => [
                    'name' => 'Legacy Site',
                    'site_number' => 'OBJ-2025-0042',
                ],
            ],
            'properties' => null,
        ]);

        $customerResponse = getJson('/v1/activity-logs?search=Legacy%20Customer');
        $customerResponse->assertOk();
        expect($customerResponse->json('data'))->toHaveCount(1)
            ->and($customerResponse->json('data.0.log_name'))->toBe('customer_changes');

        $siteResponse = getJson('/v1/activity-logs?search=OBJ-2025-0042');
        $siteResponse->assertOk();
        expect($siteResponse->json('data'))->toHaveCount(1)
            ->and($siteResponse->json('data.0.log_name'))->toBe('site_management');
    });

    test('treats backslash wildcard sequences in activity search input as literal text', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'Literal foo\%_bar marker',
        ]);

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'Literal fooXbar marker',
        ]);

        $response = getJson('/v1/activity-logs?search='.urlencode('foo\%_bar'));

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['description'])->toBe('Literal foo\%_bar marker');
    });

    test('escapes backslashes in search bindings with the shared like-pattern helper', function (): void {
        $controller = new class(app(CredentialMembershipService::class), app(ActivityPolicy::class)) extends ActivityLogController
        {
            public function applyFiltersForTest($query, IndexActivityLogRequest $request): void
            {
                $this->applyFilters($query, $request);
            }
        };

        $request = IndexActivityLogRequest::create('/v1/activity-logs', 'GET', [
            'search' => 'foo\%_bar',
        ]);

        $query = Activity::query();
        $controller->applyFiltersForTest($query, $request);

        expect($query->getBindings())->toContain('%'.LikePattern::escape('foo\%_bar').'%');
    });

    test('skips search predicates when the search input is empty', function (): void {
        $controller = new class(app(CredentialMembershipService::class), app(ActivityPolicy::class)) extends ActivityLogController
        {
            public function applyFiltersForTest($query, IndexActivityLogRequest $request): void
            {
                $this->applyFilters($query, $request);
            }
        };

        $request = IndexActivityLogRequest::create('/v1/activity-logs', 'GET', [
            'search' => '',
        ]);

        $query = Activity::query();
        $controller->applyFiltersForTest($query, $request);

        expect($query->toSql())->not->toContain('description ilike')
            ->and($query->getBindings())->toBe([]);
    });

    test('searches persisted subject metadata without jsonb casting', function (): void {
        $controller = new class(app(CredentialMembershipService::class), app(ActivityPolicy::class)) extends ActivityLogController
        {
            public function applyFiltersForTest($query, IndexActivityLogRequest $request): void
            {
                $this->applyFilters($query, $request);
            }
        };

        $request = IndexActivityLogRequest::create('/v1/activity-logs', 'GET', [
            'search' => 'metadata',
        ]);

        $query = Activity::query();
        $controller->applyFiltersForTest($query, $request);

        expect($query->toSql())->toContain("properties ->> 'subject_name'")
            ->and($query->toSql())->toContain("properties ->> 'subject_identifier'")
            ->and($query->toSql())->toContain("attribute_changes -> 'attributes' ->> 'name'")
            ->and($query->toSql())->toContain("attribute_changes -> 'old' ->> 'site_number'")
            ->and($query->toSql())->not->toContain('properties::jsonb');
    });

    test('respects pagination parameters', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->count(15)->create([
            'tenant_id' => $tenant->id,
        ]);

        $response = getJson('/v1/activity-logs?per_page=5');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(5);
        expect($response->json('meta.per_page'))->toBe(5);
        expect($response->json('meta.total'))->toBe(15);
    });

    test('enforces tenant isolation', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'description' => 'Own tenant activity',
        ]);

        $otherTenant = Tenant::factory()->create();
        Activity::factory()->create([
            'tenant_id' => $otherTenant->id,
            'description' => 'Other tenant activity',
        ]);

        $response = getJson('/v1/activity-logs');

        $response->assertOk();
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['description'])->toBe('Own tenant activity');
    });
});

describe('GET /v1/activity-logs/{activity}', function () {
    test('returns 401 when not authenticated', function (): void {
        ['tenant' => $tenant] = createActivityLogContext();

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $response = getJson("/v1/activity-logs/{$activity->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks activity_log.read permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->withToken(issueTenantTestToken($user));

        $response = getJson("/v1/activity-logs/{$activity->id}");

        $response->assertStatus(403);
    });

    test('returns 404 when user tries to access activity from different tenant', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $otherTenant = Tenant::factory()->create();
        $activity = Activity::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        $response = getJson("/v1/activity-logs/{$activity->id}");

        $response->assertNotFound();
    });

    test('returns 404 for a non-existent activity', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $response = getJson('/v1/activity-logs/1');

        $response->assertNotFound()
            ->assertJson(['message' => 'Resource not found.']);
    });

    test('returns global activity when user has permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'authentication',
            'description' => 'User logged in',
        ]);

        $response = getJson("/v1/activity-logs/{$activity->id}");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'log_name',
                    'description',
                    'event_hash',
                    'previous_hash',
                    'created_at',
                ],
            ]);

        expect($response->json('data.id'))->toBe((string) $activity->id);
        expect($response->json('data.log_name'))->toBe('authentication');
    });

    test('returns a neutral 404 for global privileged-user activity without read_system permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $systemUser = User::factory()->create();

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'causer_type' => User::class,
            'causer_id' => $systemUser->id,
            'log_name' => 'authentication',
            'description' => 'Privileged global detail activity',
        ]);

        getJson("/v1/activity-logs/{$activity->id}")
            ->assertNotFound();
    });

    test('returns own global privileged-user activity without read_system permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'causer_type' => User::class,
            'causer_id' => $user->id,
            'log_name' => 'authentication',
            'description' => 'Own privileged global detail activity',
        ]);

        getJson("/v1/activity-logs/{$activity->id}")
            ->assertOk()
            ->assertJsonPath('data.id', (string) $activity->id)
            ->assertJsonPath('data.description', 'Own privileged global detail activity');
    });

    test('includes verification data when requested', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $activity->refresh();

        $response = getJson("/v1/activity-logs/{$activity->id}?include_verification=1");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'verification' => [
                        'chain_valid',
                        'merkle_valid',
                        'ots_valid',
                    ],
                ],
            ]);
    });
});

describe('GET /v1/activity-logs/{activity}/verify', function () {
    test('returns 401 when not authenticated', function (): void {
        ['tenant' => $tenant] = createActivityLogContext();

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $response = getJson("/v1/activity-logs/{$activity->id}/verify");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks activity_log.read permission', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
        ]);

        $this->withToken(issueTenantTestToken($user));

        $response = getJson("/v1/activity-logs/{$activity->id}/verify");

        $response->assertStatus(403);
    });

    test('returns verification results for accessible activity', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $activity = Activity::factory()->create([
            'tenant_id' => $tenant->id,
            'log_name' => 'authentication',
        ]);

        $activity->refresh();

        $response = getJson("/v1/activity-logs/{$activity->id}/verify");

        $response->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'activity_id',
                    'verification' => [
                        'chain_valid',
                        'chain_link_valid',
                        'merkle_valid',
                        'ots_valid',
                    ],
                    'details' => [
                        'event_hash',
                        'previous_hash',
                        'merkle_root',
                        'is_orphaned_genesis',
                    ],
                ],
            ]);

        expect($response->json('data.activity_id'))->toBe((string) $activity->id);
        expect($response->json('data.verification.chain_valid'))->toBeTrue();
        expect($response->json('data.verification.chain_link_valid'))->toBeTrue();
    });

    test('returns 404 for verification when activity belongs to different tenant', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $otherTenant = Tenant::factory()->create();
        $activity = Activity::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        $response = getJson("/v1/activity-logs/{$activity->id}/verify");

        $response->assertNotFound();
    });

    test('returns 404 for verification of a non-existent activity', function (): void {
        ['tenant' => $tenant, 'membership' => $membership, 'user' => $user] = createActivityLogContext();

        grantTenantTestPermission($membership, 'activity_log.read');
        $this->withToken(issueTenantTestToken($user));

        $response = getJson('/v1/activity-logs/1/verify');

        $response->assertNotFound()
            ->assertJson(['message' => 'Resource not found.']);
    });
});
