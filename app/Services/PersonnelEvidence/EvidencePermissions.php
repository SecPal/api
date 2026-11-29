<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use App\Services\Access\AccessScopeType;

/** Classification-specific rights for the shared Access Assignment catalog. */
final class EvidencePermissions
{
    /** @return list<string> */
    public static function codes(): array
    {
        $codes = [];
        foreach (EvidenceClassification::cases() as $classification) {
            foreach (EvidenceAction::cases() as $action) {
                $codes[] = $classification->permission($action);
                if (($own = $classification->ownPermission($action)) !== null) {
                    $codes[] = $own;
                    $codes[] = self::delegationCeiling($own);
                }
            }
        }

        return $codes;
    }

    public static function applies(string $permission, AccessScopeType $scope): bool
    {
        if (str_starts_with($permission, 'access_assignments.delegate_personnel_evidence_agreement_own_')) {
            return self::ownAction(substr($permission, strlen('access_assignments.delegate_personnel_evidence_agreement_own_')))
                && in_array($scope, [AccessScopeType::Tenant, AccessScopeType::LinkedEmployee], true);
        }
        if (str_starts_with($permission, 'personnel_evidence.agreement.own.')) {
            return $scope === AccessScopeType::LinkedEmployee
                && self::ownAction(substr($permission, strlen('personnel_evidence.agreement.own.')));
        }
        $parts = explode('.', $permission);
        if (count($parts) !== 3 || $parts[0] !== 'personnel_evidence'
            || EvidenceClassification::tryFrom($parts[1]) === null
            || ($action = EvidenceAction::tryFrom($parts[2])) === null) {
            return false;
        }

        return $scope === AccessScopeType::Tenant
            || ($scope === AccessScopeType::Establishment && ! $action->isRetentionAdministration());
    }

    public static function delegationCeiling(string $permission): string
    {
        return str_starts_with($permission, 'personnel_evidence.agreement.own.')
            ? 'access_assignments.delegate_'.str_replace('.', '_', $permission)
            : $permission;
    }

    private static function ownAction(string $value): bool
    {
        return EvidenceAction::tryFrom($value)?->isRead() ?? false;
    }
}
