<?php

/*
 * SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
 *
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\EmployeeQualification;
use App\Models\Qualification;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use App\Support\LikePattern;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * @property Tenant $tenant
 * @property User $user
 * @property string $token
 */
beforeEach(function (): void {
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

    $this->user = User::factory()->create();
    $this->membership = createTenantTestMembership($this->tenant, $this->user, ['qualification.read']);
    $this->token = issueTenantTestToken($this->user);
});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

describe('GET /v1/employees', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->getJson('/v1/employees');
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employees.read permission', function (): void {
        $response = $this->withToken($this->token)->getJson('/v1/employees');
        $response->assertStatus(403);
    });

    test('returns paginated employees with valid permission', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->count(3)->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->withToken($this->token)->getJson('/v1/employees');

        $response->assertStatus(200)
            ->assertJsonStructure([
                'data' => [
                    '*' => ['id', 'employee_number', 'first_name', 'last_name', 'email', 'status'],
                ],
                'links',
                'meta',
            ]);
    });

    test('filters employees by status', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
        ]);

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_TERMINATED,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?status=active');

        $response->assertStatus(200);
        expect($response->json('data'))->toHaveCount(1);
    });

    test('rejects compliance status filtering on the standard employee collection', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?compliance_status=warning');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['compliance_status']);
    });

    test('rejects an empty compliance status parameter on the standard employee collection', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?compliance_status=');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['compliance_status']);
    });

    test('rejects an array compliance status parameter on the standard employee collection', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?compliance_status[]=warning');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['compliance_status']);
    });

    test('filters employees by current Establishment assignment', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');
        $branch = createTestEstablishment($this->tenant);
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $document = EmployeeDocument::factory()->contract()->create(['employee_id' => $employee->id]);
        $start = now()->toImmutable()->addSecond();
        DB::transaction(function () use ($branch, $employee, $document, $start): void {
            app(EmploymentService::class)->start($this->tenant->id, $employee->id, $start, null, $document->id, ['contract_type' => 'full_time']);
            app(EmployeeEstablishmentAssignmentService::class)->schedule($this->tenant->id, $employee->id, $branch->id, $start, null);
        });
        $this->travelTo($start);
        $this->withToken($this->token)->getJson('/v1/employees?establishment_id='.$branch->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $employee->id);
    });

    test('returns 422 for invalid establishment_id filter format', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?establishment_id=1');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['establishment_id']);
    });

    test('returns empty list for foreign-tenant establishment_id filter', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $otherTenant = Tenant::factory()->create();
        $foreignEstablishment = createTestEstablishment($otherTenant);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees?establishment_id={$foreignEstablishment->id}");

        $response->assertOk();
        expect($response->json('data'))->toBeArray();
        expect($response->json('data'))->toHaveCount(0);
    });

    test('searches employees only by normalized exact email in the authorized tenant', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'email' => 'john.doe@example.com',
        ]);

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'email' => 'jane.smith@example.com',
        ]);

        $otherTenant = Tenant::factory()->create();
        Employee::factory()->create([
            'tenant_id' => $otherTenant->id,
            'email' => 'john.doe@example.com',
        ]);

        $this->withToken($this->token)->getJson('/v1/employees?search=john.doe')
            ->assertOk()->assertJsonCount(0, 'data');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?search='.urlencode('JOHN.DOE@EXAMPLE.COM'));

        $response->assertStatus(200);
        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data')[0]['email'])->toBe('john.doe@example.com');
        expect($response->json('data')[0])->not->toHaveKeys(['email_enc', 'email_idx']);
    });

    test('returns employees with compliance alerts for dashboard overview', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->withExpiringComplianceCertifications()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
            'email' => 'alert@example.com',
        ]);

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
            'email' => 'clear@example.com',
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees/compliance-alerts');

        $response->assertOk()
            ->assertJsonCount(1, 'data');

        expect($response->json('data.0.email'))->toBe('alert@example.com')
            ->and(collect($response->json('data.0.expiring_documents'))->pluck('status')->all())
            ->toContain('expired');
    });

    test('compliance alerts endpoint paginates after alert filtering', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory(2)->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
        ]);

        Employee::factory()->withExpiringWorkPermit()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
            'email' => 'work-permit-alert@example.com',
            'nationalities' => ['TR'],
            'work_permit_expiry' => now()->addDays(5)->toDateString(),
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees/compliance-alerts?per_page=2');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.email', 'work-permit-alert@example.com')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 2);

        expect(collect($response->json('data.0.expiring_documents'))->pluck('type')->all())
            ->toContain('work_permit');
    });

    test('filters employee compliance alerts by alert status', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->withComplianceCertifications()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
            'email' => 'warning@example.com',
            'firearms_license_expiry' => now()->addDays(20)->toDateString(),
            'first_aid_cert_expiry' => now()->addDays(45)->toDateString(),
            'evacuation_cert_expiry' => now()->addDays(50)->toDateString(),
            'additional_certifications' => [
                [
                    'name' => 'Badge',
                    'issued_date' => now()->subMonth()->toDateString(),
                    'expiry_date' => now()->addDays(18)->toDateString(),
                    'issuer' => 'Customer Security',
                ],
            ],
        ]);

        Employee::factory()->withExpiringComplianceCertifications()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
            'email' => 'critical@example.com',
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees/compliance-alerts?compliance_status=warning');

        $response->assertOk()
            ->assertJsonCount(1, 'data');

        expect($response->json('data.0.email'))->toBe('warning@example.com');
    });

    test('returns 422 for invalid employee compliance alert status filter', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees/compliance-alerts?compliance_status=blocked');

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['compliance_status']);
    });

    test('rejects empty or non-scalar employee compliance alert status filters', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        foreach ([
            '/v1/employees/compliance-alerts?compliance_status=',
            '/v1/employees/compliance-alerts?compliance_status[]=warning',
        ] as $url) {
            $response = $this->withToken($this->token)->getJson($url);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['compliance_status']);
        }
    });

    test('compliance alerts endpoint paginates results and respects per_page', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory(3)->withExpiringComplianceCertifications()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees/compliance-alerts?per_page=2');

        $response->assertOk();

        expect($response->json('data'))->toHaveCount(2)
            ->and($response->json('meta'))->toHaveKey('current_page')
            ->and($response->json('meta.total'))->toBeGreaterThanOrEqual(2);
    });

    test('treats wildcard-only employee search input as a literal string', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'email' => 'john.doe@secpal.dev',
        ]);

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?search='.urlencode('%%%%%'));

        $response->assertStatus(200);
        expect($response->json('data'))->toHaveCount(0);
    });

    test('binds escaped like patterns for literal backslash wildcard employee searches', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'email' => 'foo\\%_bar@secpal.dev',
        ]);

        DB::enableQueryLog();

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees?search='.urlencode('foo\%_bar'));

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertOk();

        $bindings = collect($queries)
            ->pluck('bindings')
            ->flatten(1)
            ->filter(fn (mixed $binding): bool => is_string($binding));

        expect($bindings)->toContain('%'.LikePattern::escape('foo\%_bar').'%');
    });
});

