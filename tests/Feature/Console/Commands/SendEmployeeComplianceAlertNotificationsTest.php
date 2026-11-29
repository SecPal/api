<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Mail\EmployeeComplianceAlertMail;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\TenantKey;
use App\Models\User;
use App\Services\EmploymentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

/**
 * @property Tenant $tenant
 */
beforeEach(function (): void {
    Mail::fake();

    incrementTestKekCounter();
    TenantKey::setKekPath(getTestKekPath());
    TenantKey::generateKek();

    $this->tenant = Tenant::factory()->create();

});

afterEach(function (): void {
    cleanupTestKekFile();
    TenantKey::setKekPath(null);
});

function startComplianceAlertEmployment(Employee $employee, CarbonImmutable $from, ?CarbonImmutable $until = null): void
{
    $agreement = EmployeeDocument::factory()->contract()->for($employee)->create();
    app(EmploymentService::class)->start(
        $employee->tenant_id, $employee->id, $from, $until, $agreement->id,
        ['contract_type' => 'full_time', 'position' => 'Synthetic employee', 'weekly_hours' => 38],
    );
}

test('employee compliance alert command sends warning notifications 30 days before expiry', function (): void {
    $user = User::factory()->create([
        'email' => 'warning.employee@example.com',
    ]);

    $employee = Employee::factory()->withComplianceCertifications()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'warning.employee@example.com',
        'status' => Employee::STATUS_PRE_CONTRACT,
        'firearms_license_expiry' => now()->addDays(30)->toDateString(),
        'first_aid_cert_expiry' => now()->addDays(60)->toDateString(),
        'evacuation_cert_expiry' => now()->addDays(60)->toDateString(),
        'additional_certifications' => null,
    ]);

    createTenantTestMembership($this->tenant, $user, ['employees.read'], $employee);
    startComplianceAlertEmployment($employee, now()->toImmutable()->subDay());

    Artisan::call('employees:send-compliance-alert-notifications');

    Mail::assertQueued(EmployeeComplianceAlertMail::class, function (EmployeeComplianceAlertMail $mail) use ($employee): bool {
        return $mail->employee->is($employee)
            && $mail->severity === 'warning'
            && count($mail->content()->with['documents']) === 1;
    });
});

test('employee compliance alert command sends critical notifications 7 days before expiry', function (): void {
    $user = User::factory()->create([
        'email' => 'critical.employee@example.com',
    ]);

    $employee = Employee::factory()->withComplianceCertifications()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'critical.employee@example.com',
        'status' => Employee::STATUS_PRE_CONTRACT,
        'firearms_license_expiry' => now()->addDays(7)->toDateString(),
        'first_aid_cert_expiry' => now()->addDays(60)->toDateString(),
        'evacuation_cert_expiry' => now()->addDays(60)->toDateString(),
        'additional_certifications' => null,
    ]);

    createTenantTestMembership($this->tenant, $user, ['employees.read'], $employee);
    startComplianceAlertEmployment($employee, now()->toImmutable()->subDay());

    Artisan::call('employees:send-compliance-alert-notifications');

    Mail::assertQueued(EmployeeComplianceAlertMail::class, function (EmployeeComplianceAlertMail $mail) use ($employee): bool {
        return $mail->employee->is($employee)
            && $mail->severity === 'critical';
    });
});

test('employee compliance alert command sends expired notifications on first day after expiry', function (): void {
    $user = User::factory()->create([
        'email' => 'expired.employee@example.com',
    ]);

    $employee = Employee::factory()->withComplianceCertifications()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'expired.employee@example.com',
        'status' => Employee::STATUS_PRE_CONTRACT,
        'firearms_license_expiry' => now()->subDay()->toDateString(),
        'first_aid_cert_expiry' => now()->addDays(60)->toDateString(),
        'evacuation_cert_expiry' => now()->addDays(60)->toDateString(),
        'additional_certifications' => null,
    ]);

    createTenantTestMembership($this->tenant, $user, ['employees.read'], $employee);
    startComplianceAlertEmployment($employee, now()->toImmutable()->subDay());

    Artisan::call('employees:send-compliance-alert-notifications');

    Mail::assertQueued(EmployeeComplianceAlertMail::class, function (EmployeeComplianceAlertMail $mail) use ($employee): bool {
        return $mail->employee->is($employee)
            && $mail->severity === 'expired';
    });
});

test('employee compliance alert command dry run does not send mails', function (): void {
    $user = User::factory()->create([
        'email' => 'dry-run.employee@example.com',
    ]);

    $employee = Employee::factory()->withComplianceCertifications()->create([
        'tenant_id' => $this->tenant->id,
        'email' => 'dry-run.employee@example.com',
        'status' => Employee::STATUS_PRE_CONTRACT,
        'firearms_license_expiry' => now()->addDays(7)->toDateString(),
        'additional_certifications' => null,
    ]);

    createTenantTestMembership($this->tenant, $user, ['employees.read'], $employee);
    startComplianceAlertEmployment($employee, now()->toImmutable()->subDay());

    Artisan::call('employees:send-compliance-alert-notifications', ['--dry-run' => true]);

    Mail::assertNothingQueued();
});

test('employee compliance alert command skips employees without user accounts or email', function (): void {
    Employee::factory()->withComplianceCertifications()->create([
        'tenant_id' => $this->tenant->id,
        'email' => null,
        'status' => Employee::STATUS_ACTIVE,
        'firearms_license_expiry' => now()->addDays(7)->toDateString(),
        'additional_certifications' => null,
    ]);

    Artisan::call('employees:send-compliance-alert-notifications');

    Mail::assertNothingQueued();
});

it('excludes scheduled or expired employment even when a separate grant keeps membership active', function (bool $future): void {
    $employee = Employee::factory()->withComplianceCertifications()->create([
        'tenant_id' => $this->tenant->id,
        'status' => Employee::STATUS_ACTIVE,
        'firearms_license_expiry' => now()->addDays(7)->toDateString(),
        'additional_certifications' => null,
    ]);
    createTenantTestMembership($this->tenant, User::factory()->create(), ['employees.read'], $employee);
    $now = now()->toImmutable();
    startComplianceAlertEmployment($employee, $future ? $now->addDay() : $now->subDays(2), $future ? null : $now->subDay());

    expect(Artisan::call('employees:send-compliance-alert-notifications'))->toBe(0);
    Mail::assertNothingQueued();
})->with([true, false]);
