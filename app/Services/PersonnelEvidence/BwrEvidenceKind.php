<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum BwrEvidenceKind: string
{
    case UploadCompleted = 'upload_completed';
    case CopyDestructionDeclared = 'copy_destruction_declared';
    case RegistrationState = 'registration_state';
}
