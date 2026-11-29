<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Http\Requests\Concerns\InteractsWithCertificationValidation;
use App\Http\Requests\Concerns\InteractsWithEmployeeAddressValidation;
use App\Http\Requests\Concerns\InteractsWithWorkPermitValidation;
use App\Models\Employee;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * UpdateEmployeeRequest validates Employee update requests.
 *
 * All fields are optional (PATCH semantics).
 * Email uniqueness excludes the current employee.
 */
class UpdateEmployeeRequest extends FormRequest
{
    use InteractsWithCertificationValidation;
    use InteractsWithEmployeeAddressValidation;
    use InteractsWithWorkPermitValidation;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        /** @var Employee|null $employee */
        $employee = $this->route('employee');

        return $employee !== null && ($this->user()?->can('update', $employee) ?? false);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            /** @var Employee|null $employee */
            $employee = $this->route('employee');
            $this->validateEmployeeAddressesPayload($validator);
            if ($employee instanceof Employee) {
                $this->validateEmployeeEmail($validator, $employee);
            }
        });
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return array_merge([
            // Personal Data (will be encrypted)
            'first_name' => ['sometimes', 'required', 'string', 'max:255'],
            'last_name' => ['sometimes', 'required', 'string', 'max:255'],
            'date_of_birth' => ['sometimes', 'nullable', 'date', 'before:today'],
            'email' => ['sometimes', 'required', 'email', 'max:'.Employee::CONTACT_EMAIL_MAX_LENGTH],
            'phone' => ['sometimes', 'nullable', 'string', 'max:255'],
            'photo_path' => ['sometimes', 'nullable', 'string', 'max:255'],

            // BewachV § 16 Abs. 2 Nr. 1: BWR Tracking
            'bwr_id' => ['missing'],
            'bwr_status' => ['missing'],
            'bwr_registered_at' => ['missing'],
            'bwr_submission_date' => ['missing'],
            'bwr_notes' => ['missing'],

            // BewachV § 16 Abs. 2 Nr. 2: Identity Data
            'gender' => ['sometimes', 'nullable', Rule::in(['male', 'female', 'diverse'])],
            'birth_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'previous_names' => ['sometimes', 'nullable', 'array'],
            'previous_names.*' => ['string', 'max:255'],

            // BewachV § 16 Abs. 2 Nr. 3: Birth Place
            'birth_city' => ['sometimes', 'nullable', 'string', 'max:255'],
            'birth_country' => ['sometimes', 'nullable', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'],

            // BewachV § 16 Abs. 2 Nr. 4: Nationalities
            'nationalities' => ['sometimes', 'nullable', 'array'],
            'nationalities.*' => ['string', 'size:2', 'regex:/^[A-Z]{2}$/'],

            'addresses' => ['sometimes', 'nullable', 'array'],

            // Emergency contacts
            'emergency_contacts' => ['sometimes', 'nullable', 'array'],
            'emergency_contacts.*.name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['nullable', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:255'],
            'emergency_contacts.*.notes' => ['nullable', 'string', 'max:500'],

            // BewachV § 16 Abs. 2 Nr. 7: Intended Activities
            'intended_activities' => ['sometimes', 'nullable', 'array'],
            'intended_activities.*' => ['string', 'max:100'],

            // BewachV § 16 Abs. 2 Nr. 11: ID Document
            'id_document_type' => ['sometimes', 'nullable', Rule::in(['passport', 'id_card', 'residence_permit'])],
            'id_document_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'id_document_expiry' => ['sometimes', 'nullable', 'date', 'after:today'],
            // NOTE: id_document_copy_path is NOT client-writable (security risk)
            // This field is set server-side during file upload via dedicated upload endpoint

            // Retention & Employment End
            'employment_end_date' => ['missing'],
            'retention_period_end' => ['missing'],

            // Tax & Social Security (will be encrypted)
            'tax_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'social_security_number' => ['sometimes', 'nullable', 'string', 'max:255'],

            // Employment Status
            'status' => ['missing'],
            'position' => ['missing'],
            'management_level' => ['missing'],
            'hire_date' => ['missing'],
            'contract_start_date' => ['missing'],
            'termination_date' => ['missing'],
            'last_working_day' => ['missing'],

            // Contract Details
            'contract_type' => ['missing'],
            'weekly_hours' => ['missing'],
            'monthly_hours' => ['missing'],
            'hourly_rate' => ['missing'],

            // Health Insurance
            'health_insurance_type' => ['sometimes', 'nullable', Rule::in(['public', 'private', 'foreign'])],
            'health_insurance_provider' => ['sometimes', 'nullable', 'string', 'max:255'],
            'health_insurance_number' => ['sometimes', 'nullable', 'string', 'max:255'],

            // Legal Requirements (BewachV § 34a - Sachkunde)
            // Note: Sachkunde qualification NEVER expires - valid for life!
            'sachkunde_type' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sachkunde_certificate' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sachkunde_ihk_number' => ['sometimes', 'nullable', 'string', 'max:50'],
            'sachkunde_exam_date' => ['sometimes', 'nullable', 'date'],
            'sachkunde_issued_date' => ['sometimes', 'nullable', 'date'],

            // Work & Residence Permits
            'work_permit_type' => [
                Rule::requiredIf(fn (): bool => $this->touchesWorkPermitContext() && $this->requiresWorkPermitForCurrentPayload() && $this->mergedWorkPermitTypeIsNoneOrBlank()),
                'nullable',
                Rule::in(Employee::VALID_WORK_PERMIT_TYPES),
            ],
            'work_permit_number' => [
                Rule::requiredIf(fn (): bool => $this->touchesWorkPermitContext() && $this->requiresWorkPermitDetailsForCurrentPayload() && $this->mergedValueIsBlank('work_permit_number')),
                'nullable',
                'string',
                'max:255',
            ],
            'work_permit_expiry' => [
                Rule::requiredIf(fn (): bool => $this->touchesWorkPermitContext() && $this->requiresWorkPermitExpiryForCurrentPayload() && $this->mergedEmployeeValue('work_permit_expiry') === null),
                'nullable',
                'date',
                'after:today',
            ],
            'work_permit_issued_by' => [
                Rule::requiredIf(fn (): bool => $this->touchesWorkPermitContext() && $this->requiresWorkPermitDetailsForCurrentPayload() && $this->mergedValueIsBlank('work_permit_issued_by')),
                'nullable',
                'string',
                'max:255',
            ],
            'residence_permit_type' => ['sometimes', 'nullable', Rule::in(['unlimited', 'limited', 'none'])],
            'residence_permit_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'residence_permit_expiry' => ['sometimes', 'nullable', 'date'],

            // Criminal Record
            'criminal_record_status' => ['sometimes', 'nullable', Rule::in(['valid', 'expired', 'pending'])],
            'criminal_record_check_date' => ['sometimes', 'nullable', 'date'],

            'tenant_id' => ['missing'],
            'legal_entity_id' => ['missing'],
            'establishment_id' => ['missing'],
            'organizational_unit_id' => ['prohibited'],
        ], $this->employeeAddressItemRules(), $this->certificationValidationRules(true));
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return array_merge([
            'email.email' => __('Email address must be valid'),
            'email.unique' => __('Email address is already in use'),
            'status.missing' => __('Employee status is not writable on this endpoint.'),
            'bwr_id.missing' => __('BWR fields must be recorded through the personnel evidence endpoint.'),
            'bwr_status.missing' => __('BWR fields must be recorded through the personnel evidence endpoint.'),
            'bwr_registered_at.missing' => __('BWR fields must be recorded through the personnel evidence endpoint.'),
            'bwr_notes.missing' => __('BWR fields must be recorded through the personnel evidence endpoint.'),
            'employment_end_date.missing' => __('Retention fields are managed by the employee lifecycle and cannot be written directly.'),
            'retention_period_end.missing' => __('Retention fields are managed by the employee lifecycle and cannot be written directly.'),
            'termination_date.after_or_equal' => __('Termination date must be after or equal to contract start date'),

            // ISO country codes
            'birth_country.size' => 'Geburtsland muss ISO-Code mit 2 Buchstaben sein (z.B. DE, PL).',
            'birth_country.regex' => 'Geburtsland muss aus 2 Großbuchstaben bestehen.',
            'addresses.*.country.size' => 'Land muss ISO-Code mit 2 Buchstaben sein (z.B. DE, PL).',
            'addresses.*.country.regex' => 'Land muss aus 2 Großbuchstaben bestehen.',
            'nationalities.*.size' => 'Staatsangehörigkeit muss ISO-Code mit 2 Buchstaben sein (z.B. DE, TR).',
            'nationalities.*.regex' => 'Staatsangehörigkeit muss aus 2 Großbuchstaben bestehen.',

            // Emergency contacts
            'emergency_contacts.*.name.required' => 'Name für Notfallkontakt ist erforderlich.',
            'emergency_contacts.*.phone.required' => 'Telefonnummer für Notfallkontakt ist erforderlich.',
            'emergency_contacts.*.email.email' => 'E-Mail für Notfallkontakt muss gültig sein.',

            // Work permits
            'work_permit_type.required' => 'Arbeitserlaubnis-Typ ist für nicht freizügigkeitsberechtigte Staatsangehörigkeiten verpflichtend.',
            'work_permit_type.in' => 'Arbeitserlaubnis-Typ ist ungültig.',
            'work_permit_number.required' => 'Nummer der Arbeitserlaubnis ist verpflichtend.',
            'work_permit_issued_by.required' => 'Ausstellende Behörde der Arbeitserlaubnis ist verpflichtend.',
            'work_permit_expiry.required' => 'Ablaufdatum der Arbeitserlaubnis ist für befristete Arbeitserlaubnisse verpflichtend.',
            'work_permit_expiry.after' => 'Ablaufdatum der Arbeitserlaubnis muss in der Zukunft liegen.',
        ], $this->certificationValidationMessages());
    }

    private function touchesWorkPermitContext(): bool
    {
        foreach (['nationalities', 'work_permit_type', 'work_permit_number', 'work_permit_expiry', 'work_permit_issued_by'] as $field) {
            if ($this->exists($field)) {
                return true;
            }
        }

        return false;
    }

    private function validateEmployeeEmail(Validator $validator, Employee $employee): void
    {
        $email = $this->input('email');
        $tenantId = $employee->tenant_id;
        if ($tenantId < 1 || ! is_string($email) || $validator->errors()->has('email')) {
            return;
        }

        $matching = Employee::withTrashed()->where('tenant_id', $tenantId)
            ->where('email_idx', Employee::emailBlindIndex($tenantId, $email));
        $matching->whereKeyNot($employee->id);

        if ($matching->exists()) {
            $validator->errors()->add('email', __('validation.unique', ['attribute' => 'email']));
        }
    }
}
