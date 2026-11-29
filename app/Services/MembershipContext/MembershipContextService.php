<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use App\Enums\TenantMembershipState;
use App\Models\Tenant;
use App\Services\TenantMembershipService;
use Closure;
use LogicException;

final readonly class MembershipContextService
{
    public function __construct(private TenantMembershipService $memberships) {}

    /** @param  (Closure(): ?string)|null  $previousMembership  Resolve the prior server binding after reconciliation. */
    public function signIn(string $userId, MembershipPreference $preference, ?Closure $previousMembership = null): MembershipContext
    {
        return $this->project($userId, $preference, static function (array $selectable) use ($preference, $previousMembership): ?string {
            if (count($selectable) === 1) {
                return $selectable[0];
            }
            $previousId = $preference === MembershipPreference::ResumeLast ? $previousMembership?->__invoke() : null;

            return in_array($previousId, $selectable, true) ? $previousId : null;
        });
    }

    public function select(string $userId, MembershipPreference $preference, string $target): MembershipContext
    {
        return $this->project($userId, $preference, static fn (array $selectable): string => in_array($target, $selectable, true)
            ? $target
            : throw new MembershipUnavailable);
    }

    public function read(string $userId, MembershipPreference $preference, ?string $boundId): MembershipContext
    {
        return $this->project($userId, $preference, static function (array $selectable) use ($boundId): ?string {
            if (in_array($boundId, $selectable, true)) {
                return $boundId;
            }

            return $boundId === null && count($selectable) === 1 ? $selectable[0] : null;
        });
    }

    /** @param Closure(list<string>): ?string $choose */
    private function project(string $userId, MembershipPreference $preference, Closure $choose): MembershipContext
    {
        return $this->memberships->forAccount($userId, function () use ($userId, $preference, $choose): MembershipContext {
            $current = $this->memberships->reconcileForAccount($userId);
            $names = Tenant::query()->whereKey(array_column($current, 'tenant_id'))->pluck('name', 'id');
            $visible = [];
            $selectableIds = [];
            foreach ($current as $membership) {
                $status = match ($membership->state) {
                    TenantMembershipState::Active => 'active',
                    TenantMembershipState::Planned => 'planned',
                    default => null,
                };
                if ($status === null) {
                    continue;
                }
                $id = $membership->id;
                $tenantName = $names->get($membership->tenant_id);
                if (isset($visible[$id]) || ! is_string($tenantName) || $tenantName === '') {
                    throw new LogicException('Invalid membership context.');
                }
                $visible[$id] = ['membership_id' => $id, 'tenant_name' => $tenantName, 'status' => $status, 'selected' => false];
                if ($membership->employee_id !== null) {
                    $visible[$id]['employee_id'] = $membership->employee_id;
                }
                if ($status === 'active') {
                    $selectableIds[] = $id;
                }
            }
            $selectedId = $choose($selectableIds);
            if ($selectedId !== null) {
                if (! isset($visible[$selectedId])) {
                    throw new LogicException('Invalid selected membership.');
                }
                $visible[$selectedId]['selected'] = true;
            }

            return new MembershipContext($selectedId, $preference, array_values($visible));
        });
    }
}
