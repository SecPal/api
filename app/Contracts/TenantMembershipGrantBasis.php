<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Contracts;

use App\Models\TenantMembership;
use Carbon\CarbonImmutable;

interface TenantMembershipGrantBasis
{
    /**
     * Supply intervals for effective, non-revoked assignments with a valid
     * permission and applicable same-Tenant scope. Called under the account fence
     * in the same transaction as grant or employment changes. The query is
     * independent of the membership state, which is derived from these intervals.
     *
     * @return iterable<array{from: CarbonImmutable, until: ?CarbonImmutable}>
     */
    public function intervals(TenantMembership $membership, CarbonImmutable $at): iterable;
}
