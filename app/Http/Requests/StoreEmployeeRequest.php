<?php

// SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace App\Http\Requests;

use App\Http\Requests\Concerns\InteractsWithEmployeeAddressValidation;
use App\Http\Requests\Concerns\InteractsWithWorkPermitValidation;
use App\Models\Employee;
use App\Services\Access\AccessScope;
use App\Services\MembershipContext\MembershipRequestAuthorization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * StoreEmployeeRequest validates Employee creation requests.
 *
 * All personal data fields will be encrypted by the Employee model mutators.
 */
class StoreEmployeeRequest extends FormRequest
{
    use InteractsWithEmployeeAddressValidation;
    use InteractsWithWorkPermitValidation;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(MembershipRequestAuthorization $authorization): bool
    {
        return $authorization->runUser($this, 'employees.create', AccessScope::tenant(), static fn (): bool => true);
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return array_filter($this->json()->all(), is_string(...), ARRAY_FILTER_USE_KEY);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $this->validateEmployeeAddressesPayload($validator);
            $fields = array_filter(array_keys($this->rules()), static fn (string $field): bool => ! str_contains($field, '.'));
            if (! $this->isJson() || array_diff($this->json()->keys(), $fields) !== []) {
                $validator->errors()->add('payload', 'The personnel record contains unsupported fields.');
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
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'before:today'],
            'email' => ['required', 'email', 'max:'.Employee::CONTACT_EMAIL_MAX_LENGTH],
            'phone' => ['nullable', 'string', 'max:255'],

            // BewachV § 16 Abs. 2 Nr. 1: BWR Tracking
            'bwr_id' => [
                'nullable',
                'string',
                'size:7',
                'regex:/^[0-9]{7}$/',
            ],

            // BewachV § 16 Abs. 2 Nr. 2: Identity Data
            'gender' => ['nullable', Rule::in(['male', 'female', 'diverse'])],
            'birth_name' => ['nullable', 'string', 'max:255'], // Will be encrypted
            'previous_names' => ['nullable', 'array'], // JSON array of strings
            'previous_names.*' => ['string', 'max:255'],

            // BewachV § 16 Abs. 2 Nr. 3: Birth Place
            'birth_city' => ['nullable', 'string', 'max:255'],
            'birth_country' => ['nullable', 'string', 'size:2', 'regex:/^[A-Z]{2}$/'], // ISO 3166-1 alpha-2 Geburtsland

            // BewachV § 16 Abs. 2 Nr. 4: Nationalities (supports dual citizenship)
            'nationalities' => ['nullable', 'array'], // JSON array of ISO codes
            'nationalities.*' => ['string', 'size:2', 'regex:/^[A-Z]{2}$/'], // e.g., ["DE", "PL"]

            'addresses' => ['nullable', 'array'],

            // Emergency contacts
            'emergency_contacts' => ['nullable', 'array'],
            'emergency_contacts.*.name' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.relationship' => ['nullable', 'string', 'max:100'],
            'emergency_contacts.*.phone' => ['required', 'string', 'max:255'],
            'emergency_contacts.*.email' => ['nullable', 'email', 'max:255'],
            'emergency_contacts.*.notes' => ['nullable', 'string', 'max:500'],

            // BewachV § 16 Abs. 2 Nr. 7: Intended Activities
            'intended_activities' => ['nullable', 'array'], // JSON array of activity codes
            'intended_activities.*' => ['string', 'max:100'],

            // BewachV § 16 Abs. 2 Nr. 11: ID Document
            'id_document_type' => ['nullable', Rule::in(['passport', 'id_card', 'residence_permit'])],
            'id_document_number' => ['nullable', 'string', 'max:255'], // Will be encrypted
            'id_document_expiry' => ['nullable', 'date', 'after:today'],
            // NOTE: id_document_copy_path is NOT client-writable (security risk)
            // This field is set server-side during file upload via dedicated upload endpoint

            // Retention & Employment End (BewachV § 21)

            // Tax & Social Security (will be encrypted)
            'tax_id' => ['nullable', 'string', 'max:255'],
            'social_security_number' => ['nullable', 'string', 'max:255'],

            // Employment Status
            'status' => ['required', Rule::in(Employee::VALID_STATUSES)],

            // Contract Details

            // Health Insurance
            'health_insurance_type' => ['nullable', Rule::in(['public', 'private', 'foreign'])],
            'health_insurance_provider' => ['nullable', 'string', 'max:255'],
            'health_insurance_number' => ['nullable', 'string', 'max:255'],

            // Legal Requirements (BewachV § 34a - Sachkunde)
            // Note: Sachkunde qualification NEVER expires - valid for life!
            'sachkunde_type' => ['nullable', 'string', 'max:255'],
            'sachkunde_certificate' => ['nullable', 'string', 'max:255'],
            'sachkunde_ihk_number' => ['nullable', 'string', 'max:50'], // IHK certificate number
            'sachkunde_exam_date' => ['nullable', 'date'], // Exam date
            'sachkunde_issued_date' => ['nullable', 'date'], // Certificate issue date

            // Work & Residence Permits
            'work_permit_type' => [
                Rule::requiredIf(fn (): bool => $this->requiresWorkPermitForCurrentPayload()),
                'nullable',
                Rule::in(Employee::VALID_WORK_PERMIT_TYPES),
            ],
            'work_permit_number' => [
                Rule::requiredIf(fn (): bool => $this->requiresWorkPermitDetailsForCurrentPayload()),
                'nullable',
                'string',
                'max:255',
            ],
            'work_permit_expiry' => [
                Rule::requiredIf(fn (): bool => $this->requiresWorkPermitExpiryForCurrentPayload()),
                'nullable',
                'date',
                'after:today',
            ],
            'residence_permit_type' => ['nullable', Rule::in(['unlimited', 'limited', 'none'])],
            'residence_permit_number' => ['nullable', 'string', 'max:255'],
            'residence_permit_expiry' => ['nullable', 'date'],

            // Criminal Record
            'criminal_record_status' => ['nullable', Rule::in(['valid', 'expired', 'pending'])],
            'criminal_record_check_date' => ['nullable', 'date'],

        ], $this->employeeAddressItemRules());
    }

    /**
     * Get custom messages for validator errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            // Basic fields
            'first_name.required' => __('First name is required'),
            'last_name.required' => __('Last name is required'),
            'date_of_birth.required' => __('Date of birth is required'),
            'email.required' => __('Email address is required'),
            'email.email' => __('Email address must be valid'),
            'status.required' => __('Employment status is required'),
            'status.in' => __('Valid employee statuses are: :statuses.', [
                'statuses' => implode(', ', Employee::VALID_STATUSES),
            ]),

            // BWR-ID validation
            'bwr_id.size' => 'Die Bewacher-ID muss exakt 7 Ziffern haben.',
            'bwr_id.regex' => 'Die Bewacher-ID darf nur Ziffern enthalten (0000000-9999999).',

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
            'work_permit_expiry.required' => 'Ablaufdatum der Arbeitserlaubnis ist für befristete Arbeitserlaubnisse verpflichtend.',
            'work_permit_expiry.after' => 'Ablaufdatum der Arbeitserlaubnis muss in der Zukunft liegen.',
        ];
    }
}
