<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Models\Employment;

use App\Models\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property int $tenant_id
 * @property string $employee_id
 * @property string $initial_terms_id
 * @property CarbonImmutable $valid_from
 * @property CarbonImmutable|null $contractual_valid_until
 * @property CarbonImmutable|null $confirmed_end_at
 * @property CarbonImmutable|null $valid_until
 * @property string|null $end_evidence_id
 * @property string|null $end_verification
 * @property-read Employee|null $employee
 */
final class EmploymentPeriod extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.uP';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'employee_id', 'initial_terms_id', 'valid_from', 'contractual_valid_until'];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'valid_from' => 'immutable_datetime',
            'contractual_valid_until' => 'immutable_datetime',
            'confirmed_end_at' => 'immutable_datetime',
            'valid_until' => 'immutable_datetime',
        ];
    }
}