describe('POST /v1/employees', function () {
    test('returns 401 when not authenticated', function (): void {
        $response = $this->postJson('/v1/employees', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee.write permission', function (): void {
        $response = $this->withToken($this->token)->postJson('/v1/employees', [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'john.doe@example.com',
            'date_of_birth' => '1990-01-15',

            'status' => 'pre_contract',

        ]);

        $response->assertStatus(403);
    });

    test('returns 422 when required fields are missing', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/employees', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'first_name',
                'last_name',
                'email',
                'date_of_birth',

                'status',

            ]);
    });

    test('returns 422 when frontend-required employee fields are missing', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'email' => 'john.doe@example.com',
                'status' => Employee::STATUS_PRE_CONTRACT,

            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'date_of_birth',

            ]);
    });

    test('personnel creation rejects employment terms even with a dedicated salary read grant', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');
        grantTenantTestPermission($this->membership, 'employees.read_salary');
        $this->withToken($this->token)->postJson('/v1/employees', [
            'first_name' => 'Nina', 'last_name' => 'Newhire', 'email' => 'nina@secpal.dev',
            'date_of_birth' => '1993-05-15', 'status' => Employee::STATUS_PRE_CONTRACT, 'hourly_rate' => '16.50',
        ])->assertUnprocessable()->assertJsonValidationErrors(['payload']);
        $this->assertDatabaseCount('employees', 0);
    });

    test('creates employee with auto-generated employee_number', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $locks = [];
        DB::listen(static function (QueryExecuted $query) use (&$locks): void {
            if (str_contains($query->sql, 'advisory_xact_lock_shared')
                && $query->bindings === [0x53454350, 0x544B454B]) {
                $locks[] = 'key lease';
            }
            if (str_contains($query->sql, 'from "tenants"') && str_ends_with($query->sql, 'for update')) {
                $locks[] = 'tenant row';
            }
        });

        $response = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                'first_name' => 'John',
                'last_name' => 'Doe',
                'email' => 'john.doe@example.com',
                'date_of_birth' => '1990-01-15',

                'status' => 'pre_contract',

                'sachkunde_type' => 'none',
                'work_permit_type' => 'none',
                'criminal_record_status' => 'valid',

            ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'data' => [
                    'id',
                    'employee_number',
                    'first_name',
                    'last_name',
                    'email',
                    'status',
                    'onboarding_workflow' => ['status'],
                ],
            ]);

        $tenantRowLock = array_search('tenant row', $locks, true);
        expect($tenantRowLock)->toBeInt()->toBeGreaterThan(0);
        expect($locks[$tenantRowLock - 1])->toBe('key lease');

        $employeeNumber = $response->json('data.employee_number');
        expect($employeeNumber)->toMatch('/^EMP-\d{4}-\d{4}$/');
        expect($response->json('data.status'))->toBe(Employee::STATUS_PRE_CONTRACT);
        expect($response->json('data.onboarding_workflow.status'))->toBe(Employee::WORKFLOW_STATUS_INVITED);
    });

    test('returns a neutral duplicate conflict for an existing personnel email', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $payload = [
            'first_name' => 'John',
            'last_name' => 'Doe',
            'email' => 'duplicate.employee@example.com',
            'date_of_birth' => '1990-01-15',

            'status' => 'pre_contract',

            'sachkunde_type' => 'none',
            'work_permit_type' => 'none',
            'criminal_record_status' => 'valid',

        ];

        $this->withToken($this->token)
            ->postJson('/v1/employees', $payload)
            ->assertCreated();

        $response = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                ...$payload,
                'first_name' => 'Jane',
                'last_name' => 'Smith',
            ]);

        $response->assertConflict()->assertJsonPath('code', 'DUPLICATE_RESOURCE');
    });

    test('generates unique employee_number per tenant', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $response1 = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                'first_name' => 'First',
                'last_name' => 'Employee',
                'email' => 'first@example.com',
                'date_of_birth' => '1990-01-01',

                'status' => 'pre_contract',

                'sachkunde_type' => 'none',
                'work_permit_type' => 'none',
                'criminal_record_status' => 'valid',

            ]);

        $response2 = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                'first_name' => 'Second',
                'last_name' => 'Employee',
                'email' => 'second@example.com',
                'date_of_birth' => '1992-02-02',

                'status' => 'pre_contract',

                'sachkunde_type' => 'none',
                'work_permit_type' => 'none',
                'criminal_record_status' => 'valid',

            ]);

        $number1 = $response1->json('data.employee_number');
        $number2 = $response2->json('data.employee_number');

        expect($number1)->not->toBe($number2);
        expect($number2)->toMatch('/^EMP-\d{4}-\d{4}$/');
    });

    test('restarts the employee number sequence for each selected Tenant', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');
        $otherTenant = Tenant::factory()->create();
        $otherUser = User::factory()->create();
        createTenantTestMembership($otherTenant, $otherUser, ['employees.create']);
        $payload = [
            'first_name' => 'Synthetic', 'last_name' => 'Employee', 'email' => 'employee@example.test',
            'date_of_birth' => '1990-01-01', 'status' => Employee::STATUS_PRE_CONTRACT,
        ];
        $number = sprintf('EMP-%s-0001', now()->format('Y'));
        $this->withToken($this->token)->postJson('/v1/employees', $payload)
            ->assertCreated()->assertJsonPath('data.employee_number', $number);
        Auth::forgetGuards();
        $this->withToken(issueTenantTestToken($otherUser))->postJson('/v1/employees', $payload)
            ->assertCreated()->assertJsonPath('data.employee_number', $number);
        expect(Employee::query()->where('employee_number', $number)->count())->toBe(2);
    });

    test('rejects direct retention field writes on employee creation', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                'first_name' => 'Rita',
                'last_name' => 'Retention',
                'email' => 'rita.retention@example.com',
                'date_of_birth' => '1990-01-15',

                'status' => Employee::STATUS_PRE_CONTRACT,

                'sachkunde_type' => 'none',
                'work_permit_type' => 'none',
                'criminal_record_status' => 'valid',

                'employment_end_date' => now()->toDateString(),
                'retention_period_end' => now()->addYears(3)->endOfYear()->toDateString(),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['payload']);

        $this->assertDatabaseMissing('employees', [
            'tenant_id' => $this->tenant->id,
            'email_idx' => Employee::emailBlindIndex($this->tenant->id, 'rita.retention@example.com'),
        ]);
    });

    test('rejects direct bwr workflow state writes on employee creation', function (): void {
        grantTenantTestPermission($this->membership, 'employees.create');

        $response = $this->withToken($this->token)
            ->postJson('/v1/employees', [
                'first_name' => 'Bianca',
                'last_name' => 'Bypass',
                'email' => 'bianca.bypass@example.com',
                'date_of_birth' => '1990-01-15',

                'status' => Employee::STATUS_PRE_CONTRACT,

                'sachkunde_type' => 'none',
                'work_permit_type' => 'none',
                'criminal_record_status' => 'valid',

                'bwr_status' => 'active',
                'bwr_registered_at' => now()->toDateString(),
                'bwr_submission_date' => now()->toDateString(),
                'bwr_notes' => 'bypassed note',
                'gender' => 'female',
                'addresses' => [
                    [
                        'street' => 'Hauptstrasse',
                        'house_number' => '42A',
                        'postal_code' => '10115',
                        'city' => 'Berlin',
                        'country' => 'DE',
                        'resided_from' => '2024-01-01',
                    ],
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['payload']);

        $this->assertDatabaseMissing('employees', [
            'tenant_id' => $this->tenant->id,
            'email_idx' => Employee::emailBlindIndex($this->tenant->id, 'bianca.bypass@example.com'),
        ]);
    });
});

