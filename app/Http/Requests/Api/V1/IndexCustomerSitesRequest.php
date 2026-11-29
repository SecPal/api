<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests\Api\V1;

/**
 * IndexCustomerSitesRequest validates customer site list filters.
 */
class IndexCustomerSitesRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'customers.read';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'is_active' => ['nullable', 'boolean'],
            'type' => ['nullable', 'in:permanent,temporary'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
