<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests\Api\V1;

/**
 * IndexSiteRequest validates site list filters.
 */
class IndexSiteRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'sites.read';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'type' => ['nullable', 'in:permanent,temporary'],
            'customer_id' => [
                'nullable',
                'uuid',
            ],
            'establishment_id' => [
                'nullable',
                'uuid',
            ],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
