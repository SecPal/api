<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum EvidenceObservation: string
{
    case Draft = 'draft';
    case Approval = 'approval';
    case Print = 'print';
    case Signature = 'signature';
    case Dispatch = 'dispatch';
    case Receipt = 'receipt';
    case NoticeExpiry = 'notice_expiry';
}
