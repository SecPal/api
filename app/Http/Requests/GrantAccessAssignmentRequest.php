<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Access\AccessScopeType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class GrantAccessAssignmentRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return array_filter($this->json()->all(), is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return self::grantRules();
    }

    /** @return array<string, list<mixed>> */
    public static function grantRules(string $prefix = ''): array
    {
        return [
            $prefix.'right' => ['required', 'array:kind,name'],
            $prefix.'right.kind' => ['required', Rule::in(['permission', 'role'])],
            $prefix.'right.name' => ['required', 'string', 'max:255'],
            $prefix.'scopes' => ['required', 'array', 'list', 'min:1'],
            $prefix.'scopes.*' => ['required', 'array:kind,target_id'],
            $prefix.'scopes.*.kind' => ['required', Rule::enum(AccessScopeType::class)],
            $prefix.'scopes.*.target_id' => ['sometimes', 'required', 'uuid'],
            $prefix.'valid_from' => ['required', 'date_format:Y-m-d\TH:i:s\Z'],
            $prefix.'valid_until' => ['present', 'nullable', 'date_format:Y-m-d\TH:i:s\Z', 'after:'.$prefix.'valid_from'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->isJson() || array_diff($this->json()->keys(), ['right', 'scopes', 'valid_from', 'valid_until']) !== []) {
                $validator->errors()->add('payload', 'The access grant contains unsupported fields.');
            }
        });
    }
}
