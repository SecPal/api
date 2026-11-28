<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use App\Models\AccessAssignment;
use Carbon\CarbonImmutable;

final readonly class EffectiveAccessAssignment
{
    /**
     * @param  list<string>  $permissions
     * @param  list<AccessScope>  $targets
     */
    public function __construct(public AccessAssignment $assignment, public array $permissions, public array $targets) {}

    public function allows(string $permission, AccessScope $scope, CarbonImmutable $at): bool
    {
        if ($this->assignment->revoked_at !== null || $this->assignment->valid_from > $at
            || ($this->assignment->valid_until !== null && $this->assignment->valid_until <= $at)
            || ! in_array($permission, $this->permissions, true)
            || ! AccessPermissionCatalog::applies($permission, $scope->type)) {
            return false;
        }
        foreach ($this->targets as $target) {
            if ($target->covers($scope) && AccessPermissionCatalog::applies($permission, $target->type)) {
                return true;
            }
        }

        return false;
    }

    public function covers(string $permission, AccessScope $scope, CarbonImmutable $at, AccessAssignmentInput $request): bool
    {
        return $this->allows($permission, $scope, $at)
            && $this->assignment->valid_from <= $request->from
            && ($this->assignment->valid_until === null
                || ($request->until !== null && $this->assignment->valid_until >= $request->until));
    }
}
