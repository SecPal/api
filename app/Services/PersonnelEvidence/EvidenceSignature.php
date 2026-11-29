<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum EvidenceSignature: string
{
    case OriginalWriting = 'original_writing';
    case Electronic = 'electronic';
    case Unverified = 'unverified';
}
