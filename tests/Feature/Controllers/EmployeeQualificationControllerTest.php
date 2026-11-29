<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Models\Employee;
use App\Models\EmployeeQualification;
use App\Models\Qualification;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * @property Tenant $tenant
 * @property User $user
 * @property mixed $token
 * @property Employee $employee
 * @property Qualification $qualification
 */
uses(RefreshDatabase::class);

beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $this->user = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->user, ['customers.read']);
    $this->token = issueTenantTestToken($this->user);

    $this->employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $this->qualification = Qualification::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

describe('GET /v1/employees/{employee}/qualifications', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->getJson("/v1/employees/{$this->employee->id}/qualifications");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee_qualification.read permission', function (): void {
        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$this->employee->id}/qualifications");

        $response->assertStatus(403);
    });

    test('returns employee qualifications with relationships', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.read');

        $this->employee->qualifications()->attach($this->qualification->id, [
            'id' => Illuminate\Support\Str::uuid()->toString(),
            'obtained_date' => now()->toDateString(),
            'status' => 'valid',
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$this->employee->id}/qualifications");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => [
                        'id',
                        'employee_id',
                        'qualification_id',
                        'obtained_date',
                        'status',
                        'employee',
                        'qualification',
                    ],
                ],
            ]);

        expect($response->json('data'))->toHaveCount(1);
    });

    test('linked personnel without a qualification grant cannot list their own records', function (): void {
        app(App\Services\TenantMembershipService::class)->link($this->tenant->id, $this->user->id, $this->employee->id);
        EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $this->withToken($this->token)->getJson("/v1/employees/{$this->employee->id}/qualifications")->assertForbidden();
    });

    test('a different Establishment scope excludes qualifications for unassigned personnel', function (): void {
        $branch = app(App\Services\EstablishmentService::class)->create($this->tenant->id, 'Other branch', 'OTHER', [
            'street' => 'Hafenstraße', 'house_number' => '1', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
        ]);
        grantTenantTestPermission($this->membership, 'employee_qualification.read', App\Services\Access\AccessScope::establishment($branch->establishment_id));
        EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $this->withToken($this->token)->getJson("/v1/employees/{$this->employee->id}/qualifications")->assertForbidden();
    });
});

describe('POST /v1/employees/{employee}/qualifications', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->postJson("/v1/employees/{$this->employee->id}/qualifications", [
            'qualification_id' => $this->qualification->id,
            'obtained_date' => now()->toDateString(),
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee_qualification.write permission', function (): void {
        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->toDateString(),
            ]);

        $response->assertStatus(403);
    });

    test('a different Establishment scope excludes qualification writes for unassigned personnel', function (): void {
        $branch = app(App\Services\EstablishmentService::class)->create($this->tenant->id, 'Other branch', 'OTHER', [
            'street' => 'Hafenstraße', 'house_number' => '1', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
        ]);
        grantTenantTestPermission($this->membership, 'employee_qualification.write', App\Services\Access\AccessScope::establishment($branch->establishment_id));

        $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->toDateString(),
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('employee_qualifications', [
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);
    });

    test('returns 422 when required fields are missing', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['qualification_id', 'obtained_date']);
    });

    test('attaches qualification to employee with valid data', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->subMonth()->toDateString(),
                'expiry_date' => now()->addYear()->toDateString(),
                'certificate_number' => 'CERT-12345',
                'issuing_authority' => 'Test Authority',
                'status' => 'valid',
            ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'employee_id',
                    'qualification_id',
                    'obtained_date',
                    'expiry_date',
                    'certificate_number',
                    'status',
                ],
            ]);

        expect($response->json('data.certificate_number'))->toBe('CERT-12345');
    });

    test('returns 422 when qualification belongs to a different tenant', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $otherTenant = Tenant::factory()->create();
        $foreignQualification = Qualification::factory()->create([
            'tenant_id' => $otherTenant->id,
            'is_system_qualification' => false,
        ]);

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $foreignQualification->id,
                'obtained_date' => now()->subMonth()->toDateString(),
                'status' => 'valid',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['qualification_id']);
    });

    test('allows attaching global system qualifications', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $systemQualification = Qualification::factory()->create([
            'tenant_id' => null,
            'is_system_qualification' => true,
        ]);

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $systemQualification->id,
                'obtained_date' => now()->subMonth()->toDateString(),
                'status' => 'valid',
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.qualification_id', $systemQualification->id);
    });

    test('returns 409 when qualification already attached to employee', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $this->employee->qualifications()->attach($this->qualification->id, [
            'id' => Illuminate\Support\Str::uuid()->toString(),
            'obtained_date' => now()->toDateString(),
            'status' => 'valid',
        ]);

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->toDateString(),
                'status' => 'valid',
            ]);

        $response->assertStatus(409);
    });

    test('returns 422 when obtained_date is future', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->addDay()->toDateString(),
                'status' => 'valid',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['obtained_date']);
    });

    test('returns 422 when expiry_date is before obtained_date', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->toDateString(),
                'expiry_date' => now()->subDay()->toDateString(),
                'status' => 'valid',
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['expiry_date']);
    });
});

