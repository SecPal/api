<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use App\Enums\TenantMembershipState;
use App\Models\AccessAssignment;
use App\Models\Activity;
use App\Models\TenantMembership;
use App\Models\User;
use App\Repositories\AccessAssignmentRepository;
use App\Repositories\AccessScopeRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\GlobalIdentity\AccountLifecycleFence;
use App\Services\TenantMembershipService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/** Entry points for the server-resolved membership context. */
final readonly class AccessAssignmentService
{
    public function __construct(
        private TenantMembershipService $memberships,
        private AccessGrantBasis $grants,
        private AccessScopeRepository $scopes,
        private AccessAssignmentRepository $assignments,
        private TenantMembershipRepository $membershipRecords,
        private AccountLifecycleFence $lifecycle,
    ) {}

    public function allows(TenantMembership $context, string $permission, AccessScope $scope): bool
    {
        $userId = $context->user_id;
        if ($userId === null || ! AccessPermissionCatalog::applies($permission, $scope->type)) {
            return false;
        }
        try {
            return $this->lifecycle->run([$userId], function () use ($context, $userId, $permission, $scope): bool {
                $membership = $this->memberships->reconcile($context->tenant_id, $userId);
                $at = now()->toImmutable();
                if ($membership->id !== $context->id || $membership->state !== TenantMembershipState::Active
                    || ! $this->scopes->isApplicable($membership, $scope)) {
                    return false;
                }
                foreach ($this->grants->effective($membership, $at) as $grant) {
                    if ($grant->allows($permission, $scope, now()->toImmutable())) {
                        return true;
                    }
                }

                return false;
            }, wait: DB::transactionLevel() === 0);
        } catch (ModelNotFoundException) {
            return false;
        }
    }

    /** @return list<AccessScope> */
    public function scopesFor(TenantMembership $context, string $permission): array
    {
        return $this->scopeSnapshot($context, [$permission])['scopes'][$permission];
    }

    /**
     * @param  list<string>  $permissions
     * @return array{scopes: array<string, list<AccessScope>>, checked_at: CarbonImmutable, expires_at: CarbonImmutable}
     */
    public function scopeSnapshot(TenantMembership $context, array $permissions): array
    {
        return $this->withAuthority($context, $context, function (TenantMembership $membership, CarbonImmutable $at) use ($permissions): array {
            $scopes = array_fill_keys($permissions, []);
            $expires = $at->addSeconds(30);
            foreach ([$membership->next_boundary_at, $membership->authority_until] as $boundary) {
                if ($boundary !== null && $boundary < $expires) {
                    $expires = $boundary;
                }
            }
            foreach ($this->grants->effective($membership, $at) as $grant) {
                foreach ($grant->permissions as $permission) {
                    if (! isset($scopes[$permission])) {
                        continue;
                    }
                    foreach ($grant->targets as $target) {
                        if ($grant->allows($permission, $target, $at)) {
                            $scopes[$permission][$target->key()] = $target;
                            $until = $grant->assignment->valid_until;
                            if ($until !== null && $until < $expires) {
                                $expires = $until;
                            }
                        }
                    }
                }
            }

            return [
                'scopes' => array_map(array_values(...), $scopes),
                'checked_at' => $at,
                'expires_at' => $expires,
            ];
        });
    }

    /** @return list<array{assignment: AccessAssignment, revocable: bool}> */
    public function visibleTo(TenantMembership $actor, TenantMembership $recipient): array
    {
        return $this->withAuthority($actor, $recipient, function (TenantMembership $current, CarbonImmutable $at) use ($recipient): array {
            $grants = iterator_to_array($this->grants->effective($current, $at), preserve_keys: false);
            if (! array_any($grants, static fn (EffectiveAccessAssignment $grant): bool => array_any(
                $grant->targets, static fn (AccessScope $target): bool => $grant->allows(AccessPermissionCatalog::READ, $target, $at),
            ))) {
                throw new AuthorizationException;
            }

            $visible = [];
            foreach ($this->assignments->forMembership($recipient) as $assignment) {
                $targets = $this->assignments->targets($assignment);
                if (self::coversTargets($grants, AccessPermissionCatalog::READ, $targets, $at)) {
                    $visible[] = [
                        'assignment' => $assignment,
                        'revocable' => $recipient->user_id !== null && $assignment->revoked_at === null
                            && ($assignment->valid_until === null || $assignment->valid_until > $at)
                            && self::coversTargets($grants, AccessPermissionCatalog::REVOKE, $targets, $at),
                    ];
                }
            }

            return $visible;
        }, allowDetached: true);
    }

    /** @param list<EffectiveAccessAssignment> $grants
     * @param  list<AccessScope>  $targets
     */
    private static function coversTargets(array $grants, string $right, array $targets, CarbonImmutable $at): bool
    {
        return $targets !== [] && array_all($targets, static fn (AccessScope $target): bool => array_any(
            $grants, static fn (EffectiveAccessAssignment $grant): bool => $grant->allows($right, $target, $at),
        ));
    }

    /** @param list<string>|null $approvedRolePermissions */
    public function grant(
        TenantMembership $actor,
        TenantMembership $recipient,
        AccessAssignmentInput $input,
        ?array $approvedRolePermissions = null,
    ): AccessAssignment {
        return $this->withAuthority($actor, $recipient, fn (TenantMembership $authority, CarbonImmutable $at): AccessAssignment => $this->issueWithinAuthority(
            $authority, $recipient, $input, $at, $approvedRolePermissions,
        ));
    }

    /** @param array{right: array{kind: string, name: string}, scopes: list<array{kind: string, target_id?: string}>, valid_from: string, valid_until: ?string} $grant */
    public function grantForAdministration(TenantMembership $actor, TenantMembership $recipient, array $grant): AccessAssignment
    {
        $userId = $recipient->user_id ?? throw new AccessRecipientUnavailable;

        return $this->withAuthority($actor, $recipient, function (TenantMembership $authority, CarbonImmutable $at) use ($recipient, $userId, $grant): AccessAssignment {
            try {
                $current = $this->memberships->reconcile($authority->tenant_id, $userId);
            } catch (ModelNotFoundException) {
                throw new AccessRecipientUnavailable;
            }
            if ($current->id !== $recipient->id || $current->state === TenantMembershipState::Ended) {
                throw new AccessRecipientUnavailable;
            }

            return $this->issueWithinAuthority($authority, $current, $this->inputFor($authority, $current->employee_id, $grant), $at);
        });
    }

    /** @param list<string>|null $approvedRolePermissions */
    private function issueWithinAuthority(
        TenantMembership $authority,
        TenantMembership $recipient,
        AccessAssignmentInput $input,
        CarbonImmutable $at,
        ?array $approvedRolePermissions = null,
    ): AccessAssignment {
        $roleCeiling = $input->roleId === null ? [] : $this->assignments->rolePermissions($authority->tenant_id, $input->roleId, forIssue: true);
        if ($approvedRolePermissions !== null && $roleCeiling !== $approvedRolePermissions) {
            throw new AuthorizationException;
        }
        $ceiling = iterator_to_array($this->grants->effective($authority, $at), preserve_keys: false);
        $assignment = null;
        $this->changeRecipient($recipient, function (TenantMembership $current) use ($authority, $input, $roleCeiling, $ceiling, &$assignment): void {
            $this->confirmDelegation($current, $input, $roleCeiling, $ceiling, forIssue: true);
            $assignment = $this->assignments->issue($current, $authority->id, $input, $roleCeiling);
        });
        if ($assignment === null) {
            throw new LogicException('The authorized assignment was not recorded.');
        }
        $this->audit($assignment, 'granted', $authority->id, User::query()->findOrFail($authority->user_id));

        return $assignment;
    }

    /** @param array{right: array{kind: string, name: string}, scopes: list<array{kind: string, target_id?: string}>, valid_from: string, valid_until: ?string} $grant */
    public function inputFor(TenantMembership $actor, ?string $employeeId, array $grant): AccessAssignmentInput
    {
        $targets = array_map(static function (array $entry) use ($employeeId): AccessScope {
            $kind = AccessScopeType::from($entry['kind']);
            $target = $entry['target_id'] ?? null;
            if ($kind === AccessScopeType::Tenant || $kind === AccessScopeType::LinkedEmployee) {
                if ($target !== null) {
                    throw new InvalidArgumentException('The scope target is derived.');
                }
                $target = $kind === AccessScopeType::LinkedEmployee
                    ? ($employeeId ?? throw new AuthorizationException) : null;
            }

            return AccessScope::make($kind, $target);
        }, $grant['scopes']);
        $from = CarbonImmutable::parse($grant['valid_from']);
        $until = $grant['valid_until'] === null ? null : CarbonImmutable::parse($grant['valid_until']);
        $name = $grant['right']['name'];

        return $grant['right']['kind'] === 'permission'
            ? AccessAssignmentInput::permission($name, $targets, $from, $until)
            : AccessAssignmentInput::role(
                $this->assignments->roleId($actor->tenant_id, $name) ?? throw new AuthorizationException, $targets, $from, $until,
            );
    }

    /** @return list<string> The role permissions approved by the inviter. */
    public function authorizePlannedGrant(TenantMembership $actor, AccessAssignmentInput $input, ?string $employeeId = null): array
    {
        $userId = $actor->user_id ?? throw new AuthorizationException;

        return $this->memberships->forAccount($userId, function () use ($actor, $input, $userId, $employeeId): array {
            $authority = $this->memberships->reconcile($actor->tenant_id, $userId);
            if ($authority->id !== $actor->id || $authority->state !== TenantMembershipState::Active) {
                throw new AuthorizationException;
            }
            $roleCeiling = $input->roleId === null ? [] : $this->assignments->rolePermissions($actor->tenant_id, $input->roleId);
            $ceiling = iterator_to_array($this->grants->effective($authority, now()->toImmutable()), preserve_keys: false);
            $recipient = (new TenantMembership)->forceFill(['tenant_id' => $actor->tenant_id, 'employee_id' => $employeeId]);
            $this->confirmDelegation($recipient, $input, $roleCeiling, $ceiling, forIssue: false);

            return $roleCeiling;
        });
    }

    /**
     * @param  list<string>  $roleCeiling
     * @param  list<EffectiveAccessAssignment>  $ceiling
     */
    private function confirmDelegation(TenantMembership $recipient, AccessAssignmentInput $input, array $roleCeiling, array $ceiling, bool $forIssue): void
    {
        $rights = $input->permission === null ? $roleCeiling : [$input->permission];
        if (! AccessPermissionCatalog::permitsAll($rights, $input->targets)) {
            throw new AuthorizationException;
        }
        $controls = [
            $input->roleId === null ? AccessPermissionCatalog::ASSIGN_PERMISSION : AccessPermissionCatalog::ASSIGN_ROLE,
            AccessPermissionCatalog::ASSIGN_SCOPE,
            ...array_map(AccessPermissionCatalog::delegationCeiling(...), $rights),
        ];
        foreach ($input->targets as $scope) {
            if (! $this->scopes->isApplicable($recipient, $scope, $forIssue)) {
                throw new AuthorizationException;
            }
        }
        $issuedAt = now()->toImmutable();
        if ($input->until !== null && $input->until <= $issuedAt) {
            throw new AuthorizationException;
        }
        foreach ($input->targets as $scope) {
            foreach ($controls as $permission) {
                if (! array_any($ceiling, static fn (EffectiveAccessAssignment $grant): bool => $grant->covers($permission, $scope, $issuedAt, $input))) {
                    throw new AuthorizationException;
                }
            }
        }
    }

    public function revoke(TenantMembership $actor, TenantMembership $recipient, string $assignmentId): bool
    {
        if (! Str::isUuid($assignmentId)) {
            throw new AuthorizationException;
        }

        return $this->withAuthority($actor, $recipient, function (TenantMembership $authority, CarbonImmutable $at) use ($recipient, $assignmentId): bool {
            $ceiling = iterator_to_array($this->grants->effective($authority, $at), preserve_keys: false);
            $current = $this->membershipRecords->byId($recipient->tenant_id, $recipient->id);
            if ($current === null || ($current->user_id !== null && $current->user_id !== $recipient->user_id)) {
                throw new AuthorizationException;
            }
            $causer = User::query()->findOrFail($authority->user_id);
            $auditEvent = null;
            $assignment = null;
            $revoke = function (TenantMembership $current) use ($assignmentId, $ceiling, &$assignment, &$auditEvent): void {
                $assignment = $this->assignments->lock($current->tenant_id, $current->id, $assignmentId) ?? throw new AuthorizationException;
                $targets = $this->assignments->targets($assignment);
                $at = now()->toImmutable();
                if (! self::coversTargets($ceiling, AccessPermissionCatalog::REVOKE, $targets, $at)) {
                    throw new AuthorizationException;
                }
                if ($current->user_id === null) {
                    if ($assignment->revoked_at === null && ($assignment->valid_until === null || $assignment->valid_until > $at)) {
                        throw new AuthorizationException;
                    }

                    return;
                }
                if ($assignment->valid_until !== null && $assignment->valid_until <= $at) {
                    if ($this->expireIfDue($assignment, $at)) {
                        $auditEvent = 'expired';
                    }
                } elseif ($assignment->revoked_at === null) {
                    $this->assignments->revoke($assignment, $at);
                    $auditEvent = 'revoked';
                }
            };
            if ($current->user_id === null) {
                $revoke($current);
            } else {
                $this->changeRecipient($current, $revoke);
            }
            if ($assignment !== null && $auditEvent !== null) {
                $this->audit($assignment, $auditEvent,
                    $auditEvent === 'revoked' ? $authority->id : null,
                    $auditEvent === 'revoked' ? $causer : null,
                );
            }

            return $auditEvent === 'revoked';
        }, allowDetached: true);
    }

    /** The shared lifecycle scheduler can observe a bounded batch of expired assignments. */
    public function recordDueExpiries(int $limit = 100): int
    {
        if ($limit < 1) {
            throw new InvalidArgumentException('The expiry batch size must be positive.');
        }
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Access expiry requires independent lifecycle transactions.');
        }
        $processed = 0;
        foreach ($this->assignments->due(now()->toImmutable(), $limit) as $observed) {
            $owner = $this->membershipRecords->byId($observed->tenant_id, $observed->membership_id);
            if ($owner === null) {
                continue;
            }
            try {
                $processed += (int) DB::transaction(fn (): bool => $this->markDue($observed, $owner));
            } catch (ModelNotFoundException) {
                // A concurrent account removal leaves its historical row for the next sweep.
                continue;
            }
        }

        return $processed;
    }

    private function markDue(AccessAssignment $observed, TenantMembership $owner): bool
    {
        $expired = null;
        $update = function () use ($observed, &$expired): void {
            $assignment = $this->assignments->lock($observed->tenant_id, $observed->membership_id, $observed->id);
            if ($assignment !== null && $this->expireIfDue($assignment, now()->toImmutable())) {
                $expired = $assignment;
            }
        };
        if ($owner->user_id === null) {
            $update();
        } else {
            $this->changeRecipient($owner, $update);
        }
        if ($expired === null) {
            return false;
        }
        $this->audit($expired, 'expired');

        return true;
    }

    private function expireIfDue(AccessAssignment $assignment, CarbonImmutable $at): bool
    {
        if ($assignment->revoked_at !== null || $assignment->expiry_recorded_at !== null
            || $assignment->valid_until === null || $assignment->valid_until > $at) {
            return false;
        }
        $this->assignments->markExpiry($assignment, $at);

        return true;
    }

    /**
     * @template T
     *
     * @param  Closure(TenantMembership, CarbonImmutable): T  $action
     * @return T
     */
    private function withAuthority(TenantMembership $actor, TenantMembership $recipient, Closure $action, bool $allowDetached = false): mixed
    {
        $actorId = $actor->user_id;
        $recipientId = $recipient->user_id;
        if ($actorId === null || ($recipientId === null && ! $allowDetached) || $actor->tenant_id !== $recipient->tenant_id) {
            throw new AuthorizationException;
        }

        try {
            // An enclosing action may already hold one account from an authorization check.
            $accounts = $recipientId === null ? [$actorId] : [$actorId, $recipientId];

            return $this->lifecycle->run($accounts, function () use ($actor, $actorId, $action): mixed {
                $authority = $this->memberships->reconcile($actor->tenant_id, $actorId);
                if ($authority->id !== $actor->id || $authority->state !== TenantMembershipState::Active) {
                    throw new AuthorizationException;
                }

                return $action($authority, now()->toImmutable());
            }, wait: DB::transactionLevel() === 0);
        } catch (ModelNotFoundException) {
            throw new AuthorizationException;
        }
    }

    /** @param Closure(TenantMembership): void $action */
    private function changeRecipient(TenantMembership $recipient, Closure $action): void
    {
        $userId = $recipient->user_id ?? throw new AuthorizationException;
        $this->memberships->change($recipient->tenant_id, $userId, static function (TenantMembership $current) use ($recipient, $action): void {
            if ($current->id !== $recipient->id) {
                throw new AuthorizationException;
            }
            $action($current);
        });
    }

    private function audit(AccessAssignment $assignment, string $event, ?string $actorMembershipId = null, ?User $causer = null): void
    {
        if (DB::scalar('SHOW transaction_isolation') !== 'read committed') {
            throw new LogicException('Access assignment auditing requires READ COMMITTED.');
        }
        // Append after membership projection. Other operations may already hold the chain.
        Activity::acquireHashChainLock($assignment->tenant_id, wait: false);
        $logger = activity('rbac_changes')->causedByAnonymous();
        if ($causer !== null) {
            $logger->causedBy($causer);
        }
        $logged = $logger->performedOn($assignment)
            ->event('access_assignment.'.$event)->withProperties([
                'membership_id' => $assignment->membership_id,
                'actor_membership_id' => $actorMembershipId,
            ])->tap(function ($activity) use ($assignment): void {
                /** @var Activity $activity */
                $activity->tenant_id = $assignment->tenant_id;
            })->log('Access assignment '.$event);
        if ($logged === null) {
            throw new LogicException('Access assignment audit unavailable.');
        }
    }
}
