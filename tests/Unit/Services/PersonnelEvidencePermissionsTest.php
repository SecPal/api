<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

use App\Services\Access\AccessPermissionCatalog;
use App\Services\Access\AccessScopeType;
use App\Services\PersonnelEvidence\EvidenceAction;
use App\Services\PersonnelEvidence\EvidenceClassification;

it('requires classification-specific actions and excludes customer and site access', function (): void {
    $metadata = EvidenceClassification::Agreement->permission(EvidenceAction::Metadata);
    $download = EvidenceClassification::Agreement->permission(EvidenceAction::Download);
    $hold = EvidenceClassification::Dispute->permission(EvidenceAction::Hold);
    $destroy = EvidenceClassification::Dispute->permission(EvidenceAction::Destroy);

    expect($metadata)->not->toBe($download)
        ->and($hold)->not->toBe($destroy)
        ->and(AccessPermissionCatalog::codes())->toContain($metadata, $download, $hold, $destroy)
        ->and(AccessPermissionCatalog::applies($metadata, AccessScopeType::Establishment))->toBeTrue()
        ->and(AccessPermissionCatalog::applies($metadata, AccessScopeType::Customer))->toBeFalse()
        ->and(AccessPermissionCatalog::applies($metadata, AccessScopeType::Site))->toBeFalse()
        ->and(AccessPermissionCatalog::applies($metadata, AccessScopeType::LinkedEmployee))->toBeFalse()
        ->and(AccessPermissionCatalog::applies($hold, AccessScopeType::Establishment))->toBeFalse();
});

it('limits own evidence grants to released agreement read actions on the linked employee', function (): void {
    $own = EvidenceClassification::Agreement->ownPermission(EvidenceAction::Download);

    expect($own)->not->toBeNull()
        ->and(EvidenceClassification::Health->ownPermission(EvidenceAction::Download))->toBeNull()
        ->and(EvidenceClassification::Agreement->ownPermission(EvidenceAction::Destroy))->toBeNull()
        ->and(AccessPermissionCatalog::applies((string) $own, AccessScopeType::LinkedEmployee))->toBeTrue()
        ->and(AccessPermissionCatalog::applies((string) $own, AccessScopeType::Tenant))->toBeFalse();
});
