<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\TenantMembershipState;
use App\Models\TenantMembership;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

final readonly class AccessScopeRepository
{
    public function __construct(private EstablishmentRepository $establishments) {}

    /** Recheck the authoritative resource and hold its visibility through the caller's transaction. */
    public function isApplicable(TenantMembership $membership, AccessScope $scope, bool $forIssue = false): bool
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Access scope evaluation requires an account transaction.');
        }
        if ($scope->type === AccessScopeType::Tenant) {
            return true;
        }
        if ($scope->type === AccessScopeType::LinkedEmployee && $scope->id !== $membership->employee_id) {
            return false;
        }

        $table = match ($scope->type) {
            AccessScopeType::Establishment => 'establishments',
            AccessScopeType::Customer => 'customers',
            AccessScopeType::Site => 'sites',
            AccessScopeType::LinkedEmployee => 'employees',
            AccessScopeType::RecipientMembership => 'tenant_memberships',
        };
        $resource = DB::table($table)->where('tenant_id', $membership->tenant_id)->where('id', $scope->id);
        if ($scope->type === AccessScopeType::RecipientMembership) {
            $resource->whereNotNull('user_id')->where('state', '<>', TenantMembershipState::Ended->value);
            if (! $forIssue) {
                return $resource->exists();
            }
        }
        $columns = match ($scope->type) {
            AccessScopeType::Establishment, AccessScopeType::RecipientMembership => ['id'],
            default => ['id', 'deleted_at'],
        };
        try {
            // Resource owners may already hold their row while authorizing.
            // A contended account-side read must not wait in the reverse order.
            $row = (clone $resource)->lock($forIssue ? 'for no key update nowait' : 'for share nowait')->first($columns);
            if ($row === null) {
                return false;
            }
        } catch (QueryException $failure) {
            if ((string) $failure->getCode() === '55P03') {
                throw new DeadlockException('The access scope transaction must be retried.', 40001);
            }

            throw $failure;
        }

        if ($scope->type === AccessScopeType::Establishment) {
            $version = $this->establishments->latest($membership->tenant_id, $scope->id ?? '');

            $applicable = $version !== null && ! $version->is_closed;
        } elseif ($scope->type === AccessScopeType::RecipientMembership) {
            $applicable = true;
        } else {
            $applicable = $row->deleted_at === null;
        }

        if ($applicable && $forIssue) {
            // A resource change must see the new assignment when invalidating membership.
            $revision = match ($scope->type) {
                AccessScopeType::Establishment => 'tenant_id',
                AccessScopeType::RecipientMembership => 'basis_dirty',
                default => 'updated_at',
            };
            $resource->update([$revision => DB::raw($revision)]);
        }

        return $applicable;
    }
}
