<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\InternalCostCenter;
use App\Models\OnboardingFormSubmission;
use App\Models\OnboardingFormTemplate;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Establishment;
use App\Models\Organization\Site;
use App\Models\Qualification;
use App\Models\ServiceBooking;
use App\Models\Tenant;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\EstablishmentService;
use App\Services\GlobalIdentity\GlobalIdentityAccounts;
use App\Services\TenantMembershipService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('seeds the flat baseline without creating any identity or membership', function (): void {
    config(['address_data.import_on_setup' => false]);
    $this->seed(DatabaseSeeder::class);

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('tenant_memberships', 0);
    $this->assertDatabaseCount('access_assignments', 0);
    expect(DB::table('access_permissions')->where('code', 'customers.read')->exists())->toBeTrue();
});

it('creates a Customer fixture in the requested Tenant without a hierarchy', function (): void {
    $tenant = Tenant::factory()->create();
    Tenant::factory()->create();

    $customer = Customer::factory()->forTenant($tenant->id)->create();

    $this->assertDatabaseHas('customers', ['id' => $customer->id, 'tenant_id' => $tenant->id]);
});

it('builds Site fixtures with a flat Establishment and its exact Customer link', function (): void {
    $tenant = Tenant::factory()->create();
    Tenant::factory()->create();

    $site = Site::factory()->forTenant($tenant->id)->create();

    $this->assertDatabaseHas('customer_establishments', [
        'tenant_id' => $tenant->id,
        'customer_id' => $site->customer_id,
        'establishment_id' => $site->establishment_id,
    ]);
    expect(app(EstablishmentService::class)->current($tenant->id, $site->establishment_id)->is_closed)->toBeFalse();
});

it('creates a pre-contract Employee fixture without provisioning credentials or employment', function (): void {
    $tenant = Tenant::factory()->create();

    $employee = Employee::factory()->preContract()->create(['tenant_id' => $tenant->id]);

    expect($employee->fresh()->status)->toBe(Employee::STATUS_PRE_CONTRACT);
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('tenant_memberships', 0);
    $this->assertDatabaseCount('employment_periods', 0);
});

it('installs the flat Tenant authorities through the normal PostgreSQL migrations', function (): void {
    expect(DB::getDriverName())->toBe('pgsql');

    foreach ([
        'establishment_versions',
        'employee_establishment_assignments',
        'employment_periods',
        'tenant_memberships',
        'access_assignments',
        'tenant_invitations',
        'personnel_evidence_purposes',
        'personnel_privacy_decisions',
    ] as $table) {
        expect(Schema::hasTable($table))->toBeTrue("Missing target table {$table}");
    }

    foreach (['legal_entities', 'organizational_units', 'organizational_unit_closures', 'user_internal_organizational_scopes', 'customer_assignments', 'site_assignments'] as $table) {
        expect(Schema::hasTable($table))->toBeFalse("Retained hierarchy or legacy grants in {$table}");
    }

    expect(Schema::hasColumn('users', 'tenant_id'))->toBeFalse()
        ->and(Schema::hasColumn('employees', 'user_id'))->toBeFalse()
        ->and(Schema::hasColumn('establishments', 'legal_entity_id'))->toBeFalse()
        ->and(Schema::hasColumn('customers', 'legal_entity_id'))->toBeFalse()
        ->and(Schema::hasColumn('sites', 'legal_entity_id'))->toBeFalse();
});

