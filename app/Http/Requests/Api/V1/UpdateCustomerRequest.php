<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests\Api\V1;

/**
 * Update Customer Request validation.
 *
 * All fields are optional for partial updates.
 * Validates Tenant-owned master data when provided.
 *
 * @see SecPal/api#313 Customer CRUD API endpoints
 */
class UpdateCustomerRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'customers.update';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'max:255'],
            'vat_id' => ['sometimes', 'nullable', 'string', 'max:32'],
            'legal_entity_id' => ['prohibited'],
            'billing_address' => ['sometimes', 'array'],
            'billing_address.street' => ['required_with:billing_address', 'string', 'max:255'],
            'billing_address.house_number' => ['nullable', 'string', 'max:10'],
            'billing_address.city' => ['required_with:billing_address', 'string', 'max:100'],
            'billing_address.postal_code' => ['required_with:billing_address', 'string', 'max:20'],
            'billing_address.country' => ['required_with:billing_address', 'string', 'size:2'],
            'billing_address.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'billing_address.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'is_active' => ['sometimes', 'boolean'],
            'tenant_id' => ['prohibited'],
            'organizational_unit_id' => ['prohibited'],
            'contact' => ['prohibited'],
            'notes' => ['prohibited'],
            'metadata' => ['prohibited'],
        ];
    }

    /**
     * Get custom attribute names for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'billing_address.street' => 'billing street',
            'billing_address.city' => 'billing city',
            'billing_address.postal_code' => 'billing postal code',
            'billing_address.country' => 'billing country',
        ];
    }
}
