<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Access\AccessScope;
use Illuminate\Http\Request;

interface WorkEndpointAuthority
{
    /** Verify current endpoint proof, server approval, and the endpoint's authority for this exact action and scope. */
    public function allows(Request $request, int $tenantId, string $action, AccessScope $scope): bool;
}
