<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\EmployeePolicy;
use App\Services\Access\AccessScope;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('limits Employee rights and list visibility to their applicable Establishment assignment', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $allowed = Employee::factory()->create(['tenant_id' => $tenant->id]);
    $unassigned = Employee::factory()->create(['tenant_id' => $tenant->id]);
    $foreign = Employee::factory()->create();
    $establishment = createTestEstablishment($tenant);
    $evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $allowed->id]);
    $start = now()->toImmutable()->addSecond();
    $end = $start->addDay();
    DB::transaction(function () use ($tenant, $allowed, $evidence, $establishment, $start, $end): void {
        app(EmploymentService::class)->start($tenant->id, $allowed->id, $start, $end, $evidence->id,
            ['contract_type' => 'full_time', 'weekly_hours' => 38]);
        app(EmployeeEstablishmentAssignmentService::class)->schedule($tenant->id, $allowed->id, $establishment->id, $start, $end);
    });
    $membership = createTenantTestMembership($tenant, $actor, ['qualification.read']);
    grantTenantTestPermission($membership, 'employees.read', AccessScope::establishment($establishment->id));
    grantTenantTestPermission($membership, 'employees.update', AccessScope::establishment($establishment->id));
    bindTenantTestMembership($membership);
    $policy = app(EmployeePolicy::class);

    $this->travelTo($start);
    expect($policy->view($actor, $allowed))->toBeTrue()
        ->and($policy->update($actor, $allowed))->toBeTrue()
        ->and($policy->delete($actor, $allowed))->toBeFalse()
        ->and($policy->view($actor, $unassigned))->toBeFalse()
        ->and($policy->view($actor, $foreign))->toBeFalse()
        ->and($policy->visible($actor)->pluck('id')->all())->toBe([$allowed->id]);

    $this->travelTo($end);
    expect($policy->view($actor, $allowed))->toBeFalse()
        ->and($policy->visible($actor)->exists())->toBeFalse();
});

it('applies explicit self-service read only to the linked Employee record', function (): void {
    $tenant = Tenant::factory()->create();
    $actor = User::factory()->create();
    $employee = Employee::factory()->create(['tenant_id' => $tenant->id]);
    $other = Employee::factory()->create(['tenant_id' => $tenant->id]);
    $membership = createTenantTestMembership($tenant, $actor, ['qualification.read'], $employee);
    bindTenantTestMembership($membership);
    $policy = app(EmployeePolicy::class);
    expect($policy->view($actor, $employee))->toBeFalse();

    grantTenantTestPermission($membership, 'employee.profile.read', AccessScope::linkedEmployee($employee->id));
    expect($policy->view($actor, $employee))->toBeTrue()
        ->and($policy->view($actor, $other))->toBeFalse()
        ->and($policy->viewAny($actor))->toBeFalse()
        ->and($policy->update($actor, $employee))->toBeFalse();
    bindTenantTestMembership(null);
    expect($policy->view($actor, $employee))->toBeFalse();
});
