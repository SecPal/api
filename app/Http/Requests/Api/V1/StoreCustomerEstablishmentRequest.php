<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

final class StoreCustomerEstablishmentRequest extends ResourcePermissionRequest
{
    protected const string PERMISSION = 'customers.update';

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'uuid'],
            'establishment_id' => ['required', 'uuid'],
            'contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'comments' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'organizational_unit_id' => ['prohibited'],
        ];
    }
}
