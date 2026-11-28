<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Access;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AccessAssignmentInput
{
    /** @param list<AccessScope> $targets */
    private function __construct(
        public ?string $permission,
        public ?string $roleId,
        public array $targets,
        public CarbonImmutable $from,
        public ?CarbonImmutable $until,
    ) {
        if ($targets === [] || ($until !== null && $until <= $from)
            || count(array_unique(array_map(static fn (AccessScope $scope): string => $scope->key(), $targets))) !== count($targets)) {
            throw new InvalidArgumentException('Invalid access assignment.');
        }
    }

    /** @param list<AccessScope> $targets */
    public static function permission(string $permission, array $targets, CarbonImmutable $from, ?CarbonImmutable $until): self
    {
        return new self($permission, null, $targets, $from, $until);
    }

    /** @param list<AccessScope> $targets */
    public static function role(string $roleId, array $targets, CarbonImmutable $from, ?CarbonImmutable $until): self
    {
        if (! Str::isUuid($roleId)) {
            throw new InvalidArgumentException('Invalid access role.');
        }

        return new self(null, strtolower($roleId), $targets, $from, $until);
    }
}
