<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Http\Middleware\BindActiveMembership;
use App\Models\Employee;
use App\Models\OnboardingFormSubmission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateOnboardingSubmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        $submission = $this->route('submission');

        $actor = BindActiveMembership::get($this);
        if (! $submission instanceof OnboardingFormSubmission
            || $submission->tenant_id !== $actor->tenant_id || $submission->employee_id !== $actor->employee_id) {
            abort(404);
        }

        return $submission->employee?->status === Employee::STATUS_PRE_CONTRACT;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'form_data' => ['sometimes', 'required_without:status', 'array'],
            'status' => ['sometimes', 'required_without:form_data', 'in:draft,submitted'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->hasAny(['form_data', 'status'])) {
                $validator->errors()->add('form_data', 'The form data field is required when status is not present.');
                $validator->errors()->add('status', 'The status field is required when form data is not present.');
            }
        });
    }
}
