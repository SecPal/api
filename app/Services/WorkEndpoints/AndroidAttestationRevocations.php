<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

final readonly class AndroidAttestationRevocations
{
    /** @param list<string> $deniedSerials */
    public function __construct(public array $deniedSerials, private float $validUntil) {}

    public function current(): bool
    {
        return hrtime(true) / 1e9 < $this->validUntil;
    }
}
