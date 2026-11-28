<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Report a write failure without retaining its input or driver diagnostics. */
final class CustomerSiteWriteException extends RuntimeException
{
    public readonly ?string $sqlState;

    public function __construct(?string $sqlState = null)
    {
        $this->sqlState = $sqlState !== null && preg_match('/^[A-Z0-9]{5}$/D', $sqlState) === 1 ? $sqlState : null;

        parent::__construct($this->sqlState === null
            ? 'The customer or site change could not be saved.'
            : "The customer or site change could not be saved (SQLSTATE {$this->sqlState}).");
    }
}
