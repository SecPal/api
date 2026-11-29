<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use App\Http\Middleware\BindActiveMembership;
use App\Services\Access\AccessAssignmentService;
use Illuminate\Foundation\Http\FormRequest;

/** Check the operation before validation. Services check the exact resource under their write locks. */
abstract class ResourcePermissionRequest extends FormRequest
{
    protected const string PERMISSION = '';

    final public function authorize(AccessAssignmentService $access): bool
    {
        $membership = BindActiveMembership::optional($this);

        return $membership !== null && $access->scopesFor($membership, static::PERMISSION) !== [];
    }
}
