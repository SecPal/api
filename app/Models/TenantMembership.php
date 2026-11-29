<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models;

use App\Enums\TenantMembershipState;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * The state and boundary are projections of the two authoritative bases.
 *
 * @property string $id
 * @property int $tenant_id
 * @property string|null $user_id
 * @property string|null $employee_id
 * @property CarbonImmutable|null $employee_link_verified_at
 * @property TenantMembershipState $state
 * @property bool $is_suspended
 * @property bool $basis_dirty
 * @property CarbonImmutable|null $next_boundary_at
 * @property CarbonImmutable|null $authority_until
 * @property int $authority_generation
 */
final class TenantMembership extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'state' => TenantMembershipState::class,
            'employee_link_verified_at' => 'immutable_datetime',
            'is_suspended' => 'boolean',
            'basis_dirty' => 'boolean',
            'next_boundary_at' => 'immutable_datetime',
            'authority_until' => 'immutable_datetime',
            'authority_generation' => 'integer',
        ];
    }
}
