<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use Carbon\CarbonImmutable;

final readonly class RetentionDecision
{
    public function __construct(public RetentionState $state, public ?CarbonImmutable $boundary = null) {}
}
