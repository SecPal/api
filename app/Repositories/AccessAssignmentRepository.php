<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\AccessAssignment;
use App\Models\TenantMembership;
use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class AccessAssignmentRepository
{
    /** @return Collection<int, AccessAssignment> */
    public function forMembership(TenantMembership $membership): Collection
    {
        return AccessAssignment::query()->where('tenant_id', $membership->tenant_id)
            ->where('membership_id', $membership->id)->orderBy('id')->get();
    }

    public function roleId(int $tenantId, string $name): ?string
    {
        $id = DB::table('access_roles')->where('tenant_id', $tenantId)->where('name', $name)->value('id');

        return is_string($id) ? $id : null;
    }

    public function roleName(int $tenantId, string $id): string
    {
        $name = DB::table('access_roles')->where('tenant_id', $tenantId)->where('id', $id)->value('name');

        return is_string($name) ? $name : throw new LogicException('The assignment role is unavailable.');
    }

    /** @return Collection<int, AccessAssignment> */
    public function currentOrFuture(TenantMembership $membership, CarbonImmutable $at): Collection
    {
        return AccessAssignment::query()->where('tenant_id', $membership->tenant_id)
            ->where('membership_id', $membership->id)->whereNull('revoked_at')
            ->where(fn ($query) => $query->whereNull('valid_until')->orWhere('valid_until', '>', self::timestamp($at)))
            ->orderBy('id')->get();
    }

    /** @return list<AccessScope> */
    public function targets(AccessAssignment $assignment): array
    {
        $rows = DB::table('access_assignment_targets')
            ->where('tenant_id', $assignment->tenant_id)->where('assignment_id', $assignment->id)
            ->orderBy('id')->get();
        $targets = [];
        foreach ($rows as $target) {
            if (! is_string($target->scope)) {
                throw new LogicException('Stored access scope is invalid.');
            }
            $type = AccessScopeType::from($target->scope);
            $column = $type->column();
            $id = $column === null ? null : $target->{$column};
            if ($type === AccessScopeType::LinkedEmployee && $id === null) {
                return [];
            }
            if ($id !== null && ! is_string($id)) {
                throw new LogicException('Stored access scope target is invalid.');
            }

            $targets[] = AccessScope::make($type, $id);
        }

        return $targets;
    }

    /** @return list<string> */
    public function rolePermissions(int $tenantId, string $roleId, bool $forIssue = false): array
    {
        $owner = DB::table('access_roles')->where('tenant_id', $tenantId)->where('id', $roleId);
        try {
            $role = (clone $owner)->lock($forIssue ? 'for no key update nowait' : 'for share nowait')->first(['id']);
        } catch (QueryException $failure) {
            if ((string) $failure->getCode() === '55P03') {
                throw new DeadlockException('The access role transaction must be retried.', 40001);
            }

            throw $failure;
        }
        if ($role === null) {
            return [];
        }
        if ($forIssue) {
            // A role amendment must see the new assignment when invalidating membership.
            $owner->update(['name' => DB::raw('name')]);
        }

        /** @var list<string> $permissions */
        $permissions = DB::table('access_role_permissions')->where('tenant_id', $tenantId)
            ->where('role_id', $roleId)->orderBy('permission')->pluck('permission')->all();

        return $permissions;
    }

    /** @param list<string> $roleCeiling */
    public function issue(TenantMembership $recipient, ?string $grantedBy, AccessAssignmentInput $input, array $roleCeiling): AccessAssignment
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Access assignment issue requires a transaction.');
        }
        $assignment = new AccessAssignment;
        $assignment->forceFill([
            'tenant_id' => $recipient->tenant_id,
            'membership_id' => $recipient->id,
            'granted_by_membership_id' => $grantedBy,
            'permission' => $input->permission,
            'role_id' => $input->roleId,
            'role_permission_ceiling' => $input->roleId === null ? null : $roleCeiling,
            'valid_from' => $input->from,
            'valid_until' => $input->until,
        ])->save();
        $hasRecipient = array_any($input->targets, static fn (AccessScope $target): bool => $target->type === AccessScopeType::RecipientMembership);
        DB::table('access_assignment_targets')->insert(array_map(static function (AccessScope $target) use ($assignment, $hasRecipient): array {
            $column = $target->type->column();

            $row = [
                'tenant_id' => $assignment->tenant_id, 'assignment_id' => $assignment->id, 'scope' => $target->type->value,
                'establishment_id' => null, 'customer_id' => null, 'site_id' => null, 'employee_id' => null,
            ];
            if ($hasRecipient) {
                $row['recipient_membership_id'] = null;
            }
            if ($column !== null) {
                $row[$column] = $target->id;
            }

            return $row;
        }, $input->targets));

        return $assignment;
    }

    public function lock(int $tenantId, string $membershipId, string $assignmentId): ?AccessAssignment
    {
        return AccessAssignment::query()->where('tenant_id', $tenantId)->where('membership_id', $membershipId)
            ->whereKey($assignmentId)->lockForUpdate()->first();
    }

    public function revoke(AccessAssignment $assignment, CarbonImmutable $at): void
    {
        $assignment->forceFill(['revoked_at' => $at])->save();
    }

    public function markExpiry(AccessAssignment $assignment, CarbonImmutable $at): void
    {
        $assignment->forceFill(['expiry_recorded_at' => $at])->save();
    }

    /** @return Collection<int, AccessAssignment> */
    public function due(CarbonImmutable $at, int $limit): Collection
    {
        return AccessAssignment::query()->whereNotNull('valid_until')->where('valid_until', '<=', self::timestamp($at))
            ->whereNull('revoked_at')->whereNull('expiry_recorded_at')->orderBy('valid_until')->orderBy('id')->limit($limit)->get();
    }

    public static function timestamp(CarbonImmutable $instant): string
    {
        return $instant->format('Y-m-d H:i:s.uP');
    }
}
