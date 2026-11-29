<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests\Api\V1;

/**
 * Request validation for activity log index filtering.
 *
 * Supports filtering by:
 * - Date range (from_date, to_date)
 * - Log name (log_name)
 * - Search (description + persisted subject metadata)
 * - Causer type and ID
 * - Subject type and ID
 *
 * Authorization handled by ActivityPolicy.
 *
 * @see \App\Http\Controllers\Api\V1\ActivityLogController
 * @see \App\Policies\ActivityPolicy
 */
class IndexActivityLogRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'activity_log.read';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            // Date range filtering
            'from_date' => ['nullable', 'date'],
            'to_date' => ['nullable', 'date', 'after_or_equal:from_date'],

            // Log name filtering (exact match)
            'log_name' => ['nullable', 'string', 'max:255'],

            // Search in description and persisted subject metadata (case-insensitive)
            'search' => ['nullable', 'string', 'max:255'],

            // Causer filtering
            'causer_type' => ['nullable', 'string', 'max:255'],
            'causer_id' => ['nullable', 'uuid'],

            // Subject filtering
            'subject_type' => ['nullable', 'string', 'max:255'],
            'subject_id' => ['nullable', 'uuid'],

            // Pagination
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],

            // Include verification data
            'include_verification' => ['nullable', 'boolean'],
        ];
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to_date.after_or_equal' => 'End date must be on or after start date.',
            'per_page.max' => 'Maximum 100 items per page.',
        ];
    }
}