describe('GET /v1/employees/{employee}', function () {
    test('returns 401 when not authenticated', function (): void {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->getJson("/v1/employees/{$employee->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employees.read permission', function (): void {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$employee->id}");

        $response->assertStatus(403);
    });

    test('returns the personnel profile without duplicating employment terms', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->withToken($this->token)->getJson("/v1/employees/{$employee->id}")->assertOk()
            ->assertJsonPath('data.id', $employee->id)
            ->assertJsonMissingPath('data.position')->assertJsonMissingPath('data.hourly_rate');
    });

    test('includes side resources only with their dedicated read permissions', function (bool $canReadSideResources): void {
        grantTenantTestPermission($this->membership, 'employees.read');
        if ($canReadSideResources) {
            grantTenantTestPermission($this->membership, 'employee_qualification.read');
        }

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);
        $employeeQualification = EmployeeQualification::factory()->create([
            'employee_id' => $employee->id,
            'qualification_id' => Qualification::factory()->create([
                'tenant_id' => $this->tenant->id,
            ])->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$employee->id}")
            ->assertOk();

        if ($canReadSideResources) {
            $response->assertJsonMissingPath('data.documents')->assertJsonPath('data.qualifications.0.id', $employeeQualification->id);

            return;
        }

        $response->assertJsonMissingPath('data.documents')
            ->assertJsonMissingPath('data.qualifications');
    })->with([false, true]);

    test('omits sensitive identifiers for managers without employees.read_sensitive', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'tax_id' => '12345678901',
            'social_security_number' => '65 123456 A 123',
            'id_document_number' => 'L01X00T47',
            'health_insurance_number' => 'AOK123456789',
            'work_permit_number' => 'WP-123456',
            'residence_permit_number' => 'RP-123456',
            'sachkunde_ihk_number' => 'IHK-123456',
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$employee->id}");

        $response->assertOk();
        expect($response->json('data'))->not->toHaveKeys([
            'tax_id',
            'social_security_number',
            'id_document_number',
            'health_insurance_number',
            'work_permit_number',
            'residence_permit_number',
            'sachkunde_ihk_number',
        ]);
    });

    test('returns sensitive identifiers for HR users with employees.read_sensitive', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');
        grantTenantTestPermission($this->membership, 'employees.read_sensitive');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'tax_id' => '12345678901',
            'social_security_number' => '65 123456 A 123',
            'id_document_number' => 'L01X00T47',
            'health_insurance_number' => 'AOK123456789',
            'work_permit_number' => 'WP-123456',
            'residence_permit_number' => 'RP-123456',
            'sachkunde_ihk_number' => 'IHK-123456',
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$employee->id}");

        $response->assertOk()
            ->assertJsonPath('data.tax_id', '12345678901')
            ->assertJsonPath('data.social_security_number', '65 123456 A 123')
            ->assertJsonPath('data.id_document_number', 'L01X00T47')
            ->assertJsonPath('data.health_insurance_number', 'AOK123456789')
            ->assertJsonPath('data.work_permit_number', 'WP-123456')
            ->assertJsonPath('data.residence_permit_number', 'RP-123456')
            ->assertJsonPath('data.sachkunde_ihk_number', 'IHK-123456');
    });

    test('omits salary fields without employees.read_salary', function (): void {
        $user = User::factory()->create();
        createTenantTestMembership($this->tenant, $user, ['employees.read']);
        $token = issueTenantTestToken($user);

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'hourly_rate' => '29.75',
        ]);

        $response = $this->withToken($token)
            ->getJson("/v1/employees/{$employee->id}");

        $response->assertOk();
        expect($response->json('data'))->not->toHaveKey('hourly_rate');
    });

    test('returns 404 when user tries to access employee from different tenant', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $otherTenant = Tenant::factory()->create();
        $employee = Employee::factory()->create([
            'tenant_id' => $otherTenant->id,
        ]);

        $response = $this->withToken($this->token)
            ->getJson("/v1/employees/{$employee->id}");

        $response->assertNotFound();
    });

    test('returns 404 for invalid employee id format', function (): void {
        grantTenantTestPermission($this->membership, 'employees.read');

        $response = $this->withToken($this->token)
            ->getJson('/v1/employees/1');

        $response->assertNotFound()
            ->assertExactJson([
                'message' => 'Resource not found.',
            ]);
    });
});

