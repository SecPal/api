<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\WorkEndpoints;

final readonly class AttestedWorkEndpointKey
{
    /** @param list<string> $certificateSerials */
    public function __construct(
        public string $publicKey,
        public array $certificateSerials,
        public int $validUntil,
    ) {}
}
