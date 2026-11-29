<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\MembershipContext;

use RuntimeException;

final class MembershipUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This membership is unavailable.');
    }
}
