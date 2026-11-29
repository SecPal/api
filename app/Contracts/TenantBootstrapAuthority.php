<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Invitations\TenantBootstrapPlan;

/** Bound by the approved operational context for the privileged command. */
interface TenantBootstrapAuthority
{
    public function approvedPlan(string $approvalId): TenantBootstrapPlan;
}
