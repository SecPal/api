<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum EvidenceClassification: string
{
    case Agreement = 'agreement';
    case Qualification = 'qualification';
    case Identity = 'identity';
    case BwrUpload = 'bwr_upload';
    case WorkAuthorization = 'work_authorization';
    case Termination = 'termination';
    case Dispute = 'dispute';
    case Banking = 'banking';
    case Tax = 'tax';
    case Health = 'health';
    case CriminalRecords = 'criminal_records';
    case Onboarding = 'onboarding';

    public function permission(EvidenceAction $action): string
    {
        return "personnel_evidence.{$this->value}.{$action->value}";
    }

    public function ownPermission(EvidenceAction $action): ?string
    {
        return $this === self::Agreement && $action->isRead()
            ? "personnel_evidence.agreement.own.{$action->value}"
            : null;
    }
}
