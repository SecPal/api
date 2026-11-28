<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property int $tenant_id
 * @property string $membership_id
 * @property string|null $granted_by_membership_id
 * @property string|null $permission
 * @property string|null $role_id
 * @property list<string>|null $role_permission_ceiling
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $valid_until
 * @property CarbonImmutable|null $revoked_at
 * @property CarbonImmutable|null $expiry_recorded_at
 */
final class AccessAssignment extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'role_permission_ceiling' => 'array',
            'valid_from' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'expiry_recorded_at' => 'immutable_datetime',
        ];
    }
}
