<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Invitations\EmployeeLinkProof;
use App\Services\Invitations\InvitationRegistration;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\Validator;

final class ConsumeTenantInvitationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return array_filter($this->json()->all(), is_string(...), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, list<string|Password>> */
    public function rules(): array
    {
        $rules = [
            'token' => ['required', 'string', 'max:128'],
            'employee_proof' => ['sometimes', 'required', 'array:first_name,last_name,date_of_birth'],
            'employee_proof.first_name' => ['required_with:employee_proof', 'string', 'max:255'],
            'employee_proof.last_name' => ['required_with:employee_proof', 'string', 'max:255'],
            'employee_proof.date_of_birth' => ['required_with:employee_proof', 'date_format:Y-m-d', 'before:today'],
        ];

        if ($this->routeIs('identity.invitations.register')) {
            $rules['name'] = ['required', 'string', 'max:255'];
            $rules['password'] = ['required', 'string', 'max:512', Password::defaults()];
        }

        return $rules;
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $fields = $this->routeIs('identity.invitations.register')
                ? ['token', 'name', 'password', 'employee_proof'] : ['token', 'employee_proof'];
            if (! $this->isJson() || array_diff($this->json()->keys(), $fields) !== []) {
                $validator->errors()->add('payload', 'The invitation contains unsupported fields.');
            }
        });
    }

    public function invitationToken(): string
    {
        /** @var string $token */
        $token = $this->validated('token');

        return $token;
    }

    public function registration(): ?InvitationRegistration
    {
        $name = $this->validated('name');
        $password = $this->validated('password');

        return is_string($name) && is_string($password) ? new InvitationRegistration($name, $password) : null;
    }

    public function employeeProof(): ?EmployeeLinkProof
    {
        /** @var array{first_name: string, last_name: string, date_of_birth: string}|null $proof */
        $proof = $this->validated('employee_proof');

        return $proof === null ? null : new EmployeeLinkProof($proof['first_name'], $proof['last_name'], $proof['date_of_birth']);
    }
}
