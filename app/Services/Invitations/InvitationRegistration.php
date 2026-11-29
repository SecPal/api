<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\Invitations;

use SensitiveParameter;

final readonly class InvitationRegistration
{
    public function __construct(public string $name, #[SensitiveParameter] public string $password) {}
}
