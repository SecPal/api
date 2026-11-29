<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Contracts;

use App\Services\PersonnelEvidence\PrivacyDecision;

interface PersonnelPrivacyJournal
{
    /**
     * Return the detached, base64-encoded receipt only after independent durable
     * retention. The same stream and sequence may be retried with identical bytes.
     * Reject a sequence gap or a conflicting reuse of the same identity.
     */
    public function append(string $stream, PrivacyDecision $decision): string;
}
