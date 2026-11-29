<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Invitations\InvitationRegistration;
use Illuminate\Foundation\Http\FormRequest;

final class ConsumeTenantInvitationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'max:128'],
            'name' => ['required_with:password', 'string', 'max:255'],
            'password' => ['required_with:name', 'string', 'max:512'],
        ];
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
}
