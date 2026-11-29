<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Enums\TenantMembershipState;
use App\Models\TenantMembership;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class TenantMembershipRepository
{
    public function fenceUser(string $userId): bool
    {
        // Advance the database row version without changing account data.
        // Older repeatable-read snapshots cannot cross a committed basis change.
        return DB::table('users')->where('id', $userId)->update(['updated_at' => DB::raw('updated_at')]) === 1;
    }

    public function find(int $tenantId, string $userId): ?TenantMembership
    {
        return TenantMembership::query()->where('tenant_id', $tenantId)->where('user_id', $userId)->first();
    }

    public function byId(int $tenantId, string $membershipId): ?TenantMembership
    {
        return TenantMembership::query()->where('tenant_id', $tenantId)->whereKey($membershipId)->first();
    }

    /** @return Collection<int, TenantMembership> */
    public function forUser(string $userId): Collection
    {
        return TenantMembership::query()->where('user_id', $userId)->orderBy('id')->get();
    }

    public function setEmployee(int $tenantId, string $userId, ?TenantMembership $membership, ?string $employeeId, bool $verified = false): TenantMembership
    {
        $verifiedAt = $membership?->employee_id === $employeeId ? $membership?->employee_link_verified_at : null;
        $membership ??= new TenantMembership;
        $membership->forceFill([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'employee_id' => $employeeId,
            'employee_link_verified_at' => $verified ? ($verifiedAt ?? now()) : $verifiedAt,
        ])->save();

        return $membership->refresh();
    }

    public function setSuspended(TenantMembership $membership, bool $suspended): void
    {
        $membership->forceFill(['is_suspended' => $suspended])->save();
    }

    public function project(
        TenantMembership $membership,
        TenantMembershipState $state,
        ?CarbonImmutable $boundary,
        ?CarbonImmutable $authorityUntil,
        bool $authorityLapsed,
        bool $basisDirty,
    ): TenantMembership {
        $membership->forceFill([
            'state' => $state,
            'next_boundary_at' => $boundary,
            'authority_until' => $authorityUntil,
            'authority_generation' => $membership->authority_generation + (int) $authorityLapsed,
            'basis_dirty' => $basisDirty,
        ])->save();

        return $membership;
    }

    /** @return list<string> */
    public function usersForEmployee(int $tenantId, string $employeeId): array
    {
        /** @var list<string> $users */
        $users = TenantMembership::query()->where('tenant_id', $tenantId)->where('employee_id', $employeeId)
            ->whereNotNull('user_id')->orderBy('user_id')->pluck('user_id')->all();

        return $users;
    }

    /** @return Collection<int, TenantMembership> */
    public function due(CarbonImmutable $at, int $limit): Collection
    {
        return TenantMembership::query()->whereNotNull('user_id')
            ->where(fn ($query) => $query->where('basis_dirty', true)->orWhere('next_boundary_at', '<=', $at->format('Y-m-d H:i:s.uP')))
            ->orderBy('next_boundary_at')->orderBy('id')->limit($limit)->get();
    }

    public function detachEndedUser(string $userId): void
    {
        TenantMembership::query()->where('user_id', $userId)->where('state', TenantMembershipState::Ended)
            ->update(['user_id' => null, 'is_suspended' => false]);
    }
}
