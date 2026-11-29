<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum EvidenceHoldAuthority: string
{
    case Claim = 'claim';
    case Dispute = 'dispute';
    case RegulatoryRequirement = 'regulatory_requirement';
    case ProcessingRestriction = 'processing_restriction';
}
