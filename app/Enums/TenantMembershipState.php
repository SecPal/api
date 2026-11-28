<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Enums;

enum TenantMembershipState: string
{
    case Ended = 'ended';
    case Suspended = 'suspended';
    case Active = 'active';
    case Planned = 'planned';
}
