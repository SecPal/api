<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use App\Services\Access\AccessAssignmentInput;
use Carbon\CarbonImmutable;
use SensitiveParameter;

final readonly class TenantBootstrapPlan
{
    /** @param non-empty-list<AccessAssignmentInput> $grants */
    public function __construct(
        public string $approvalId,
        public string $operator,
        public string $name,
        #[SensitiveParameter] public string $recipient,
        public CarbonImmutable $expires,
        public array $grants,
    ) {}
}