describe('PATCH /v1/employees/{employee}', function () {
    test('returns 401 when not authenticated', function (): void {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->patchJson("/v1/employees/{$employee->id}", [
            'weekly_hours' => 35,
        ]);

        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employee.write permission', function (): void {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'weekly_hours' => 35,
            ]);

        $response->assertStatus(403);
    });

    test('updates employee with valid data', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'birth_city' => 'Bremen',
            ]);

        $response->assertStatus(200);
        $response->assertJsonPath('data.birth_city', 'Bremen');
    });

    test('rejects salary updates without employees.read_salary permission', function (): void {
        $user = User::factory()->create();
        createTenantTestMembership($this->tenant, $user, ['employees.update']);
        $token = issueTenantTestToken($user);

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'hourly_rate' => 15.50,
        ]);

        $response = $this->withToken($token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'hourly_rate' => 19.75,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['hourly_rate']);

        expect($employee->fresh()->hourly_rate)->toBe(15.5);
    });

    test('rejects blank address rows without deleting existing address history', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->withAddressHistory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $existingAddressIds = $employee->addresses()->orderBy('id')->pluck('id')->all();

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'addresses' => [
                    [
                        'street' => '',
                        'house_number' => '',
                        'postal_code' => '',
                        'city' => '',
                        'supplement' => '',
                        'country' => null,
                        'resided_from' => null,
                        'resided_until' => null,
                    ],
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['addresses.0']);

        expect($employee->addresses()->orderBy('id')->pluck('id')->all())
            ->toBe($existingAddressIds);
    });

    test('treats addresses null as a no-op for existing address history', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->withAddressHistory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $existingAddressIds = $employee->addresses()->orderBy('id')->pluck('id')->all();

        expect($existingAddressIds)->not->toBeEmpty();

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'addresses' => null,
            ]);

        $response->assertOk();

        expect($employee->fresh()->addresses()->orderBy('id')->pluck('id')->all())
            ->toBe($existingAddressIds);
    });

    test('rejects an address row where all fields are empty', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $existingCount = $employee->addresses()->count();

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'addresses' => [
                    ['street' => null, 'house_number' => null, 'postal_code' => null, 'city' => null, 'supplement' => null, 'country' => null, 'resided_from' => null, 'resided_until' => null],
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['addresses.0']);

        expect($employee->fresh()->addresses()->count())->toBe($existingCount);
    });

    test('rejects an address row where all fields are blank strings', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $existingCount = $employee->addresses()->count();

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'addresses' => [
                    ['street' => '   ', 'house_number' => '', 'postal_code' => '', 'city' => '', 'supplement' => '', 'country' => null, 'resided_from' => null, 'resided_until' => null],
                ],
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['addresses.0']);

        expect($employee->fresh()->addresses()->count())->toBe($existingCount);
    });

    test('rejects addresses null for employees that require a current BWR address', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->withAddressHistory()->create([
            'tenant_id' => $this->tenant->id,

            'bwr_status' => 'pending',
        ]);

        $existingAddressIds = $employee->addresses()->orderBy('id')->pluck('id')->all();

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'addresses' => null,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['addresses']);

        expect($employee->fresh()->addresses()->orderBy('id')->pluck('id')->all())
            ->toBe($existingAddressIds);
    });

    test('rejects direct status changes via patch', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'status' => Employee::STATUS_TERMINATED,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        expect($employee->fresh()->status)->toBe(Employee::STATUS_ACTIVE);
    });

    test('rejects null status via patch', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'status' => Employee::STATUS_ACTIVE,
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'status' => null,
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        expect($employee->fresh()->status)->toBe(Employee::STATUS_ACTIVE);
    });

    test('rejects direct bwr field changes via patch and preserves audit trail invariants', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'bwr_status' => 'pending',
            'bwr_id' => null,
            'bwr_notes' => null,
            'bwr_registered_at' => null,
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'bwr_status' => 'active',
                'bwr_id' => '1234567',
                'bwr_notes' => 'Attempted bypass',
                'bwr_registered_at' => now()->toDateString(),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'bwr_status' => 'BWR fields must be recorded through the personnel evidence endpoint.',
                'bwr_id',
                'bwr_notes',
                'bwr_registered_at',
            ]);

        $employee->refresh();

        expect($employee->bwr_status)->toBe('pending')
            ->and($employee->bwr_id)->toBeNull()
            ->and($employee->bwr_notes)->toBeNull()
            ->and($employee->bwr_registered_at)->toBeNull();

        $this->assertDatabaseMissing('activity_log', [
            'description' => 'BWR status updated',
            'subject_type' => Employee::class,
            'subject_id' => $employee->id,
        ]);
    });

    test('rejects direct retention field changes via patch', function (): void {
        grantTenantTestPermission($this->membership, 'employees.update');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

            'employment_end_date' => null,
            'retention_period_end' => null,
        ]);

        $response = $this->withToken($this->token)
            ->patchJson("/v1/employees/{$employee->id}", [
                'employment_end_date' => now()->toDateString(),
                'retention_period_end' => now()->addYears(3)->endOfYear()->toDateString(),
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'employment_end_date',
                'retention_period_end',
            ]);

        $employee->refresh();

        expect($employee->employment_end_date)->toBeNull()
            ->and($employee->retention_period_end)->toBeNull();
    });
});

