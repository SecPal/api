<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum EvidenceAction: string
{
    case Metadata = 'metadata';
    case Read = 'read';
    case Download = 'download';
    case Create = 'create';
    case Correct = 'correct';
    case Observe = 'observe';
    case Approve = 'approve';
    case Retention = 'retention';
    case Hold = 'hold';
    case Destroy = 'destroy';

    public function isRead(): bool
    {
        return in_array($this, [self::Metadata, self::Read, self::Download], true);
    }

    public function isRetentionAdministration(): bool
    {
        return in_array($this, [self::Retention, self::Hold, self::Destroy], true);
    }

    public function isOrdinaryProcessing(): bool
    {
        return $this->isRead() || in_array($this, [self::Approve, self::Correct, self::Observe], true);
    }
}
