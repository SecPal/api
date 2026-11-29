<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Repositories;

use App\Models\TenantInvitation;
use App\Services\GlobalIdentity\GlobalIdentityOperationContext;
use App\Services\Invitations\InvitationGrant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class TenantInvitationRepository
{
    public function find(string $id): ?TenantInvitation
    {
        return GlobalIdentityOperationContext::isCanonicalId($id) ? TenantInvitation::query()->find($id) : null;
    }

    /**
     * @param  list<string>  $operations
     * @return list<string>
     */
    public function issuerAccounts(array $operations): array
    {
        /** @var list<string> $ids */
        $ids = DB::table('tenant_invitations as invitation')
            ->join('tenant_memberships as issuer', static function (JoinClause $join): void {
                $join->on('invitation.tenant_id', '=', 'issuer.tenant_id')
                    ->on('invitation.inviter_membership_id', '=', 'issuer.id');
            })
            ->whereIn('invitation.id', $operations)->whereNotNull('issuer.user_id')->distinct()->pluck('issuer.user_id')->all();

        return $ids;
    }

    /** The caller holds the original issuer's account fence before resolving replacements. */
    public function latest(TenantInvitation $original): TenantInvitation
    {
        $invitation = $original;
        while (($replacement = TenantInvitation::query()->where('tenant_id', $original->tenant_id)
            ->where('replaces_invitation_id', $invitation->id)->first()) !== null) {
            $invitation = $replacement;
        }

        return $invitation;
    }

    public function current(GlobalIdentityOperationContext $context, bool $lock = false): ?TenantInvitation
    {
        $query = TenantInvitation::query()->where('tenant_id', $context->tenantId)->whereKey($context->id);
        $invitation = ($lock ? $query->lockForUpdate() : $query)->first();
        if ($invitation === null || $invitation->accepted_at !== null || $invitation->revoked_at !== null
            || ! $invitation->expires_at->isFuture() || $invitation->intended_user_id !== $context->userId
            || ($invitation->bound_to_user && $context->userId === null)
            || TenantInvitation::query()->where('replaces_invitation_id', $invitation->id)->exists()) {
            return null;
        }

        return $invitation;
    }

    public function accept(TenantInvitation $invitation, CarbonImmutable $acceptedAt): void
    {
        $invitation->forceFill(['accepted_at' => $acceptedAt])->saveOrFail();
    }

    public function revoke(TenantInvitation $invitation, CarbonImmutable $revokedAt): void
    {
        $invitation->forceFill(['revoked_at' => $revokedAt])->saveOrFail();
    }

    public function replace(TenantInvitation $invitation, string $replacementId): void
    {
        $invitation->replicate(['id', 'accepted_at', 'revoked_at', 'created_at', 'replaces_invitation_id'])->forceFill([
            'id' => $replacementId,
            'created_at' => now(),
            'replaces_invitation_id' => $invitation->id,
        ])->saveOrFail();
    }

    /** @param list<InvitationGrant> $grants */
    public function insert(
        string $id,
        int $tenantId,
        ?string $inviter,
        ?string $approval,
        ?string $intendedUser,
        array $grants,
        CarbonImmutable $expires,
        ?string $employeeId = null,
    ): TenantInvitation {
        $invitation = new TenantInvitation;
        $invitation->forceFill([
            'id' => $id,
            'tenant_id' => $tenantId,
            'inviter_membership_id' => $inviter,
            'bootstrap_approval_id' => $approval,
            'bound_to_user' => $intendedUser !== null,
            'intended_user_id' => $intendedUser,
            'intended_employee_id' => $employeeId,
            'grants' => array_map(static fn (InvitationGrant $grant): array => $grant->toStorage(), $grants),
            'created_at' => now(),
            'expires_at' => $expires,
        ])->saveOrFail();

        return $invitation;
    }
}
