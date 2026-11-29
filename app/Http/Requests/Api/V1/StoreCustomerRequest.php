<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests\Api\V1;

/**
 * Store Customer Request validation.
 *
 * Validates customer creation with required fields:
 * - name (company/organization name)
 * - billing_address (structured JSON)
 * - contact (optional primary contact)
 *
 * @see SecPal/api#313 Customer CRUD API endpoints
 */
class StoreCustomerRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'customers.create';

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'vat_id' => ['nullable', 'string', 'max:32'],
            'legal_entity_id' => ['prohibited'],
            'customer_number' => ['nullable', 'string', 'max:50'],
            'billing_address' => ['required', 'array'],
            'billing_address.street' => ['required', 'string', 'max:255'],
            'billing_address.house_number' => ['nullable', 'string', 'max:10'],
            'billing_address.city' => ['required', 'string', 'max:100'],
            'billing_address.postal_code' => ['required', 'string', 'max:20'],
            'billing_address.country' => ['required', 'string', 'size:2'], // ISO 3166-1 alpha-2
            'billing_address.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'billing_address.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'is_active' => ['nullable', 'boolean'],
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
