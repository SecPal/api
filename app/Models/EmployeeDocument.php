<?php

// SPDX-FileCopyrightText: 2025 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Models;

use App\Casts\EncryptedWithDek;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * EmployeeDocument model.
 *
 * @property string $id
 * @property int $tenant_id
 * @property string $employee_id
 * @property string $uploaded_by
 * @property string $title
 * @property string|null $description
 * @property string $document_type
 * @property string $file_path
 * @property string $file_name
 * @property string $mime_type
 * @property int $file_size
 * @property \Illuminate\Support\Carbon|null $expiry_date
 * @property string $status
 * @property bool $visible_to_employee
 */
class EmployeeDocument extends TenantEncryptedModel
{
    /** @use HasFactory<\Database\Factories\EmployeeDocumentFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'employee_id',
        'uploaded_by',
        'title',
        'description',
        'document_type',
        'file_path',
        'file_name',
        'mime_type',
        'file_size',
        'expiry_date',
        'status',
        'visible_to_employee',
    ];

    protected $hidden = ['title_enc', 'description_enc', 'file_name_enc'];

    protected function casts(): array
    {
        return [
            'title' => EncryptedWithDek::class.':title_enc',
            'description' => EncryptedWithDek::class.':description_enc',
            'file_name' => EncryptedWithDek::class.':file_name_enc',
            'expiry_date' => 'date',
            'file_size' => 'integer',
            'visible_to_employee' => 'boolean',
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
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}