it('registers the active membership and personnel cutover routes without the retired intake', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())->keyBy(static fn ($route): string => $route->uri());

    foreach ([
        'v1/auth/membership-context',
        'v1/memberships/{membershipId}/access-assignments',
        'v1/auth/invitations/{operationId}/accept',
        'v1/auth/invitations/{operationId}/register',
        'v1/employees/{employee}/personnel-evidence',
        'v1/employees/{employee}/bwr/evidence',
    ] as $uri) {
        expect($routes->has($uri))->toBeTrue("Missing cutover route {$uri}");
    }

    foreach ([
        'v1/organizational-units',
        'v1/employees/{employee}/documents',
        'v1/employees/{employee}/bwr/status',
        'v1/onboarding/submissions/{submission}/files',
        'v1/onboarding/complete',
        'v1/onboarding/validate-token',
        'v1/customers/{customer}/assignments',
        'v1/sites/{site}/assignments',
        'v1/me/customer-assignments',
        'v1/me/site-assignments',
    ] as $uri) {
        expect($routes->has($uri))->toBeFalse("Retained obsolete route {$uri}");
    }
});

it('issues a native credential with an explicit unselected membership context for a global identity', function (): void {
    $email = 'cutover-identity@secpal.dev';
    $password = 'Synthetic-cutover-fixture-only-2026';
    $user = app(GlobalIdentityAccounts::class)->create(new User([
        'name' => 'Cutover Identity',
        'password' => Hash::make($password),
    ]), $email);

    $response = $this->postJson('/v1/auth/token', [
        'email' => $email,
        'password' => $password,
        'device_name' => 'Synthetic Cutover',
    ])->assertCreated()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('membership_context.memberships', [])
        ->assertJsonMissingPath('user.roles')
        ->assertJsonMissingPath('user.hasOrganizationalScopes');

    $this->withToken($response->json('token'))
        ->getJson('/v1/auth/membership-context')
        ->assertOk()
        ->assertJsonPath('memberships', []);
});

it('lists and resolves establishments only through the active membership and explicit scope', function (): void {
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $service = app(EstablishmentService::class);
    $address = ['street' => 'Hafenstraße', 'house_number' => '4', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $visible = $service->create($tenant->id, 'Visible Establishment', 'V', $address);
    $concealed = $service->create($tenant->id, 'Concealed Establishment', 'C', $address);
    $foreign = $service->create($otherTenant->id, 'Foreign Establishment', 'F', $address);
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'establishments.read', [AccessScope::establishment($visible->establishment_id)], now()->toImmutable()->subDay(), null,
    ), []);
    $credential = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($credential);
    $projection = [
        'id' => $visible->establishment_id,
        'name' => 'Visible Establishment',
        'code' => 'V',
        'address' => $address,
        'closed_at' => null,
    ];
    $this->getJson('/v1/establishments')->assertOk()->assertExactJson([$projection]);
    $this->getJson("/v1/establishments/{$visible->establishment_id}")->assertOk()->assertExactJson($projection);
    $this->getJson("/v1/establishments/{$concealed->establishment_id}")->assertNotFound();
    $this->getJson("/v1/establishments/{$foreign->establishment_id}")->assertNotFound();
});

it('creates a pre-contract personnel record without bootstrapping an identity', function (): void {
    $tenant = Tenant::factory()->create();
    $issuer = User::factory()->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $issuer->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'employees.create', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $token = $this->postJson('/v1/auth/token', [
        'email' => $issuer->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $data = [
        'first_name' => 'Synthetic',
        'last_name' => 'Employee',
        'date_of_birth' => '1991-01-15',
        'email' => 'precontract-without-account@secpal.dev',
        'status' => 'pre_contract',
    ];
    $this->withToken($token)->postJson('/v1/employees', [...$data, 'send_invitation' => true])->assertUnprocessable();
    $this->postJson('/v1/employees', $data)->assertCreated()
        ->assertJsonPath('data.first_name', 'Synthetic')
        ->assertJsonPath('data.user_id', null)
        ->assertJsonMissingPath('data.onboarding_invitation')
        ->assertJsonMissingPath('data.legal_entity_id');
    expect(app(GlobalIdentityAccounts::class)->find($data['email']))->toBeNull();
    $this->assertDatabaseCount('tenant_invitations', 0);
    Log::spy();
    $this->postJson('/v1/employees', $data)->assertConflict()->assertJsonPath('code', 'DUPLICATE_RESOURCE');
    Log::shouldNotHaveReceived('error');
});

it('searches personnel by encrypted email equality inside the active Tenant', function (): void {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $email = 'synthetic-search@secpal.dev';
    $employee = Employee::factory()->preContract()->create(['tenant_id' => $tenant->id, 'email' => $email]);
    $hidden = Employee::factory()->preContract()->create(['tenant_id' => $foreign->id, 'email' => $email]);
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'employees.read', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);

    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token)->getJson('/v1/employees?search='.urlencode(strtoupper($email)))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $employee->id);
    $this->getJson('/v1/employees?search=synthetic-search')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/v1/employees/{$employee->id}")->assertOk()->assertJsonMissingPath('data.tax_id');
    $this->getJson("/v1/employees/{$hidden->id}")->assertNotFound();
});

