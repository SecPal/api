<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

class StoreSiteRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'sites.create';

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return $this->siteRules(create: true);
    }

    /** @return array<string, list<string>> */
    protected function siteRules(bool $create): array
    {
        $presence = $create ? 'required' : 'sometimes';
        $address = $create ? 'required' : 'required_with:address';

        return [
            'name' => [$presence, 'string', 'max:255'],
            'site_number' => [$create ? 'nullable' : 'sometimes', 'string', 'max:50'],
            'customer_id' => [$presence, 'uuid'],
            'establishment_id' => [$presence, 'uuid'],
            'type' => [$presence, 'in:permanent,temporary'],
            'address' => [$presence, 'array:street,house_number,city,postal_code,country,latitude,longitude'],
            'address.street' => [$address, 'string', 'max:255'],
            'address.house_number' => ['nullable', 'string', 'max:10'],
            'address.city' => [$address, 'string', 'max:100'],
            'address.postal_code' => [$address, 'string', 'max:20'],
            'address.country' => [$address, 'string', 'size:2'],
            'address.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'address.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'contact' => ['nullable', 'array:name,email,phone,position', 'required_array_keys:name'],
            'contact.name' => ['required_with:contact', 'string', 'max:255'],
            'contact.email' => ['nullable', 'email', 'max:255'],
            'contact.phone' => ['nullable', 'string', 'max:50'],
            'contact.position' => ['nullable', 'string', 'max:100'],
            'access_instructions' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'metadata' => ['nullable', 'array'],
            'is_active' => [$create ? 'nullable' : 'sometimes', 'boolean'],
            'valid_from' => ['nullable', 'date_format:Y-m-d'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'tenant_id' => ['prohibited'],
            'legal_entity_id' => ['prohibited'],
            'organizational_unit_id' => ['prohibited'],
        ];
    }
}
