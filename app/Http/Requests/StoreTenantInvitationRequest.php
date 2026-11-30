<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests;

use App\Exceptions\GlobalIdentityKeyException;
use App\Services\GlobalIdentity\GlobalEmailAddress;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreTenantInvitationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return array_filter($this->json()->all(), is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'max:254', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value)) {
                    return;
                }
                try {
                    GlobalEmailAddress::parse($value);
                } catch (GlobalIdentityKeyException) {
                    $fail('The email field must be a valid email address.');
                }
            }],
            'employee_id' => ['sometimes', 'required', 'uuid'],
            'grants' => ['present', 'array', 'list'],
            'grants.*' => ['required', 'array:right,scopes,valid_from,valid_until'],
            ...GrantAccessAssignmentRequest::grantRules('grants.*.'),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $data = $this->validationData();
            if (! $this->isJson() || array_diff($this->json()->keys(), ['email', 'employee_id', 'grants']) !== []) {
                $validator->errors()->add('payload', 'The invitation contains unsupported fields.');
            }
            if (($data['grants'] ?? null) === [] && ! isset($data['employee_id'])) {
                $validator->errors()->add('grants', 'An ordinary invitation requires at least one grant.');
            }
        });
    }
}
