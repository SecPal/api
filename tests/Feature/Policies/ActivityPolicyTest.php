<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Activity;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use App\Models\Tenant;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Services\Access\AccessScope;
use App\Services\EmployeeEstablishmentAssignmentService;
use App\Services\EmploymentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

it('restricts Employee activities to the Establishment effective when the event occurred', function (): void {
    $tenant = Tenant::factory()->create();
    $first = createTestEstablishment($tenant, 'First branch');
    $second = createTestEstablishment($tenant, 'Second branch');
    $employee = Employee::factory()->create(['tenant_id' => $tenant->id]);
    $evidence = EmployeeDocument::factory()->contract()->create(['employee_id' => $employee->id]);
    $member = createTenantTestMembership($tenant, User::factory()->create(), ['qualification.read']);
    $start = now()->toImmutable()->addSeconds(3)->startOfSecond();
    $move = $start->addDay();
    $end = $move->addDay();

    DB::transaction(function () use ($tenant, $first, $second, $employee, $evidence, $start, $move, $end): void {
        $assignments = app(EmployeeEstablishmentAssignmentService::class);
        app(EmploymentService::class)->start($tenant->id, $employee->id, $start, $end, $evidence->id, ['contract_type' => 'full_time']);
        $initial = $assignments->schedule($tenant->id, $employee->id, $first->id, $start, $end);
        $assignments->schedule($tenant->id, $employee->id, $second->id, $move, $end, $initial->id);
    });

    $policy = app(ActivityPolicy::class);
    expect(fn () => $policy->visibleTo($member))->toThrow(AuthorizationException::class);
    grantTenantTestPermission($member, 'activity_log.read', AccessScope::establishment($first->id));
    $record = fn ($at): Activity => Activity::factory()->create([
        'tenant_id' => $tenant->id, 'log_name' => 'employee_changes', 'subject_type' => Employee::class,
        'subject_id' => $employee->id, 'created_at' => $at,
    ]);
    $before = $record($move->subSecond());
    $after = $record($move);
    $outside = $record($end);
    $this->travelTo($end->addSecond());

    expect($policy->visibleTo($member)->whereKey([$before->id, $after->id, $outside->id])->pluck('id')->all())
        ->toBe([$before->id]);
});
