<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

enum MembershipPreference: string
{
    case Ask = 'ask';
    case ResumeLast = 'resume_last';
}
