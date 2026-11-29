<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

enum RetentionState: string
{
    case AwaitEvent = 'await_event';
    case Retain = 'retain';
    case Review = 'review';
    case PurposeEnded = 'purpose_ended';
    case RequiredDestruction = 'required_destruction';
}
