<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Http\Middleware\BindActiveMembership;
use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * SubmitOnboardingFormRequest validates onboarding form submission requests.
 *
 * Form data structure is validated against the form template schema at controller level.
 */
class SubmitOnboardingFormRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $actor = BindActiveMembership::get($this);

        return Employee::query()->where('tenant_id', $actor->tenant_id)
            ->whereKey($actor->employee_id)->where('status', Employee::STATUS_PRE_CONTRACT)->exists();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $tenantId = BindActiveMembership::get($this)->tenant_id;

        return [
            'form_template_id' => [
                'bail', 'required', 'uuid',
                Rule::exists('onboarding_form_templates', 'id')->where(
                    static fn (\Illuminate\Database\Query\Builder $query) => $query->whereNull('deleted_at')
                        ->where(static fn (\Illuminate\Database\Query\Builder $templates) => $templates
                            ->whereNull('tenant_id')->orWhere('tenant_id', $tenantId)),
                ),
            ],
            'form_data' => ['present', 'array'],
            'status' => ['required', 'in:draft,submitted'],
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
            'form_template_id.required' => __('Form template is required'),
            'form_template_id.exists' => __('Selected form template does not exist'),
            'form_data.present' => __('Form data is required'),
            'form_data.array' => __('Form data must be an array'),
        ];
    }
}