it('authorizes onboarding review through the active membership and Employee scope', function (): void {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $reviewer = User::factory()->create();
    $employee = Employee::factory()->preContract()->create(['tenant_id' => $tenant->id]);
    $foreignEmployee = Employee::factory()->preContract()->create(['tenant_id' => $foreign->id]);
    $template = OnboardingFormTemplate::factory()->systemTemplate()->create();
    $submission = OnboardingFormSubmission::factory()->submitted()->create([
        'employee_id' => $employee->id, 'tenant_id' => $tenant->id, 'form_template_id' => $template->id,
    ]);
    $foreignSubmission = OnboardingFormSubmission::factory()->submitted()->create([
        'employee_id' => $foreignEmployee->id, 'tenant_id' => $foreign->id, 'form_template_id' => $template->id,
    ]);
    $membership = app(TenantMembershipService::class)->link($tenant->id, $reviewer->id, null);
    $permissions = app(AccessAssignmentRepository::class);
    $permissions->issue($membership, null, AccessAssignmentInput::permission(
        'employees.read', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $token = $this->postJson('/v1/auth/token', [
        'email' => $reviewer->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $this->postJson("/v1/onboarding-review/submissions/{$submission->id}/approve")->assertForbidden();
    $this->postJson("/v1/onboarding-review/submissions/{$foreignSubmission->id}/approve")->assertNotFound();

    $permissions->issue($membership, null, AccessAssignmentInput::permission(
        'onboarding.approve', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $this->postJson("/v1/onboarding-review/submissions/{$submission->id}/approve")->assertOk()
        ->assertJsonPath('data.status', 'approved');
    $this->postJson("/v1/onboarding-review/submissions/{$foreignSubmission->id}/approve")->assertNotFound();
    expect($foreignSubmission->refresh()->status)->toBe('submitted');
});

it('uses active Tenant permissions for Internal Cost Center operations', function (): void {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $foreignCostCenter = InternalCostCenter::factory()->create(['tenant_id' => $foreign->id]);
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    $permissions = app(AccessAssignmentRepository::class);
    $permissions->issue($membership, null, AccessAssignmentInput::permission(
        'internal_cost_centers.read', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $payload = ['code' => 'CUTOVER', 'name' => 'Internal Cutover'];
    $this->postJson('/v1/internal-cost-centers', $payload)->assertForbidden();
    $this->getJson('/v1/internal-cost-centers')->assertOk()->assertJsonCount(0, 'data');
    $this->getJson("/v1/internal-cost-centers/{$foreignCostCenter->id}")->assertNotFound();

    foreach (['create', 'update', 'deactivate'] as $action) {
        $permissions->issue($membership, null, AccessAssignmentInput::permission(
            'internal_cost_centers.'.$action, [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $this->postJson('/v1/internal-cost-centers', [...$payload, 'tenant_id' => $foreign->id])
        ->assertUnprocessable()->assertJsonValidationErrors('tenant_id');
    $id = $this->postJson('/v1/internal-cost-centers', $payload)->assertCreated()->json('data.id');
    $this->assertDatabaseHas('internal_cost_centers', ['id' => $id, 'tenant_id' => $tenant->id]);
    $this->patchJson("/v1/internal-cost-centers/{$id}", ['name' => 'Updated'])->assertOk()
        ->assertJsonPath('data.name', 'Updated');
    $this->withHeader('Accept', 'application/json')
        ->post("/v1/internal-cost-centers/{$id}/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
    $this->assertDatabaseHas('activity_log', ['tenant_id' => $tenant->id, 'subject_id' => $id]);
});

it('scopes qualification catalogs and Employee qualifications to the active membership', function (): void {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $employee = Employee::factory()->preContract()->create(['tenant_id' => $tenant->id]);
    $foreignEmployee = Employee::factory()->preContract()->create(['tenant_id' => $foreign->id]);
    $qualification = Qualification::factory()->create(['tenant_id' => $tenant->id]);
    $foreignQualification = Qualification::factory()->create(['tenant_id' => $foreign->id]);
    $systemQualification = Qualification::factory()->system()->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, $employee->id);
    $permissions = app(AccessAssignmentRepository::class);
    $permissions->issue($membership, null, AccessAssignmentInput::permission(
        'employees.read', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $this->getJson('/v1/qualifications')->assertForbidden();
    $this->getJson("/v1/employees/{$employee->id}/qualifications")->assertForbidden();

    foreach (['qualification.read', 'qualification.write', 'employee_qualification.read', 'employee_qualification.write'] as $permission) {
        $permissions->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $this->getJson("/v1/qualifications/{$qualification->id}")->assertOk();
    $this->getJson("/v1/qualifications/{$foreignQualification->id}")->assertNotFound();
    $this->getJson("/v1/qualifications/{$systemQualification->id}")->assertOk();
    $this->patchJson("/v1/qualifications/{$systemQualification->id}", ['name' => 'Cannot edit'])->assertForbidden();
    $payload = ['obtained_date' => now()->toDateString()];
    $this->postJson("/v1/employees/{$foreignEmployee->id}/qualifications", [...$payload, 'qualification_id' => $qualification->id])->assertNotFound();
    $this->postJson("/v1/employees/{$employee->id}/qualifications", [
        ...$payload, 'qualification_id' => $foreignQualification->id, 'tenant_id' => $foreign->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('qualification_id');
    $id = $this->postJson("/v1/employees/{$employee->id}/qualifications", [...$payload, 'qualification_id' => $qualification->id])
        ->assertCreated()->json('data.id');
    $this->getJson("/v1/employee-qualifications/{$id}")->assertOk()->assertJsonPath('data.id', $id);
});

it('filters Contract and Service Booking histories by the exact Customer permission scope', function (): void {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $customer = Customer::factory()->forTenant($tenant->id)->create();
    $visible = Contract::factory()->forCustomer($customer)->create();
    $concealed = Contract::factory()->forTenant($tenant->id)->create();
    $foreignContract = Contract::factory()->forTenant($foreign->id)->create();
    $booking = ServiceBooking::factory()->forContract($visible)->create();
    $hiddenBooking = ServiceBooking::factory()->forContract($concealed)->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    $permissions = app(AccessAssignmentRepository::class);
    foreach (['contracts.read', 'service_bookings.read', 'contracts.update'] as $permission) {
        $permissions->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::customer($customer->id)], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $this->getJson('/v1/contracts')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible->id);
    $this->getJson("/v1/contracts/{$concealed->id}")->assertNotFound();
    $this->getJson("/v1/contracts/{$foreignContract->id}")->assertNotFound();
    $this->patchJson("/v1/contracts/{$visible->id}", ['customer_id' => $concealed->customer_id])->assertNotFound();
    $this->patchJson("/v1/contracts/{$visible->id}", ['tenant_id' => $foreign->id, 'ends_on' => null])->assertUnprocessable();
    $this->getJson('/v1/service-bookings')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $booking->id);
    $this->getJson("/v1/service-bookings/{$hiddenBooking->id}")->assertNotFound();
    $this->getJson("/v1/service-bookings/{$booking->id}/cost-center-allocations")->assertForbidden();
});

it('restricts nested Cost Center operations to the selected Site and explicit actions', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $site = Site::factory()->forTenant($tenant->id)->create();
    $hidden = Site::factory()->forTenant($tenant->id)->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    $permissions = app(AccessAssignmentRepository::class);
    foreach (['sites.read', 'sites.update'] as $permission) {
        $permissions->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::site($site->id)], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $scope = "/v1/sites/{$site->id}/cost-centers";
    $payload = ['code' => 'OPS', 'name' => 'Operations'];
    $this->postJson($scope, $payload)->assertForbidden();
    foreach (['read', 'create', 'update', 'delete'] as $action) {
        $permissions->issue($membership, null, AccessAssignmentInput::permission(
            'cost-centers.'.$action, [AccessScope::site($site->id)], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $id = $this->postJson($scope, $payload)->assertCreated()->assertJsonPath('data.site_id', $site->id)->json('data.id');
    $this->getJson($scope)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("/v1/sites/{$hidden->id}/cost-centers/{$id}")->assertNotFound();
    $this->putJson($scope.'/'.$id, ['name' => 'Updated'])->assertOk()->assertJsonPath('data.name', 'Updated');
    $this->deleteJson($scope.'/'.$id)->assertNoContent();
});

it('uses only the selected Tenant for encrypted Person lookup and writes', function (): void {
    $tenant = Tenant::factory()->create();
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    $permissions = app(AccessAssignmentRepository::class);
    $permissions->issue($membership, null, AccessAssignmentInput::permission(
        'employees.read', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $token = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($token);
    $payload = ['email_plain' => 'person-cutover@secpal.dev'];
    $this->postJson("/v1/tenants/{$tenant->id}/persons", $payload)->assertForbidden();
    foreach (['person.read', 'person.write'] as $permission) {
        $permissions->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $this->postJson("/v1/tenants/{$foreign->id}/persons", $payload)->assertNotFound();
    $this->withHeader('X-Tenant', (string) $foreign->id);
    $id = $this->postJson("/v1/tenants/{$tenant->id}/persons", $payload)->assertCreated()->json('data.id');
    $query = '/persons/by-email?email='.urlencode($payload['email_plain']);
    $this->getJson("/v1/tenants/{$tenant->id}".$query)->assertOk()->assertJsonPath('data.id', $id);
    $this->getJson("/v1/tenants/{$foreign->id}".$query)->assertNotFound();
});

it('returns only linked Customers in the active membership scope for a Site lookup', function (): void {
    $tenant = Tenant::factory()->create();
    $otherTenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $address = ['street' => 'Hafenstraße', 'house_number' => '4', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $establishments = app(EstablishmentService::class);
    $branch = $establishments->create($tenant->id, 'Harbour', 'H', $address);
    $foreignBranch = $establishments->create($otherTenant->id, 'Foreign', 'F', $address);
    $visible = Customer::factory()->forTenant($tenant->id)->create();
    $hidden = Customer::factory()->forTenant($tenant->id)->create();
    foreach ([$visible, $hidden] as $customer) {
        CustomerEstablishment::query()->create([
            'tenant_id' => $tenant->id,
            'customer_id' => $customer->id,
            'establishment_id' => $branch->establishment_id,
        ]);
    }
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'sites.create', [AccessScope::customer($visible->id)], now()->toImmutable()->subDay(), null,
    ), []);

    $credential = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($credential)
        ->getJson("/v1/lookups/establishments/{$branch->establishment_id}/customers")
        ->assertOk()
        ->assertExactJson(['data' => [['id' => $visible->id, 'name' => $visible->name]]]);
    $this->getJson("/v1/lookups/establishments/{$foreignBranch->establishment_id}/customers")->assertNotFound();
});

it('manages a local Customer relationship through explicit membership rights', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $customer = Customer::factory()->forTenant($tenant->id)->create();
    $address = ['street' => 'Hafenstraße', 'house_number' => '4', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $branch = app(EstablishmentService::class)->create($tenant->id, 'Harbour', 'H', $address);
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    foreach (['customers.read', 'customers.update'] as $permission) {
        app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $credential = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $fields = [
        'customer_id' => $customer->id,
        'establishment_id' => $branch->establishment_id,
        'contact_name' => 'Synthetic desk',
    ];
    $id = $this->withToken($credential)->postJson('/v1/customer-establishments', $fields)
        ->assertCreated()->assertJsonPath('data.contact_name', 'Synthetic desk')->json('data.id');
    $this->postJson('/v1/customer-establishments', $fields)->assertConflict()->assertJsonPath('code', 'DUPLICATE_RESOURCE');
    $this->getJson("/v1/customer-establishments/{$id}")->assertOk()->assertJsonPath('data.customer_id', $customer->id);
    $this->patchJson("/v1/customer-establishments/{$id}", ['contact_name' => null])
        ->assertOk()->assertJsonPath('data.contact_name', null);
    $this->deleteJson("/v1/customer-establishments/{$id}")->assertNoContent();
    $this->getJson("/v1/customer-establishments/{$id}")->assertNotFound();
});

it('creates, reads and updates Customer master data without a hierarchy', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    foreach (['customers.create', 'customers.read', 'customers.update', 'customers.delete'] as $permission) {
        app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $credential = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $customer = [
        'name' => 'Synthetic Customer GmbH',
        'billing_address' => ['street' => 'Hafenstraße', 'house_number' => '4', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'],
    ];
    $id = $this->withToken($credential)->postJson('/v1/customers', $customer)
        ->assertCreated()->assertJsonMissingPath('data.legal_entity_id')->json('data.id');
    $this->postJson('/v1/customers', $customer)->assertConflict()->assertJsonPath('code', 'DUPLICATE_RESOURCE');
    $first = $this->getJson("/v1/customers/{$id}")->assertOk()->assertHeader('ETag');
    $this->patchJson("/v1/customers/{$id}", ['name' => 'Updated customer'])
        ->assertOk()->assertJsonPath('data.name', 'Updated customer');
    $second = $this->getJson("/v1/customers/{$id}")->assertOk()->assertHeader('ETag');
    expect($second->headers->get('ETag'))->not->toBe($first->headers->get('ETag'));
    $edit = ['customer' => ['name' => 'Transactional name'], 'customer_establishments' => []];
    $this->putJson("/v1/customers/{$id}/transactional-edit", $edit, ['If-Match' => $first->headers->get('ETag')])
        ->assertStatus(412);
    $this->putJson("/v1/customers/{$id}/transactional-edit", $edit, ['If-Match' => $second->headers->get('ETag')])
        ->assertOk()->assertJsonPath('data.name', 'Transactional name')->assertHeaderMissing('ETag');
    $this->deleteJson("/v1/customers/{$id}")->assertNoContent();
    $this->getJson("/v1/customers/{$id}")->assertNotFound();
});

it('writes Site secrets only through the authorized flat relationship', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $reader = User::factory()->create();
    $customer = Customer::factory()->forTenant($tenant->id)->create();
    $address = ['street' => 'Hafenstraße', 'house_number' => '4', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $branch = app(EstablishmentService::class)->create($tenant->id, 'Harbour', 'H', $address);
    CustomerEstablishment::query()->create([
        'tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'establishment_id' => $branch->establishment_id,
    ]);
    $service = app(TenantMembershipService::class);
    $grants = app(AccessAssignmentRepository::class);
    $membership = $service->link($tenant->id, $actor->id, null);
    foreach (['sites.create', 'sites.read', 'sites.update'] as $permission) {
        $grants->issue($membership, null, AccessAssignmentInput::permission(
            $permission, [AccessScope::customer($customer->id)], now()->toImmutable()->subDay(), null,
        ), []);
    }
    $grants->issue($service->link($tenant->id, $reader->id, null), null, AccessAssignmentInput::permission(
        'sites.read', [AccessScope::establishment($branch->establishment_id)], now()->toImmutable()->subDay(), null,
    ), []);

    $token = fn (User $user) => $this->postJson('/v1/auth/token', [
        'email' => $user->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $actorToken = $token($actor);
    $readerToken = $token($reader);
    $id = $this->withToken($actorToken)->postJson('/v1/sites', [
        'customer_id' => $customer->id,
        'establishment_id' => $branch->establishment_id,
        'name' => 'Synthetic gate',
        'type' => 'temporary',
        'address' => $address,
        'valid_from' => '2026-11-29',
        'valid_until' => '2026-12-01',
        'notes' => 'Synthetic internal note',
    ])->assertCreated()->assertJsonPath('data.notes', 'Synthetic internal note')->json('data.id');
    $this->getJson("/v1/sites/{$id}")->assertOk()->assertJsonPath('data.notes', 'Synthetic internal note');
    $this->patchJson("/v1/sites/{$id}", ['valid_until' => '2026-11-28'])->assertUnprocessable();
    $this->app['auth']->forgetGuards();
    $this->withToken($readerToken)->getJson("/v1/sites/{$id}")
        ->assertOk()->assertJsonMissingPath('data.notes')->assertJsonMissingPath('data.access_instructions');
});

it('retains Activity BIGINT identifiers through authorized list, detail and verification responses', function (): void {
    $tenant = Tenant::factory()->create(['id' => 9007199254740993]);
    $foreign = Tenant::factory()->create();
    $actor = User::factory()->create();
    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    $store = fn (Tenant $owner, int $id): Activity => DB::transaction(function () use ($owner, $id, $actor): Activity {
        $activity = (new Activity)->forceFill([
            'id' => $id,
            'tenant_id' => $owner->id,
            'log_name' => 'employee_changes',
            'description' => 'Synthetic activity',
            'event' => 'updated',
            'causer_type' => User::class,
            'causer_id' => $actor->id,
        ]);
        $activity->saveOrFail();

        return $activity->refresh();
    });
    $entry = $store($tenant, 9007199254740995);
    $unavailable = $store($foreign, 9007199254740996);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'activity_log.read', [AccessScope::tenant()], now()->toImmutable()->subDay(), null,
    ), []);
    $credential = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($credential)
        ->getJson('/v1/activity-logs?tenant_id='.$foreign->id)
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', (string) $entry->id)
        ->assertJsonPath('data.0.tenant_id', (string) $tenant->id)
        ->assertJsonMissingPath('data.0.organizational_unit_id');
    $this->getJson("/v1/activity-logs/{$entry->id}")->assertOk()->assertJsonPath('data.id', (string) $entry->id);
    $this->getJson("/v1/activity-logs/{$entry->id}/verify")->assertOk()->assertJsonPath('data.activity_id', (string) $entry->id);
    foreach (['', '/verify'] as $suffix) {
        $missing = $this->getJson("/v1/activity-logs/9007199254740997{$suffix}")->assertNotFound()->json();
        $this->getJson("/v1/activity-logs/{$unavailable->id}{$suffix}")->assertNotFound()->assertExactJson($missing);
        $this->getJson("/v1/activity-logs/9223372036854775808{$suffix}")->assertNotFound();
    }
});

it('uses the recorded Establishment scope consistently for list, detail and verification', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $address = ['street' => 'Hafenstraße', 'house_number' => '4', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE'];
    $establishments = app(EstablishmentService::class);
    $branch = $establishments->create($tenant->id, 'Harbour', 'H', $address);
    $otherBranch = $establishments->create($tenant->id, 'Warehouse', 'W', $address);
    $record = fn (string $id) => DB::transaction(fn () => activity('establishments')
        ->causedBy($actor)->performedOn(Establishment::query()->findOrFail($id))
        ->event('updated')->log('Synthetic Establishment event'));
    $visible = $record($branch->establishment_id);
    $hidden = $record($otherBranch->establishment_id);
    $unresolved = DB::transaction(fn () => Activity::query()->forceCreate([
        'tenant_id' => $tenant->id,
        'log_name' => 'establishments',
        'description' => 'An event without a retained Establishment subject',
        'subject_type' => Establishment::class,
        'subject_id' => (string) Str::uuid7(),
        'properties' => [Activity::ESTABLISHMENT_SCOPE_PROPERTY => $branch->establishment_id],
    ]));

    $membership = app(TenantMembershipService::class)->link($tenant->id, $actor->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'activity_log.read', [AccessScope::establishment($branch->establishment_id)], now()->toImmutable()->subDay(), null,
    ), []);
    $credential = $this->postJson('/v1/auth/token', [
        'email' => $actor->emailForDisplay(), 'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($credential)->getJson('/v1/activity-logs')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $visible->id);
    foreach (['', '/verify'] as $suffix) {
        $this->getJson("/v1/activity-logs/{$visible->id}{$suffix}")->assertOk();
        $this->getJson("/v1/activity-logs/{$hidden->id}{$suffix}")->assertNotFound();
        $this->getJson("/v1/activity-logs/{$unresolved->id}{$suffix}")->assertNotFound();
    }
});

it('records manual upload and destruction with the authenticated membership and accepts no copy', function (): void {
    $tenant = Tenant::factory()->create();
    $user = User::factory()->create();
    $employee = Employee::withoutEvents(static function () use ($tenant): Employee {
        $employee = new Employee;
        $employee->forceFill([
            'id' => (string) Str::uuid7(),
            'tenant_id' => $tenant->id,
            'employee_number' => 'CUTOVER-EMPLOYEE',
            'first_name' => 'Synthetic',
            'last_name' => 'Employee',
            'contract_type' => 'part_time',
        ])->save();

        return $employee;
    });
    $membership = app(TenantMembershipService::class)->link($tenant->id, $user->id, null);
    app(AccessAssignmentRepository::class)->issue($membership, null, AccessAssignmentInput::permission(
        'personnel_evidence.bwr_upload.observe',
        [AccessScope::tenant()],
        now()->toImmutable()->subDay(),
        null,
    ), []);

    $credential = $this->postJson('/v1/auth/token', [
        'email' => $user->emailForDisplay(),
        'password' => 'password',
    ])->assertCreated()->json('token');
    $this->withToken($credential);
    $uri = "/v1/employees/{$employee->id}/bwr/evidence";
    $observed = now()->subMinute()->utc()->format('Y-m-d\TH:i:s\Z');
    $upload = [
        'kind' => 'upload_completed',
        'reference' => (string) Str::uuid7(),
        'observed_at' => $observed,
    ];
    $this->postJson($uri, [...$upload, 'file' => 'synthetic-copy'])->assertUnprocessable();
    $this->assertDatabaseCount('personnel_bwr_evidence', 0);
    $uploadId = $this->postJson($uri, $upload)->assertCreated()->json('id');
    $this->postJson($uri, [
        'kind' => 'copy_destruction_declared',
        'reference' => (string) Str::uuid7(),
        'observed_at' => $observed,
        'upload_id' => $uploadId,
    ])->assertCreated();
    $this->assertDatabaseHas('personnel_bwr_evidence', [
        'tenant_id' => $tenant->id,
        'actor_membership_id' => $membership->id,
        'upload_id' => $uploadId,
        'kind' => 'copy_destruction_declared',
    ]);
    expect($employee->fresh()->bwr_status)->toBe('not_registered');
});
