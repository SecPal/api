<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Services\GlobalIdentity;

interface GlobalIdentityInvitationReissue extends GlobalIdentityOperationSubject
{
    /**
     * @param  list<string>  $operations
     * @return list<string>
     */
    public function replacementIssuerAccounts(array $operations): array;

    /** Recheck the current domain authority after its account fences are acquired. */
    public function permitsReplacement(GlobalIdentityOperationContext $operation): bool;

    /**
     * Revalidate and establish the replacement invitation in the owning domain
     * using the current database transaction. Return the domain's authorized
     * address if it owns one. Otherwise the incident service uses the exact
     * retained recipient envelope, or the current address of a bound User.
     */
    public function authorizeReplacement(
        GlobalIdentityOperationContext $previous,
        GlobalIdentityOperationContext $replacement,
    ): ?string;
}
