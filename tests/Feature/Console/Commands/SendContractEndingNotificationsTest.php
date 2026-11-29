<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later
declare(strict_types=1);

use App\Mail\ContractEndingSoonMail;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Organization\EstablishmentVersion;
use App\Models\Tenant;
use App\Models\User;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use App\Services\EstablishmentService;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Mail::fake();
    $this->tenant = Tenant::factory()->create();
    $this->site = app(EstablishmentService::class)->create($this->tenant->id, 'Training', null, [
        'street' => 'Hafenstraße', 'house_number' => '12', 'city' => 'Bremen', 'postal_code' => '28217', 'country' => 'DE',
    ]);
});

function noticeEmployment(EstablishmentVersion $site, ?CarbonImmutable $until, bool $linked = true): Employee
{
    $employee = Employee::factory()->preContract()->create(['tenant_id' => $site->tenant_id]);
    if ($linked) {
        app(TenantMembershipService::class)->link($site->tenant_id, User::factory()->create()->id, $employee->id);
    }
    $agreement = EmployeeDocument::factory()->contract()->create(['employee_id' => $employee->id]);
    DB::transaction(function () use ($site, $employee, $agreement, $until): void {
        app(EmploymentService::class)->start($site->tenant_id, $employee->id, $site->effective_at, $until, $agreement->id, [
            'contract_type' => 'full_time',
        ]);
        app(EmployeeEstablishmentAssignmentService::class)->schedule(
            $site->tenant_id, $employee->id, $site->establishment_id, $site->effective_at, $until,
        );
    });

    return $employee;
}

it('sends reminders for the recorded employment boundary seven days ahead', function (): void {
    $expiry = now()->toImmutable()->addDays(7)->startOfDay();
    $first = noticeEmployment($this->site, $expiry);
    noticeEmployment($this->site, $expiry);
    noticeEmployment($this->site, $expiry->addDay());
    noticeEmployment($this->site, null);
    noticeEmployment($this->site, $expiry, linked: false);

    $this->artisan('employees:send-contract-ending-notifications')->assertSuccessful();

    Mail::assertQueued(ContractEndingSoonMail::class, 2);
    Mail::assertQueued(ContractEndingSoonMail::class, static fn (ContractEndingSoonMail $mail): bool => $mail->employee->id === $first->id
        && $mail->end->equalTo($expiry));
});

it('leaves the queue empty in dry-run mode', function (): void {
    noticeEmployment($this->site, now()->toImmutable()->addDays(7)->startOfDay());
    $this->artisan('employees:send-contract-ending-notifications', ['--dry-run' => true])->assertSuccessful();
    Mail::assertNothingQueued();
});
