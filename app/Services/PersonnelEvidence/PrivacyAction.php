<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum PrivacyAction: string
{
    case Hold = 'hold';
    case Restrict = 'restrict';
    case Release = 'release';
    case Minimize = 'minimize';
    case ClosePurpose = 'close_purpose';
    case PurposeEvent = 'purpose_event';
    case ReopenPurpose = 'reopen_purpose';
    case Erase = 'erase';

    public function createsHold(): bool
    {
        return $this === self::Hold || $this === self::Restrict;
    }

    public function recordsPurposeEvent(): bool
    {
        return $this === self::PurposeEvent || $this === self::ReopenPurpose;
    }
}
