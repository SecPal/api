<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\PersonnelEvidence;

use Carbon\CarbonImmutable;
use SensitiveParameter;

final readonly class EmploymentEndDecision
{
    /** @param list<string> $observations */
    public function __construct(
        public EmploymentEndBasis $basis,
        public string $evidenceId,
        public string $authorityReference,
        #[SensitiveParameter] public string $reason,
        public CarbonImmutable $effectiveAt,
        public array $observations = [],
        public ?string $replacesApproval = null,
        public ?string $coverageEstablishment = null,
        public ?string $boundaryId = null,
    ) {}
}
