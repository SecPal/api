<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Models\Employee;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->tenant = Tenant::factory()->create();
});

test('employee observer updates blind indexes when encrypted fields change', function () {
    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'first_name' => 'Original',
        'last_name' => 'Name',
        'status' => Employee::STATUS_ACTIVE,
    ]);

    $originalFirstNameIdx = $employee->first_name_idx;
    $originalLastNameIdx = $employee->last_name_idx;

    // Update encrypted fields
    $employee->first_name = 'Updated';
    $employee->last_name = 'Changed';
    $employee->save();

    // Indexes should be updated
    $employee->refresh();
    expect($employee->first_name_idx)->not->toBe($originalFirstNameIdx);
    expect($employee->last_name_idx)->not->toBe($originalLastNameIdx);
});

test('personnel updates never initialize an account', function () {
    Mail::fake();

    $employee = Employee::factory()->create([
        'tenant_id' => $this->tenant->id,
        'status' => Employee::STATUS_ACTIVE,
    ]);

    // Update non-status field
    $employee->employee_number = 'NEW-001';
    $employee->save();

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('tenant_memberships', 0);
    Mail::assertNothingQueued();
});
