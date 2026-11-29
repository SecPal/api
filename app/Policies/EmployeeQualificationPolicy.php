<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Policies;

use App\Models\Employee;
use App\Models\EmployeeQualification;
use App\Models\User;

final readonly class EmployeeQualificationPolicy
{
    public function __construct(private EmployeePolicy $employees) {}

    public function viewAny(User $user, Employee $employee): bool
    {
        return $this->employees->allows($user, $employee, 'employee_qualification.read');
    }

    public function view(User $user, EmployeeQualification $employeeQualification): bool
    {
        $employee = $employeeQualification->employee;

        return $employee !== null && $this->viewAny($user, $employee);
    }

    public function create(User $user, Employee $employee): bool
    {
        return $this->employees->allows($user, $employee, 'employee_qualification.write');
    }

    public function update(User $user, EmployeeQualification $employeeQualification): bool
    {
        $employee = $employeeQualification->employee;

        return $employee !== null && $this->create($user, $employee);
    }

    public function delete(User $user, EmployeeQualification $employeeQualification): bool
    {
        return $this->update($user, $employeeQualification);
    }
}
