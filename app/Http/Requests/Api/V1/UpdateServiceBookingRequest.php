<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests\Api\V1;

use Illuminate\Validation\Validator;

final class UpdateServiceBookingRequest extends ServiceBookingRequest
{
    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $rules = $this->businessRules([]);
        unset($rules['contract_id']);

        return array_merge(
            ['serviceBooking' => ['required', 'uuid']],
            $this->closedBodyRules($rules, self::UPDATE_FIELDS),
        );
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->mutationValidationData(['serviceBooking' => $this->route('serviceBooking')]);
    }

    /** @return list<callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->rejectMutationQueryParameters($validator);
                $originalBodyKeys = $this->getInputSource()->keys();

                if ($originalBodyKeys === []) {
                    $validator->errors()->add(
                        'serviceBooking',
                        'At least one Service Booking property is required.',
                    );
                }
            },
        ];
    }
}
