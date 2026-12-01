<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $credential_id
 * @property string $revision
 * @property ?string $withdrawn_revision
 * @property ?string $confirmed_revision
 * @property ?string $confirmed_generation
 * @property ?int $candidate_id
 * @property ?string $candidate_verifier
 * @property ?string $predecessor_generation
 * @property ?string $target_id
 * @property ?int $target_generation
 * @property ?CarbonImmutable $prepare_expires_at
 * @property ?CarbonImmutable $credential_expires_at
 */
final class NativeCredentialAdoption extends Model
{
    protected $primaryKey = 'credential_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $hidden = ['candidate_verifier'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'prepare_expires_at' => 'immutable_datetime',
            'credential_expires_at' => 'immutable_datetime',
        ];
    }
}
