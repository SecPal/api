<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use App\Services\Access\AccessAssignmentInput;
use App\Services\Access\AccessScope;
use App\Services\Access\AccessScopeType;
use Carbon\CarbonImmutable;
use LogicException;

final readonly class InvitationGrant
{
    /** @param list<string> $rolePermissions */
    public function __construct(public AccessAssignmentInput $input, public array $rolePermissions = []) {}

    /** @return array{permission: ?string, role_id: ?string, targets: list<array{scope: string, id: ?string}>, from: string, until: ?string, role_permissions: list<string>} */
    public function toStorage(): array
    {
        return [
            'permission' => $this->input->permission,
            'role_id' => $this->input->roleId,
            'targets' => array_map(static fn (AccessScope $scope): array => [
                'scope' => $scope->type->value,
                'id' => $scope->id,
            ], $this->input->targets),
            'from' => $this->input->from->format('Y-m-d\TH:i:s.uP'),
            'until' => $this->input->until?->format('Y-m-d\TH:i:s.uP'),
            'role_permissions' => $this->rolePermissions,
        ];
    }

    /** @param array<string, mixed> $row */
    public static function fromStorage(array $row): self
    {
        $permission = $row['permission'] ?? null;
        $role = $row['role_id'] ?? null;
        $from = $row['from'] ?? null;
        $until = $row['until'] ?? null;
        $targets = $row['targets'] ?? null;
        $rights = $row['role_permissions'] ?? null;
        if (! (is_string($permission) xor is_string($role)) || ! is_string($from) || ($until !== null && ! is_string($until))
            || ! is_array($targets) || ! array_is_list($targets) || ! is_array($rights) || ! array_is_list($rights)) {
            throw new LogicException('Invalid invitation grant plan.');
        }
        $scopes = [];
        foreach ($targets as $target) {
            if (! is_array($target) || ! is_string($target['scope'] ?? null)) {
                throw new LogicException('Invalid invitation grant target.');
            }
            $id = $target['id'] ?? null;
            if ($id !== null && ! is_string($id)) {
                throw new LogicException('Invalid invitation grant target.');
            }
            $scopes[] = AccessScope::make(AccessScopeType::from($target['scope']), $id);
        }
        $rolePermissions = [];
        foreach ($rights as $right) {
            if (! is_string($right)) {
                throw new LogicException('Invalid invitation role permissions.');
            }
            $rolePermissions[] = $right;
        }
        $availableFrom = CarbonImmutable::parse($from);
        $availableUntil = $until === null ? null : CarbonImmutable::parse($until);
        $input = is_string($permission)
            ? AccessAssignmentInput::permission($permission, $scopes, $availableFrom, $availableUntil)
            : AccessAssignmentInput::role(is_string($role) ? $role : throw new LogicException('Missing invitation role.'), $scopes, $availableFrom, $availableUntil);

        return new self($input, $rolePermissions);
    }
}
