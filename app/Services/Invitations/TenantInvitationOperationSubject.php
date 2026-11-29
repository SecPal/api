<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use App\Exceptions\GlobalIdentityKeyException;
use App\Models\User;
use App\Repositories\TenantInvitationRepository;
use App\Repositories\TenantMembershipRepository;
use App\Services\Access\AccessAssignmentService;
use App\Services\Access\AccessScope;
use App\Services\GlobalIdentity\GlobalEmailRepository;
use App\Services\GlobalIdentity\GlobalIdentityInvitationReissue;
use App\Services\GlobalIdentity\GlobalIdentityOperationContext;
use App\Services\GlobalIdentity\GlobalIdentityOperationType;
use App\Services\GlobalIdentity\IdentityOperationSubject;
use Illuminate\Auth\Access\AuthorizationException;

/** Install as the shared operation subject when the functional invitation schema is activated. */
final readonly class TenantInvitationOperationSubject implements GlobalIdentityInvitationReissue
{
    public function __construct(
        private TenantInvitationRepository $invitations,
        private IdentityOperationSubject $identity,
        private GlobalEmailRepository $email,
        private TenantMembershipRepository $memberships,
        private AccessAssignmentService $access,
        private InvitationEmployeeLink $employeeLinks,
    ) {}

    public function isCurrent(GlobalIdentityOperationContext $operation): bool
    {
        return $operation->type === GlobalIdentityOperationType::Invitation
            ? $this->invitations->current($operation) !== null
            : $this->identity->isCurrent($operation);
    }

    public function replacementIssuerAccounts(array $operations): array
    {
        return $this->invitations->issuerAccounts($operations);
    }

    public function permitsReplacement(GlobalIdentityOperationContext $operation): bool
    {
        $invitation = $this->invitations->current($operation);
        if ($invitation === null) {
            return false;
        }
        $grants = array_map(InvitationGrant::fromStorage(...), $invitation->grants);
        if (array_any($grants, static fn (InvitationGrant $grant): bool => $grant->input->until !== null && ! $grant->input->until->isFuture())) {
            return false;
        }
        if ($invitation->inviter_membership_id === null) {
            return true;
        }
        $inviter = $this->memberships->byId($invitation->tenant_id, $invitation->inviter_membership_id);
        if ($inviter === null || ! $this->access->allows($inviter, 'memberships.invite', AccessScope::tenant())) {
            return false;
        }
        try {
            $employeeId = $invitation->intended_employee_id;
            if ($employeeId !== null) {
                $this->employeeLinks->authorize($inviter, $employeeId, $invitation->intended_user_id);
            }

            return array_all($grants, fn (InvitationGrant $grant): bool => $this->access->authorizePlannedGrant(
                $inviter, $grant->input, $employeeId,
            ) === $grant->rolePermissions);
        } catch (AuthorizationException) {
            return false;
        }
    }

    public function recipient(GlobalIdentityOperationContext $operation): string
    {
        if ($operation->type !== GlobalIdentityOperationType::Invitation) {
            return $this->identity->recipient($operation);
        }
        $invitation = $this->invitations->current($operation);
        $user = $invitation?->intended_user_id === null ? null : User::query()->find($invitation->intended_user_id);
        if ($user === null) {
            throw new GlobalIdentityKeyException('Identity operation recipient is unavailable.');
        }

        return $this->email->withEmail($user->id, $user->email_version, true, static fn (#[\SensitiveParameter] string $value): string => $value);
    }

    public function authorizeReplacement(GlobalIdentityOperationContext $previous, GlobalIdentityOperationContext $replacement): ?string
    {
        $invitation = $this->invitations->current($previous, lock: true);
        if ($invitation === null || $previous->type !== GlobalIdentityOperationType::Invitation || $replacement->type !== $previous->type
            || $replacement->tenantId !== $previous->tenantId || $replacement->userId !== $previous->userId) {
            throw new GlobalIdentityKeyException('Invitation replacement authority unavailable.');
        }
        $this->invitations->replace($invitation, $replacement->id);

        return null;
    }
}
