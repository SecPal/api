<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Policies;

use App\Http\Middleware\BindActiveMembership;
use App\Models\Employee;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use App\Services\EmployeeEstablishmentAssignmentService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class EmployeePolicy
{
    public function __construct(
        private AccessAssignmentService $access,
        private EmployeeEstablishmentAssignmentService $establishments,
    ) {}

    public function viewAny(User $user): bool
    {
        $membership = $this->membership($user);

        return $membership !== null && $this->access->scopesFor($membership, 'employees.read') !== [];
    }

    public function view(User $user, Employee $employee): bool
    {
        $membership = $this->membership($user);

        return $membership !== null && $membership->tenant_id === $employee->tenant_id
            && (($membership->employee_id === $employee->id && $this->access->allows(
                $membership, 'employee.profile.read', AccessScope::linkedEmployee($employee->id),
            )) || $this->allows($user, $employee, 'employees.read'));
    }

    public function update(User $user, Employee $employee): bool
    {
        return $this->allows($user, $employee, 'employees.update');
    }

    public function delete(User $user, Employee $employee): bool
    {
        return $this->allows($user, $employee, 'employees.delete');
    }

    public function confirmOnboarding(User $user, Employee $employee): bool
    {
        return $this->allows($user, $employee, 'onboarding.confirm');
    }

    public function allows(User $user, Employee $employee, string $permission): bool
    {
        $membership = $this->membership($user);
        if ($membership === null || $membership->tenant_id !== $employee->tenant_id) {
            return false;
        }
        if ($this->access->allows($membership, $permission, AccessScope::tenant())) {
            return true;
        }

        $assignment = $this->establishments->at($employee->tenant_id, $employee->id, now());

        return $assignment !== null && $this->access->allows(
            $membership, $permission, AccessScope::establishment($assignment['establishment']->establishment_id),
        );
    }

    /** @return Builder<Employee> */
    public function visible(User $user): Builder
    {
        $membership = $this->membership($user) ?? throw new AuthorizationException;
        $scopes = $this->access->scopesFor($membership, 'employees.read');
        if ($scopes === []) {
            throw new AuthorizationException;
        }
        $employees = Employee::query()->where('employees.tenant_id', $membership->tenant_id);
        if (array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant)) {
            return $employees;
        }

        return $this->inEstablishments($employees, array_map(static fn (AccessScope $scope): ?string => $scope->id, $scopes));
    }

    /** @param Builder<Employee> $employees
     * @param  list<?string>  $ids
     * @return Builder<Employee>
     */
    public function inEstablishments(Builder $employees, array $ids): Builder
    {
        return $employees->whereExists(static function (QueryBuilder $assignment) use ($ids): void {
            $assignment->from('employee_establishment_assignments as assignment')
                ->whereColumn('assignment.tenant_id', 'employees.tenant_id')
                ->whereColumn('assignment.employee_id', 'employees.id')
                ->whereNull('assignment.cancelled_at')
                ->whereIn('assignment.establishment_id', $ids)
                ->whereRaw('assignment.effective_range @> ?::timestamptz', [now()->format('Y-m-d H:i:s.uP')]);
        });
    }

    private function membership(User $actor): ?TenantMembership
    {
        $membership = BindActiveMembership::optional(request());

        return $membership?->user_id === $actor->id ? $membership : null;
    }
}
