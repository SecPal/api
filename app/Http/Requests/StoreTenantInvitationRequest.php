<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class StoreTenantInvitationRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->isJson() ? $this->json()->all() : $this->request->all();
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'recipient' => ['required', 'string', 'max:320'],
            'grants' => ['required', 'array', 'list', 'min:1', 'max:16'],
            'grants.*' => ['required', 'array:permission,role_id,targets,valid_from,valid_until'],
            'grants.*.permission' => ['required_without:grants.*.role_id', 'prohibits:grants.*.role_id', 'string', 'max:128'],
            'grants.*.role_id' => ['required_without:grants.*.permission', 'uuid'],
            'grants.*.targets' => ['required', 'array', 'list', 'min:1', 'max:16'],
            'grants.*.targets.*' => ['required', 'array:scope,id'],
            'grants.*.targets.*.scope' => ['required', Rule::enum(AccessScopeType::class)],
            'grants.*.targets.*.id' => ['nullable', 'uuid'],
            'grants.*.valid_from' => ['required', 'date'],
            'grants.*.valid_until' => ['nullable', 'date', 'after:grants.*.valid_from'],
        ];
    }

    public function recipient(): string
    {
        /** @var string $recipient */
        $recipient = $this->validated('recipient');

        return $recipient;
    }

    /** @return non-empty-list<AccessAssignmentInput> */
    public function grants(): array
    {
        /** @var non-empty-list<array{
         *     permission?: string, role_id?: string, valid_from: string, valid_until?: ?string,
         *     targets: list<array{scope: string, id?: ?string}>
         * }> $grants
         */
        $grants = $this->validated('grants');
        try {
            return array_map(static function (array $grant): AccessAssignmentInput {
                $targets = array_map(static fn (array $target): AccessScope => AccessScope::make(
                    AccessScopeType::from($target['scope']), $target['id'] ?? null,
                ), $grant['targets']);
                $from = CarbonImmutable::parse($grant['valid_from']);
                $until = isset($grant['valid_until']) ? CarbonImmutable::parse($grant['valid_until']) : null;

                return isset($grant['permission'])
                    ? AccessAssignmentInput::permission($grant['permission'], $targets, $from, $until)
                    : AccessAssignmentInput::role($grant['role_id'] ?? '', $targets, $from, $until);
            }, $grants);
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages(['grants' => ['Invalid invitation grant.']]);
        }
    }
}
