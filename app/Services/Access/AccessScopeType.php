<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

enum AccessScopeType: string
{
    case Tenant = 'tenant';
    case Establishment = 'establishment';
    case Customer = 'customer';
    case Site = 'site';
    case LinkedEmployee = 'linked_employee';
    case RecipientMembership = 'recipient_membership';

    public function column(): ?string
    {
        return match ($this) {
            self::Tenant => null,
            self::Establishment => 'establishment_id',
            self::Customer => 'customer_id',
            self::Site => 'site_id',
            self::LinkedEmployee => 'employee_id',
            self::RecipientMembership => 'recipient_membership_id',
        };
    }
}
