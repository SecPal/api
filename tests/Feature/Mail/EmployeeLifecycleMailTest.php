<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\ContractEndingSoonMail;
use App\Mail\EmployeeComplianceAlertMail;
use App\Mail\QualificationExpiringMail;
use App\Models\Employee;
use App\Models\EmployeeQualification;
use App\Models\Qualification;
use App\Models\Tenant;
use App\Models\TenantKey;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * @property Tenant $tenant
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('app.frontend_url', 'https://app.secpal.dev');
    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();
});

afterEach(function () {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

test('employee lifecycle mail subjects resolve in English', function () {
    app()->setLocale('en');

    expect(__('emails.contract_ending_soon.subject'))->toBe('Employment contract reminder')
        ->and(__('emails.qualification_expiring.qualification_fallback'))->toBe('Qualification')
        ->and(__('emails.qualification_expiring.subject', ['qualification_name' => 'First Aid']))
        ->toBe('Qualification Expiring Soon: First Aid');
});

test('employee lifecycle mail subjects resolve in German', function () {
    app()->setLocale('de');

    expect(__('emails.contract_ending_soon.subject'))->toBe('Erinnerung zu Ihrem Arbeitsvertrag')
        ->and(__('emails.qualification_expiring.qualification_fallback'))->toBe('Qualifikation')
        ->and(__('emails.qualification_expiring.subject', ['qualification_name' => 'Erste Hilfe']))
        ->toBe('Qualifikation läuft bald ab: Erste Hilfe');
});

test('contract ending soon mail has correct content', function () {
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Alice',
        'last_name' => 'Brown',
        'email' => 'alice.brown.ending@secpal.dev',
        'status' => Employee::STATUS_ACTIVE,
        'termination_date' => now()->addDays(30),
    ]);

    $mail = new ContractEndingSoonMail($employee, now()->toImmutable()->addDays(30));

    $content = $mail->content();
    expect($content->markdown)->toBe('emails.employees.contract-ending-soon');
});

test('contract ending soon mail contains future termination date', function () {
    $futureDate = now()->addDays(45);
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'termination_date' => $futureDate,
    ]);

    $mail = new ContractEndingSoonMail($employee, $futureDate->toImmutable());

    expect($mail->end->format('Y-m-d'))->toBe($futureDate->format('Y-m-d'));
});

test('qualification expiring mail has correct content', function () {
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Charlie',
        'last_name' => 'Wilson',
        'email' => 'charlie.wilson.qual@secpal.dev',
        'status' => Employee::STATUS_ACTIVE,
    ]);

    $qualification = Qualification::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'First Aid Certificate',
        'code' => 'FIRST-AID',
        'is_active' => true,
    ]);

    $empQual = EmployeeQualification::create([
        'employee_id' => $employee->id,
        'qualification_id' => $qualification->id,
        'obtained_date' => now()->subYears(2),
        'expiry_date' => now()->addDays(30),
        'status' => EmployeeQualification::STATUS_EXPIRING,
    ]);

    $mail = new QualificationExpiringMail($empQual);

    $content = $mail->content();
    expect($content->markdown)->toBe('emails.employees.qualification-expiring');
});

test('qualification expiring mail contains qualification data', function () {
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
    ]);

    $qualification = Qualification::create([
        'tenant_id' => $this->tenant->id,
        'name' => 'Safety Training',
        'code' => 'SAFETY-001',
        'is_active' => true,
    ]);

    $expiryDate = now()->addDays(25);
    $empQual = EmployeeQualification::create([
        'employee_id' => $employee->id,
        'qualification_id' => $qualification->id,
        'obtained_date' => now()->subYears(1),
        'expiry_date' => $expiryDate,
        'status' => EmployeeQualification::STATUS_EXPIRING,
        'certificate_number' => 'CERT-12345',
        'issuing_authority' => 'Test Authority',
    ]);

    $mail = new QualificationExpiringMail($empQual);

    expect($mail->qualification->qualification->name)->toBe('Safety Training');
    expect($mail->qualification->certificate_number)->toBe('CERT-12345');
    expect($mail->qualification->issuing_authority)->toBe('Test Authority');
});

test('employee compliance alert mail has correct content', function () {
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Taylor',
        'last_name' => 'Alert',
        'email' => 'taylor.alert@secpal.dev',
        'status' => Employee::STATUS_ACTIVE,
    ]);

    $mail = new EmployeeComplianceAlertMail($employee, [
        [
            'type' => 'firearms_license',
            'label' => 'Firearms License',
            'expiry' => now()->addDays(7)->toDateString(),
            'status' => 'critical',
            'days_until_expiry' => 7,
        ],
    ], 'critical');

    $content = $mail->content();
    expect($content->markdown)->toBe('emails.employees.compliance-alert');
});

test('employee compliance alert mail stores provided severity and documents', function () {
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'severity.alert@secpal.dev',
        'status' => Employee::STATUS_ACTIVE,
    ]);

    $documents = [
        [
            'type' => 'firearms_license',
            'label' => 'Firearms License',
            'expiry' => now()->subDay()->toDateString(),
            'status' => 'expired',
            'days_until_expiry' => -1,
        ],
    ];

    $mail = new EmployeeComplianceAlertMail($employee, $documents, 'expired');

    expect($mail->employee->id)->toBe($employee->id);
    expect($mail->content()->with['documents'])->toBe($documents);
    expect($mail->severity)->toBe('expired');
});

test('employee compliance alert mail envelope subject contains translated severity', function () {
    app()->setLocale('en');

    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'envelope.test@secpal.dev',
        'status' => Employee::STATUS_ACTIVE,
    ]);

    $mail = new EmployeeComplianceAlertMail($employee, [], 'critical');

    $subject = $mail->envelope()->subject;
    expect($subject)->toBe('Compliance documents require attention: critical');
});