test('exposes the evidence-based BWR endpoint and excludes the legacy export capability', function (): void {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($route): bool => str_contains($route->uri(), '/bwr/'));
    expect($routes->pluck('uri')->values()->all())->toBe(['v1/employees/{employee}/bwr/evidence'])
        ->and($routes->first()?->methods())->toBe(['POST'])
        ->and(DB::table('access_permissions')->where('code', 'employees.export')->exists())->toBeFalse();
});

describe('DELETE /v1/employees/{employee}', function () {
    test('returns 401 when not authenticated', function (): void {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->deleteJson("/v1/employees/{$employee->id}");
        $response->assertStatus(401);
    });

    test('returns 403 when user lacks employees.delete permission', function (): void {
        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->withToken($this->token)
            ->deleteJson("/v1/employees/{$employee->id}");

        $response->assertStatus(403);
    });

    test('soft deletes employee with valid permission', function (): void {
        grantTenantTestPermission($this->membership, 'employees.delete');

        $employee = Employee::factory()->create([
            'tenant_id' => $this->tenant->id,

        ]);

        $response = $this->withToken($this->token)
            ->deleteJson("/v1/employees/{$employee->id}");

        $response->assertNoContent();
        expect(Employee::withTrashed()->find($employee->id)->deleted_at)->not->toBeNull();
    });

    test('deleting a personnel record preserves the independently authorized account in another Tenant', function (): void {
        grantTenantTestPermission($this->membership, 'employees.delete');
        $user = User::factory()->create();
        $employee = Employee::factory()->create(['tenant_id' => $this->tenant->id]);
        app(App\Services\TenantMembershipService::class)->link($this->tenant->id, $user->id, $employee->id);
        $other = Tenant::factory()->create();
        $otherMembership = createTenantTestMembership($other, $user, ['customers.read']);
        $otherToken = issueTenantTestToken($user);

        $this->withToken($this->token)->deleteJson("/v1/employees/{$employee->id}")->assertNoContent();
        expect(Employee::withTrashed()->findOrFail($employee->id)->trashed())->toBeTrue()
            ->and(User::query()->whereKey($user->id)->exists())->toBeTrue()
            ->and($otherMembership->fresh()->state->value)->toBe('active');
        Auth::forgetGuards();
        $this->withToken($otherToken)->getJson('/v1/customers')->assertOk();
    });
});
