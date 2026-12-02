<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Contracts;

use App\Services\Access\AccessScope;
use Closure;
use Illuminate\Http\Request;

interface WorkEndpointAuthority
{
    /**
     * Prepare external evidence before the lifecycle transaction and verify current authority inside it.
     *
     * @return (Closure(int): bool)|null
     */
    public function prepare(Request $request, string $action, AccessScope $scope): ?Closure;
}
