<?php

// SPDX-FileCopyrightText: 2025 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Models;

use App\Casts\EncryptedWithDek;
use App\Models\Concerns\EnforcesTenantRouteBinding;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * OnboardingFormSubmission model.
 *
 * @property string $id
 * @property int $tenant_id
 * @property string $employee_id
 * @property string $form_template_id
 * @property array<string, mixed>|null $form_data Encrypted submitted form data (emergency contacts, banking details, etc.)
 * @property string $status draft|submitted|approved|rejected
 * @property \Illuminate\Support\Carbon|null $submitted_at
 * @property string|null $reviewed_by
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property string|null $review_notes
 */
class OnboardingFormSubmission extends TenantEncryptedModel
{
    /** @use HasFactory<\Database\Factories\OnboardingFormSubmissionFactory> */
    use EnforcesTenantRouteBinding, HasFactory, HasUuids, SoftDeletes {
        EnforcesTenantRouteBinding::resolveRouteBindingQuery insteadof HasUuids;
        HasUuids::resolveRouteBindingQuery as resolveUuidRouteBindingQuery;
    }

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'form_template_id',
        'form_data',
        'status',
        'submitted_at',
        'reviewed_by',
        'reviewed_at',
        'review_notes',
    ];

    protected $hidden = [
        'form_data_enc',
        'review_notes_enc',
    ];

    protected function casts(): array
    {
        return [
            'form_data' => EncryptedWithDek::class.':form_data_enc,array',
            'review_notes' => EncryptedWithDek::class.':review_notes_enc',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Employee, $this>
     */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /**
     * @return BelongsTo<OnboardingFormTemplate, $this>
     */
    public function formTemplate(): BelongsTo
    {
        return $this->belongsTo(OnboardingFormTemplate::class, 'form_template_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return HasMany<OnboardingSubmissionFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(OnboardingSubmissionFile::class, 'onboarding_form_submission_id');
    }

    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    protected function applyTenantRouteBindingConstraint(Builder $query, int $tenantId): Builder
    {
        return $query->where('tenant_id', $tenantId);
    }
}