describe('GET /v1/employee-qualifications/{employeeQualification}', function () {
    test('returns 401 when not authenticated', function (): void {
        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->getJson("/v1/employee-qualifications/{$pivot->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee_qualification.read permission', function (): void {
        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employee-qualifications/{$pivot->id}");

        $response->assertStatus(403);
    });

    test('returns employee qualification details with relationships', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.read');

        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employee-qualifications/{$pivot->id}");

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'employee_id',
                    'qualification_id',
                    'employee',
                    'qualification',
                ],
            ]);
    });

    test('returns 404 for invalid employee qualification id format', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employee-qualifications/1');

        $response->assertNotFound()
            ->assertJson(['message' => 'Resource not found.']);
    });
});

describe('PATCH /v1/employee-qualifications/{employeeQualification}', function () {
    test('returns 401 when not authenticated', function (): void {
        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->patchJson("/v1/employee-qualifications/{$pivot->id}", [
            'status' => 'expired',
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee_qualification.write permission', function (): void {
        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employee-qualifications/{$pivot->id}", [
                'status' => 'expired',
            ]);

        $response->assertStatus(403);
    });

    test('updates employee qualification with valid data', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
            'status' => 'valid',
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employee-qualifications/{$pivot->id}", [
                'status' => 'expiring_soon',
                'notes' => 'Renewal required',
            ]);

        $response->assertStatus(200);
        expect($response->json('data.status'))->toBe('expiring_soon');
        expect($response->json('data.notes'))->toBe('Renewal required');
    });
});

describe('document_path is not exposed via the public API', function () {
    test('attach ignores document_path in request and omits it from response', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $response = $this->withToken($this->token)
            ->postJson("/v1/employees/{$this->employee->id}/qualifications", [
                'qualification_id' => $this->qualification->id,
                'obtained_date' => now()->subMonth()->toDateString(),
                'status' => 'valid',
                'document_path' => 'employees/1/qualifications/leaked.pdf',
            ]);

        $response->assertStatus(201);
        expect(array_key_exists('document_path', $response->json('data')))->toBeFalse();

        $employeeQualification = EmployeeQualification::query()->findOrFail($response->json('data.id'));
        expect($employeeQualification->document_path)->toBeNull();
    });

    test('update ignores document_path in request and omits it from response', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
            'status' => 'valid',
        ]);
        $pivot->forceFill(['document_path' => 'employees/1/qualifications/internal.enc'])->save();

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employee-qualifications/{$pivot->id}", [
                'notes' => 'Updated notes',
                'document_path' => 'employees/1/qualifications/leaked.pdf',
            ]);

        $response->assertStatus(200);
        expect(array_key_exists('document_path', $response->json('data')))->toBeFalse();
        expect($response->json('data.notes'))->toBe('Updated notes');

        $pivot->refresh();
        expect($pivot->document_path)->toBe('employees/1/qualifications/internal.enc');
    });

    test('read endpoints omit document_path even when stored internally', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.read');

        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
            'status' => 'valid',
        ]);
        $pivot->forceFill(['document_path' => 'employees/1/qualifications/internal.enc'])->save();

        $showResponse = $this->withToken($this->token)
            ->getJson("/v1/employee-qualifications/{$pivot->id}");
        $showResponse->assertStatus(200);
        expect(array_key_exists('document_path', $showResponse->json('data')))->toBeFalse();

        $listResponse = $this->withToken($this->token)
            ->getJson("/v1/employees/{$this->employee->id}/qualifications");
        $listResponse->assertStatus(200);
        expect(array_key_exists('document_path', $listResponse->json('data.0')))->toBeFalse();
    });
});

describe('DELETE /v1/employee-qualifications/{employeeQualification}', function () {
    test('returns 401 when not authenticated', function (): void {
        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->deleteJson("/v1/employee-qualifications/{$pivot->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee_qualification.write permission', function (): void {
        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->withToken($this->token)
            ->deleteJson("/v1/employee-qualifications/{$pivot->id}");

        $response->assertStatus(403);
    });

    test('deletes employee qualification with valid permission', function (): void {
        grantTenantTestPermission($this->membership, 'employee_qualification.write');

        $pivot = EmployeeQualification::factory()->create([
            'employee_id' => $this->employee->id,
            'qualification_id' => $this->qualification->id,
        ]);

        $response = $this->withToken($this->token)
            ->deleteJson("/v1/employee-qualifications/{$pivot->id}");

        $response->assertNoContent();
        expect(EmployeeQualification::find($pivot->id))->toBeNull();
    });
});
