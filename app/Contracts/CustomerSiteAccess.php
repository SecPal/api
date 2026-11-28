<?php

// SPDX-FileCopyrightText: 2026 SecPal Contributors
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace App\Contracts;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** The active membership and Access Assignment policy supplies these decisions at cutover. */
interface CustomerSiteAccess
{
    /**
     * Resolve the requested action over the complete set of affected records.
     * An empty target set requires authority over the Tenant itself.
     *
     * @param  array{customer?: string, establishment?: string, site?: string}  $targets
     */
    public function allows(User $actor, int $tenantId, string $permission, array $targets): bool;

    /**
     * Constrain a read to the records visible under the requested permission
     * and affirm the authorization. False denies the read.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $records
     */
    public function constrainRead(User $actor, int $tenantId, string $permission, Builder $records): bool;
}
