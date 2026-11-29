<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum EmploymentEndBasis: string
{
    case OrdinaryTermination = 'ordinary_termination';
    case ExtraordinaryTermination = 'extraordinary_termination';
    case MutualAgreement = 'mutual_agreement';
    case FixedTermExpiry = 'fixed_term_expiry';
    case CourtDecisionOrSettlement = 'court_decision_or_settlement';

    public function classification(): EvidenceClassification
    {
        return match ($this) {
            self::FixedTermExpiry => EvidenceClassification::Agreement,
            self::CourtDecisionOrSettlement => EvidenceClassification::Dispute,
            default => EvidenceClassification::Termination,
        };
    }

    public function requiresReceipt(): bool
    {
        return $this === self::OrdinaryTermination || $this === self::ExtraordinaryTermination;
    }

    public function requiresOriginalWriting(): bool
    {
        return $this->requiresReceipt() || $this === self::MutualAgreement;
    }
}
