<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services;

use App\Contracts\TenantMembershipGrantBasis;
use App\Enums\TenantMembershipState;
use App\Models\Employee;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\EmploymentRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\GlobalIdentity\AccountLifecycleFence;
use App\Services\GlobalIdentity\GlobalIdentityAccountDeprovisioner;
use App\Services\MembershipContext\FunctionalUserSchema;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Lifecycle persistence for callers with an independently authorized Tenant and action. */
final readonly class TenantMembershipService
{
    public function __construct(
        private TenantMembershipRepository $memberships,
        private EmploymentRepository $employment,
        private AccountLifecycleFence $lifecycle,
        private TenantMembershipGrantBasis $grants,
    ) {}

    /** A null Employee explicitly removes the live link. */
    public function link(int $tenantId, string $userId, ?string $employeeId, bool $verified = false): TenantMembership
    {
        $userId = $this->accountId($userId);
        $employeeId = $employeeId === null ? null : strtolower($employeeId);

        return $this->forAccount($userId, function () use ($tenantId, $userId, $employeeId, $verified): TenantMembership {
            $existing = $this->memberships->find($tenantId, $userId);
            $employees = array_unique(array_filter([$existing?->employee_id, $employeeId], static fn (?string $id): bool => $id !== null));
            sort($employees, SORT_STRING);
            foreach ($employees as $id) {
                $this->employment->lockEmployee($tenantId, $id, requiredActive: $id === $employeeId);
            }
            $removedLink = $existing?->employee_id !== null && $existing->employee_id !== $employeeId;
            if ($existing !== null) {
                $this->reconcilePriorBasis($existing);
            }

            $membership = $this->memberships->setEmployee($tenantId, $userId, $existing, $employeeId, $verified);

            $at = now()->toImmutable();

            return $removedLink ? $this->finishBasisChange($membership, $at) : $this->evaluate($membership, $at);
        });
    }

    public function setSuspended(int $tenantId, string $userId, bool $suspended): TenantMembership
    {
        return $this->change($tenantId, $userId, function (TenantMembership $membership) use ($suspended): void {
            $this->memberships->setSuspended($membership, $suspended);
        });
    }

    /**
     * Re-evaluate after a participating mutation of the membership's bases.
     * Grant writes and their derived state commit together.
     *
     * @param  Closure(TenantMembership): void  $update
     */
    public function change(int $tenantId, string $userId, Closure $update): TenantMembership
    {
        $userId = $this->accountId($userId);

        return $this->forAccount($userId, function () use ($tenantId, $userId, $update): TenantMembership {
            $membership = $this->memberships->find($tenantId, $userId) ?? throw new ModelNotFoundException;
            $this->reconcilePriorBasis($membership);
            $update($membership);

            return $this->finishBasisChange($membership->refresh(), now()->toImmutable());
        });
    }

    /** Use a fresh reconciliation when deciding whether a context is active. */
    public function reconcile(int $tenantId, string $userId): TenantMembership
    {
        $userId = $this->accountId($userId);

        return $this->forAccount($userId, fn (): TenantMembership => $this->evaluate(
            $this->memberships->find($tenantId, $userId) ?? throw new ModelNotFoundException,
            now()->toImmutable(),
        ));
    }

    /** @return list<TenantMembership> */
    public function reconcileForAccount(string $userId): array
    {
        return $this->forAccount($userId, function () use ($userId): array {
            $at = now()->toImmutable();
            $reconciled = [];
            foreach ($this->memberships->forUser(strtolower($userId)) as $membership) {
                $reconciled[] = $this->evaluate($membership, $at);
            }

            return $reconciled;
        });
    }

    /** Check current or future basis under the caller's existing account fence. */
    public function hasBasis(TenantMembership $membership): bool
    {
        $at = now()->toImmutable();
        foreach ($this->intervals($membership, $at) as ['from' => $from, 'until' => $until]) {
            if ($until === null || ($until > $at && $until > $from)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cutover's scheduler re-evaluates time boundaries and invalidated grant bases.
     * Recheck each candidate under its account lock and with the current clock.
     */
    public function reconcileDue(int $limit = 100): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The due membership batch size must be positive.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Due memberships require independent account transactions.');
        }

        $processed = 0;
        foreach ($this->memberships->due(now()->toImmutable(), $limit) as $observed) {
            $userId = $observed->user_id;
            if ($userId === null) {
                continue;
            }

            $processed += (int) $this->lifecycle->run([$userId], function () use ($observed, $userId): bool {
                if (! $this->memberships->fenceUser($userId)) {
                    return false;
                }
                $live = $this->memberships->find($observed->tenant_id, $userId);
                $at = now()->toImmutable();
                if ($live === null || $live->id !== $observed->id
                    || (! $live->basis_dirty && ($live->next_boundary_at === null || $live->next_boundary_at > $at))) {
                    return false;
                }
                $this->finishBasisChange($live, $at);

                return true;
            });
        }

        return $processed;
    }

    /**
     * Tenant-spanning mutation seam for callers that must recheck current
     * and future bases before credential or identity changes.
     *
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    public function forAccount(string $userId, Closure $action): mixed
    {
        $userId = $this->accountId($userId);

        return $this->lifecycle->run([$userId], function () use ($userId, $action): mixed {
            if (! $this->memberships->fenceUser($userId)) {
                throw (new ModelNotFoundException)->setModel(User::class);
            }

            return $action();
        });
    }

    /**
     * Discover the linked accounts without record locks. A change of the
     * observed links causes a retry from discovery, never an inverse lock order.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function changeEmployment(
        int $tenantId,
        string $employeeId,
        Closure $write,
        bool $requiredActive = true,
        ?string $decisionActorId = null,
    ): mixed {
        if (! Str::isUuid($employeeId)) {
            throw (new ModelNotFoundException)->setModel(Employee::class);
        }

        $actor = $decisionActorId === null ? [] : [$this->accountId($decisionActorId)];
        $discovery = fn (): array => [...$this->memberships->usersForEmployee($tenantId, $employeeId), ...$actor];

        return $this->lifecycle->run(
            $discovery,
            function (array $accounts) use ($tenantId, $employeeId, $write, $requiredActive, $actor): mixed {
                foreach ($accounts as $account) {
                    if (! $this->memberships->fenceUser($account)) {
                        throw new DeadlockException('The employment membership transaction must be retried.', 40001);
                    }
                }
                $this->employment->lockEmployee($tenantId, $employeeId, $requiredActive);
                $linked = $this->memberships->usersForEmployee($tenantId, $employeeId);
                $current = array_unique([...$linked, ...$actor]);
                sort($current, SORT_STRING);
                if ($current !== $accounts) {
                    throw new DeadlockException('The employment membership transaction must be retried.', 40001);
                }

                $memberships = [];
                foreach ($linked as $account) {
                    $membership = $this->memberships->find($tenantId, $account) ?? throw new LogicException('Locked membership is unavailable.');
                    $this->reconcilePriorBasis($membership);
                    $memberships[] = $membership;
                }

                $result = $write();
                $at = now()->toImmutable();
                foreach ($memberships as $membership) {
                    $this->finishBasisChange($membership, $at);
                }

                return $result;
            },
            attempts: 2,
            wait: $decisionActorId === null || DB::transactionLevel() === 0,
        );
    }

    private function reconcilePriorBasis(TenantMembership $membership): void
    {
        $at = now()->toImmutable();
        if ($membership->state === TenantMembershipState::Active
            && ($membership->basis_dirty || ($membership->next_boundary_at !== null && $membership->next_boundary_at <= $at))) {
            $this->evaluate($membership, $at);
        }
    }

    /** Recheck every Tenant while the shared account fence still protects the change. */
    private function finishBasisChange(TenantMembership $membership, CarbonImmutable $at): TenantMembership
    {
        $membership = $this->evaluate($membership, $at, checkStillDue: false);
        if ($membership->state !== TenantMembershipState::Ended || $membership->user_id === null
            || ! app(FunctionalUserSchema::class)->active()) {
            return $membership;
        }

        $userId = $membership->user_id;
        foreach ($this->memberships->forUser($userId) as $other) {
            $other = $other->id === $membership->id ? $membership : $this->evaluate($other, $at, checkStillDue: false);
            if ($other->state !== TenantMembershipState::Ended || ($other->employee_id !== null
                && $this->employment->hasUnconfirmedExpiry($other->tenant_id, $other->employee_id, $at))) {
                return $membership;
            }
        }

        $user = User::query()->findOrFail($userId);
        app(GlobalIdentityAccountDeprovisioner::class)->revokeCredentials($user);
        $this->memberships->detachEndedUser($userId);
        if (! $user->deleteOrFail()) {
            throw new LogicException('Global User could not be deleted.');
        }
        DB::afterCommit(static fn () => Log::info('Global identity deleted after last membership basis.', ['user_id' => $userId]));

        return $membership->refresh();
    }

    private function evaluate(TenantMembership $membership, CarbonImmutable $at, bool $checkStillDue = true): TenantMembership
    {
        $current = false;
        $boundary = null;
        $remaining = [];
        foreach ($this->intervals($membership, $at) as ['from' => $from, 'until' => $until]) {
            if ($until !== null && $until <= $from) {
                throw new LogicException('Invalid membership basis interval.');
            }
            if ($until !== null && $until <= $at) {
                continue;
            }
            $remaining[] = ['from' => $from, 'until' => $until];
            $current = $current || $from <= $at;
            $next = $from > $at ? $from : $until;
            if ($next !== null && ($boundary === null || $next < $boundary)) {
                $boundary = $next;
            }
        }
        $state = match (true) {
            ! $current && $boundary === null => TenantMembershipState::Ended,
            $membership->is_suspended => TenantMembershipState::Suspended,
            $current => TenantMembershipState::Active,
            default => TenantMembershipState::Planned,
        };

        // A resource or role change can erase the evidence of continuous authority
        // before the next projection. Require a fresh context in that case.
        $previous = $membership->state;
        $authorityLapsed = $previous === TenantMembershipState::Active
            && ($membership->basis_dirty || ($membership->authority_until !== null && $membership->authority_until <= $at));
        $authorityUntil = $state === TenantMembershipState::Active ? $this->continuousAuthorityEnd($remaining, $at) : null;
        // Request-side evaluation may deny an expired context before the due
        // processor runs. Preserve the account check when it clears the deadline.
        $basisDirty = $checkStillDue && $state === TenantMembershipState::Ended
            && ($previous !== TenantMembershipState::Ended || $membership->basis_dirty);
        if ($previous !== $state || $authorityLapsed) {
            $audit = [
                'tenant_id' => $membership->tenant_id,
                'membership_id' => $membership->id,
                'previous_state' => $previous->value,
                'state' => $state->value,
                'context_revoked' => $previous === TenantMembershipState::Active && ($state !== $previous || $authorityLapsed),
            ];
            DB::afterCommit(static fn () => Log::info('Tenant membership authority changed.', $audit));
        }

        return $this->memberships->project($membership, $state, $boundary, $authorityUntil, $authorityLapsed, $basisDirty);
    }

    /** @param list<array{from: CarbonImmutable, until: ?CarbonImmutable}> $intervals */
    private function continuousAuthorityEnd(array $intervals, CarbonImmutable $at): ?CarbonImmutable
    {
        usort($intervals, static fn (array $left, array $right): int => $left['from'] <=> $right['from']);
        $coveredThrough = $at;
        foreach ($intervals as ['from' => $from, 'until' => $until]) {
            if ($from > $coveredThrough) {
                break;
            }
            if ($until === null) {
                return null;
            }
            if ($until > $coveredThrough) {
                $coveredThrough = $until;
            }
        }

        return $coveredThrough;
    }

    /** @return iterable<array{from: CarbonImmutable, until: ?CarbonImmutable}> */
    private function intervals(TenantMembership $membership, CarbonImmutable $at): iterable
    {
        if ($membership->employee_id !== null) {
            foreach ($this->employment->basisPeriods($membership->tenant_id, $membership->employee_id, $at) as $period) {
                yield ['from' => $period->valid_from, 'until' => $period->valid_until];
            }
        }

        yield from $this->grants->intervals($membership, $at);
    }

    private function accountId(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(User::class);
        }

        return strtolower($id);
    }
}
