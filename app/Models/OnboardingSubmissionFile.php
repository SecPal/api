<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Models;

use App\Casts\EncryptedWithDek;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/** @property string $file_name */
class OnboardingSubmissionFile extends TenantEncryptedModel
{
    use HasUuids;
    use SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'onboarding_form_submission_id',
        'uploaded_by',
        'document_type',
        'document_subtype',
        'idempotency_key',
        'content_fingerprint',
        'file_path',
        'file_name',
        'mime_type',
        'file_size',
    ];

    protected $hidden = ['file_name_enc', 'content_fingerprint', 'idempotency_key'];

    protected function casts(): array
    {
        return ['file_name' => EncryptedWithDek::class.':file_name_enc'];
    }

    /**
     * @return BelongsTo<OnboardingFormSubmission, $this>
     */
    public function submission(): BelongsTo
    {
        return $this->belongsTo(OnboardingFormSubmission::class, 'onboarding_form_submission_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
