<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use App\Models\Employee;
use App\Models\TenantMembership;
use App\Repositories\EmploymentRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;

final readonly class InvitationEmployeeLink
{
    public function __construct(
        private EmploymentRepository $employment,
        private TenantMembershipRepository $memberships,
        private AccessAssignmentService $access,
    ) {}

    /** The caller holds the issuer and intended account fences. */
    public function authorize(TenantMembership $issuer, string $employeeId, ?string $intendedAccount): Employee
    {
        $tenantId = $issuer->tenant_id;
        if (! $this->access->allows($issuer, 'memberships.link_employee', AccessScope::tenant())) {
            throw new AuthorizationException;
        }
        try {
            $this->employment->lockEmployee($tenantId, $employeeId);
            $employee = Employee::query()->where('tenant_id', $tenantId)->findOrFail($employeeId);
        } catch (ModelNotFoundException) {
            throw new AuthorizationException;
        }
        $currentLink = $intendedAccount === null ? null : $this->memberships->find($tenantId, $intendedAccount)?->employee_id;
        if (($currentLink !== null && $currentLink !== $employeeId)
            || array_diff($this->memberships->usersForEmployee($tenantId, $employeeId), [$intendedAccount]) !== []) {
            throw new AuthorizationException;
        }

        return $employee;
    }

    public function hasEmploymentBasis(Employee $employee): bool
    {
        $basis = $this->employment->basis($employee->tenant_id, $employee->id, now()->toImmutable());

        return $basis['current'] !== null || $basis['future'] !== null;
    }
}
