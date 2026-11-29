<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Employee;
use App\Models\EmployeeQualification;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\EmployeeQualificationPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('requires the action permission and rejects a mismatched actor or tenant', function (?string $permission): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $employee = Employee::factory()->for($tenant)->create();
    $qualification = EmployeeQualification::factory()->for($employee)->create();
    $foreign = Employee::factory()->for(Tenant::factory())->create();

    bindTenantTestMembership(createTenantTestMembership($tenant, $actor, $permission === null ? ['employees.read'] : [$permission]));
    $policy = app(EmployeeQualificationPolicy::class);
    $read = $permission === 'employee_qualification.read';
    $write = $permission === 'employee_qualification.write';

    expect($policy->viewAny($actor, $employee))->toBe($read)
        ->and($policy->view($actor, $qualification))->toBe($read)
        ->and($policy->create($actor, $employee))->toBe($write)
        ->and($policy->update($actor, $qualification))->toBe($write)
        ->and($policy->delete($actor, $qualification))->toBe($write)
        ->and($policy->viewAny($actor, $foreign))->toBeFalse()
        ->and($policy->create($actor, $foreign))->toBeFalse()
        ->and($policy->view(User::factory()->create(), $qualification))->toBeFalse();

    bindTenantTestMembership(null);
    expect($policy->view($actor, $qualification))->toBeFalse()
        ->and($policy->update($actor, $qualification))->toBeFalse();
})->with([null, 'employee_qualification.read', 'employee_qualification.write']);
