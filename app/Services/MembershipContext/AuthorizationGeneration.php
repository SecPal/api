<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

/** A server-side reference for pending work. It carries no bearer or session credential. */
final readonly class AuthorizationGeneration
{
    /** @param 'browser'|'native' $transport */
    public function __construct(public string $userId, public string $id, public string $transport) {}
}
