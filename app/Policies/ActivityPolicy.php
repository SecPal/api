<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Policies;

use App\Models\Activity;
use App\Models\Employee;
use App\Models\Organization\CustomerEstablishment;
use App\Models\Organization\Establishment;
use App\Models\Organization\Site;
use App\Models\TenantMembership;
use App\Models\User;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final readonly class ActivityPolicy
{
    public function __construct(private AccessAssignmentService $access) {}

    /** @return Builder<Activity> */
    public function visibleTo(TenantMembership $membership): Builder
    {
        $scopes = $this->access->scopesFor($membership, 'activity_log.read');
        if ($scopes === []) {
            throw new AuthorizationException;
        }

        $query = Activity::query()->where('tenant_id', $membership->tenant_id);
        if (! array_any($scopes, static fn (AccessScope $scope): bool => $scope->type === AccessScopeType::Tenant)) {
            $establishments = array_map(static fn (AccessScope $scope): ?string => $scope->id, $scopes);
            $query->where(static function (Builder $query) use ($establishments): void {
                $query->where(static fn (Builder $resources) => $resources
                    ->whereIn('subject_type', [Establishment::class, Site::class, CustomerEstablishment::class])
                    ->whereIn('properties->'.Activity::ESTABLISHMENT_SCOPE_PROPERTY, $establishments))
                    ->orWhere(static function (Builder $employees) use ($establishments): void {
                        $employees->where('subject_type', Employee::class)
                            ->whereExists(static function (QueryBuilder $assignment) use ($establishments): void {
                                $assignment->from('employee_establishment_assignments as assignment')
                                    ->whereColumn('assignment.tenant_id', 'activity_log.tenant_id')
                                    ->whereColumn('assignment.employee_id', 'activity_log.subject_id')
                                    ->whereNull('assignment.cancelled_at')
                                    ->whereIn('assignment.establishment_id', $establishments)
                                    ->whereRaw("assignment.effective_range @> (activity_log.created_at AT TIME ZONE 'UTC')");
                            });
                    });
            });
        }

        if (! $this->access->allows($membership, 'activity_log.read_system', AccessScope::tenant())) {
            $query->where(static fn (Builder $records) => $records->whereNull('log_name')->orWhere('log_name', '<>', 'system'))
                ->where(static function (Builder $records) use ($membership): void {
                    $records->whereNull('causer_type')->orWhere('causer_type', '<>', User::class)
                        ->orWhere('causer_id', $membership->user_id)->orWhereNotNull('causer_employee_id');
                });
        }

        return $query;
    }
}
